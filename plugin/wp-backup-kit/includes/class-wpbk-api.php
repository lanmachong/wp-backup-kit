<?php
/**
 * 接口层（1.0.1）
 *
 * 所有 ajax 只在这里注册，动作名与返回结构见 CONTRACT.md。
 * UI（views/panel.php + assets/admin.js）只依赖这一层，不直接碰业务类。
 */
defined('ABSPATH') || exit;

class WPBK_API
{
    const CAP = 'manage_options';

    /** 直推任务状态（源站侧）：记录 pair + 当前阶段 */
    const PUSH_OPT = 'wpbk_push_auto';

    public static function init()
    {
        $map = [
            'wpbk_info' => 'info',
            'wpbk_selftest' => 'selftest',
            'wpbk_scan' => 'scan',
            'wpbk_harvest' => 'harvest',
            'wpbk_backup_start' => 'backup_start',
            'wpbk_backup_step' => 'backup_step',
            'wpbk_backup_status' => 'backup_status',
            'wpbk_backup_abort' => 'backup_abort',
            'wpbk_pkg_list' => 'pkg_list',
            'wpbk_pkg_verify' => 'pkg_verify',
            'wpbk_pkg_delete' => 'pkg_delete',
            'wpbk_restore_start' => 'restore_start',
            'wpbk_restore_step' => 'restore_step',
            'wpbk_restore_status' => 'restore_status',
            'wpbk_restore_abort' => 'restore_abort',
            'wpbk_gate_status' => 'gate_status',
            'wpbk_gate_purge_start' => 'purge_start',
            'wpbk_gate_purge_step' => 'purge_step',
            'wpbk_gate_rollback_start' => 'rollback_start',
            'wpbk_gate_rollback_step' => 'rollback_step',
            'wpbk_peer_info' => 'peer_info',
            'wpbk_peer_rotate' => 'peer_rotate',
            'wpbk_peer_receiving' => 'peer_receiving',
            'wpbk_peer_test' => 'peer_test',
            'wpbk_push_start' => 'push_start',
            'wpbk_push_step' => 'push_step',
            'wpbk_push_status' => 'push_status',
            'wpbk_push_abort' => 'push_abort',
            'wpbk_update_check' => 'update_check',
            'wpbk_update_do' => 'update_do',
        ];
        foreach ($map as $action => $method) {
            add_action('wp_ajax_' . $action, [__CLASS__, $method]);
        }
    }

    private static function ok($data)
    {
        wp_send_json_success($data);
    }

    private static function fail($msg)
    {
        wp_send_json_error(['message' => (string) $msg]);
    }

    private static function guard()
    {
        WPBK_Admin::guard();
    }

    private static function long()
    {
        @set_time_limit(0);
        @ignore_user_abort(true);
        @ini_set('memory_limit', '512M');
    }

    // ---------------------------------------------------------------- 站点

    public static function info()
    {
        self::guard();
        $space = WPBK_Util::space();
        $u = wp_get_current_user();
        $profiles = [];
        foreach (WPBK_Scanner::profiles() as $k => $p) {
            $profiles[] = ['key' => $k, 'label' => $p['label'], 'desc' => $p['desc']];
        }
        $conf = WPBK_Peer::conf();
        $rec = WPBK_Peer::recv_history(5);
        self::ok([
            'version' => WPBK_VERSION,
            'php' => PHP_VERSION,
            'memory_limit' => (string) ini_get('memory_limit'),
            'free_space' => (int) ($space['free'] ?? 0),
            'disk_total' => (int) ($space['total'] ?? 0),
            'backups_size' => (int) ($space['backups'] ?? 0),
            'uploads_size' => (int) WPBK_Util::dir_size(WPBK_Util::uploads_dir()),
            'webp' => ['ok' => WPBK_WebP::supported(), 'engine' => WPBK_WebP::engine()],
            'zip' => class_exists('ZipArchive'),
            'admin' => ['id' => get_current_user_id(), 'name' => $u ? $u->display_name : ''],
            'profiles' => $profiles,
            'packages' => self::packages(),
            'receiving' => [
                'enabled' => !empty($conf['restore']),
                'count' => count($rec),
                'last' => $rec ? $rec[0] : null,
            ],
        ]);
    }

    private static function packages()
    {
        $out = [];
        foreach ((array) glob(WPBK_BACKUP_DIR . '/*.zip') as $p) {
            $n = basename($p);
            if (!preg_match('/^wpbk-(full|slim|clone)-([0-9]{8}-[0-9]{6}-[0-9a-f]{6})\.zip$/', $n, $m)) {
                continue;
            }
            $out[] = [
                'file' => $n,
                'profile' => $m[1],
                'size' => (int) @filesize($p),
                'created' => (int) @filemtime($p),
                'valid' => true,
            ];
        }
        usort($out, function ($a, $b) {
            return $b['created'] - $a['created'];
        });
        return $out;
    }

    public static function selftest()
    {
        self::guard();
        $cases = [];
        $pass = 0;
        foreach ((array) WPBK_Url::selftest() as $c) {
            $ok = !empty($c['ok']);
            if ($ok) {
                $pass++;
            }
            $cases[] = [
                'name' => (string) ($c['case'] ?? ''),
                'ok' => $ok,
                'note' => mb_substr((string) ($c['detail'] ?? ''), 0, 120),
            ];
        }
        $webp = WPBK_WebP::selftest();
        self::ok([
            'url' => ['pass' => $pass, 'total' => count($cases), 'cases' => $cases],
            'webp' => $webp,
        ]);
    }

    // ---------------------------------------------------------------- 备份

    public static function scan()
    {
        self::guard();
        $profile = sanitize_key($_POST['profile'] ?? 'slim');
        if (!isset(WPBK_Scanner::profiles()[$profile])) {
            $profile = 'slim';
        }
        $keep = null;
        $harvested = false;
        if ($profile === 'clone') {
            $c = WPBK_Harvester::cached(0);
            if ($c && !empty($c['keep'])) {
                $keep = $c['keep'];
                $harvested = true;
            }
        }
        $est = WPBK_Scanner::estimate($profile, $keep);
        $by = [];
        foreach ((array) ($est['by_type'] ?? []) as $k => $v) {
            // by_type 可能是 [bucket => ['bytes'=>..,'files'=>..]] 或 [bucket => bytes]
            $by[$k] = is_array($v) ? (int) ($v['bytes'] ?? 0) : (int) $v;
        }
        $packed = (int) ($est['packed'] ?? 0);
        self::ok([
            'profile' => $profile,
            'files' => (int) ($est['count'] ?? 0),
            'bytes' => (int) ($est['bytes'] ?? 0),
            'by' => $by,
            'top_dirs' => array_slice((array) ($est['top_dirs'] ?? []), 0, 8),
            'estimate_zip' => $packed,
            'estimate_webp' => ($profile === 'clone' && WPBK_WebP::supported() && $packed > 0)
                ? (int) round($packed * 0.5)
                : null,
            'need_harvest' => $profile === 'clone' && !$harvested,
            'harvested' => $harvested,
        ]);
    }

    public static function harvest()
    {
        self::guard();
        self::long();
        $h = new WPBK_Harvester(0);
        $h->reset();
        $start = microtime(true);
        $pages = 0;
        $refs = 0;
        $err = '';
        while (microtime(true) - $start < 45) {
            $r = $h->harvest(12, 10);
            $pages = (int) ($r['pages'] ?? 0);
            $refs = (int) ($r['refs'] ?? 0);
            if (!empty($r['error'])) {
                $err = (string) $r['error'];
                break;
            }
            if (!empty($r['done'])) {
                break;
            }
        }
        if ($err !== '') {
            self::fail($err);
        }
        $built = $h->build_keep_set(0);
        $h->cache($built, ['pages' => $pages, 'refs' => $refs]);
        self::ok([
            'pages' => $pages,
            'refs' => $refs,
            'missing' => (int) ($built['stats']['missing'] ?? 0),
            'picked' => (int) ($built['stats']['picked'] ?? 0),
            'note' => '页面引用采集完成',
        ]);
    }

    public static function backup_start()
    {
        self::guard();
        $profile = sanitize_key($_POST['profile'] ?? 'slim');
        if (!isset(WPBK_Scanner::profiles()[$profile])) {
            self::fail('未知的备份模式');
        }
        $rs = WPBK_Restore::get();
        if ($rs && in_array($rs['phase'] ?? '', ['reset_files', 'files', 'db', 'reset_db', 'users', 'finalize'], true)) {
            self::fail('正在恢复，等恢复结束再备份');
        }
        $g = WPBK_Gate::get();
        if ($g && empty($g['done'])) {
            self::fail('正在清空/回滚，等它结束');
        }
        WPBK_Job::clear();
        $job = WPBK_Job::start($profile, 0, !empty($_POST['include_trash']), null, false, false);
        if (is_wp_error($job)) {
            self::fail($job->get_error_message());
        }
        self::ok(['started' => true] + self::job_payload(WPBK_Job::status($job)));
    }

    public static function backup_step()
    {
        self::guard();
        self::long();
        $st = WPBK_Job::step(12.0);
        if (!empty($st['error'])) {
            self::fail($st['error']);
        }
        if (($st['phase'] ?? '') === 'error') {
            self::fail('备份失败，日志里有具体原因（可能是某个文件读取失败或磁盘空间不足）');
        }
        self::ok(self::job_payload($st));
    }

    public static function backup_status()
    {
        self::guard();
        $job = WPBK_Job::get();
        if (!$job) {
            self::ok(['active' => false, 'done' => true, 'phase' => 'none', 'progress' => 0]);
        }
        self::ok(['active' => $job['phase'] !== 'done'] + self::job_payload(WPBK_Job::status($job)));
    }

    public static function backup_abort()
    {
        self::guard();
        WPBK_Job::abort();
        self::ok(['aborted' => true, 'phase' => 'aborted']);
    }

    private static function job_payload(array $st)
    {
        $phase = (string) ($st['phase'] ?? '');
        $done = $phase === 'done';
        $note = '';
        if ($phase === 'webp') {
            $note = 'WebP 转码 ' . (int) ($st['webp_converted'] ?? 0) . '/' . (int) ($st['webp_total'] ?? 0)
                . '（保留原图 ' . (int) ($st['webp_failed'] ?? 0) . '）';
        } elseif ($phase === 'files') {
            $note = '写入文件 ' . (int) ($st['files_done'] ?? 0) . '/' . (int) ($st['files_total'] ?? 0);
        } elseif ($phase === 'db') {
            $note = '导出数据库';
        } elseif ($phase === 'harvest') {
            $note = '采集页面引用';
        } elseif ($phase === 'finalize') {
            $note = '生成清单与自检';
        }
        $out = [
            'done' => $done,
            'phase' => $phase,
            'progress' => (int) ($st['progress'] ?? 0),
            'files' => (int) ($st['files_done'] ?? 0),
            'total_files' => (int) ($st['files_total'] ?? 0),
            'done_bytes' => (int) ($st['bytes'] ?? 0),
            'total_bytes' => (int) ($st['est_bytes'] ?? 0),
            'note' => $note,
            'webp_total' => (int) ($st['webp_total'] ?? 0),
            'webp_done' => (int) ($st['webp_done'] ?? 0),
            'webp_converted' => (int) ($st['webp_converted'] ?? 0),
            'webp_failed' => (int) ($st['webp_failed'] ?? 0),
            'error' => (string) ($st['error'] ?? ''),
            'result' => null,
        ];
        if ($done) {
            $job = WPBK_Job::get();
            $webp = is_array($job) && isset($job['stats']['webp']) ? $job['stats']['webp'] : null;
            $verify = is_array($job) && isset($job['stats']['harvest']) ? null : null;
            $out['result'] = [
                'file' => (string) ($st['archive'] ?? ''),
                'size' => (int) ($st['size'] ?? $st['bytes'] ?? 0),
                'entries' => (int) ($st['entries'] ?? 0),
                'profile' => (string) ($st['profile'] ?? ''),
                'seconds' => (int) ($st['seconds'] ?? 0),
                'webp' => $webp ? [
                    'converted' => (int) ($webp['converted'] ?? 0),
                    'failed' => (int) ($webp['failed'] ?? 0),
                    'note' => (string) ($webp['note'] ?? ''),
                ] : null,
                'verify' => self::verify_of((string) ($st['archive'] ?? '')),
            ];
            unset($verify);
        }
        return $out;
    }

    /** 从包内 manifest 取引用自检结果（读包尾，不整包解压） */
    private static function verify_of($file)
    {
        $file = basename((string) $file);
        if ($file === '') {
            return null;
        }
        $zip = WPBK_BACKUP_DIR . '/' . $file;
        if (!is_file($zip)) {
            return null;
        }
        $m = WPBK_Restore::manifest($zip);
        if (!$m || empty($m['verify'])) {
            return null;
        }
        return [
            'in_pack' => (int) ($m['verify']['in_pack'] ?? 0),
            'expected' => (int) ($m['verify']['expected'] ?? 0),
            'missing' => (int) ($m['verify']['missing_count'] ?? 0),
            'missing_refs' => (array) ($m['verify']['missing'] ?? []),
        ];
    }

    public static function pkg_list()
    {
        self::guard();
        self::ok(['items' => self::packages()]);
    }

    public static function pkg_verify()
    {
        self::guard();
        $file = basename((string) ($_POST['file'] ?? ''));
        $zip = WPBK_BACKUP_DIR . '/' . $file;
        if ($file === '' || !is_file($zip)) {
            self::fail('找不到这个备份包');
        }
        $m = WPBK_Restore::manifest($zip);
        if (!$m) {
            self::fail('这个包不是本插件生成的（缺 manifest.json）');
        }
        $v = $m['verify'] ?? [];
        self::ok([
            'verify' => [
                'in_pack' => (int) ($v['in_pack'] ?? 0),
                'expected' => (int) ($v['expected'] ?? 0),
                'missing' => (int) ($v['missing_count'] ?? 0),
                'missing_refs' => (array) ($v['missing'] ?? []),
                'webp' => is_array($m['webp'] ?? null) ? $m['webp'] : null,
                'meta_check' => is_array($m['meta_check'] ?? null) ? $m['meta_check'] : null,
            ],
            'profile' => (string) ($m['profile'] ?? ''),
            'counts' => (array) ($m['counts'] ?? []),
            'notes' => array_slice((array) ($m['notes'] ?? []), 0, 8),
        ]);
    }

    public static function pkg_delete()
    {
        self::guard();
        $file = basename((string) ($_POST['file'] ?? ''));
        $zip = WPBK_BACKUP_DIR . '/' . $file;
        if ($file === '' || !is_file($zip)) {
            self::fail('找不到这个备份包');
        }
        if (!@unlink($zip)) {
            self::fail('删除失败，检查文件权限');
        }
        WPBK_Util::log('删除备份包 ' . $file);
        self::ok(['deleted' => true, 'file' => $file]);
    }

    // ---------------------------------------------------------------- 恢复

    public static function restore_start()
    {
        self::guard();
        $file = basename((string) ($_POST['file'] ?? ''));
        $zip = WPBK_BACKUP_DIR . '/' . $file;
        if ($file === '' || !is_file($zip)) {
            self::fail('找不到这个备份包');
        }
        $s = WPBK_Restore::start($zip, [
            'files' => !empty($_POST['files']),
            'db' => !empty($_POST['db']),
            'reset' => !empty($_POST['reset']),
        ]);
        if (is_wp_error($s)) {
            self::fail($s->get_error_message());
        }
        self::ok(['started' => true] + self::restore_payload(WPBK_Restore::status($s)));
    }

    public static function restore_step()
    {
        self::guard();
        self::long();
        $st = WPBK_Restore::step(10.0);
        if (!empty($st['error'])) {
            self::fail($st['error']);
        }
        self::ok(self::restore_payload($st));
    }

    public static function restore_status()
    {
        self::guard();
        $s = WPBK_Restore::get();
        if (!$s) {
            self::ok(['active' => false, 'done' => true, 'phase' => 'none']);
        }
        self::ok(['active' => !empty($s['phase']) && $s['phase'] !== 'done'] + self::restore_payload(WPBK_Restore::status($s)));
    }

    public static function restore_abort()
    {
        self::guard();
        WPBK_Restore::abort();
        self::ok(['aborted' => true]);
    }

    private static function restore_payload(array $st)
    {
        $phase = (string) ($st['phase'] ?? '');
        $done = $phase === 'done';
        $errs = (array) ($st['errs'] ?? []);
        $dberrs = (array) ($st['db_errs'] ?? []);
        $out = [
            'done' => $done,
            'phase' => $phase,
            'progress' => (int) ($st['progress'] ?? 0),
            'written' => (int) ($st['written'] ?? 0),
            'total' => (int) ($st['total'] ?? 0),
            'sql_stmts' => (int) ($st['db_stmts'] ?? 0),
            'url_rewrites' => (int) ($st['url_rewrites'] ?? 0),
            'authors_mapped' => (int) ($st['authors'] ?? 0),
            'reset_deleted' => (int) ($st['reset_deleted'] ?? 0),
            'errors' => count($errs) + count($dberrs),
            'note' => (string) ($st['note'] ?? ''),
            'result' => null,
        ];
        if ($done) {
            $out['result'] = [
                'files' => (int) ($st['written'] ?? 0),
                'sql' => (int) ($st['db_stmts'] ?? 0),
                'url_rewrites' => (int) ($st['url_rewrites'] ?? 0),
                'authors' => (int) ($st['authors'] ?? 0),
                'errors' => count($errs) + count($dberrs),
                'seconds' => (int) ($st['seconds'] ?? 0),
            ];
        }
        return $out;
    }

    // ---------------------------------------------------------------- 清空 / 回滚

    public static function gate_status()
    {
        self::guard();
        self::ok(WPBK_Gate::status());
    }

    public static function purge_start()
    {
        self::guard();
        $s = WPBK_Gate::purge_start((string) ($_POST['confirm'] ?? ''), !empty($_POST['snapshot']));
        if (is_wp_error($s)) {
            self::fail($s->get_error_message());
        }
        self::ok(['started' => true] + WPBK_Gate::status($s));
    }

    public static function purge_step()
    {
        self::guard();
        self::long();
        $s = WPBK_Gate::purge_step(12.0);
        if (is_wp_error($s)) {
            self::fail($s->get_error_message());
        }
        self::ok($s);
    }

    public static function rollback_start()
    {
        self::guard();
        $s = WPBK_Gate::rollback_start((string) ($_POST['confirm'] ?? ''));
        if (is_wp_error($s)) {
            self::fail($s->get_error_message());
        }
        self::ok(['started' => true] + WPBK_Gate::status($s));
    }

    public static function rollback_step()
    {
        self::guard();
        self::long();
        $s = WPBK_Gate::rollback_step(12.0);
        if (is_wp_error($s)) {
            self::fail($s->get_error_message());
        }
        self::ok($s);
    }

    // ---------------------------------------------------------------- 线上克隆

    public static function peer_info()
    {
        self::guard();
        $conf = WPBK_Peer::conf();
        $pair = WPBK_Peer::pair_string();
        $secret = WPBK_Peer::ensure_secret();
        self::ok([
            'pair' => $pair,
            'secret_masked' => substr($secret, 0, 6) . '…' . substr($secret, -4),
            'receiving' => ['enabled' => !empty($conf['restore']), 'count' => 0],
            'records' => WPBK_Peer::recv_history(10),
        ]);
    }

    public static function peer_rotate()
    {
        self::guard();
        $secret = WPBK_Peer::ensure_secret(true);
        WPBK_Util::log('接收密钥已更换');
        self::ok(['pair' => WPBK_Peer::pair_string(), 'secret_masked' => substr($secret, 0, 6) . '…' . substr($secret, -4)]);
    }

    public static function peer_receiving()
    {
        self::guard();
        $conf = WPBK_Peer::conf();
        // 接收端开关：收到包后是否自动展开 + 导库（peer 里的键名是 restore）
        $conf['restore'] = !empty($_POST['enabled']) ? 1 : 0;
        WPBK_Peer::save_conf($conf);
        self::ok(['enabled' => !empty($conf['restore'])]);
    }

    public static function peer_test()
    {
        self::guard();
        [$base, $secret] = WPBK_Peer::parse_pair((string) ($_POST['pair'] ?? ''));
        if ($base === '' || !preg_match('/^[a-f0-9]{64}$/i', $secret)) {
            self::fail('配对串格式不对，应为「https://目标站||密钥」');
        }
        $t0 = microtime(true);
        $r = WPBK_Peer::ping($base, $secret);
        if (!empty($r['error'])) {
            self::fail('连不上：' . $r['error']);
        }
        self::ok([
            'ok' => true,
            'target' => $base,
            'version' => (string) ($r['version'] ?? ''),
            'disk_free' => (int) ($r['disk_free'] ?? 0),
            'ms' => (int) round((microtime(true) - $t0) * 1000),
        ]);
    }

    public static function push_start()
    {
        self::guard();
        self::long();
        [$base, $secret] = WPBK_Peer::parse_pair((string) ($_POST['pair'] ?? ''));
        if ($base === '' || !preg_match('/^[a-f0-9]{64}$/i', $secret)) {
            self::fail('配对串格式不对，应为「https://目标站||密钥」');
        }
        $ping = WPBK_Peer::ping($base, $secret);
        if (!empty($ping['error'])) {
            self::fail('目标站连不上：' . $ping['error']);
        }
        // 直推：源站先按克隆规则生成一份包（推完即删，不进备份列表），再分块推
        $job = WPBK_Job::get();
        if (!$job || $job['profile'] !== 'clone' || $job['phase'] === 'done') {
            WPBK_Job::clear();
            $job = WPBK_Job::start('clone', 0, false, null, false, false);
            if (is_wp_error($job)) {
                self::fail($job->get_error_message());
            }
        }
        update_option(self::PUSH_OPT, [
            'base' => (string) $base,
            'secret' => (string) $secret,
            'phase' => 'build',
            'started' => time(),
            'hb' => time(),
        ], false);
        self::ok(['started' => true, 'phase' => 'build', 'progress' => 0]);
    }

    public static function push_step()
    {
        self::guard();
        self::long();
        $j = get_option(self::PUSH_OPT, null);
        if (!is_array($j)) {
            self::fail('没有进行中的直推任务');
        }
        $j['hb'] = time();
        $start = microtime(true);

        if (($j['phase'] ?? '') === 'build') {
            $st = WPBK_Job::step(12.0);
            // status() 恒带 error 字段（没出错时是空串），必须判内容不能只判 isset
            if (!empty($st['error'])) {
                self::fail($st['error']);
            }
            if (($st['phase'] ?? '') === 'done') {
                $job = WPBK_Job::get();
                $zip = $job ? (string) $job['archive'] : '';
                if (!$zip || !is_file($zip)) {
                    self::fail('打包完成但找不到成品包');
                }
                $r = WPBK_Peer::push_start($j['base'], $j['secret'], $zip, 'auto');
                if (!empty($r['error'])) {
                    self::fail($r['error']);
                }
                $j['phase'] = 'push';
                $j['file'] = basename($zip);
                $j['size'] = (int) @filesize($zip);
            }
            update_option(self::PUSH_OPT, $j, false);
            // 打包阶段用自己的进度条：0-60 给打包，60-100 给推送
            $pct = (int) round(((int) ($st['progress'] ?? 0)) * 0.6);
            self::ok([
                'done' => false,
                'phase' => (string) ($j['phase'] ?? 'build'),
                'progress' => min(60, $pct),
                'note' => ($j['phase'] ?? '') === 'push'
                    ? '打包完成，开始推送'
                    : '源站打包（' . (int) ($st['progress'] ?? 0) . '%）',
                'sent_bytes' => 0,
                'total_bytes' => (int) ($st['est_bytes'] ?? 0),
                'chunks' => 0,
                'total_chunks' => 0,
                'speed' => 0,
            ]);
        }

        $r = WPBK_Peer::push_step(8.0);
        if (isset($r['error']) && $r['error'] !== '') {
            self::fail($r['error']);
        }
        update_option(self::PUSH_OPT, $j, false);
        $blocks = (int) ($r['blocks'] ?? 0);
        $seq = (int) ($r['seq'] ?? 0);
        $sent = (int) ($r['sent'] ?? 0);
        $done = ($r['phase'] ?? '') === 'done' || (string) ($r['phase'] ?? '') === 'finished';
        $elapsed = max(0.5, microtime(true) - (int) $j['started']);
        $pct = $done ? 100 : ($blocks > 0 ? 60 + (int) floor($seq / $blocks * 40) : 61);
        $out = [
            'done' => $done,
            'phase' => $done ? 'done' : 'files',
            'progress' => min($done ? 100 : 99, $pct),
            'note' => $done ? '推送完成' : ('推送 ' . $seq . '/' . $blocks . ' 块'),
            'sent_bytes' => $sent,
            'total_bytes' => (int) ($r['size'] ?? $j['size'] ?? 0),
            'chunks' => $seq,
            'total_chunks' => $blocks,
            'speed' => $sent > 0 ? (int) round($sent / $elapsed) : 0,
            'result' => null,
        ];
        if ($done) {
            $out['result'] = [
                'bytes' => $sent,
                'chunks' => $seq,
                'files' => (int) ($r['files'] ?? 0),
                'seconds' => (int) (time() - (int) $j['started']),
                'target' => (string) $j['base'],
            ];
            // 清理源站的临时包：直推不留包
            if (!empty($j['file'])) {
                $tmp = WPBK_BACKUP_DIR . '/' . basename($j['file']);
                if (is_file($tmp)) {
                    @unlink($tmp);
                }
            }
            WPBK_Job::clear();
            delete_option(self::PUSH_OPT);
        }
        self::ok($out);
    }

    public static function push_status()
    {
        self::guard();
        $j = get_option(self::PUSH_OPT, null);
        $pj = WPBK_Peer::push_job();
        if (!is_array($j) && !$pj) {
            self::ok(['active' => false, 'done' => true, 'phase' => 'none', 'progress' => 0]);
        }
        if (!is_array($j)) {
            self::ok(['active' => false, 'done' => true, 'phase' => 'none', 'progress' => 0]);
        }
        $blocks = $pj ? (int) ($pj['blocks'] ?? 0) : 0;
        $seq = $pj ? (int) ($pj['seq'] ?? 0) : 0;
        $pct = ($j['phase'] ?? '') === 'build' ? 30 : ($blocks > 0 ? 60 + (int) floor($seq / $blocks * 40) : 61);
        self::ok([
            'active' => true,
            'done' => false,
            'phase' => (string) ($j['phase'] ?? ''),
            'progress' => $pct,
            'sent_bytes' => $pj ? (int) ($pj['sent'] ?? 0) : 0,
            'total_bytes' => (int) ($j['size'] ?? 0),
            'chunks' => $seq,
            'total_chunks' => $blocks,
            'speed' => 0,
            'note' => $pj ? ('推送 ' . $seq . '/' . $blocks . ' 块') : '源站打包中',
        ]);
    }

    public static function push_abort()
    {
        self::guard();
        WPBK_Peer::push_abort();
        $j = get_option(self::PUSH_OPT, null);
        if (is_array($j) && !empty($j['file'])) {
            $tmp = WPBK_BACKUP_DIR . '/' . basename($j['file']);
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
        delete_option(self::PUSH_OPT);
        WPBK_Job::abort();
        self::ok(['aborted' => true]);
    }

    // ---------------------------------------------------------------- 更新

    public static function update_check()
    {
        self::guard();
        $rel = WPBK_Updater::latest(true);
        if (!$rel) {
            self::ok([
                // installed 与 current 双写：前端历史上读过两个名字，避免再出现「当前 v」后面空着
                'installed' => WPBK_VERSION,
                'current' => WPBK_VERSION,
                'latest' => '',
                'has_update' => false,
                'api_ok' => false,
                'notes' => '',
                'url' => '',
                'error' => '取不到最新版本（网络不通或 Release 里没有安装包）',
            ]);
        }
        $has = version_compare(WPBK_VERSION, (string) $rel['version'], '<');
        if ($has) {
            // 面板检查到新版本后，顺手刷掉 WP 的更新 transient，插件页才会立刻出现「有更新」
            delete_site_transient('update_plugins');
        }
        self::ok([
            'installed' => WPBK_VERSION,
            'current' => WPBK_VERSION,
            'latest' => (string) $rel['version'],
            'has_update' => $has,
            'api_ok' => true,
            'notes' => mb_substr((string) ($rel['notes'] ?? ''), 0, 600),
            'url' => (string) ($rel['url'] ?? ''),
            'error' => '',
        ]);
    }

    public static function update_do()
    {
        self::guard();
        self::long();
        // Upgrader 自己会输出 JSON 并结束请求，这里不能再追加一次响应
        WPBK_Updater::ajax_do_update();
    }
}
