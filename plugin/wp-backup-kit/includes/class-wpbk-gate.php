<?php
/**
 * 清空网站 + 回滚（1.0.1，SPEC 第 7、8 节）
 *
 * 快照不复制整站，用「目录改名」代替拷贝：
 *   - 数据库：全表 dump（含用户表）→ .wpbk-snapshot/db.sql.gz
 *   - 文件：把要清空的目录整体 rename 进快照目录（同分区，秒级、零拷贝、100% 可还原）
 * 清空范围 A：内容表清空 + uploads 清空 + 非激活主题/插件挪走；
 * 保留：表结构、当前管理员账号、激活主题/插件、本插件自身。
 */
defined('ABSPATH') || exit;

class WPBK_Gate
{
    const OPT = 'wpbk_gate';
    const SNAP = '.wpbk-snapshot';

    /** 确认词：中文 / 英文任一匹配（大小写、首尾空格忽略） */
    const W_PURGE = ['确认清空', 'confirm purge'];
    const W_ROLLBACK = ['确认回滚', 'confirm rollback'];

    /** 清空时整表清掉的内容表（保留 options / users / usermeta 等运行必需） */
    private static $content_tables = [
        'posts', 'postmeta', 'comments', 'commentmeta',
        'terms', 'term_taxonomy', 'term_relationships', 'termmeta', 'links',
    ];

    public static function dir()
    {
        return WP_CONTENT_DIR . '/' . self::SNAP;
    }

    public static function db_gz()
    {
        return self::dir() . '/db.sql.gz';
    }

    public static function db_plain()
    {
        return self::dir() . '/db.sql';
    }

    public static function meta_path()
    {
        return self::dir() . '/meta.json';
    }

    /** 读任务状态（带僵尸清理：30 分钟无心跳且未完成 → 清掉） */
    public static function get()
    {
        $s = get_option(self::OPT, null);
        if (!is_array($s)) {
            return null;
        }
        if (empty($s['done']) && time() - (int) ($s['hb'] ?? 0) > 1800) {
            self::clear();
            WPBK_Util::log('清理僵尸清空/回滚任务（超 30 分钟无心跳）');
            return null;
        }
        return $s;
    }

    public static function save(array $s)
    {
        $s['hb'] = time();
        update_option(self::OPT, $s, false);
        return $s;
    }

    public static function clear()
    {
        delete_option(self::OPT);
    }

    public static function meta()
    {
        $f = self::meta_path();
        if (!is_file($f)) {
            return null;
        }
        $m = json_decode((string) @file_get_contents($f), true);
        return is_array($m) ? $m : null;
    }

    public static function has_snapshot()
    {
        return is_file(self::db_gz());
    }

    /** 快照摘要（面板显示用，不触发任何写操作） */
    public static function snapshot_info()
    {
        $m = self::meta();
        if (!$m || !self::has_snapshot() || self::consumed($m)) {
            return ['exists' => false];
        }
        return [
            'exists' => true,
            'time' => (int) ($m['time'] ?? 0),
            'size' => (int) ($m['db_size'] ?? 0) + (int) ($m['files_bytes'] ?? 0),
            'files' => (int) ($m['files_count'] ?? 0),
            'dirs' => count((array) ($m['dirs'] ?? [])),
            'tables' => count((array) ($m['tables'] ?? [])),
        ];    }

    public static function word($kind)
    {
        // 走 __() 便于其他语言用户按界面语言输入；中英任一匹配即通过
        return $kind === 'rollback' ? __('确认回滚', 'wp-backup-kit') : __('确认清空', 'wp-backup-kit');
    }

    public static function check_word($input, $kind)
    {
        $in = strtolower(trim((string) $input));
        if ($in === '') {
            return false;
        }
        $words = $kind === 'rollback' ? self::W_ROLLBACK : self::W_PURGE;
        foreach ($words as $w) {
            if ($in === strtolower($w)) {
                return true;
            }
        }
        return false;
    }

    /** 互斥：同一时间只允许一个任务（已完成/已失败的不算占位） */
    public static function busy()
    {
        $j = WPBK_Job::get();
        if ($j && !in_array((string) ($j['phase'] ?? ''), ['done', 'error', 'aborted'], true)) {
            return '当前有备份任务在进行（' . $j['phase'] . '）';
        }
        $r = WPBK_Restore::get();
        if ($r && !in_array((string) ($r['phase'] ?? ''), ['done', 'error'], true)) {
            return '当前有恢复任务在进行（' . ($r['phase'] ?? '') . '）';
        }
        $g = self::get();
        if ($g && empty($g['done']) && ($g['phase'] ?? '') !== 'error') {
            return '已有清空/回滚任务在跑';
        }
        return '';
    }

    public static function purge_start($confirm, $snapshot = true)
    {
        if (!self::check_word($confirm, 'purge')) {
            return new WP_Error('word', '确认词不对，请输入：' . self::word('purge'));
        }
        $busy = self::busy();
        if ($busy) {
            return new WP_Error('busy', $busy);
        }
        $dir = self::dir();

        // 快照里已经躺着原始文件（上次清空挪进去的）→ 这时它全站唯一一份，
        // 再清一次就等于把原件删了。必须先回滚（或手动删除快照）才允许重新清空。
        $old = self::meta();
        if ($old && !empty($old['dirs']) && !self::consumed($old)) {
            return new WP_Error('snap_holds', '快照里还存着清空前的原始文件（全站唯一一份），'
                . '再清空会把它删掉。请先「回滚」把文件放回去，或手动删除 '
                . self::SNAP . ' 目录后再清空。');
        }

        // 只保留一份快照：先清掉旧的（目录不存在也无所谓），再建新目录
        self::wipe_snapshot();
        wp_mkdir_p($dir);

        $s = [
            'op' => 'purge',
            'phase' => $snapshot ? 'snapshot_db' : 'clear_db',
            'started' => time(),
            'done' => false,
            'do_snapshot' => (bool) $snapshot,
            'db_state' => $dir . '/db.state.json',
            'db_rows' => 0,
            'renamed' => [],
            'cleared' => [],
            'errors' => [],
            'deleted_files' => 0,
        ];
        self::save($s);
        WPBK_Util::log('清空任务开始（' . ($snapshot ? '先做快照' : '不做快照') . '）');
        return $s;
    }

    public static function purge_step($budget = 12.0)
    {
        $s = self::get();
        if (!$s || ($s['op'] ?? '') !== 'purge') {
            return new WP_Error('none', '没有进行中的清空任务');
        }
        $start = microtime(true);
        try {
            switch ($s['phase']) {
                case 'snapshot_db':
                    $d = new WPBK_Dumper('full', $s['db_state'], self::db_gz(), [], true, false);
                    $r = $d->dump(min(10, $budget));
                    $s['db_rows'] = (int) ($r['rows'] ?? 0);
                    if (!empty($r['done'])) {
                        $s['phase'] = 'snapshot_files';
                        WPBK_Util::log('快照数据库完成：' . (int) ($r['tables'] ?? 0) . ' 表 / '
                            . (int) ($r['rows'] ?? 0) . ' 行');
                    }
                    break;

                case 'snapshot_files':
                    $plan = self::plan_renames();
                    $moved = [];
                    $fatal = 0;
                    foreach ($plan as $p) {
                        list($from, $to) = $p;
                        if (!file_exists($from)) {
                            continue;
                        }
                        wp_mkdir_p(dirname($to));
                        if (is_dir($to)) {
                            // 目标已存在（上次残留）：不覆盖，跳过并记账
                            $s['errors'][] = '快照目标已存在，跳过：' . $to;
                            $fatal++;
                            continue;
                        }
                        if (!@rename($from, $to)) {
                            $s['errors'][] = '改名失败：' . $from;
                            $fatal++;
                            continue;
                        }
                        $moved[] = ['from' => $from, 'to' => $to];
                    }
                    $s['renamed'] = $moved;
                    if ($fatal > 0) {
                        // 文件没全部挪进快照就清库 = 原件和内容一起丢，必须停手
                        $s['phase'] = 'error';
                        $s['errors'][] = '有 ' . $fatal . ' 个目录未能进快照，已停止清空（未动数据库）';
                        WPBK_Util::log('快照文件失败 ' . $fatal . ' 个目录，熔断清空流程');
                        break;
                    }
                    $st = json_decode((string) @file_get_contents($s['db_state']), true);
                    self::write_meta([
                        'time' => time(),
                        'op' => 'purge',
                        'tables' => is_array($st) ? (array) ($st['tables'] ?? []) : [],
                        'db_size' => (int) @filesize(self::db_gz()),
                        'dirs' => $moved,
                        'consumed' => false,
                    ]);
                    // 清空的目录要重新建出来，否则后续推送/上传会失败
                    wp_mkdir_p(WP_CONTENT_DIR . '/uploads');
                    @file_put_contents(WP_CONTENT_DIR . '/uploads/index.php', "<?php\n// Silence is golden.\n");
                    $s['phase'] = 'clear_db';
                    WPBK_Util::log('快照文件完成：' . count($moved) . ' 个目录已挪进快照');
                    break;

                case 'clear_db':
                    global $wpdb;
                    $cleared = [];
                    foreach (self::$content_tables as $t) {
                        $full = $wpdb->prefix . $t;
                        $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $full));
                        if ($exists !== $full) {
                            continue;
                        }
                        if ($wpdb->query("TRUNCATE TABLE `{$full}`") === false) {
                            $s['errors'][] = '清空失败：' . $full;
                            continue;
                        }
                        $cleared[] = $full;
                    }
                    $s['cleared'] = $cleared;
                    $s['phase'] = 'done';
                    $s['done'] = true;
                    WPBK_Util::log('清空完成：' . count($cleared) . ' 张内容表');
                    break;

                case 'done':
                default:
                    $s['done'] = true;
                    break;
            }
        } catch (Throwable $e) {
            $s['errors'][] = $e->getMessage();
            $s['phase'] = 'error';
            WPBK_Util::log('清空异常：' . $e->getMessage());
        }
        self::save($s);
        return self::status($s, $start);
    }

    public static function rollback_start($confirm)
    {
        if (!self::check_word($confirm, 'rollback')) {
            return new WP_Error('word', '确认词不对，请输入：' . self::word('rollback'));
        }
        $busy = self::busy();
        if ($busy) {
            return new WP_Error('busy', $busy);
        }
        if (!self::has_snapshot()) {
            return new WP_Error('nosnap', '没有可用的快照，回滚无从执行');
        }
        $s = [
            'op' => 'rollback',
            'phase' => 'restore_files',
            'started' => time(),
            'done' => false,
            'file_idx' => 0,
            'sql_offset' => 0,
            'sql_done' => 0,
            'errors' => [],
            'restored_files' => 0,
        ];
        self::save($s);
        WPBK_Util::log('回滚任务开始');
        return $s;
    }

    public static function rollback_step($budget = 12.0)
    {
        $s = self::get();
        if (!$s || ($s['op'] ?? '') !== 'rollback') {
            return new WP_Error('none', '没有进行中的回滚任务');
        }
        $start = microtime(true);
        $m = self::meta();
        try {
            switch ($s['phase']) {
                case 'restore_files':
                    $dirs = self::rollback_plan($m);
                    if (!$dirs) {
                        $s['errors'][] = '快照里没有可还原的目录';
                        $s['phase'] = 'done';
                        $s['done'] = true;
                        break;
                    }
                    $i = (int) $s['file_idx'];
                    while ($i < count($dirs)) {
                        $d = $dirs[$i];
                        $from = (string) $d['from'];
                        $to = (string) $d['to'];
                        $i++;
                        if (!file_exists($to)) {
                            $s['errors'][] = '快照文件缺失：' . $to;
                            continue;
                        }
                        // 当前目录（清空后新进来的文件）先挪到 failed 区，不直接删
                        if (file_exists($from)) {
                            $fail = self::dir() . '/failed/' . gmdate('Ymd-His') . '/' . basename($from);
                            wp_mkdir_p(dirname($fail));
                            if (!@rename($from, $fail)) {
                                $s['errors'][] = '无法腾空目标：' . $from;
                                continue;
                            }
                        }
                        wp_mkdir_p(dirname($from));
                        if (!@rename($to, $from)) {
                            $s['errors'][] = '还原失败：' . $to;
                            continue;
                        }
                        $s['restored_files']++;
                        if (microtime(true) - $start > $budget) {
                            break;
                        }
                    }
                    $s['file_idx'] = $i;
                    if ($i >= count($dirs)) {
                        $s['phase'] = 'restore_db';
                    }
                    break;

                case 'restore_db':
                    if (!is_file(self::db_plain()) && !self::decompress($s)) {
                        $s['phase'] = 'done';
                        $s['done'] = true;
                        $s['errors'][] = '快照数据库解压失败，文件已还原但数据未导入';
                        break;
                    }
                    $r = self::run_sql_slice($s, $budget);
                    $s['sql_done'] += $r['count'];
                    if ($r['done']) {
                        $s['phase'] = 'done';
                        $s['done'] = true;
                        WPBK_Util::log('回滚完成：' . $s['restored_files'] . ' 个文件 / ' . $s['sql_done'] . ' 条 SQL');
                        // 快照已被消费（文件已挪回原位、库已导入），留着只会让界面
                        // 仍显示「可回滚」而实际无从再滚。有错误则保留现场供排查。
                        if (empty($s['errors'])) {
                            self::consume_snapshot();
                        }
                    }
                    break;

                case 'done':
                default:
                    $s['done'] = true;
                    break;
            }
        } catch (Throwable $e) {
            $s['errors'][] = $e->getMessage();
            $s['phase'] = 'error';
            WPBK_Util::log('回滚异常：' . $e->getMessage());
        }
        self::save($s);
        return self::status($s, $start);
    }

    /** 状态输出（面板用） */
    public static function status($s = null, $start = null)
    {
        if ($s === null) {
            $s = self::get();
        }
        $phases = ['snapshot_db' => 10, 'snapshot_files' => 45, 'clear_db' => 80, 'done' => 100,
                   'restore_files' => 40, 'restore_db' => 85, 'error' => 100];
        $phase = $s ? (string) ($s['phase'] ?? '') : '';
        $pct = $phase !== '' && isset($phases[$phase]) ? $phases[$phase] : 0;
        return [
            'active' => $s && empty($s['done']) && $phase !== 'error',
            'op' => $s ? (string) ($s['op'] ?? '') : '',
            'phase' => $phase,
            'progress' => $pct,
            'done' => $s ? !empty($s['done']) : false,
            'errors' => $s ? count((array) ($s['errors'] ?? [])) : 0,
            'error_list' => $s ? array_slice((array) ($s['errors'] ?? []), 0, 8) : [],
            'deleted_files' => 0,
            'cleared_tables' => $s ? count((array) ($s['cleared'] ?? [])) : 0,
            'restored_files' => $s && isset($s['restored_files']) ? (int) $s['restored_files'] : 0,
            'sql' => $s && isset($s['sql_done']) ? (int) $s['sql_done'] : 0,
            'snapshot' => self::snapshot_info(),
            'words' => ['purge' => self::word('purge'), 'rollback' => self::word('rollback')],
            'elapsed' => $s && $start ? round(microtime(true) - $start, 2) : null,
        ];
    }

    public static function abort()
    {
        $s = self::get();
        if (!$s) {
            return true;
        }
        if (!in_array($s['phase'] ?? '', ['snapshot_db', 'restore_files'], true)) {
            return new WP_Error('late', '任务已进入不可中断阶段，请等它跑完再用回滚');
        }
        self::clear();
        WPBK_Util::log('清空/回滚任务已中止');
        return true;
    }

    // ---------------------------------------------------------------- 内部

    /** 生成改名计划：uploads 整体、非激活主题、非激活插件（本插件永不挪） */
    private static function plan_renames()
    {
        $out = [];
        $uploads = WP_CONTENT_DIR . '/uploads';
        if (is_dir($uploads)) {
            $out[] = [$uploads, self::dir() . '/files/uploads'];
        }

        $keep_theme = [get_template(), get_stylesheet(), defined('WP_DEFAULT_THEME') ? WP_DEFAULT_THEME : 'twentytwentyfour'];
        foreach ((array) glob(WP_CONTENT_DIR . '/themes/*') as $p) {
            if (!is_dir($p)) {
                continue;
            }
            $name = basename($p);
            if (in_array($name, $keep_theme, true)) {
                continue;
            }
            $out[] = [$p, self::dir() . '/files/themes/' . $name];
        }

        $self = basename(dirname(WPBK_FILE));
        $keep_plugin = [$self];
        foreach ((array) get_option('active_plugins', []) as $a) {
            $a = (string) $a;
            if ($a !== '') {
                $keep_plugin[] = explode('/', $a)[0];
            }
        }
        foreach ((array) glob(WP_PLUGIN_DIR . '/*') as $p) {
            if (!is_dir($p)) {
                continue;
            }
            $name = basename($p);
            if (in_array($name, $keep_plugin, true)) {
                continue;
            }
            $out[] = [$p, self::dir() . '/files/plugins/' . $name];
        }
        return $out;
    }

    private static function write_meta(array $m)
    {
        wp_mkdir_p(self::dir());
        @file_put_contents(self::meta_path(), json_encode($m, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /** 这份快照是否已被回滚消费掉 */
    private static function consumed($m)
    {
        return !empty($m['consumed']);
    }

    /**
     * 回滚用改名计划：优先用快照里记的清单。
     * meta 丢了 / 目录清单空但快照里确实有文件时，按约定布局反推，避免「文件不还原只导库」的半截状态。
     */
    private static function rollback_plan($m)
    {
        $dirs = (array) (($m['dirs'] ?? []) ?: []);
        if ($dirs) {
            return $dirs;
        }
        $root = self::dir() . '/files';
        if (!is_dir($root)) {
            return [];
        }
        $out = [];
        if (is_dir($root . '/uploads')) {
            $out[] = ['from' => WP_CONTENT_DIR . '/uploads', 'to' => $root . '/uploads'];
        }
        foreach (['themes' => WP_CONTENT_DIR . '/themes', 'plugins' => WP_PLUGIN_DIR] as $k => $dest) {
            foreach ((array) glob($root . '/' . $k . '/*') as $p) {
                if (is_dir($p)) {
                    $out[] = ['from' => $dest . '/' . basename($p), 'to' => $p];
                }
            }
        }
        return $out;
    }

    /** 回滚完成后把快照标记为已消费并清掉数据库副本（文件已归位，留着占空间且状态会混淆） */
    private static function consume_snapshot()
    {
        $m = self::meta();
        if ($m) {
            $m['consumed'] = true;
            $m['dirs'] = [];
            $m['consumed_time'] = time();
            self::write_meta($m);
        }
        @unlink(self::db_gz());
        @unlink(self::db_plain());
        @unlink(self::dir() . '/db.state.json');
        @rmdir(self::dir() . '/files/themes');
        @rmdir(self::dir() . '/files/plugins');
        @rmdir(self::dir() . '/files');
    }

    private static function wipe_snapshot()
    {
        $dir = self::dir();
        if (!is_dir($dir)) {
            return;
        }
        self::rmdir($dir);
    }

    private static function rmdir($dir)
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach ((array) glob($dir . '/*') as $f) {
            if (is_dir($f)) {
                self::rmdir($f);
            } else {
                @unlink($f);
            }
        }
        @unlink($dir . '/index.php');
        @rmdir($dir);
    }

    private static function count_files($dir)
    {
        $n = 0;
        $it = @new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY
        );
        foreach ($it as $f) {
            if ($f->isFile()) {
                $n++;
            }
        }
        return $n;
    }

    /** 把 db.sql.gz 解压成 db.sql（分块，一次跑完；超大库也只是一次文件流） */
    private static function decompress(array $s)
    {
        $gz = self::db_gz();
        if (!is_file($gz)) {
            return false;
        }
        if (!function_exists('gzopen')) {
            return false;
        }
        $fh = @gzopen($gz, 'rb');
        if (!$fh) {
            return false;
        }
        $out = @fopen(self::db_plain(), 'wb');
        if (!$out) {
            gzclose($fh);
            return false;
        }
        while (!gzeof($fh)) {
            $buf = gzread($fh, 262144);
            if ($buf === false) {
                break;
            }
            fwrite($out, $buf);
        }
        gzclose($fh);
        fclose($out);
        return is_file(self::db_plain());
    }

    /** 从 db.sql 的指定偏移继续执行语句，返回 ['done'=>bool,'count'=>int] */
    private static function run_sql_slice(array &$s, $budget)
    {
        global $wpdb;
        $fh = @fopen(self::db_plain(), 'rb');
        if (!$fh) {
            return ['done' => true, 'count' => 0];
        }
        fseek($fh, (int) $s['sql_offset']);
        $start = microtime(true);
        $count = 0;
        $buf = '';
        $done = false;
        while (!feof($fh)) {
            $chunk = fread($fh, 262144);
            if ($chunk === false || $chunk === '') {
                $done = true;
                break;
            }
            $buf .= $chunk;
            $parts = preg_split('/;\n/', $buf);
            // 最后一段可能不完整，留在 buffer 里
            $buf = array_pop($parts);
            foreach ($parts as $sql) {
                // 注释行要逐行剔掉，整段 trim 后判 '--' 会把注释后面的 DROP/CREATE 一起丢掉
                $lines = preg_split('/\r?\n/', $sql);
                $keep = [];
                foreach ((array) $lines as $ln) {
                    if (preg_match('/^\s*--/', $ln)) {
                        continue;
                    }
                    $keep[] = $ln;
                }
                $sql = trim(implode("\n", $keep));
                if ($sql === '') {
                    continue;
                }
                $wpdb->query($sql);
                if ($wpdb->last_error !== '') {
                    $s['errors'][] = 'SQL 失败：' . substr($wpdb->last_error, 0, 160);
                    $wpdb->last_error = '';
                }
                $count++;
            }
            $s['sql_offset'] = ftell($fh);
            if (microtime(true) - $start > $budget) {
                break;
            }
        }
        if (feof($fh)) {
            if (trim($buf) !== '') {
                $wpdb->query(trim($buf));
                $count++;
            }
            $done = true;
            @unlink(self::db_plain());
        }
        fclose($fh);
        return ['done' => $done, 'count' => $count];
    }
}
