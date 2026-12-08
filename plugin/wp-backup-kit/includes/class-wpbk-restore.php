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

    /**
     * 页面加载自愈（每次打开插件面板跑一次）：
     * ① home/siteurl 被恢复包冲回旧值 → 立刻改回当前站（防「恢复完跳源站」）
     * ② 上次恢复卡在账号/收尾阶段（前端断了）→ 服务端补跑，并返回说明文字给界面展示
     */
    public static function heal()
    {
        $notes = [];
        $g = get_option('wpbk_align_guard');
        if (is_array($g) && !empty($g['url']) && (time() - (int) ($g['t'] ?? 0)) < DAY_IN_SECONDS) {
            $home = (string) get_option('home');
            $site = (string) get_option('siteurl');
            if ($home !== (string) $g['url'] || $site !== (string) $g['url']) {
                update_option('home', $g['url']);
                update_option('siteurl', $g['url']);
                wp_cache_flush();
                WPBK_Util::log('自愈：home/siteurl 与恢复目标不一致，已改回 ' . $g['url']);
                $notes[] = '检测到站点地址被恢复包改回旧域名，已自动改回 ' . $g['url'] . '。';
            }
        }
        $s = self::get();
        if ($s && in_array($s['phase'], ['users', 'finalize'], true)) {
            $hb = (int) ($s['hb'] ?? 0);
            if ($hb && time() - $hb > 180) {
                $s = self::step(8);
                if (in_array($s['phase'], ['done', 'error'], true)) {
                    $notes[] = '上次恢复在收尾阶段中断，已自动完成（' . $s['file'] . '）。';
                }
            }
        }
        return $notes;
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

    /** 恢复前快照的登记文件：恢复会把 wp_options 整表覆盖，反悔信息必须存文件。
     *  存在备份目录里（恢复引擎本来就跳过 wpbk-backups，不会被自己的恢复覆盖）。 */
    public static function point_file()
    {
        return WPBK_BACKUP_DIR . '/restore-point.json';
    }

    /** 当前可用的恢复前快照（不存在或包已被删则返回 null） */
    public static function point()
    {
        $f = self::point_file();
        if (!is_file($f)) {
            return null;
        }
        $p = json_decode((string) file_get_contents($f), true);
        if (!is_array($p) || empty($p['file'])) {
            return null;
        }
        $path = WPBK_BACKUP_DIR . '/' . basename($p['file']);
        if (!is_file($path)) {
            return null;
        }
        return [
            'file' => basename($p['file']),
            'size' => (int) ($p['size'] ?? 0),
            'time' => (int) ($p['time'] ?? 0),
            'available' => true,
        ];
    }

    public static function set_point($file, $size)
    {
        @file_put_contents(self::point_file(), json_encode([
            'file' => basename((string) $file),
            'size' => (int) $size,
            'time' => time(),
        ]), LOCK_EX);
        WPBK_Util::log('恢复前快照已登记：' . basename((string) $file));
    }

    public static function clear_point()
    {
        @unlink(self::point_file());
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
            'home' => self::current_site_url(),
            'opts' => [
                'files' => !empty($opts['files']),
                'db' => !empty($opts['db']),
                'config' => !empty($opts['config']),
                // 重置式恢复：先把「包里没有」的旧文件与旧表清掉，等效重置站点后再导入
                'reset' => !empty($opts['reset']),
                // 替换管理员：勾选后以包里的账号密码为准；默认保留本站账号与登录状态
                'replace_admin' => !empty($opts['replace_admin']),
            ],
            'list_file' => $list,
            'list_off' => 0,
            'total' => $total,
            'bytes' => $bytes,
            'idx' => 0,
            'written' => 0,
            'phase' => !empty($opts['reset']) ? 'reset_files' : (!empty($opts['files']) ? 'files' : (!empty($opts['db']) ? 'db' : 'finalize')),
            // 重置式恢复的进行中状态（跨请求断点续）
            'rst_stack' => [],
            'rst_del' => 0,
            'rst_bytes' => 0,
            'rst_rounds' => 0,
            // reset_db：包内表清单扫描断点
            'db_tables' => [],
            'tbl_pos' => 0,
            'tbl_done' => false,
            'tables_dropped' => 0,
            'db_size' => $db_size,
            'db_file' => '',
            'db_pos' => 0,
            'db_stmts' => 0,
            'db_errs' => [],
            'errs' => [],
            // 保留本站管理员：用户表写回的断点游标
            'usr_pos' => 0,
            'umeta_pos' => 0,
            'users_restored' => 0,
            'actor_id' => (int) get_current_user_id(),
            'started' => time(),
        ];
        // 保留本站管理员：导库前把当前用户表与登录态快照到文件（导库会整表替换 wp_users，
        // 不留快照的话本站账号密码会跟着包里的库走，当前登录会话也会失效）
        // 新包（manifest 带 users=false，三档都不打包用户表）导库根本不碰 wp_users，
        // 不需要快照，也不进 users 阶段 —— 恢复完还是本站原来的账号与登录态。
        if (!empty($opts['db']) && empty($opts['replace_admin']) && !array_key_exists('users', $m)) {
            global $wpdb;
            $users = $wpdb->get_results(
                "SELECT ID,user_login,user_pass,user_nicename,user_email,user_url,user_registered,user_activation_key,user_status,display_name FROM {$wpdb->users}",
                ARRAY_A
            );
            $meta = $wpdb->get_results(
                $wpdb->prepare("SELECT user_id,meta_key,meta_value FROM {$wpdb->usermeta} WHERE meta_key='_session_tokens' OR meta_key LIKE %s", '%capabilities'),
                ARRAY_A
            );
            $uf = WPBK_Util::tmp_dir() . '/restore-' . $id . '-users.json';
            if ($users && @file_put_contents($uf, json_encode(['users' => $users, 'meta' => $meta]))) {
                $state['users_snapshot'] = count($users);
                WPBK_Util::log('恢复：已快照本站 ' . count($users) . ' 个账号（含登录态），恢复完成后写回');
            }
        }
        self::save($state);
        WPBK_Util::log('恢复开始 ' . basename($zip) . ' 文件=' . ($opts['files'] ? '是' : '否') . ' 数据库=' . ($opts['db'] ? '是' : '否'));
        // 任务落地就自己推自己：线上直推的目标站没有人开着面板，等浏览器来点「继续」= 永远卡 0%
        self::kick(0);
        return $state;
    }

    /* ================================================================
     * 自驱动：恢复任务不能只靠浏览器往前推
     *
     * 以前的问题：直推到目标站后自动建了恢复任务，但没有任何人 step 它，
     * 进度条永远停在 0%，用户以为恢复失败。
     *
     * 做法（与 WPvivid 的任务监控同一思路）：
     *   - 任务落地/每步结束 → 排一次 wp-cron 单次事件，并立刻打一发自己的 REST 端点
     *   - 该端点跑一步 step，没跑完再排下一次，直到 done
     *   - 面板开着时前端依然自己循环，两边用一把锁互斥，不会重复干活
     * 这样即使关掉浏览器、或者目标站根本没人登录，恢复也能跑完。
     * ============================================================== */

    const DRIVE_HOOK = 'wpbk_drive_restore';

    public static function boot()
    {
        add_action('rest_api_init', function () {
            register_rest_route('wpbk/v1', '/drive', [
                'methods' => ['GET', 'POST'],
                'callback' => [__CLASS__, 'r_drive'],
                // 用任务自身派生的一次性令牌鉴权：恢复期间用户表可能已被替换，
                // 不能依赖 cookie / nonce，否则导库那一步之后自驱立刻 403。
                'permission_callback' => '__return_true',
            ]);
        });
        add_action(self::DRIVE_HOOK, [__CLASS__, 'drive']);
    }

    /** 由任务 id + 开始时间派生，不入库、不可预测 */
    public static function drive_token(array $s)
    {
        return substr(hash_hmac('sha256', 'drive|' . ($s['id'] ?? '') . '|' . ($s['started'] ?? 0), wp_salt('auth')), 0, 32);
    }

    /** 把「下一步」排进队列，并立刻催一次 */
    public static function kick($delay = 1)
    {
        $s = self::get();
        if (!$s || (string) ($s['phase'] ?? '') === 'done') {
            self::stop_drive();
            return;
        }
        if (!wp_next_scheduled(self::DRIVE_HOOK)) {
            wp_schedule_single_event(time() + max(0, (int) $delay), self::DRIVE_HOOK);
        }
        self::spawn();
    }

    public static function stop_drive()
    {
        // 加次数上限：wp_unschedule_event 万一清不掉，while 会把这个请求卡死
        for ($i = 0; $i < 5; $i++) {
            $ts = wp_next_scheduled(self::DRIVE_HOOK);
            if (!$ts) {
                return;
            }
            wp_unschedule_event($ts, self::DRIVE_HOOK);
        }
    }

    /** 非阻塞打一发自己的端点：不依赖主机的 wp-cron 是否可用 / 是否被禁用 */
    private static function spawn()
    {
        $s = self::get();
        if (!$s) {
            return;
        }
        $url = add_query_arg([
            'rest_route' => '/wpbk/v1/drive',
            't' => self::drive_token($s),
        ], home_url('/'));
        wp_remote_get($url, [
            // 只为把请求发出去，不等响应。0.05 秒在 HTTPS + 慢 DNS 下常常连都没连上就超时了，
            // 给到 0.5 秒仍属「发完就走」，不会拖慢当前请求。
            'timeout' => 0.5,
            'blocking' => false,
            'sslverify' => false,
        ]);
    }

    /** wp-cron 侧驱动 */
    public static function drive()
    {
        $s = self::get();
        if (!$s || (string) ($s['phase'] ?? '') === 'done') {
            self::stop_drive();
            return;
        }
        self::run_drive($s);
    }

    /** 真正干活：跑一步，没跑完再排下一步 */
    private static function run_drive(array $s)
    {
        // 面板开着时前端正在循环，让给它；拿不到锁就过几秒再看
        if (!WPBK_Util::lock('restore_step', 180)) {
            self::kick(5);
            return;
        }
        $before = (int) ($s['idx'] ?? 0) . '|' . (string) ($s['phase'] ?? '');
        try {
            $st = self::step(15.0);
            if (!empty($st['error'])) {
                WPBK_Util::log('恢复自驱：' . $st['error']);
            }
        } catch (Throwable $e) {
            WPBK_Util::log('恢复自驱异常：' . $e->getMessage());
        }
        WPBK_Util::unlock('restore_step');

        $s = self::get();
        if (!$s || (string) ($s['phase'] ?? '') === 'done') {
            self::stop_drive();
            return;
        }
        // 连续多轮原地踏步就停手，别把站点打爆（日志里留现场，等人看）
        $after = (int) ($s['idx'] ?? 0) . '|' . (string) ($s['phase'] ?? '');
        $s['drive_stall'] = ($before === $after) ? ((int) ($s['drive_stall'] ?? 0) + 1) : 0;
        self::save($s);
        if ((int) $s['drive_stall'] >= 20) {
            WPBK_Util::log('恢复自驱：连续 20 轮没有进展，已暂停自动推进（可手动点继续或中止）');
            self::stop_drive();
            return;
        }
        self::kick(1);
    }

    /** REST 端点：外部（自己 / 主机 cron）触发一次推进 */
    public static function r_drive($req)
    {
        $s = self::get();
        if (!$s) {
            return new WP_REST_Response(['ok' => true, 'phase' => 'none'], 200);
        }
        $t = (string) $req->get_param('t');
        if (!hash_equals(self::drive_token($s), $t)) {
            return new WP_REST_Response(['ok' => false, 'why' => 'bad token'], 403);
        }
        if ((string) ($s['phase'] ?? '') === 'done') {
            self::stop_drive();
            return new WP_REST_Response(['ok' => true, 'phase' => 'done'], 200);
        }
        self::run_drive($s);
        $s = self::get();
        return new WP_REST_Response([
            'ok' => true,
            'phase' => (string) ($s['phase'] ?? ''),
            'progress' => (int) ($s['progress'] ?? 0),
        ], 200);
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
            if ($s['phase'] === 'reset_files') {
                $s = self::step_reset_files($s, $budget);
            } elseif ($s['phase'] === 'files') {
                $s = self::step_files($s, $budget);
            } elseif ($s['phase'] === 'db') {
                $s = self::step_db($s, min($budget, 8));
            } elseif ($s['phase'] === 'reset_db') {
                $s = self::step_reset_db($s, min($budget, 8));
            } elseif ($s['phase'] === 'users') {
                $s = self::step_users($s, $budget);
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

    /** 当前站的地址：不取库里的 home/siteurl（导库带进来的旧站地址不可信）。
     * 优先 wp-config 里的常量，其次本次请求的域名（用户在哪个域名操作面板，恢复后就该是哪个域名），CLI 下退回 home_url() */
    private static function current_site_url()
    {
        if (defined('WP_SITEURL') && WP_SITEURL) {
            return untrailingslashit(WP_SITEURL);
        }
        if (!empty($_SERVER['HTTP_HOST'])) {
            return untrailingslashit((is_ssl() ? 'https://' : 'http://') . preg_replace('/[^a-z0-9.\-\[\]:]/i', '', $_SERVER['HTTP_HOST']));
        }
        return untrailingslashit(home_url());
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
            $s['phase'] = !empty($s['opts']['db']) && $s['db_size'] > 0 ? 'db' : (!empty($s['opts']['db']) ? 'reset_db' : 'finalize');
        }
        if (count($s['errs']) > 50) {
            $s['errs'] = array_slice($s['errs'], 0, 50);
        }
        return $s;
    }

    /** 重置式恢复 · 文件侧：删掉「包里没有」的站点文件（覆盖导入只加不减，残留正是重导效果差的主因）。
     *  扫描范围只限 wp-content / wp-admin / wp-includes 三个标准目录；根目录散文件（wp-config.php、
     *  .htaccess、.user.ini 等主机配置）一律不碰。插件自己、本插件备份目录、.well-known 永远跳过。 */
    private static function step_reset_files(array $s, $budget)
    {
        // 每步重建包内清单集合（22k 行 ~1MB，代价可接受；PHP 请求间无共享内存）
        $keep = [];
        $fh = fopen($s['list_file'], 'rb');
        if (!$fh) {
            throw new RuntimeException('待恢复清单丢失，请重新开始');
        }
        while (($line = fgets($fh)) !== false) {
            $e = json_decode(trim($line), true);
            if (is_array($e) && !empty($e['p'])) {
                $keep[$e['p']] = true;
            }
        }
        fclose($fh);

        $protected = [
            'wp-content/plugins/wp-backup-kit/',
            'wp-content/uploads/wpbk-backups/',
            'wp-content/upgrade/',
            '.well-known/',
        ];
        $roots = ['wp-content', 'wp-admin', 'wp-includes'];
        $stack = $s['rst_stack'];
        $rounds = (int) $s['rst_rounds'];
        if (empty($stack) && $rounds === 0) {
            foreach (array_reverse($roots) as $r) {
                if (is_dir(WPBK_Util::abs($r))) {
                    $stack[] = ['d' => $r, 'first' => true];
                }
            }
            WPBK_Util::log('重置式恢复：开始清理包外旧文件（范围 wp-content / wp-admin / wp-includes）');
        }

        $start = microtime(true);
        $deleted = 0;
        $del_bytes = 0;
        while ($stack) {
            $top = array_pop($stack);
            $rel = $top['d'];
            if (empty($top['first'])) {
                // 子项已处理完：目录清空了才删得掉
                $abs = WPBK_Util::abs($rel);
                if (is_dir($abs)) {
                    $cur = @scandir($abs);
                    if ($cur !== false && count($cur) <= 2) {
                        @rmdir($abs);
                        $deleted++;
                    }
                }
            } else {
                $prot = false;
                foreach ($protected as $p) {
                    if (strpos($rel . '/', $p) === 0) {
                        $prot = true;
                        break;
                    }
                }
                if ($prot || isset($keep[$rel])) {
                    continue;
                }
                $abs = WPBK_Util::abs($rel);
                $items = @scandir($abs);
                if ($items === false) {
                    continue;
                }
                // 本目录自身受保护但子项也要处理（如 wpbk-backups 直接整段跳过由上面的 prot 拦住）
                $push_children = [];
                $interrupted = false;
                foreach ($items as $name) {
                    if ($name === '.' || $name === '..') {
                        continue;
                    }
                    $crel = $rel . '/' . $name;
                    $cprot = false;
                    foreach ($protected as $p) {
                        if (strpos($crel . '/', $p) === 0) {
                            $cprot = true;
                            break;
                        }
                    }
                    if ($cprot) {
                        continue;
                    }
                    $cabs = WPBK_Util::abs($crel);
                    if (is_dir($cabs)) {
                        $push_children[] = ['d' => $crel, 'first' => true];
                        $push_children[] = ['d' => $crel, 'first' => false];
                    } elseif (is_file($cabs)) {
                        if (isset($keep[$crel])) {
                            continue;
                        }
                        $del_bytes += (int) @filesize($cabs);
                        // 已被上一步删掉的（目录中断重扫）不算错误
                        if (!file_exists($cabs) || @unlink($cabs)) {
                            $deleted++;
                            $s['rst_del']++;
                        } else {
                            $s['errs'][] = '清理失败：' . $crel;
                        }
                    }
                    // 大目录分批：预算用完就本目录重扫续删（已删的文件直接跳过）
                    if (microtime(true) - $start > $budget) {
                        $push_children[] = ['d' => $rel, 'first' => true];
                        $interrupted = true;
                        break;
                    }
                }
                // 子目录先入栈：reverse 让正向顺序出栈
                foreach (array_reverse($push_children) as $c) {
                    $stack[] = $c;
                }
                if ($interrupted) {
                    break;
                }
            }
            if (microtime(true) - $start > $budget) {
                break;
            }
        }
        $s['rst_stack'] = $stack;
        $s['rst_rounds'] = $rounds + 1;
        $s['rst_bytes'] += $del_bytes;
        if ($deleted > 0) {
            WPBK_Util::log('重置式恢复：本步清理 ' . $deleted . ' 项，累计 ' . (int) $s['rst_del'] . ' 个文件（' . WPBK_Util::bytes((int) $s['rst_bytes']) . '）');
        }
        if (empty($stack)) {
            WPBK_Util::log('重置式恢复：包外旧文件清理完成，共 ' . (int) $s['rst_del'] . ' 个文件');
            $s['phase'] = !empty($s['opts']['files']) ? 'files' : (!empty($s['opts']['db']) ? 'db' : 'finalize');
        }
        if (count($s['errs']) > 50) {
            $s['errs'] = array_slice($s['errs'], 0, 50);
        }
        return $s;
    }

    /** 重置式恢复 · 数据库侧：导库完成后，删掉「包里没有」的旧表（旧插件卸载残留是效果差的主因之二） */
    private static function step_reset_db(array $s, $budget)
    {
        if (empty($s['opts']['db'])) {
            $s['phase'] = 'finalize';
            return $s;
        }
        // 阶段 1：从已解压的 db_file 流式扫描 DROP TABLE 语句，收集包内表清单（可断点续）
        if (!$s['tbl_done']) {
            if (empty($s['db_file']) || !is_file($s['db_file'])) {
                WPBK_Util::log('重置式恢复：没有可用的导入 SQL，跳过旧表清理');
                $s['tbl_done'] = true;
                $s['phase'] = 'finalize';
                return $s;
            }
            $fh = gzopen($s['db_file'], 'rb');
            if (!$fh) {
                $s['phase'] = 'error';
                $s['errs'][] = '重置式恢复：SQL 文件无法打开';
                return $s;
            }
            if (!empty($s['tbl_pos'])) {
                gzseek($fh, (int) $s['tbl_pos']);
            }
            $start = microtime(true);
            $tail = (string) ($s['tbl_tail'] ?? '');
            while (microtime(true) - $start <= $budget) {
                $chunk = gzread($fh, 262144);
                if ($chunk === false || $chunk === '') {
                    $s['tbl_done'] = true;
                    break;
                }
                $buf = $tail . $chunk;
                if (preg_match_all('/DROP TABLE IF EXISTS `([^`]+)`/', $buf, $mm)) {
                    foreach ($mm[1] as $t) {
                        $s['db_tables'][$t] = true;
                    }
                }
                $tail = strlen($buf) > 40 ? substr($buf, -40) : $buf;
                $s['tbl_pos'] = gztell($fh);
            }
            gzclose($fh);
            $s['tbl_tail'] = $s['tbl_done'] ? '' : $tail;
            if (!$s['tbl_done']) {
                return $s;
            }
            unset($s['tbl_tail']);
        }

        // 阶段 2：SHOW TABLES 与包内清单求差集，DROP 掉残留表
        global $wpdb;
        if (empty($s['db_tables'])) {
            // 保命：导入 SQL 里一条 DROP TABLE 都没扫到（异常包），绝不能清库
            WPBK_Util::log('重置式恢复：导入 SQL 里没有表清单，跳过旧表清理');
            $s['phase'] = self::after_db_phase($s, true);
            $s = self::users_after_db($s);
            return $s;
        }
        $tables = $wpdb->get_col('SHOW TABLES');
        $drop = [];
        foreach ((array) $tables as $t) {
            if (!isset($s['db_tables'][$t])) {
                $drop[] = $t;
            }
        }
        if ($drop) {
            $wpdb->suppress_errors(true);
            foreach ($drop as $t) {
                if ($wpdb->query('DROP TABLE IF EXISTS `' . str_replace('`', '', (string) $t) . '`')) {
                    $s['tables_dropped']++;
                }
            }
            $wpdb->suppress_errors(false);
            WPBK_Util::log('重置式恢复：删除包外旧表 ' . $s['tables_dropped'] . ' 张（' . implode('、', array_slice($drop, 0, 8)) . ($drop && count($drop) > 8 ? ' 等' : '') . '）');
        } else {
            WPBK_Util::log('重置式恢复：没有包外旧表需要清理');
        }
        $s['phase'] = self::after_db_phase($s, true);
        $s = self::users_after_db($s);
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
                // 占位符 → 当前站地址。必须逐值替换（序列化长度前缀要重算），
                // 整条 SQL 做 str_replace 会把 s:N 的长度改坏、整条 option 报废。
                if (strpos($sql, WPBK_Url::MARK) !== false) {
                    $n = 0;
                    $sql = WPBK_Url::rewrite_insert($sql, (string) $s['home'], $n);
                    if ($n > 0) {
                        $s['url_repl'] = (int) ($s['url_repl'] ?? 0) + $n;
                    }
                }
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
                if (strpos($sql, WPBK_Url::MARK) !== false) {
                    $n = 0;
                    $sql = WPBK_Url::rewrite_insert($sql, (string) $s['home'], $n);
                    if ($n > 0) {
                        $s['url_repl'] = (int) ($s['url_repl'] ?? 0) + $n;
                    }
                }
                $wpdb->query($sql);
                $s['db_stmts']++;
            }
            $s['sql_buf'] = '';
        }
        if ($done) {
            // 导库一完成立刻对齐域名：不等收尾，前端断了也不会跳回源站
            $s = self::align_home($s);
            // reset_db 阶段内部有保护：包里没有表清单时绝不 DROP
            $s['phase'] = !empty($s['opts']['reset']) ? self::after_db_phase($s, true) : self::after_db_phase($s);
            $s = self::users_after_db($s);
            // 包内不含用户表，文章作者会指向本站不存在的用户 ID：统一挂到当前管理员
            $s = self::map_authors($s);
        }
        return $s;
    }

    /** 把 home/siteurl 无条件写回当前站地址（旧包兼容 + 新包兜底）；同时登记自愈守卫 */
    private static function align_home(array $s)
    {
        global $wpdb;
        if (empty($s['opts']['db']) || empty($s['home'])) {
            return $s;
        }
        $home = (string) $s['home'];
        $wpdb->update($wpdb->options, ['option_value' => $home], ['option_name' => 'home']);
        $wpdb->update($wpdb->options, ['option_value' => $home], ['option_name' => 'siteurl']);
        // 自愈守卫：万一收尾没跑到，下次打开面板自动再对齐一次
        update_option('wpbk_align_guard', ['url' => $home, 't' => time()], false);
        if (!empty($s['src_url']) && rtrim($s['src_url'], '/') !== rtrim($home, '/')) {
            $s['note'] = '源站是 ' . $s['src_url'] . '，已把 home/siteurl 改成当前地址；正文与元数据里的旧域名未替换（会破坏序列化），需要的话用 WP-CLI search-replace。';
        } else {
            $s['note'] = '已把 home/siteurl 对齐到当前地址。';
        }
        WPBK_Util::log('恢复：' . $s['note']);
        return $s;
    }

    /** 导库后的下一阶段：reset 未跑完 → 继续清库；保留本站账号 → users 写回；否则收尾 */
    private static function after_db_phase(array $s, $from_reset = false)
    {
        if (!$from_reset && !empty($s['opts']['reset'])) {
            return 'reset_db';
        }
        return (!empty($s['users_snapshot']) && empty($s['opts']['replace_admin'])) ? 'users' : 'finalize';
    }

    /** 导库完成的同一请求里处理账号：写回本站用户（会话几乎无缝）或种上包内管理员登录态（全程不用手动登录） */
    private static function users_after_db(array $s)
    {
        if ($s['phase'] === 'users') {
            try {
                $s = self::writeback_users($s);
            } catch (Throwable $e) {
                // 保底：写回中断时本站会话已随导库失效，种上包管理员登录态让恢复能继续跑完
                WPBK_Util::log('恢复：账号写回中断（' . $e->getMessage() . '），先种包管理员登录态保底，断点稍后续跑');
                $uid = self::relogin_package_admin();
                if ($uid) {
                    $s['reauth_user'] = $uid;
                }
            }
        } elseif ($s['phase'] === 'finalize' && !empty($s['opts']['replace_admin'])) {
            $uid = self::relogin_package_admin();
            if ($uid) {
                $s['reauth_user'] = $uid;
            }
        }
        return $s;
    }

    /**
     * 作者归属映射：包内不含用户表，文章的 post_author 可能是本站不存在的 ID。
     * 统一挂到当前操作者（没有则本站第一个管理员），否则后台文章作者栏是空的。
     */
    private static function map_authors(array $s)
    {
        global $wpdb;
        if (empty($s['opts']['db'])) {
            return $s;
        }
        $uid = (int) ($s['actor_id'] ?? 0);
        if ($uid <= 0 || !$wpdb->get_var($wpdb->prepare("SELECT ID FROM {$wpdb->users} WHERE ID = %d", $uid))) {
            $uid = (int) $wpdb->get_var(
                "SELECT u.ID FROM {$wpdb->users} u INNER JOIN {$wpdb->usermeta} m ON m.user_id = u.ID"
                . " WHERE m.meta_key = '{$wpdb->prefix}capabilities' AND m.meta_value LIKE '%administrator%'"
                . " ORDER BY u.ID ASC LIMIT 1"
            );
        }
        if ($uid <= 0) {
            return $s;
        }
        $n = (int) $wpdb->query(
            "UPDATE {$wpdb->posts} p LEFT JOIN {$wpdb->users} u ON u.ID = p.post_author"
            . " SET p.post_author = {$uid} WHERE p.post_author > 0 AND u.ID IS NULL"
        );
        if ($n > 0) {
            $s['authors_mapped'] = (int) ($s['authors_mapped'] ?? 0) + $n;
            WPBK_Util::log('恢复：' . $n . ' 篇文章的作者已归到当前管理员（用户 ' . $uid . '）');
        }
        return $s;
    }

    /** 给包里的管理员种登录 cookie，返回用户 ID（失败返回 0）。恢复完不用重新登录 */
    private static function relogin_package_admin()
    {
        global $wpdb;
        if (!function_exists('wp_set_auth_cookie') || headers_sent()) {
            return 0;
        }
        // 注意 meta_key 前缀不能限定为 $wpdb->prefix：包带来的 usermeta 用的是源站前缀，
        // 与本站 wp-config 定义的可能不同（跨站恢复的常态）
        $uid = (int) $wpdb->get_var(
            "SELECT u.ID FROM {$wpdb->users} u INNER JOIN {$wpdb->usermeta} m ON m.user_id = u.ID"
            . " WHERE m.meta_key LIKE '%capabilities' AND m.meta_value LIKE '%administrator%'"
            . " ORDER BY u.ID ASC LIMIT 1"
        );
        if (!$uid) {
            return 0;
        }
        try {
            wp_clear_auth_cookie();
            wp_set_auth_cookie($uid, true, is_ssl());
        } catch (Throwable $e) {
            WPBK_Util::log('恢复：自动登录包内管理员失败（' . $e->getMessage() . '）');
            return 0;
        }
        WPBK_Util::log('恢复：已登录包内管理员（用户 ' . $uid . '），恢复结束后无需重新登录');
        return $uid;
    }

    /** 把导库前的本站用户与登录态写回：INSERT 整行覆盖包里的同 ID 用户，再恢复 capabilities 与会话令牌 */
    private static function step_users(array $s, $budget)
    {
        try {
            $s = self::writeback_users($s);
        } catch (Throwable $e) {
            WPBK_Util::log('恢复：账号写回中断（' . $e->getMessage() . '），保留断点续跑');
        }
        return $s;
    }

    /** 一次性写回全部用户与元数据（站内用户量级通常几十个，毫秒级）；失败抛异常由调用方决定是否留断点 */
    private static function writeback_users(array $s)
    {
        global $wpdb;
        $uf = WPBK_Util::tmp_dir() . '/restore-' . $s['id'] . '-users.json';
        $data = is_file($uf) ? json_decode((string) @file_get_contents($uf), true) : null;
        if (!is_array($data)) {
            $s['phase'] = 'finalize';
            return $s;
        }
        $users = array_values((array) ($data['users'] ?? []));
        $meta = array_values((array) ($data['meta'] ?? []));

        // 用户表：按 ID 整行写回（ID 相同=覆盖包里同位用户；ID 不同=把本站账号补回去）
        while ($s['usr_pos'] < count($users)) {
            $u = $users[$s['usr_pos']];
            $cols = ['ID', 'user_login', 'user_pass', 'user_nicename', 'user_email', 'user_url', 'user_registered', 'user_activation_key', 'user_status', 'display_name'];
            $row = [];
            foreach ($cols as $c) {
                $row[$c] = isset($u[$c]) ? (string) $u[$c] : '';
            }
            $wpdb->delete($wpdb->users, ['ID' => (int) $row['ID']]);
            $wpdb->insert($wpdb->users, $row);
            $s['usr_pos']++;
            $s['users_restored']++;
        }

        // 用户元数据：capabilities 决定谁能进后台，_session_tokens 决定当前登录是否还有效
        while ($s['umeta_pos'] < count($meta)) {
            $m = $meta[$s['umeta_pos']];
            $wpdb->delete($wpdb->usermeta, ['user_id' => (int) $m['user_id'], 'meta_key' => (string) $m['meta_key']]);
            $wpdb->insert($wpdb->usermeta, [
                'user_id' => (int) $m['user_id'],
                'meta_key' => (string) $m['meta_key'],
                'meta_value' => (string) $m['meta_value'],
            ]);
            $s['umeta_pos']++;
        }

        @unlink($uf);
        $s['phase'] = 'finalize';
        WPBK_Util::log('恢复：已写回本站 ' . (int) $s['users_restored'] . ' 个账号与登录态（密码不变，无需重新登录）');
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
        // 幂等兜底：正常路径在导库完成时已对齐过
        $s = self::align_home($s);

        wp_cache_flush();
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
        // 导库把备份时的 wpbk_job / 锁原样带了回来（状态可能是「进行中」，心跳还是新的，
        // 30 分钟内会挡住下一次恢复/回滚）。本插件与备份不允许并发，此刻清掉绝无误伤。
        if (!empty($s['opts']['db'])) {
            if (get_option('wpbk_job')) {
                delete_option('wpbk_job');
                WPBK_Util::log('恢复：清掉随库带回来的备份任务状态（防僵尸任务）');
            }
            delete_option('wpbk_lock_job');
        }
        // 恢复完成的最后一刻无条件重建当前操作者的登录态：
        // 导库会冲掉会话令牌，重新种一次 cookie，恢复完不需要再输账号密码
        $uid = 0;
        if (!empty($s['opts']['db'])) {
            $uid = !empty($s['opts']['replace_admin'])
                ? self::relogin_package_admin()
                : self::relogin_user((int) ($s['actor_id'] ?? 0));
            if ($uid) {
                $s['reauth_user'] = $uid;
            }
        }
        @unlink($s['db_file'] ?? '');
        @unlink($s['list_file'] ?? '');
        $s['phase'] = 'done';
        $s['finished'] = time();
        WPBK_Util::log('恢复完成 ' . $s['file'] . '：文件 ' . $s['written'] . ' 个，SQL ' . $s['db_stmts'] . ' 条，错误 ' . count($s['errs']) . '/' . count($s['db_errs']));
        WPBK_Util::unlock('restore');
        WPBK_Util::unlock('restore_step');
        // 导库会把源站的 cron 数组一起带进来，顺手把自驱事件清干净，别让任务复活
        self::stop_drive();
        return $s;
    }

    /** 给指定用户重建登录态（恢复完成后调用，避免用户被要求重新输密码） */
    private static function relogin_user($uid)
    {
        global $wpdb;
        $uid = (int) $uid;
        if ($uid <= 0 || !function_exists('wp_set_auth_cookie') || headers_sent()) {
            return 0;
        }
        if (!$wpdb->get_var($wpdb->prepare("SELECT ID FROM {$wpdb->users} WHERE ID = %d", $uid))) {
            return 0;
        }
        try {
            wp_clear_auth_cookie();
            wp_set_auth_cookie($uid, true, is_ssl());
        } catch (Throwable $e) {
            WPBK_Util::log('恢复：重建登录态失败（' . $e->getMessage() . '）');
            return 0;
        }
        WPBK_Util::log('恢复：已为当前账号重建登录态（用户 ' . $uid . '），无需重新登录');
        return $uid;
    }

    public static function status(array $s)
    {
        $pct = 0;
        if ($s['phase'] === 'reset_files') {
            // 无总量可预估：给个安静的中间值，靠日志看细节
            $pct = 5;
        } elseif ($s['phase'] === 'files') {
            $pct = $s['total'] > 0 ? (int) floor($s['idx'] / $s['total'] * 75) : 0;
        } elseif ($s['phase'] === 'db') {
            $pct = 75;
            if ($s['db_size'] > 0 && !empty($s['db_file']) && is_file($s['db_file'])) {
                $pct = 75 + (int) floor(min(1, (int) $s['db_pos'] / max(1, (int) filesize($s['db_file']))) * 23);
            }
        } elseif ($s['phase'] === 'reset_db') {
            $pct = 98;
        } elseif ($s['phase'] === 'users') {
            $pct = 98;
        } elseif ($s['phase'] === 'finalize') {
            $pct = 99;
        } elseif ($s['phase'] === 'done' || $s['phase'] === 'error') {
            $pct = 100;
        }
        $st = [
            'phase' => $s['phase'],
            'progress' => $pct,
            'file' => $s['file'],
            'written' => (int) $s['written'],
            'total' => (int) $s['total'],
            'bytes' => (int) $s['bytes'],
            'db_stmts' => (int) $s['db_stmts'],
            'reset' => !empty($s['opts']['reset']),
            'reset_deleted' => (int) ($s['rst_del'] ?? 0),
            'tables_dropped' => (int) ($s['tables_dropped'] ?? 0),
            'users_restored' => (int) ($s['users_restored'] ?? 0),
            'reauth_user' => (int) ($s['reauth_user'] ?? 0),
            // 换址次数 / 作者映射数：面板直接显示，也算「恢复到底做了什么」的凭证
            'url_rewrites' => (int) ($s['url_repl'] ?? 0),
            'authors' => (int) ($s['authors_mapped'] ?? 0),
            'seconds' => max(0, time() - (int) ($s['started'] ?? time())),
            'errs' => array_slice($s['errs'], 0, 8),
            'db_errs' => array_slice($s['db_errs'], 0, 8),
            'note' => (string) ($s['note'] ?? ''),
            'log' => WPBK_Util::tail_log(10),
        ];
        // done 时附带可用快照：前端据此显示「回到恢复前」按钮
        if ($s['phase'] === 'done') {
            $st['rollback'] = self::point();
        }
        return $st;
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
        WPBK_Util::unlock('restore_step');
        self::stop_drive();
        WPBK_Util::log('恢复已中止');
    }
}
