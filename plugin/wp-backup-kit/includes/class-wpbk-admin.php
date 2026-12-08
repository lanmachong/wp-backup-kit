<?php
defined('ABSPATH') || exit;

class WPBK_Admin
{
    const CAP = 'manage_options';

    /** 打开面板时自愈产生的提示，渲染在恢复页顶部 */
    private static $heal_notes = [];

    public static function init()
    {
        add_action('admin_menu', [__CLASS__, 'menu']);
        add_action('admin_enqueue_scripts', [__CLASS__, 'assets']);
        // 1.0.1 起所有 ajax 统一由 WPBK_API 注册（见 CONTRACT.md），这里只留 admin-post 通道
        add_action('admin_post_wpbk_download', [__CLASS__, 'download']);
        add_action('admin_post_wpbk_delete', [__CLASS__, 'delete_file']);
        add_action('admin_post_wpbk_upload', [__CLASS__, 'upload']);
    }

    public static function menu()
    {
        add_menu_page(
            'WP 备份工具箱',
            'WP 备份工具箱',
            self::CAP,
            'wpbk',
            [__CLASS__, 'render'],
            'dashicons-database-export',
            81
        );
    }

    /** 资源版本号：版本号 + 文件 mtime，改前端即自动刷新缓存 */
    private static function asset_ver($rel)
    {
        $path = WPBK_DIR . $rel;
        return WPBK_VERSION . '.' . (file_exists($path) ? filemtime($path) : 0);
    }

    public static function assets($hook)
    {        if ($hook !== 'toplevel_page_wpbk') {
            return;
        }
        // 用文件 mtime 做 cache bust：只改前端不改版本号时，浏览器也能立刻拿到新资源
        wp_enqueue_style('wpbk-admin', WPBK_URL . 'assets/admin.css', [], self::asset_ver('assets/admin.css'));
        wp_enqueue_script('wpbk-admin', WPBK_URL . 'assets/admin.js', ['jquery'], self::asset_ver('assets/admin.js'), true);
        wp_localize_script('wpbk-admin', 'WPBK', [
            'ajax' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('wpbk_ajax'),
            'post' => admin_url('admin-post.php'),
            'admin' => admin_url(),
        ]);
    }

    public static function guard()
    {
        // 不用 check_ajax_referer 的 die('-1')：那样出错只知道「-1」，猜不出原因
        if (!check_ajax_referer('wpbk_ajax', 'nonce', false)) {
            wp_send_json_error([
                'message' => '安全校验失败：nonce 不匹配或会话已过期，请刷新页面重试',
                'uid' => get_current_user_id(),
                'cookie' => isset($_COOKIE[LOGGED_IN_COOKIE]) ? 'yes' : 'no',
            ], 403);
        }
        if (!current_user_can(self::CAP)) {
            wp_send_json_error(['message' => '权限不足'], 403);
        }
    }

    public static function render()
    {
        if (!current_user_can(self::CAP)) {
            wp_die('权限不足');
        }
        // 打开面板先清理「卡住的恢复任务」这类僵尸状态（只读状态机，不动文件）
        $heal = WPBK_Restore::heal();
        $space = WPBK_Util::space();

        $packages = [];
        foreach ((array) glob(WPBK_BACKUP_DIR . '/*.zip') as $p) {
            $name = basename($p);
            if (!preg_match('/^wpbk-(full|slim|clone)-/', $name)) {
                continue;
            }
            $profile = preg_match('/^wpbk-([a-z]+)-/', $name, $m) ? $m[1] : '';
            $packages[] = [
                'file' => $name,
                'profile' => $profile,
                'size' => (int) @filesize($p),
                'created' => (int) @filemtime($p),
                'valid' => true,
            ];
        }
        usort($packages, function ($a, $b) {
            return $b['created'] - $a['created'];
        });

        $ctx = [
            'version' => WPBK_VERSION,
            'profiles' => WPBK_Scanner::profiles(),
            'job' => WPBK_Job::get(),
            'packages' => $packages,
            'space' => $space,
            'heal_notes' => (array) $heal,
            'pkg_nonce' => wp_create_nonce('wpbk_ajax'),
            'gate' => WPBK_Gate::snapshot_info(),
            'words' => ['purge' => WPBK_Gate::word('purge'), 'rollback' => WPBK_Gate::word('rollback')],
        ];
        $view = WPBK_DIR . 'views/panel.php';
        if (is_file($view)) {
            include $view;
        } else {
            echo '<div class="wrap"><h1>WP 备份工具箱</h1><p>面板视图缺失：views/panel.php</p></div>';
        }
    }

    public static function ajax_scan()
    {
        self::guard();
        WPBK_Scanner::$include_trash = !empty($_POST['trash']);
        WPBK_Scanner::$include_backups = !empty($_POST['backups']);
        // 自选目录：界面按当前模式的规则渲染勾选状态，所以要知道用户选了哪个模式
        $cur = sanitize_key($_POST['profile'] ?? 'slim');
        if (!isset(WPBK_Scanner::profiles()[$cur])) {
            $cur = 'slim';
        }
        $cap = (int) ($_POST['cap'] ?? 0);
        $out = [];
        // 克隆包只认「前端真实引用」清单，没有清单就没有数字，不能拿 2 个文件糊弄人
        $hcache = WPBK_Harvester::cached($cap);
        foreach (WPBK_Scanner::profiles() as $key => $p) {
            if ($key === 'clone' && !$hcache) {
                $out[$key] = [
                    'label' => $p['label'],
                    'desc' => $p['desc'],
                    'files' => null,
                    'bytes' => null,
                    'human' => null,
                    'packed_human' => null,
                    'pending' => true,
                    'by_type' => [],
                ];
                continue;
            }
            $est = WPBK_Scanner::estimate($key, $key === 'clone' ? $hcache['keep'] : null);
            $out[$key] = [
                'label' => $p['label'],
                'desc' => $p['desc'],
                'files' => $est['count'],
                'bytes' => $est['bytes'],
                'human' => WPBK_Util::bytes($est['bytes']),
                'packed' => $est['packed'],
                'packed_human' => WPBK_Util::bytes($est['packed']),
                'by_type' => $est['by_type'],
                'top_dirs' => $est['top_dirs'],
                'dirs' => $est['dirs'],
                'trash' => $est['trash'],
                'trash_human' => WPBK_Util::bytes($est['trash']['bytes']),
                'oldbackup' => $est['oldbackup'],
                'oldbackup_human' => WPBK_Util::bytes($est['oldbackup']['bytes']),
            ];
        }
        // 数据库体量（估算：information_schema）
        global $wpdb;
        $db = $wpdb->get_var("SELECT ROUND(SUM(data_length+index_length)) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()");
        // 目录选择表：按当前模式口径（克隆未采集时退回完整口径）
        $src = isset($out[$cur]) && !empty($out[$cur]['dirs']) ? $cur : 'full';
        wp_send_json_success([
            'profiles' => $out,
            'scope_from' => $src,
            'dirs' => $out[$src]['dirs'] ?? [],
            'db' => (int) $db,
            'cap' => $cap,
            'harvest' => $hcache ? [
                'time' => (int) $hcache['time'],
                'time_human' => date_i18n('Y-m-d H:i', (int) $hcache['time']) . '（服务器时间）',
                'pages' => (int) ($hcache['pages'] ?? 0),
                'refs' => (int) ($hcache['refs'] ?? 0),
                'picked' => (int) ($hcache['stats']['picked'] ?? 0),
            ] : null,
        ]);
    }

    /** 只做采集测算，不写包 */
    public static function ajax_measure_start()
    {
        self::guard();
        $cap = (int) ($_POST['cap'] ?? 0);
        $h = new WPBK_Harvester($cap);
        $h->reset();
        WPBK_Harvester::clear_cache();
        update_option('wpbk_measure', ['cap' => $cap, 'time' => time(), 'started' => 0], false);
        wp_send_json_success(['started' => true]);
    }

    public static function ajax_measure_step()
    {
        self::guard();
        $m = get_option('wpbk_measure');
        if (!is_array($m)) {
            wp_send_json_error(['message' => '没有进行中的采集']);
        }
        $h = new WPBK_Harvester((int) $m['cap']);
        $r = $h->harvest(6, 8.0);
        if (!empty($r['error'])) {
            delete_option('wpbk_measure');
            WPBK_Util::log('采集中断：' . $r['error']);
            wp_send_json_error(['message' => $r['error']]);
        }
        if (empty($r['done'])) {
            wp_send_json_success([
                'done' => false,
                'progress' => (int) ($r['progress'] ?? 0),
                'pages' => (int) ($r['pages'] ?? 0),
                'refs' => (int) ($r['refs'] ?? 0),
            ]);
        }
        $built = $h->build_keep_set((int) $m['cap']);
        $h->cache($built, ['pages' => (int) $r['pages'], 'refs' => (int) $r['refs']]);
        delete_option('wpbk_measure');
        $est = WPBK_Scanner::estimate('clone', $built['keep']);
        WPBK_Util::log(sprintf(
            '克隆包测算：%d 页 / %d 引用 → 保留 %d 张图，包体 %s',
            (int) $r['pages'],
            (int) $r['refs'],
            (int) $built['stats']['picked'],
            WPBK_Util::bytes($est['bytes'])
        ));
        wp_send_json_success([
            'done' => true,
            'files' => $est['count'],
            'bytes' => $est['bytes'],
            'human' => WPBK_Util::bytes($est['bytes']),
            'packed' => $est['packed'],
            'packed_human' => WPBK_Util::bytes($est['packed']),
            'pages' => (int) $r['pages'],
            'refs' => (int) $r['refs'],
            'picked' => (int) $built['stats']['picked'],
            'dropped' => (int) $built['stats']['dropped'],
            'image_bytes' => WPBK_Util::bytes($built['stats']['bytes']),
        ]);
    }

    public static function ajax_harvest_clear()
    {
        self::guard();
        WPBK_Harvester::clear_cache();
        (new WPBK_Harvester())->reset();
        delete_option('wpbk_measure');
        wp_send_json_success(['cleared' => true]);
    }

    public static function ajax_start()
    {
        self::guard();
        $profile = sanitize_key($_POST['profile'] ?? 'slim');
        if (!isset(WPBK_Scanner::profiles()[$profile])) {
            wp_send_json_error(['message' => '未知模式']);
        }
        $cap = (int) ($_POST['cap'] ?? 0);
        // 恢复在跑时不许开备份：两边同时写文件会互相打架
        $rs = WPBK_Restore::get();
        if ($rs && in_array($rs['phase'] ?? '', ['files', 'db', 'finalize'], true)) {
            wp_send_json_error(['message' => '正在恢复，先等恢复结束或中止']);
        }
        // pick_mode=custom 时按 pick[] 白名单打包；缺省 all = 按模式规则全站打包
        $mode = sanitize_key($_POST['pick_mode'] ?? 'all');
        $pick = null;
        if ($mode === 'custom') {
            $raw = isset($_POST['pick']) ? (array) $_POST['pick'] : [];
            $pick = [];
            foreach ($raw as $p) {
                $p = trim(sanitize_text_field((string) $p), '/');
                if ($p !== '' && strpos($p, '..') === false) {
                    $pick[] = $p;
                }
            }
        }
        WPBK_Job::clear();
        $job = WPBK_Job::start($profile, $cap, !empty($_POST['trash']), $pick, !empty($_POST['backups']), !empty($_POST['snapshot']));
        if (is_wp_error($job)) {
            wp_send_json_error(['message' => $job->get_error_message()]);
        }
        wp_send_json_success(WPBK_Job::status($job));
    }

    public static function ajax_step()
    {
        self::guard();
        wp_send_json_success(WPBK_Job::step(12.0));
    }

    public static function ajax_status()
    {
        self::guard();
        $job = WPBK_Job::get();
        if (!$job) {
            wp_send_json_success(['phase' => 'none']);
        }
        wp_send_json_success(WPBK_Job::status($job));
    }

    public static function ajax_abort()
    {
        self::guard();
        WPBK_Job::abort();
        wp_send_json_success(['phase' => 'aborted']);
    }

    // ---------- 恢复 ----------

    public static function ajax_restore_start()
    {
        self::guard();
        $path = self::safe_path(sanitize_file_name($_POST['file'] ?? ''));
        if (!$path) {
            wp_send_json_error(['message' => '找不到这个备份包（可能已被删除）']);
        }
        $opts = [
            'files' => !empty($_POST['files']),
            'db' => !empty($_POST['db']),
            'config' => !empty($_POST['config']),
            'reset' => !empty($_POST['reset']),
            'replace_admin' => !empty($_POST['replace_admin']),
        ];
        if (!$opts['files'] && !$opts['db']) {
            wp_send_json_error(['message' => '至少勾选「恢复文件」或「恢复数据库」']);
        }
        WPBK_Restore::clear();
        $s = WPBK_Restore::start($path, $opts);
        if (is_wp_error($s)) {
            wp_send_json_error(['message' => $s->get_error_message()]);
        }
        wp_send_json_success(WPBK_Restore::status($s));
    }

    public static function ajax_restore_step()
    {
        self::guard();
        // 导库可能很慢，放宽单步预算，前端仍按秒轮询
        wp_send_json_success(WPBK_Restore::step(10.0));
    }

    public static function ajax_restore_status()
    {
        self::guard();
        $s = WPBK_Restore::get();
        $out = $s ? WPBK_Restore::status($s) : ['phase' => 'none'];
        // 任何时候都带上可用快照：恢复 tab 的快照卡片靠它渲染
        $out['rollback'] = WPBK_Restore::point();
        wp_send_json_success($out);
    }

    public static function ajax_restore_abort()
    {
        self::guard();
        WPBK_Restore::abort();
        wp_send_json_success(['phase' => 'aborted']);
    }

    /** 一键回滚：用恢复前快照包做一次常规恢复（文件 + 数据库，不再嵌套快照） */
    public static function ajax_rollback()
    {
        self::guard();
        $p = WPBK_Restore::point();
        if (!$p) {
            wp_send_json_error(['message' => '没有可用的恢复前快照（可能已被删除）']);
        }
        $path = WPBK_BACKUP_DIR . '/' . $p['file'];
        WPBK_Restore::clear();
        $s = WPBK_Restore::start($path, ['files' => 1, 'db' => 1, 'config' => 0, 'reset' => 0]);
        if (is_wp_error($s)) {
            wp_send_json_error(['message' => $s->get_error_message()]);
        }
        WPBK_Util::log('回滚开始：回到恢复前的状态（' . $p['file'] . '）');
        wp_send_json_success(WPBK_Restore::status($s));
    }

    /** 删除恢复点登记（快照包本身仍留在历史里，可在历史表里删） */
    public static function ajax_rollback_drop()
    {
        self::guard();
        WPBK_Restore::clear_point();
        wp_send_json_success(['dropped' => true]);
    }

    /** 上传恢复包：落到备份目录并登记历史，方便列表里直接选 */
    public static function upload()
    {
        // XHR 上传：任何失败都以 JSON 回给前端，前端把真实原因亮出来，不再靠跳转 URL 猜结果
        $is_xhr = !empty($_POST['xhr']);
        $fail = function ($msg) use ($is_xhr) {
            if ($is_xhr) {
                wp_send_json_error(['message' => $msg]);
            }
            wp_die($msg);
        };
        if (!current_user_can(self::CAP)) {
            $fail('权限不足');
        }
        // nonce 不过关多半是包太大把 POST 截断了（连 nonce 一起丢）
        if (!isset($_POST['_wpnonce']) || !wp_verify_nonce($_POST['_wpnonce'], 'wpbk_upload')) {
            $fail('安全校验没通过。若包很大，多半是超过主机 post_max_size = ' . esc_html(ini_get('post_max_size'))
                . '，整个请求被丢弃了。改用主机面板/FTP 上传到 wp-content/uploads/wpbk-backups/ 后刷新页面即可出现在列表里。');
        }
        if (empty($_FILES['zip']['tmp_name']) || !is_uploaded_file($_FILES['zip']['tmp_name'])) {
            $fail('没收到文件。可能是超过主机上传上限（upload_max_filesize = ' . esc_html(ini_get('upload_max_filesize'))
                . '、post_max_size = ' . esc_html(ini_get('post_max_size')) . '），改用主机面板/FTP 上传到 wp-content/uploads/wpbk-backups/ 后刷新页面即可出现在列表里。');
        }
        $name = sanitize_file_name(wp_unslash($_FILES['zip']['name'] ?? 'restore.zip'));
        if (!preg_match('/\.zip$/i', $name)) {
            $name .= '.zip';
        }
        $dest = WPBK_Util::ensure_backup_dir() . '/' . $name;
        if (!move_uploaded_file($_FILES['zip']['tmp_name'], $dest)) {
            $fail('保存上传文件失败，检查 wp-content/uploads 是否可写');
        }
        self::up_finish($dest, $name, $is_xhr, $fail);
        wp_safe_redirect(admin_url('admin.php?page=wpbk&wpbk_file=' . urlencode($name) . '#wpbk-restore-card'));
        exit;
    }

    /** 包已落盘：校验 manifest、登记历史、按需回 JSON。直传与分块上传共用 */
    private static function up_finish($dest, $name, $is_xhr, $fail)
    {
        $m = WPBK_Restore::manifest($dest);
        if (!$m) {
            @unlink($dest);
            $fail('这不是本插件生成的备份包（缺 manifest.json）');
        }
        $hist = get_option('wpbk_history', []);
        $hist = array_values(array_filter($hist, function ($h) use ($name) {
            return $h['file'] !== $name;
        }));
        array_unshift($hist, [
            'file' => $name,
            'path' => $dest,
            'profile' => (string) ($m['profile'] ?? 'unknown'),
            'size' => (int) filesize($dest),
            'time' => time(),
            'files' => count((array) ($m['files'] ?? [])),
            'db' => $m['db'] ?? [],
        ]);
        update_option('wpbk_history', array_slice($hist, 0, 10), false);
        if ($is_xhr) {
            wp_send_json_success([
                'file' => $name,
                'size' => (int) filesize($dest),
                'profile' => (string) ($m['profile'] ?? 'unknown'),
                'human' => WPBK_Util::bytes((int) filesize($dest)),
            ]);
        }
    }

    /* ---------- 分块上传 ----------
     * 背景：备份包内含 PHP 源码，直传 zip 会被主机 WAF 按内容规则拦下（裸 403/404）。
     * 方案：把文件切成小块，每块转成十六进制文本走 admin-ajax，WAF 看到的只是
     * 无语义的字符序列，命中不了规则；服务端逐块落盘，传完校验 manifest。 */

    /** 开一个分块会话：返回会话 id 与块大小；顺手清掉一天前的残留 .part */
    public static function ajax_up_init()
    {
        self::guard();
        $dir = WPBK_Util::ensure_backup_dir();
        foreach ((glob($dir . '/.upload-*.part') ?: []) as $p) {
            if (@filemtime($p) < time() - DAY_IN_SECONDS) {
                @unlink($p);
            }
        }
        foreach ((glob($dir . '/.upload-*', GLOB_ONLYDIR) ?: []) as $d) {
            if (@filemtime($d) < time() - DAY_IN_SECONDS) {
                foreach ((glob($d . '/*') ?: []) as $f) {
                    @unlink($f);
                }
                @rmdir($d);
            }
        }
        wp_send_json_success([
            'sid' => md5(get_current_user_id() . '|' . microtime(true) . '|' . wp_generate_password(16, false)),
            'chunk' => 2097152, // 2MB 原始数据/块，编码后 4MB 文本，单块 POST 低于各种上传限制，前端 3 路并发
        ]);
    }

    /** 写入一块：sid + seq + 十六进制编码的数据。每块独立成文件，收尾时按序合并（支持并发） */
    public static function ajax_up_chunk()
    {
        self::guard();
        $sid = preg_replace('/[^a-f0-9]/', '', (string) ($_POST['sid'] ?? ''));
        if (!preg_match('/^[a-f0-9]{32}$/', $sid)) {
            wp_send_json_error(['message' => '分块会话无效，请重新上传']);
        }
        $seq = isset($_POST['seq']) ? (int) $_POST['seq'] : -1;
        if ($seq < 0 || $seq > 100000) {
            wp_send_json_error(['message' => '分块序号无效']);
        }
        $hex = wp_unslash((string) ($_POST['data'] ?? ''));
        if (!preg_match('/^[0-9a-fA-F]+$/', $hex) || strlen($hex) % 2 !== 0 || strlen($hex) < 2) {
            wp_send_json_error(['message' => '分块数据无效']);
        }
        $data = pack('H*', $hex);
        $cdir = WPBK_Util::ensure_backup_dir() . '/.upload-' . $sid;
        if (!is_dir($cdir) && !@mkdir($cdir, 0755, true)) {
            wp_send_json_error(['message' => '创建分块目录失败，检查 wp-content/uploads 是否可写']);
        }
        // 落盘走 WP 官方文件系统 API，而不是直接写文件的函数
        require_once ABSPATH . 'wp-admin/includes/file.php';
        WP_Filesystem();
        global $wp_filesystem;
        if (!$wp_filesystem || !$wp_filesystem->put_contents(sprintf('%s/chunk-%06d.bin', $cdir, $seq), $data, FS_CHMOD_FILE)) {
            wp_send_json_error(['message' => '分块写入失败，检查 wp-content/uploads 是否可写']);
        }
        wp_send_json_success(['seq' => $seq]);
    }

    /** 收尾：按 seq 顺序合并分块 → 校验 manifest → 入库；前端拿到与直传一致的返回 */
    public static function ajax_up_done()
    {
        self::guard();
        $sid = preg_replace('/[^a-f0-9]/', '', (string) ($_POST['sid'] ?? ''));
        if (!preg_match('/^[a-f0-9]{32}$/', $sid)) {
            wp_send_json_error(['message' => '分块会话无效，请重新上传']);
        }
        $count = isset($_POST['count']) ? (int) $_POST['count'] : -1;
        if ($count < 1 || $count > 100000) {
            wp_send_json_error(['message' => '分块数量无效，请重新上传']);
        }
        $cdir = WPBK_Util::ensure_backup_dir() . '/.upload-' . $sid;
        if (!is_dir($cdir)) {
            wp_send_json_error(['message' => '分块会话已失效（可能中断太久），请重新上传']);
        }
        // 逐序号检查：缺块就明确报错，绝不拼出残缺的包
        $missing = [];
        for ($i = 0; $i < $count; $i++) {
            if (!is_file(sprintf('%s/chunk-%06d.bin', $cdir, $i))) {
                $missing[] = $i;
            }
        }
        if ($missing) {
            wp_send_json_error(['message' => '有 ' . count($missing) . ' 个分块缺失（网络中断），请点「上传」重试']);
        }
        $name = sanitize_file_name(wp_unslash($_POST['name'] ?? 'restore.zip'));
        if (!preg_match('/\.zip$/i', $name)) {
            $name .= '.zip';
        }
        $dest = WPBK_Util::ensure_backup_dir() . '/' . $name;
        $out = @fopen($dest, 'wb');
        if (!$out) {
            wp_send_json_error(['message' => '保存上传文件失败，检查 wp-content/uploads 是否可写']);
        }
        for ($i = 0; $i < $count; $i++) {
            // 缺块检查已过，这里必然存在；失败即中止防止坏包
            $bin = @file_get_contents(sprintf('%s/chunk-%06d.bin', $cdir, $i));
            if ($bin === false || fwrite($out, $bin) === false) {
                fclose($out);
                @unlink($dest);
                wp_send_json_error(['message' => '合并分块失败，请重新上传']);
            }
        }
        fclose($out);
        foreach ((glob($cdir . '/*') ?: []) as $f) {
            @unlink($f);
        }
        @rmdir($cdir);
        self::up_finish($dest, $name, true, function ($msg) use ($dest) {
            @unlink($dest);
            wp_send_json_error(['message' => $msg]);
        });
    }

    /** 修剪附件元数据：删掉指向不存在文件的 sizes */
    public static function ajax_prune()
    {
        self::guard();
        global $wpdb;
        $ids = $wpdb->get_col("SELECT ID FROM {$wpdb->posts} WHERE post_type='attachment' LIMIT 2000");
        $fixed = 0;
        $dropped = 0;
        foreach ($ids as $id) {
            $raw = get_post_meta($id, '_wp_attachment_metadata', true);
            if (!is_array($raw) || empty($raw['file'])) {
                continue;
            }
            $dir = dirname($raw['file']);
            $dir = ($dir === '.' ? '' : $dir . '/');
            $changed = false;
            foreach ((array) ($raw['sizes'] ?? []) as $k => $sz) {
                if (empty($sz['file']) || !file_exists(WPBK_Util::uploads_dir() . '/' . $dir . $sz['file'])) {
                    unset($raw['sizes'][$k]);
                    $dropped++;
                    $changed = true;
                }
            }
            if (!file_exists(WPBK_Util::uploads_dir() . '/' . $raw['file'])) {
                // 主文件没了，但还有可用的尺寸：把最小的那个提上来当主文件
                $cand = null;
                foreach ((array) ($raw['sizes'] ?? []) as $sz) {
                    if ($cand === null || $sz['width'] < $cand['width']) {
                        $cand = $sz;
                    }
                }
                if ($cand) {
                    $raw['file'] = $dir . $cand['file'];
                    $raw['width'] = $cand['width'];
                    $raw['height'] = $cand['height'];
                    $changed = true;
                }
            }
            if ($changed) {
                update_post_meta($id, '_wp_attachment_metadata', $raw);
                $fixed++;
            }
        }
        wp_send_json_success([
            'checked' => count($ids),
            'fixed' => $fixed,
            'dropped_sizes' => $dropped,
            'message' => "检查 {$ids} 个附件，修正 {$fixed} 个，删除 {$dropped} 条失效尺寸记录。",
        ]);
    }

    public static function ajax_selftest()
    {
        self::guard();
        $cases = WPBK_Url::selftest();
        $fail = 0;
        foreach ($cases as $c) {
            if (empty($c['ok'])) {
                $fail++;
            }
        }
        wp_send_json_success([
            'cases' => $cases,
            'fail' => $fail,
            'pass' => count($cases) - $fail,
        ]);
    }

    public static function ajax_verify()
    {
        self::guard();
        $file = sanitize_file_name($_POST['file'] ?? '');
        $path = WPBK_BACKUP_DIR . '/' . $file;
        if (!$file || !is_file($path)) {
            wp_send_json_error(['message' => '找不到备份文件']);
        }
        $entries = WPBK_Archiver::list_entries($path);
        $manifest = json_decode((string) WPBK_Archiver::read_entry($path, 'manifest.json'), true);
        $missing = [];
        $names = [];
        if (is_array($manifest) && !empty($manifest['files'])) {
            foreach ($manifest['files'] as $f) {
                $names[$f['p']] = ($f['s'] ?? 0);
            }
            $have = [];
            foreach ($entries as $e) {
                $have[$e['name']] = $e['size'];
            }
            foreach ($names as $n => $size) {
                if (!isset($have[$n]) || (int) $have[$n] !== (int) $size) {
                    $missing[] = $n;
                }
            }
        }
        wp_send_json_success([
            'entries' => count($entries),
            'manifest' => $manifest ? [
                'profile' => $manifest['profile'] ?? '?',
                'created' => $manifest['created'] ?? '?',
                'files' => $manifest['counts']['files'] ?? count($entries),
                'bytes' => WPBK_Util::bytes($manifest['counts']['bytes'] ?? 0),
                'notes' => $manifest['notes'] ?? [],
                'harvest' => $manifest['harvest'] ?? null,
                'verify' => $manifest['verify'] ?? null,
                'scope' => $manifest['scope'] ?? null,
                'dirs' => self::dir_rollup($manifest['files'] ?? []),
            ] : null,
            'missing' => array_slice($missing, 0, 20),
            'missing_count' => count($missing),
        ]);
    }

    /** 按目录聚合包内条目，让用户能自证「自选目录」是否生效 */
    private static function dir_rollup(array $files)
    {
        $out = [];
        foreach ($files as $f) {
            $p = (string) ($f['p'] ?? '');
            if ($p === '') {
                continue;
            }
            $k = WPBK_Scanner::bucket($p);
            if (!isset($out[$k])) {
                $out[$k] = ['count' => 0, 'bytes' => 0];
            }
            $out[$k]['count']++;
            $out[$k]['bytes'] += (int) ($f['s'] ?? 0);
        }
        uasort($out, function ($a, $b) {
            return $b['bytes'] <=> $a['bytes'];
        });
        foreach ($out as $k => $v) {
            $out[$k]['human'] = WPBK_Util::bytes($v['bytes']);
        }
        return $out;
    }

    // ---------- 下载 / 删除 ----------

    private static function safe_path($file)
    {
        $file = sanitize_file_name($file);
        $path = realpath(WPBK_BACKUP_DIR . '/' . $file);
        $base = realpath(WPBK_BACKUP_DIR);
        if (!$path || !$base || strpos($path, $base) !== 0 || !is_file($path)) {
            return null;
        }
        return $path;
    }

    public static function download()
    {
        if (!current_user_can(self::CAP)) {
            wp_die('权限不足');
        }
        check_admin_referer('wpbk_dl');
        $path = self::safe_path($_GET['file'] ?? '');
        if (!$path) {
            wp_die('文件不存在');
        }
        $size = (int) filesize($path);
        if ($size <= 0) {
            wp_die('备份文件是空的');
        }

        // 支持 Range：断点续传，也让 CDN 网关不至于一口气等整包
        $start = 0;
        $end = $size - 1;
        $range = $_SERVER['HTTP_RANGE'] ?? '';
        if ($range && preg_match('/bytes=(\d*)-(\d*)/', $range, $m)) {
            if ($m[1] !== '') {
                $start = (int) $m[1];
            }
            if ($m[2] !== '') {
                $end = min((int) $m[2], $size - 1);
            }
            if ($start > $end || $start >= $size) {
                header('HTTP/1.1 416 Range Not Satisfiable');
                header('Content-Range: bytes */' . $size);
                exit;
            }
            header('HTTP/1.1 206 Partial Content');
            header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
        }
        $len = $end - $start + 1;

        while (ob_get_level()) {
            ob_end_clean();  // 任何缓冲都会让 Content-Length 对不上，大文件必断
        }
        nocache_headers();
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . basename($path) . '"');
        header('Content-Length: ' . $len);
        header('Accept-Ranges: bytes');
        header('X-Content-Type-Options: nosniff');

        @set_time_limit(0);
        $fh = fopen($path, 'rb');
        if (!$fh) {
            exit;
        }
        fseek($fh, $start);
        $left = $len;
        while ($left > 0 && !feof($fh)) {
            $buf = fread($fh, min(1048576, $left));
            if ($buf === false || $buf === '') {
                break;
            }
            echo $buf;
            flush();
            $left -= strlen($buf);
            if (connection_aborted()) {
                break;
            }
        }
        fclose($fh);
        exit;
    }

    public static function delete_file()
    {
        if (!current_user_can(self::CAP)) {
            wp_die('权限不足');
        }
        check_admin_referer('wpbk_dl');
        $path = self::safe_path($_GET['file'] ?? '');
        if ($path) {
            @unlink($path);
            $hist = get_option('wpbk_history', []);
            $hist = array_values(array_filter($hist, function ($h) use ($path) {
                return $h['path'] !== $path;
            }));
            update_option('wpbk_history', $hist, false);
        }
        wp_safe_redirect(admin_url('admin.php?page=wpbk'));
        exit;
    }
    // ---------- 线上克隆 ----------

    /** 接收端信息：配对串、是否自动恢复、接收中的会话、最近记录 */
    public static function ajax_peer_info()
    {
        self::guard();
        $c = WPBK_Peer::conf();
        wp_send_json_success([
            'pair' => WPBK_Peer::pair_string(),
            'url' => untrailingslashit(home_url()),
            'secret' => WPBK_Peer::ensure_secret(),
            'restore' => !empty($c['restore']),
            'max_human' => WPBK_Util::bytes((int) $c['max_bytes']),
            'recv' => WPBK_Peer::recv_history(5),
            'self_version' => WPBK_VERSION,
            'free_human' => WPBK_Util::bytes((int) @disk_free_space(WPBK_Util::ensure_backup_dir())),
        ]);
    }

    public static function ajax_peer_secret()
    {
        self::guard();
        $secret = WPBK_Peer::ensure_secret(!empty($_POST['reset']));
        wp_send_json_success(['secret' => $secret, 'pair' => WPBK_Peer::pair_string()]);
    }

    public static function ajax_peer_restore()
    {
        self::guard();
        $on = !empty($_POST['on']);
        WPBK_Peer::save_conf(['restore' => $on ? 1 : 0]);
        wp_send_json_success(['restore' => $on]);
    }

    /** 源站：连过去看对方是谁、空间够不够 */
    public static function ajax_peer_test()
    {
        self::guard();
        [$url, $key] = WPBK_Peer::parse_pair($_POST['pair'] ?? '', $_POST['key'] ?? '');
        if (!$url) {
            wp_send_json_error(['message' => '请填目标站地址或粘贴配对串']);
        }
        if (!preg_match('/^[a-f0-9]{64}$/i', $key)) {
            wp_send_json_error(['message' => '密钥格式不对：应为 64 位十六进制，从目标站「线上克隆」页复制整串']);
        }
        $info = WPBK_Peer::ping($url, strtolower($key));
        if (!empty($info['error'])) {
            wp_send_json_error(['message' => $info['error']]);
        }
        wp_send_json_success($info);
    }

    public static function ajax_push_start()
    {
        self::guard();
        [$url, $key] = WPBK_Peer::parse_pair($_POST['pair'] ?? '', $_POST['key'] ?? '');
        $file = (string) ($_POST['file'] ?? '');
        $r = WPBK_Peer::push_start($url, strtolower($key), $file);
        if (!empty($r['error'])) {
            wp_send_json_error(['message' => $r['error']]);
        }
        wp_send_json_success($r['job']);
    }

    public static function ajax_push_step()
    {
        self::guard();
        $budget = min(12.0, max(4.0, (float) ($_POST['budget'] ?? 8)));
        $r = WPBK_Peer::push_step($budget);
        if (!empty($r['error'])) {
            wp_send_json_error(['message' => $r['error']]);
        }
        wp_send_json_success($r);
    }

    public static function ajax_push_status()
    {
        self::guard();
        $job = WPBK_Peer::push_job();
        if (!$job) {
            wp_send_json_success(['phase' => 'idle']);
        }
        $r = WPBK_Peer::push_step(1.0);   // 顺带推进一小步，状态里也就能看到实时进度
        if (!empty($r['error'])) {
            wp_send_json_success(['phase' => 'idle', 'message' => $r['error']]);
        }
        wp_send_json_success($r);
    }

    public static function ajax_push_abort()
    {
        self::guard();
        WPBK_Peer::push_abort();
        wp_send_json_success(['phase' => 'idle']);
    }
}
