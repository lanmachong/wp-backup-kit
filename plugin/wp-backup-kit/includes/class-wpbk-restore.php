<?php
defined('ABSPATH') || exit;

/**
 * 恢复：解包 → 落盘 → 导库 → 域名对齐。
 * 与备份对称的分步状态机：前端反复调用 step，超时可从断点续。
 *
 * 只认本插件生成的包（必须有 manifest.json），不猜别人的包结构。
 */
class WPBK_Restore
{
    /** 状态存文件而不是 wp_options：导库会用备份里的 options 表整表覆盖，
     *  存库里会被冲掉（且对象缓存陈旧导致 update_option 失效），存文件免疫。 */
    public static function state_file()
    {
        return WPBK_Util::tmp_dir() . '/restore-state.json';
    }

    public static function get()
    {
        $f = self::state_file();
        if (!is_file($f)) {
            // 兼容旧版：状态还在 option 里就迁到文件
            $old = get_option('wpbk_restore');
            if (is_array($old)) {
                self::save($old);
                delete_option('wpbk_restore');
                return $old;
            }
            return null;
        }
        $s = json_decode((string) file_get_contents($f), true);
        return is_array($s) ? $s : null;
    }

    public static function save(array $s)
    {
        @file_put_contents(self::state_file(), json_encode($s), LOCK_EX);
    }

    public static function clear()
    {
        $s = self::get();
        if ($s) {
            @unlink($s['list_file'] ?? '');
            @unlink($s['db_file'] ?? '');
        }
        @unlink(self::state_file());
        delete_option('wpbk_restore');
        WPBK_Util::unlock('restore');
    }

    /** 读 manifest（只取需要的字段，23k 条文件清单不进内存） */
    public static function manifest($zip)
    {
        $raw = WPBK_Archiver::read_entry($zip, 'manifest.json');
        if (!$raw) {
            return null;
        }
        $m = json_decode($raw, true);
        return (is_array($m) && ($m['format'] ?? '') === 'wpbk-zip') ? $m : null;
    }

    public static function start($zip, array $opts = [])
    {
        if (WPBK_Job::active()) {
            return new WP_Error('busy', '有备份任务在跑，先等它结束或中止');
        }
        if (!WPBK_Util::lock('restore', 1800)) {
            return new WP_Error('busy', '已有恢复任务在跑');
        }
        $zip = realpath($zip);
        if (!$zip || !is_file($zip)) {
            return new WP_Error('nofile', '找不到备份包');
        }
        $m = self::manifest($zip);
        if (!$m) {
            return new WP_Error('badzip', '不是本插件生成的包（缺 manifest.json）');
        }

        $files = isset($m['files']) && is_array($m['files']) ? $m['files'] : [];
        $total = 0;
        $bytes = 0;
        $db_size = 0;
        $id = gmdate('Ymd-His') . '-' . substr(md5(uniqid('', true)), 0, 6);
        $list = WPBK_Util::tmp_dir() . '/restore-' . $id . '.jsonl';
        $fh = fopen($list, 'wb');
        foreach ($files as $f) {
            $p = (string) ($f['p'] ?? '');
            if ($p === '' || $p === 'manifest.json' || $p === 'db.sql.gz') {
                continue;
            }
            fwrite($fh, json_encode(['p' => $p, 's' => (int) ($f['s'] ?? 0)]) . "\n");
            $total++;
            $bytes += (int) ($f['s'] ?? 0);
        }
        fclose($fh);
        foreach (WPBK_Archiver::list_entries($zip) as $e) {
            if ($e['name'] === 'db.sql.gz') {
                $db_size = (int) $e['size'];
            }
        }

        $state = [
            'id' => $id,
            'zip' => $zip,
            'file' => basename($zip),
            'profile' => (string) ($m['profile'] ?? ''),
            'created' => (string) ($m['created'] ?? ''),
            'src_url' => (string) ($m['site']['url'] ?? ''),
            'home' => home_url(),
            'opts' => [
                'files' => !empty($opts['files']),
                'db' => !empty($opts['db']),
                'config' => !empty($opts['config']),
            ],
            'list_file' => $list,
            'list_off' => 0,
            'total' => $total,
            'bytes' => $bytes,
            'idx' => 0,
            'written' => 0,
            'phase' => !empty($opts['files']) ? 'files' : (!empty($opts['db']) ? 'db' : 'finalize'),
            'db_size' => $db_size,
            'db_file' => '',
            'db_pos' => 0,
            'db_stmts' => 0,
            'db_errs' => [],
            'errs' => [],
            'started' => time(),
        ];
        self::save($state);
        WPBK_Util::log('恢复开始 ' . basename($zip) . ' 文件=' . ($opts['files'] ? '是' : '否') . ' 数据库=' . ($opts['db'] ? '是' : '否'));
        return $state;
    }

    public static function step($budget = 10.0)
    {
        $s = self::get();
        if (!$s) {
            return ['error' => '没有进行中的恢复任务'];
        }
        $start = microtime(true);
        $prev = (string) $s['phase'];
        try {
            if ($s['phase'] === 'files') {
                $s = self::step_files($s, $budget);
            } elseif ($s['phase'] === 'db') {
                $s = self::step_db($s, min($budget, 8));
            } elseif ($s['phase'] === 'finalize') {
                $s = self::finalize($s);
            }
        } catch (Throwable $e) {
            $s['phase'] = 'error';
            $s['errs'][] = $e->getMessage();
            WPBK_Util::log('恢复异常：' . $e->getMessage());
        }
        // 心跳：每步都留痕，中途被 PHP 致命错误打断时，日志的最后一条就是死亡现场
        $no_progress = ((int) $s['idx'] === (int) ($s['hb'] ?? -1)) && (int) $s['idx'] > 0 && $s['phase'] === $prev;
        if ($s['phase'] === 'error' && $prev !== 'error') {
            WPBK_Util::log('恢复失败：' . implode('；', array_slice(array_merge($s['errs'], $s['db_errs']), 0, 3)));
        } elseif ($s['phase'] !== $prev) {
            WPBK_Util::log('恢复：进入阶段 ' . $s['phase'] . '（文件 ' . (int) $s['idx'] . '/' . (int) $s['total'] . '，SQL ' . (int) $s['db_stmts'] . ' 条）');
        } elseif ($no_progress) {
            WPBK_Util::log('恢复：本步无进展，仍在 ' . $s['phase'] . ' 阶段 文件 ' . (int) $s['idx'] . '/' . (int) $s['total'] . '——若连续出现请中止后重试');
        }
        $s['hb'] = (int) $s['idx'];
        self::save($s);
        return self::status($s);
    }

    /** 合法的相对路径：不许跳出 ABSPATH、不许绝对路径 */
    private static function safe_rel($p)
    {
        $p = str_replace('\\', '/', (string) $p);
        if ($p === '' || $p[0] === '/' || preg_match('#^[A-Za-z]:#', $p)) {
            return false;
        }
        if (strpos('/' . $p . '/', '/../') !== false) {
            return false;
        }
        return true;
    }

    private static function step_files(array $s, $budget)
    {
        $zip_entries = [];
        foreach (WPBK_Archiver::list_entries($s['zip']) as $e) {
            $zip_entries[$e['name']] = $e;
        }
        $fh = fopen($s['list_file'], 'rb');
        if (!$fh) {
            throw new RuntimeException('待恢复清单丢失，请重新开始');
        }
        fseek($fh, (int) $s['list_off']);
        $start = microtime(true);
        $n = 0;
        while (($line = fgets($fh)) !== false) {
            $e = json_decode(trim($line), true);
            if (!is_array($e)) {
                continue;
            }
            $rel = (string) $e['p'];
            $s['idx']++;
            $s['list_off'] = ftell($fh);
            if (!self::safe_rel($rel)) {
                $s['errs'][] = '跳过可疑路径：' . $rel;
                $s['written']++;
                continue;
            }
            if ($rel === 'wp-config.php' && empty($s['opts']['config'])) {
                $s['written']++;   // 默认不动数据库连接配置
                continue;
            }
            if (strpos($rel, 'wp-content/uploads/wpbk-backups/') === 0) {
                $s['written']++;
                continue;          // 不把旧备份包写回去（可能是几 GB）
            }
            if (strpos($rel, 'wp-content/plugins/wp-backup-kit/') === 0) {
                $s['written']++;
                continue;          // 插件自己正在跑，用包里的旧版本覆盖自己会当场把面板搞坏
            }
            if (!isset($zip_entries[$rel])) {
                $s['errs'][] = '包内缺条目：' . $rel;
                $s['written']++;
                continue;
            }
            $dest = WPBK_Util::abs($rel);
            $ok = WPBK_Archiver::extract_to($s['zip'], $zip_entries[$rel], $dest);
            if ($ok === false) {
                $s['errs'][] = '解包失败：' . $rel;
            }
            $s['written']++;
            $n++;
            if (microtime(true) - $start > $budget || $n >= 600) {
                break;
            }
        }
        $eof = feof($fh);
        fclose($fh);
        if ($n > 0) {
            WPBK_Util::log('恢复：文件 ' . (int) $s['idx'] . '/' . (int) $s['total'] . '（本步写入 ' . $n . '，错误 ' . count($s['errs']) . '）');
        }
        if ($eof) {
            $s['phase'] = !empty($s['opts']['db']) && $s['db_size'] > 0 ? 'db' : 'finalize';
        }
        if (count($s['errs']) > 50) {
            $s['errs'] = array_slice($s['errs'], 0, 50);
        }
        return $s;
    }

    private static function step_db(array $s, $budget)
    {
        if (empty($s['db_file']) || !is_file($s['db_file'])) {
            $dest = WPBK_Util::tmp_dir() . '/restore-' . $s['id'] . '.sql.gz';
            $entry = null;
            foreach (WPBK_Archiver::list_entries($s['zip']) as $e) {
                if ($e['name'] === 'db.sql.gz') {
                    $entry = $e;
                    break;
                }
            }
            if (!$entry) {
                $s['phase'] = 'finalize';
                return $s;
            }
            if (WPBK_Archiver::extract_to($s['zip'], $entry, $dest) === false) {
                $s['phase'] = 'error';
                $s['errs'][] = '数据库文件解压失败';
                return $s;
            }
            $s['db_file'] = $dest;
        }

        $fh = gzopen($s['db_file'], 'rb');
        if (!$fh) {
            $s['phase'] = 'error';
            $s['errs'][] = '数据库文件无法打开';
            return $s;
        }
        if (!empty($s['db_pos'])) {
            gzseek($fh, (int) $s['db_pos']);
        }

        global $wpdb;
        $wpdb->suppress_errors(true);
        $buffer = (string) ($s['sql_buf'] ?? '');
        $start = microtime(true);
        $stmts = 0;
        $done = false;
        while (true) {
            $batch = self::take_statements($buffer);
            foreach ($batch as $sql) {
                $wpdb->query($sql);
                $err = (string) $wpdb->last_error;
                if ($err !== '') {
                    $s['db_errs'][] = mb_substr(preg_replace('/\s+/', ' ', $err . ' | ' . substr($sql, 0, 120)), 0, 200);
                    if (count($s['db_errs']) > 50) {
                        $s['db_errs'] = array_slice($s['db_errs'], 0, 50);
                    }
                }
                $s['db_stmts']++;
                $stmts++;
            }
            if (microtime(true) - $start > $budget || $stmts >= 400) {
                break;
            }
            if (gzeof($fh)) {
                $done = true;
                break;
            }
            $chunk = gzread($fh, 262144);
            if ($chunk === false || $chunk === '') {
                $done = true;
                break;
            }
            $buffer .= $chunk;
        }
        $s['db_pos'] = gztell($fh);
        $s['sql_buf'] = $done ? '' : $buffer;
        gzclose($fh);
        $wpdb->suppress_errors(false);
        if ($stmts > 0) {
            WPBK_Util::log('恢复：SQL ' . (int) $s['db_stmts'] . ' 条（本步 ' . $stmts . '，错误 ' . count($s['db_errs']) . '）');
        }

        if ($done && trim($s['sql_buf']) !== '') {
            $sql = self::clean_sql($s['sql_buf']);
            if ($sql !== '') {
                $wpdb->query($sql);
                $s['db_stmts']++;
            }
            $s['sql_buf'] = '';
        }
        if ($done) {
            $s['phase'] = 'finalize';
        }
        return $s;
    }

    /** 从缓冲区切出所有完整语句（以 ";\n" 为界），剩下的半句留在 $buffer */
    public static function take_statements(&$buffer)
    {
        $out = [];
        while (($p = strpos($buffer, ";\n")) !== false) {
            $sql = self::clean_sql(substr($buffer, 0, $p + 1));
            $buffer = substr($buffer, $p + 2);
            if ($sql !== '') {
                $out[] = $sql;
            }
        }
        return $out;
    }

    /** 去掉注释行与空行；保留语句本身 */
    public static function clean_sql($sql)
    {
        $out = [];
        foreach (preg_split('/\r\n|\n/', $sql) as $line) {
            $t = ltrim($line);
            if ($t === '' || strpos($t, '--') === 0 || strpos($t, '/*') === 0) {
                continue;
            }
            $out[] = $line;
        }
        $s = trim(implode("\n", $out));
        return ($s === ';' || $s === '') ? '' : $s;
    }

    private static function finalize(array $s)
    {
        global $wpdb;

        // 源站域名与当前不同：只改 home/siteurl 这两条（正文里的旧域名不动，避免破坏序列化）
        $note = '';
        if (!empty($s['opts']['db']) && $s['src_url'] && $s['home'] && rtrim($s['src_url'], '/') !== rtrim($s['home'], '/')) {
            $wpdb->update($wpdb->options, ['option_value' => $s['home']], ['option_name' => 'home']);
            $wpdb->update($wpdb->options, ['option_value' => $s['home']], ['option_name' => 'siteurl']);
            $note = '源站是 ' . $s['src_url'] . '，已把 home/siteurl 改成当前地址；正文与元数据里的旧域名未替换（会破坏序列化），需要的话用 WP-CLI search-replace。';
            WPBK_Util::log('恢复：' . $note);
        }

        wp_cache_flush();
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
        @unlink($s['db_file'] ?? '');
        @unlink($s['list_file'] ?? '');
        $s['phase'] = 'done';
        $s['note'] = $note;
        $s['finished'] = time();
        WPBK_Util::log('恢复完成 ' . $s['file'] . '：文件 ' . $s['written'] . ' 个，SQL ' . $s['db_stmts'] . ' 条，错误 ' . count($s['errs']) . '/' . count($s['db_errs']));
        WPBK_Util::unlock('restore');
        return $s;
    }

    public static function status(array $s)
    {
        $pct = 0;
        if ($s['phase'] === 'files') {
            $pct = $s['total'] > 0 ? (int) floor($s['idx'] / $s['total'] * 75) : 0;
        } elseif ($s['phase'] === 'db') {
            $pct = 75;
            if ($s['db_size'] > 0 && !empty($s['db_file']) && is_file($s['db_file'])) {
                $pct = 75 + (int) floor(min(1, (int) $s['db_pos'] / max(1, (int) filesize($s['db_file']))) * 23);
            }
        } elseif ($s['phase'] === 'finalize') {
            $pct = 99;
        } elseif ($s['phase'] === 'done' || $s['phase'] === 'error') {
            $pct = 100;
        }
        return [
            'phase' => $s['phase'],
            'progress' => $pct,
            'file' => $s['file'],
            'written' => (int) $s['written'],
            'total' => (int) $s['total'],
            'bytes' => (int) $s['bytes'],
            'db_stmts' => (int) $s['db_stmts'],
            'errs' => array_slice($s['errs'], 0, 8),
            'db_errs' => array_slice($s['db_errs'], 0, 8),
            'note' => (string) ($s['note'] ?? ''),
            'log' => WPBK_Util::tail_log(10),
        ];
    }

    public static function abort()
    {
        $s = self::get();
        if (!$s) {
            return;
        }
        @unlink($s['db_file'] ?? '');
        @unlink($s['list_file'] ?? '');
        @unlink(self::state_file());
        WPBK_Util::unlock('restore');
        WPBK_Util::log('恢复已中止');
    }
}
