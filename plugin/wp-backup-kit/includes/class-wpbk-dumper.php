<?php
defined('ABSPATH') || exit;

/**
 * 数据库导出：按表分片、按主键游标翻页，逐表写成一个独立的 gzip 成员。
 * 多成员 gzip 是标准允许的（gunzip / gzopen 都认），好处是每张表都能断点续传。
 */
class WPBK_Dumper
{
    const CHUNK_ROWS = 800;
    const MAX_STMT_BYTES = 524288;

    private $wpdb;
    private $profile;
    private $state_path;
    private $out_path;
    private $start = 0.0;
    private $budget = 15.0;
    private $columns = [];
    private $needles = [];
    private $host_re = null;
    /** 克隆档的 WebP 改名表：uploads 相对路径 => 新相对路径（转码失败的项不在表内，引用保持原样） */
    private $ext_map = [];
    /** 裸文件名索引（_wp_attachment_metadata.sizes[].file 只有文件名，不含目录） */
    private $ext_base = null;
    /** 回滚快照要连用户表一起存（还原账号状态），备份包则永远不含用户表 */
    private static $keep_users = false;
    /** 快照不做 URL 占位符（回滚必须原样还原） */
    private $encode = true;

    /** 精简/克隆模式整表丢弃的：纯索引、缓存、队列（都能重扫重建） */
    /** 注意：trrocket_translations 是真翻译内容，wc_webhooks 是配置，两者都不能丢 */
    private static $drop_tables = [
        'trrocket_occurrences', 'trrocket_strings', 'trrocket_search',
        'trrocket_search_posts', 'trrocket_stats',
        'trp_gettext_original_strings', 'trp_gettext_original_meta', 'trp_gettext_en_us',
        'trp_gettext_fr_fr', 'trp_original_strings', 'trp_original_meta',
        'trp_dictionary_en_us_fr_fr', 'trp_machine_translation_locks', 'trp_original_languages',
        'actionscheduler_actions', 'actionscheduler_logs', 'actionscheduler_claims',
        'wc_admin_notes', 'wc_admin_note_actions',
        'woocommerce_sessions', 'woocommerce_log', 'woocommerce_payment_tokens',
        'wc_rate_limits', 'wc_reserved_stock', 'wc_download_log',
        'litespeed_url', 'litespeed_url_file', 'e_events',
        'hostinger_reach_carts', 'hostinger_reach_forms', 'hostinger_reach_contact_lists',
        'jetpack_sync_queue',
    ];

    /** options 里可以丢的（能自动重建/纯缓存） */
    private static $drop_options_like = [
        'elementor_remote_info_library',
        'xts_backups_auto',
        'rewrite_rules',
        'woocommerce_marketplace_suggestions',
        'elementor_log',
        '_transient_*',
        '_site_transient_*',
        'uninstall_plugins',
    ];

    public function __construct($profile, $state_path, $out_path, array $ext_map = [], $with_users = false, $encode = true)
    {
        global $wpdb;
        $this->wpdb = $wpdb;
        $this->profile = $profile;
        $this->state_path = $state_path;
        $this->out_path = $out_path;
        $this->ext_map = $ext_map;
        // 裸文件名索引一次建好（几百上千项），避免每条记录每张图重复算
        $this->ext_base = $ext_map ? WPBK_WebP::basename_index($ext_map) : null;
        self::$keep_users = (bool) $with_users;
        $this->encode = (bool) $encode;
        // 站点地址 → 占位符（三种档都做）
        $this->needles = WPBK_Url::needles();
        $this->host_re = WPBK_Url::host_regex();
    }

    public static function table_allowed($name, $profile)
    {
        $short = preg_replace('/^' . preg_quote($GLOBALS['wpdb']->prefix, '/') . '/', '', $name);
        // 用户表任何档都不打包：包里不该出现账号、密码哈希、会话令牌。
        // 恢复端也不导入用户表 → 恢复完还是本站原来的管理员，不用重新登录。
        if (in_array($short, ['users', 'usermeta'], true)) {
            return self::$keep_users;
        }
        if ($profile === 'full') {
            return true;
        }
        foreach (self::$drop_tables as $t) {
            if ($short === $t) {
                return false;
            }
        }
        return true;
    }

    public static function option_allowed($name, $profile)
    {
        // 本插件自己的运行时状态一律不进包：任务断点、锁、恢复状态里存的是服务器绝对路径；
        // wpbk_peer_conf 存的是配对密钥（进包等于把目标站钥匙送人）；历史里也全是本机路径。
        if (strpos($name, 'wpbk_') === 0) {
            return false;
        }
        if ($profile === 'full') {
            return true;
        }
        foreach (self::$drop_options_like as $pat) {
            if (fnmatch($pat, $name)) {
                return false;
            }
        }
        return true;
    }

    public function state()
    {
        if (file_exists($this->state_path)) {
            $s = json_decode((string) file_get_contents($this->state_path), true);
            if (is_array($s)) {
                return $s;
            }
        }
        return ['idx' => 0, 'tables' => null, 'last_pk' => null, 'offset' => 0, 'rows' => 0, 'head' => false, 'done' => false];
    }

    private function save($s)
    {
        file_put_contents($this->state_path, json_encode($s));
    }

    public function dump($budget = 15.0)
    {
        $start = microtime(true);
        $this->start = $start;
        $this->budget = $budget;
        $s = $this->state();
        if ($s['done']) {
            return ['done' => true, 'tables' => count((array) $s['tables']), 'rows' => $s['rows']];
        }
        if ($s['tables'] === null) {
            $all = $this->wpdb->get_col('SHOW TABLES');
            $s['tables'] = array_values(array_filter($all, function ($t) {
                return self::table_allowed($t, $this->profile);
            }));
            $this->save($s);
        }

        while ($s['idx'] < count($s['tables'])) {
            $table = $s['tables'][$s['idx']];
            $res = $this->dump_table($table, $s);
            if ($res === false) {
                $this->save($s);
                return ['done' => false, 'table' => $table, 'rows' => $s['rows'], 'elapsed' => round(microtime(true) - $start, 2)];
            }
            $s['idx']++;
            $s['rows'] += $res;
            $s['offset'] = 0;
            $s['last_pk'] = null;
            $s['head'] = false;
            $this->save($s);
            if (microtime(true) - $start > $budget) {
                return ['done' => false, 'table' => $table, 'rows' => $s['rows'], 'elapsed' => round(microtime(true) - $start, 2)];
            }
        }
        $s['done'] = true;
        $this->save($s);
        return ['done' => true, 'tables' => count($s['tables']), 'rows' => $s['rows']];
    }

    /** 单表落盘，未完成返回 false（已保存断点） */
    private function dump_table($table, array &$s)
    {
        $fh = fopen($this->out_path, 'ab');
        if (!$fh) {
            throw new RuntimeException('无法写入 SQL 临时文件');
        }
        $gzip = deflate_init(ZLIB_ENCODING_GZIP, ['level' => 6]);

        $write = function ($text) use (&$gzip, $fh) {
            $z = deflate_add($gzip, $text, ZLIB_NO_FLUSH);
            if ($z !== '') {
                fwrite($fh, $z);
            }
        };

        $got_rows = 0;
        // 每个表一个 gzip 成员，头里带注释方便人工排查
        $write("\n-- ----------------------------\n-- Table: {$table}\n-- ----------------------------\n");
        if (empty($s['head'])) {
            $create = $this->wpdb->get_row("SHOW CREATE TABLE `{$table}`", ARRAY_N);
            if ($create && isset($create[1])) {
                $write("DROP TABLE IF EXISTS `{$table}`;\n");
                $write($create[1] . ";\n");
            }
            $s['head'] = true;
        }

        $pk = $this->primary_key($table);
        $skip_rev = ($table === $this->wpdb->posts && $this->profile !== 'full');
        $type_idx = null;
        if ($skip_rev) {
            if (!isset($this->columns[$table])) {
                $this->columns[$table] = $this->wpdb->get_col("SHOW COLUMNS FROM `{$table}`");
            }
            $type_idx = array_search('post_type', $this->columns[$table], true);
        }

        $last = $s['last_pk'];
        $offset = (int) $s['offset'];

        while (true) {
            if ($pk !== null) {
                $where = $last === null ? '' : 'WHERE `' . $pk . '` > ' . (is_numeric($last) ? $last : "'" . $this->esc($last) . "'");
                $sql = "SELECT * FROM `{$table}` {$where} ORDER BY `{$pk}` ASC LIMIT " . self::CHUNK_ROWS;
            } else {
                $sql = "SELECT * FROM `{$table}` LIMIT {$offset}, " . self::CHUNK_ROWS;
            }
            $rows = $this->wpdb->get_results($sql, ARRAY_N);
            if (!$rows) {
                break;
            }
            $batch = [];
            $stmt_bytes = 0;
            foreach ($rows as $r) {
                if ($skip_rev && $type_idx !== false && $type_idx !== null && isset($r[$type_idx]) && $r[$type_idx] === 'revision') {
                    continue;
                }
                if ($table === $this->wpdb->options) {
                    $opt = (string) $r[1];
                    if (!self::option_allowed($opt, $this->profile)) {
                        continue;
                    }
                }
                // 全库文本值统一编码：本站地址 → __WPBK_HOME__（含序列化递归、JSON 转义形态）
                // home/siteurl 不需要特殊处理，它们本身就是本站地址，编码后自然变成占位符，
                // 且子目录安装（site.com/wp）会保留成 __WPBK_HOME__/wp。
                $vals = [];
                foreach ($r as $v) {
                    if (is_string($v) && $v !== '' && $this->encode) {
                        // 域名占位符 + 克隆档图片改名的顺序无关，都下沉到序列化叶子层处理，
                        // 否则 s:17:"x.jpg" 被替换成更长的 .webp 会让 unserialize 整串失败。
                        $v = WPBK_Url::encode($v, $this->needles, $this->host_re, $this->ext_map, $this->ext_base);
                    }
                    $vals[] = $this->val($v);
                }
                $line = '(' . implode(',', $vals) . ')';
                $batch[] = $line;
                $stmt_bytes += strlen($line);
                if ($stmt_bytes > self::MAX_STMT_BYTES) {
                    $write("INSERT INTO `{$table}` VALUES\n" . implode(",\n", $batch) . ";\n");
                    $batch = [];
                    $stmt_bytes = 0;
                }
                $got_rows++;
                if ($pk !== null) {
                    $last = $r[0];
                } else {
                    $offset++;
                }
            }
            if ($batch) {
                $write("INSERT INTO `{$table}` VALUES\n" . implode(",\n", $batch) . ";\n");
            }
            // 断点：把进度存下来再决定是否让出
            $s['last_pk'] = $last;
            $s['offset'] = $offset;
            $this->save($s);
            if (microtime(true) - $this->start > min(12, $this->budget)) {
                $write('');
                fwrite($fh, deflate_add($gzip, '', ZLIB_FINISH));
                fclose($fh);
                return false;
            }
            if (count($rows) < self::CHUNK_ROWS) {
                break;
            }
        }

        fwrite($fh, deflate_add($gzip, '', ZLIB_FINISH));
        fclose($fh);
        return $got_rows;
    }

    private function primary_key($table)
    {
        $keys = $this->wpdb->get_results("SHOW KEYS FROM `{$table}` WHERE Key_name = 'PRIMARY'", ARRAY_A);
        $cols = [];
        foreach ((array) $keys as $k) {
            if (!empty($k['Column_name'])) {
                $cols[] = $k['Column_name'];
            }
        }
        // 复合主键用 keyset 会漏行，退回 offset 分页
        return count($cols) === 1 ? $cols[0] : null;
    }

    private function esc($v)
    {
        if (method_exists($this->wpdb, '_real_escape')) {
            return $this->wpdb->_real_escape($v);
        }
        return addslashes($v);
    }

    private function val($v)
    {
        if ($v === null) {
            return 'NULL';
        }
        if (is_int($v) || is_float($v)) {
            return (string) $v;
        }
        return "'" . $this->esc((string) $v) . "'";
    }
}
