<?php
defined('ABSPATH') || exit;

/**
 * 线上克隆（站点对站点直传）。
 *
 * 两端装同一个插件即可，不需要对方 WordPress 的账号密码：
 * - 目标站生成一枚「接收密钥」，把「地址 + 密钥」给源站；
 * - 源站按块把 zip 推过去（hex 编码，规避 WAF 对 PHP 源码的拦截），目标站合并并校验 sha256；
 * - 目标站可自行勾选「收到包后自动恢复」，默认关闭。
 *
 * REST 命名空间 wpbk/v1：ping / push/init / push/chunk / push/done / push/abort
 */
class WPBK_Peer
{
    const OPT_CONF = 'wpbk_peer';       // 目标站配置：secret / restore / max_bytes / created
    const OPT_PUSH = 'wpbk_push';       // 源站推送任务
    const NS = 'wpbk/v1';
    // 1MB/块（hex 后约 2MB 文本）。原来 2MB/块 = 4MB 文本，实测在 Hostinger 上会被
    // WAF / post_max_size 在边界上截断：块照样落盘、HTTP 200，但内容少一截，最后整包 sha 才报错。
    // 512KB 块实测只有 0.9 块/秒（2.9GB 要跑两小时），1MB + 6 路并发是速度和安全的分界点；
    // 每块带 crc，真被截断也是当场重传，不会推完才发现。
    const BLOCK = 1048576;              // 默认 1MB/块（hex 后约 2MB 文本）
    const MIN_BLOCK = 262144;           // 256KB 下限
    const BATCH = 6;                    // 并发上传块数
    const MAX_RETRY = 3;

    public static function init()
    {
        add_action('rest_api_init', [__CLASS__, 'routes']);
    }

    // ---------------- 目标站：密钥 ----------------

    public static function conf()
    {
        $c = get_option(self::OPT_CONF, []);
        if (!is_array($c)) {
            $c = [];
        }
        return array_merge([
            'secret' => '',
            'restore' => 0,          // 收到包后是否自动恢复
            'max_bytes' => 4294967296, // 单包上限 4GB
            'created' => 0,
        ], $c);
    }

    public static function ensure_secret($reset = false)
    {
        $c = self::conf();
        if ($reset || !preg_match('/^[a-f0-9]{64}$/', (string) $c['secret'])) {
            $c['secret'] = bin2hex(random_bytes(32));
            $c['created'] = time();
            update_option(self::OPT_CONF, $c, false);
        }
        return $c['secret'];
    }

    public static function save_conf(array $c)
    {
        update_option(self::OPT_CONF, array_merge(self::conf(), $c), false);
    }

    /** 给用户复制的配对串：地址||密钥（不用 base64，避免触发主机扫描规则） */
    public static function pair_string()
    {
        return untrailingslashit(home_url()) . '||' . self::ensure_secret();
    }

    /** 解析用户粘进来的配对串，也接受「只填地址 + 单填密钥」 */
    public static function parse_pair($raw, $key = '')
    {
        $raw = trim((string) $raw);
        if (strpos($raw, '||') !== false) {
            [$url, $k] = array_pad(explode('||', $raw, 2), 2, '');
            return [untrailingslashit(trim($url)), trim($k)];
        }
        return [untrailingslashit($raw), trim((string) $key)];
    }

    // ---------------- 目标站：REST ----------------

    public static function routes()
    {
        $auth = [__CLASS__, 'auth'];
        register_rest_route(self::NS, '/ping', [
            'methods' => 'POST', 'callback' => [__CLASS__, 'r_ping'], 'permission_callback' => $auth,
        ]);
        register_rest_route(self::NS, '/push/init', [
            'methods' => 'POST', 'callback' => [__CLASS__, 'r_init'], 'permission_callback' => $auth,
        ]);
        register_rest_route(self::NS, '/push/chunk', [
            'methods' => 'POST', 'callback' => [__CLASS__, 'r_chunk'], 'permission_callback' => $auth,
        ]);
        register_rest_route(self::NS, '/push/done', [
            'methods' => 'POST', 'callback' => [__CLASS__, 'r_done'], 'permission_callback' => $auth,
        ]);
        register_rest_route(self::NS, '/push/abort', [
            'methods' => 'POST', 'callback' => [__CLASS__, 'r_abort'], 'permission_callback' => $auth,
        ]);
    }

    /**
     * 只认密钥，不认 cookie：连的上说明持有对方面板里那串密钥。
     * 密钥比较用 hash_equals（常量时间），失败按 IP 限流，防爆破。
     */
    public static function auth($req)
    {
        $c = self::conf();
        if (!preg_match('/^[a-f0-9]{64}$/', (string) $c['secret'])) {
            return new WP_Error('wpbk_no_secret', '目标站还没生成接收密钥', ['status' => 403]);
        }
        $given = (string) $req->get_header('x-wpbk-key');
        if ($given === '') {
            $given = (string) $req->get_param('key');
        }
        $given = preg_replace('/[^a-f0-9]/i', '', $given);
        if ($given === '' || !hash_equals($c['secret'], strtolower($given))) {
            self::hit_limit();
            return new WP_Error('wpbk_bad_key', '密钥不对', ['status' => 401]);
        }
        self::unhit_limit();
        return true;
    }

    private static function limit_key()
    {
        $ip = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '0';
        return 'wpbk_pk_' . md5($ip);
    }

    private static function hit_limit()
    {
        $k = self::limit_key();
        $n = (int) get_transient($k);
        set_transient($k, $n + 1, 300);
        if ($n + 1 > 10) {
            WPBK_Util::log('线上克隆：密钥错误次数过多，已临时拒绝（' . ($_SERVER['REMOTE_ADDR'] ?? '?') . '）');
        }
    }

    private static function unhit_limit()
    {
        delete_transient(self::limit_key());
    }

    private static function too_many()
    {
        return (int) get_transient(self::limit_key()) > 10;
    }

    private static function recv_root()
    {
        return WPBK_Util::ensure_backup_dir() . '/.peer';
    }

    private static function recv_dir($id)
    {
        $id = preg_replace('/[^a-f0-9]/', '', (string) $id);
        if (!preg_match('/^[a-f0-9]{32}$/', $id)) {
            return '';
        }
        return self::recv_root() . '/' . $id;
    }

    private static function read_meta($dir)
    {
        $f = $dir . '/meta.json';
        if (!is_file($f)) {
            return null;
        }
        $m = json_decode((string) @file_get_contents($f), true);
        return is_array($m) ? $m : null;
    }

    /** 拿 WP_Filesystem（落盘走官方 API，不用裸 file_put_contents） */
    private static function fs()
    {
        static $ready = false;
        if (!$ready) {
            $f = ABSPATH . 'wp-admin/includes/file.php';
            if (is_file($f)) {
                require_once $f;
            }
            if (function_exists('WP_Filesystem')) {
                WP_Filesystem();
            }
            $ready = true;
        }
        return isset($GLOBALS['wp_filesystem']) && is_object($GLOBALS['wp_filesystem']) ? $GLOBALS['wp_filesystem'] : null;
    }

    private static function write_meta($dir, array $m)
    {
        $fs = self::fs();
        if (!$fs) {
            return false;
        }
        return (bool) $fs->put_contents($dir . '/meta.json', wp_json_encode($m), defined('FS_CHMOD_FILE') ? FS_CHMOD_FILE : 0644);
    }

    public static function r_ping($req)
    {
        $c = self::conf();
        $free = @disk_free_space(WPBK_Util::ensure_backup_dir());
        global $wpdb;
        $posts = 0;
        if (is_object($wpdb) && method_exists($wpdb, 'get_var')) {
            $posts = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status='publish' AND post_type IN ('post','page')");
        }
        // 目标站 post_max_size 决定单块多大：hex 是原文的 2 倍，再留一半余量
        $pm = self::to_bytes((string) ini_get('post_max_size'));
        $block = self::BLOCK;
        if ($pm > 0) {
            $block = min($block, (int) ($pm / 2.4));
        }
        if ($block < self::MIN_BLOCK) {
            $block = self::MIN_BLOCK;
        }
        return [
            'ok' => true,
            'version' => WPBK_VERSION,
            'site' => home_url(),
            'name' => wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES),
            'wp' => get_bloginfo('version'),
            'php' => PHP_VERSION,
            'published' => $posts,
            'free' => (int) $free,
            'free_human' => WPBK_Util::bytes((int) $free),
            'block' => $block,
            'restore' => !empty($c['restore']),
            'max_bytes' => (int) $c['max_bytes'],
        ];
    }

    public static function r_init($req)
    {
        if (self::too_many()) {
            return new WP_Error('wpbk_flood', '请求过于频繁，稍后再试', ['status' => 429]);
        }
        $name = sanitize_file_name((string) $req->get_param('name'));
        if (!preg_match('/\.zip$/i', $name)) {
            $name .= '.zip';
        }
        $size = (int) $req->get_param('size');
        $sha = strtolower((string) $req->get_param('sha'));
        if ($size <= 0 || !preg_match('/^[a-f0-9]{64}$/', $sha)) {
            return new WP_Error('wpbk_bad_init', '包信息不完整', ['status' => 400]);
        }
        $c = self::conf();
        if ($size > (int) $c['max_bytes']) {
            return new WP_Error('wpbk_too_big', '包超过目标站允许的上限 ' . WPBK_Util::bytes((int) $c['max_bytes']), ['status' => 413]);
        }
        $free = (int) @disk_free_space(WPBK_Util::ensure_backup_dir());
        if ($free > 0 && $free < $size * 1.3 + 64 * 1048576) {
            return new WP_Error('wpbk_no_space', '目标站空间不足：剩 ' . WPBK_Util::bytes($free) . '，需要约 ' . WPBK_Util::bytes((int) ($size * 1.3)), ['status' => 507]);
        }
        $id = bin2hex(random_bytes(16));
        $dir = self::recv_dir($id);
        if (!wp_mkdir_p($dir)) {
            return new WP_Error('wpbk_mkdir', '无法创建接收目录，检查 wp-content/uploads 是否可写', ['status' => 500]);
        }
        $meta = [
            'id' => $id, 'name' => $name, 'size' => $size, 'sha' => $sha,
            'from' => esc_url_raw((string) $req->get_param('from')),
            'block' => (int) $req->get_param('block') ?: self::BLOCK,
            'blocks' => (int) ceil($size / max(1, (int) $req->get_param('block'))),
            'created' => time(),
        ];
        if (!self::write_meta($dir, $meta)) {
            return new WP_Error('wpbk_meta', '写入接收信息失败', ['status' => 500]);
        }
        WPBK_Util::log('线上克隆：开始接收 ' . $name . '（' . WPBK_Util::bytes($size) . '，来自 ' . $meta['from'] . '）');
        return ['ok' => true, 'id' => $id, 'blocks' => $meta['blocks']];
    }

    public static function r_chunk($req)
    {
        if (self::too_many()) {
            return new WP_Error('wpbk_flood', '请求过于频繁，稍后再试', ['status' => 429]);
        }
        $dir = self::recv_dir((string) $req->get_param('id'));
        $meta = $dir ? self::read_meta($dir) : null;
        if (!$meta) {
            return new WP_Error('wpbk_no_sess', '接收会话不存在或已过期', ['status' => 404]);
        }
        $seq = (int) $req->get_param('seq');
        $enc = (string) $req->get_param('enc');
        $data = (string) $req->get_param('data');
        if ($seq < 0 || $seq >= (int) $meta['blocks']) {
            return new WP_Error('wpbk_bad_chunk', '分块序号越界', ['status' => 400]);
        }
        // 新协议发 base64url（体积只涨 33%，hex 要翻一倍）；旧版源站发的仍是 hex，继续认
        if ($enc === 'b64') {
            $bin = base64_decode(strtr($data, '-_', '+/'), true);
            if ($bin === false) {
                return new WP_Error('wpbk_bad_chunk', '分块数据无效（base64 解码失败）', ['status' => 400]);
            }
        } else {
            if (!preg_match('/^[0-9a-fA-F]*$/', $data) || strlen($data) % 2) {
                return new WP_Error('wpbk_bad_chunk', '分块数据无效', ['status' => 400]);
            }
            $bin = pack('H*', $data);
        }
        // 长度必须与 init 时报的 size/block 完全对上。短了就是请求在中途被 truncate，
        // 旧版会照样落盘、照样回 HTTP 200，最后才用整包 sha 报错——问题被拖到最末端。
        $want = self::chunk_len((int) $meta['size'], (int) $meta['block'], (int) $meta['blocks'], $seq);
        if ($want > 0 && strlen($bin) !== $want) {
            return new WP_Error('wpbk_chunk_len',
                '第 ' . $seq . ' 块长度不对（应为 ' . $want . ' 字节，实收 ' . strlen($bin) . '），多半是主机/WAF 截断了请求',
                ['status' => 400]);
        }
        $fs = self::fs();
        if (!$fs || !$fs->put_contents(sprintf('%s/chunk-%06d.bin', $dir, $seq), $bin, defined('FS_CHMOD_FILE') ? FS_CHMOD_FILE : 0644)) {
            return new WP_Error('wpbk_write', '分块写入失败，检查磁盘空间/权限', ['status' => 500]);
        }
        if ($seq === 0 || $seq % 50 === 0) {
            WPBK_Util::log('线上克隆：已收 ' . $seq . '/' . (int) $meta['blocks'] . ' 块');
        }
        // 回一个 crc：源站逐块比对，坏块当场重传，不用等整包 sha 才发现
        return ['ok' => true, 'seq' => $seq, 'got' => strlen($bin), 'crc' => hash('crc32b', $bin)];
    }

    /** base64url：URL / 表单安全，体积只比原文大 33%（hex 要翻一倍） */
    private static function b64($bin)
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    /** 某一块应有的字节数（末块是余数），用于拒收被截断的分块 */
    private static function chunk_len($size, $block, $blocks, $seq)
    {
        if ($blocks <= 0 || $block <= 0 || $seq < 0 || $seq >= $blocks) {
            return 0;
        }
        if ($seq === $blocks - 1) {
            return max(0, $size - ($blocks - 1) * $block);
        }
        return $block;
    }

    public static function r_done($req)
    {
        $dir = self::recv_dir((string) $req->get_param('id'));
        $meta = $dir ? self::read_meta($dir) : null;
        if (!$meta) {
            return new WP_Error('wpbk_no_sess', '接收会话不存在或已过期', ['status' => 404]);
        }
        @set_time_limit(300);
        $blocks = (int) $meta['blocks'];
        $missing = [];
        for ($i = 0; $i < $blocks; $i++) {
            if (!is_file(sprintf('%s/chunk-%06d.bin', $dir, $i))) {
                $missing[] = $i;
                if (count($missing) >= 20) {
                    break;
                }
            }
        }
        if ($missing) {
            return new WP_Error('wpbk_gap', '缺 ' . count($missing) . ' 个分块（首个 #' . $missing[0] . '），请重推', ['status' => 409]);
        }

        $dest = WPBK_Util::ensure_backup_dir() . '/' . $meta['name'];
        if (is_file($dest)) {
            $dest = WPBK_Util::ensure_backup_dir() . '/' . preg_replace('/\.zip$/i', '', $meta['name'])
                . '-' . gmdate('Ymd-His') . '.zip';
        }
        $out = @fopen($dest, 'wb');
        if (!$out) {
            return new WP_Error('wpbk_merge', '无法写入目标文件', ['status' => 500]);
        }
        $written = 0;
        for ($i = 0; $i < $blocks; $i++) {
            $f = sprintf('%s/chunk-%06d.bin', $dir, $i);
            $fh = @fopen($f, 'rb');
            if (!$fh) {
                fclose($out);
                @unlink($dest);
                return new WP_Error('wpbk_merge', '读取分块失败 #' . $i, ['status' => 500]);
            }
            $written += (int) stream_copy_to_stream($fh, $out);
            fclose($fh);
        }
        fclose($out);

        $sha = hash_file('sha256', $dest);
        $want_size = (int) $meta['size'];
        $sha_ok = hash_equals(strtolower((string) $meta['sha']), (string) $sha);
        if (!$sha_ok || $written !== $want_size) {
            @unlink($dest);
            foreach ((glob($dir . '/chunk-*.bin') ?: []) as $f) {
                @unlink($f);
            }
            self::write_meta($dir, array_merge($meta, ['created' => time()]));
            // 别只说「sha 不一致」：把差多少字节、哪一段对上不上说清楚，否则下次还是瞎猜
            $diff = $want_size - $written;
            $msg = '整包校验失败：应为 ' . $want_size . ' 字节 / sha ' . substr((string) $meta['sha'], 0, 12)
                . '，实收 ' . $written . ' 字节 / sha ' . substr((string) $sha, 0, 12)
                . ($diff !== 0 ? '（差 ' . $diff . ' 字节）' : '（字节数一致但内容不同）')
                . '。已删除坏包，请重推';
            WPBK_Util::log('线上克隆：' . $msg);
            return new WP_Error('wpbk_sha', $msg, ['status' => 422]);
        }

        // 清掉分块目录
        foreach ((glob($dir . '/chunk-*.bin') ?: []) as $f) {
            @unlink($f);
        }
        @unlink($dir . '/meta.json');
        @rmdir($dir);

        WPBK_Util::log('线上克隆：接收完成 ' . basename($dest) . '（' . WPBK_Util::bytes($written) . '，sha256 一致）');

        $restored = false;
        $restore_error = '';
        $c = self::conf();
        if (!empty($c['restore'])) {
            // 目标站自己说了算：勾了「收到包后自动恢复」才动手
            $r = WPBK_Restore::start($dest, ['files' => 1, 'db' => 1, 'config' => 1]);
            if (is_wp_error($r)) {
                $restore_error = $r->get_error_message();
                WPBK_Util::log('线上克隆：自动恢复没起来（' . $restore_error . '），包已保存，可手动点恢复');
            } else {
                $restored = true;
            }
        }
        return [
            'ok' => true, 'file' => basename($dest), 'size' => $written, 'sha' => $sha,
            'restored' => $restored, 'restore_error' => $restore_error,
        ];
    }

    public static function r_abort($req)
    {
        $dir = self::recv_dir((string) $req->get_param('id'));
        if (!$dir || !is_dir($dir)) {
            return ['ok' => true];
        }
        foreach ((glob($dir . '/chunk-*.bin') ?: []) as $f) {
            @unlink($f);
        }
        @unlink($dir . '/meta.json');
        @rmdir($dir);
        return ['ok' => true];
    }

    // ---------------- 接收历史（面板用） ----------------

    public static function recv_history($limit = 5)
    {
        $root = self::recv_root();
        if (!is_dir($root)) {
            return [];
        }
        $out = [];
        foreach ((array) scandir($root) as $d) {
            if ($d === '.' || $d === '..' || !preg_match('/^[a-f0-9]{32}$/', $d)) {
                continue;
            }
            $m = self::read_meta($root . '/' . $d);
            if (!$m) {
                continue;
            }
            $got = count((glob($root . '/' . $d . '/chunk-*.bin') ?: []));
            $m['got'] = $got;
            $m['percent'] = ($m['blocks'] ?? 0) > 0 ? min(100, round($got / $m['blocks'] * 100)) : 0;
            $out[] = $m;
        }
        usort($out, function ($a, $b) {
            return ($b['created'] ?? 0) <=> ($a['created'] ?? 0);
        });
        return array_slice($out, 0, $limit);
    }

    // ---------------- 源站：推送 ----------------

    public static function push_job()
    {
        $j = get_option(self::OPT_PUSH, null);
        return is_array($j) && !empty($j['id']) ? $j : null;
    }

    private static function save_job(array $j)
    {
        $j['hb'] = time();
        update_option(self::OPT_PUSH, $j, false);
    }

    /** 目标站 REST 基址：固定链接是 plain 时 /wp-json/ 不通，退回 ?rest_route= */
    public static function endpoint($base, $route, $style = null)
    {
        $base = untrailingslashit($base);
        if ($style === 'query') {
            return $base . '/?rest_route=/' . self::NS . $route;
        }
        return $base . '/wp-json/' . self::NS . $route;
    }

    public static function ping($base, $secret)
    {
        $base = untrailingslashit(trim((string) $base));
        if (!preg_match('#^https?://#i', $base)) {
            return ['error' => '地址要以 http:// 或 https:// 开头'];
        }
        $tried = [];
        foreach (['pretty', 'query'] as $style) {
            $r = wp_remote_post(self::endpoint($base, '/ping', $style), [
                'timeout' => 20,
                'headers' => ['X-WPBK-Key' => $secret, 'Accept' => 'application/json'],
                'body' => ['key' => $secret, 'probe' => 1],
            ]);
            if (is_wp_error($r)) {
                $tried[] = $style . '：' . $r->get_error_message();
                continue;
            }
            $code = (int) wp_remote_retrieve_response_code($r);
            $body = json_decode((string) wp_remote_retrieve_body($r), true);
            if ($code === 200 && is_array($body) && !empty($body['ok'])) {
                $body['style'] = $style;
                return $body;
            }
            $msg = is_array($body) && !empty($body['message']) ? $body['message'] : ('HTTP ' . $code);
            $tried[] = $style . '：' . $msg;
        }
        return ['error' => '连不上目标站：' . implode('；', $tried)];
    }

    /**
     * 开始推送：校验包、算 sha256、先在目标站 init。
     * $file 只认 wpbk-backups 下的 zip。
     */
    public static function push_start($base, $secret, $file, $label = '')
    {
        $base = untrailingslashit(trim((string) $base));
        $path = self::safe_zip($file);
        if (!$path) {
            return ['error' => '找不到这个备份包'];
        }
        if (!preg_match('/^[a-f0-9]{64}$/', (string) $secret)) {
            return ['error' => '接收密钥格式不对（应为 64 位十六进制）'];
        }
        $info = self::ping($base, $secret);
        if (!empty($info['error'])) {
            return $info;
        }
        $size = (int) filesize($path);
        // 目标站会按自己的 post_max_size 报一个 block，但绝不能超过本插件的上限：
        // 块越大越容易在 WAF 边界被截断，宁可多发几次请求
        $block = (int) ($info['block'] ?? self::BLOCK);
        $block = max(self::MIN_BLOCK, min(self::BLOCK, $block > 0 ? $block : self::BLOCK));
        if ($size > (int) ($info['max_bytes'] ?? 0) && !empty($info['max_bytes'])) {
            return ['error' => '包比目标站允许的上限大（' . WPBK_Util::bytes((int) $info['max_bytes']) . '）'];
        }
        @set_time_limit(300);
        $sha = hash_file('sha256', $path);
        $name = basename($path);

        $r = wp_remote_post(self::endpoint($base, '/push/init', $info['style']), [
            'timeout' => 40,
            'headers' => ['X-WPBK-Key' => $secret, 'Accept' => 'application/json'],
            'body' => [
                'key' => $secret, 'name' => $name, 'size' => $size, 'sha' => $sha,
                'block' => $block, 'from' => home_url(),
            ],
        ]);
        if (is_wp_error($r)) {
            return ['error' => '目标站建会话失败：' . $r->get_error_message()];
        }
        $body = json_decode((string) wp_remote_retrieve_body($r), true);
        if ((int) wp_remote_retrieve_response_code($r) !== 200 || empty($body['id'])) {
            return ['error' => '目标站拒绝接收：' . (is_array($body) && !empty($body['message']) ? $body['message'] : 'HTTP ' . wp_remote_retrieve_response_code($r))];
        }

        $job = [
            'id' => $body['id'],
            'base' => $base,
            'style' => $info['style'],
            'secret' => self::seal($secret),
            'file' => $name,
            'path' => $path,
            'size' => $size,
            'sha' => $sha,
            'block' => $block,
            'blocks' => (int) $body['blocks'],
            'seq' => 0,
            'sent' => 0,
            'retry' => 0,
            'phase' => 'push',
            'error' => '',
            'label' => (string) $label,
            'started' => time(),
            'log' => ['开始推送 ' . $name . '（' . WPBK_Util::bytes($size) . '，' . (int) $body['blocks'] . ' 块 × ' . WPBK_Util::bytes($block) . '）'],
        ];
        self::save_job($job);
        WPBK_Util::log('线上克隆：推送 ' . $name . ' → ' . $base);
        return ['ok' => true, 'job' => self::public_job($job)];
    }

    public static function push_step($budget = 8.0)
    {
        $job = self::push_job();
        if (!$job) {
            return ['error' => '没有进行中的推送'];
        }
        if ($job['phase'] !== 'push') {
            return self::public_job($job);
        }
        $secret = self::unseal((string) $job['secret']);
        $fh = @fopen($job['path'], 'rb');
        if (!$fh) {
            return self::push_fail($job, '本地包不见了：' . $job['file']);
        }
        $start = microtime(true);
        while ($job['seq'] < $job['blocks']) {
            if (microtime(true) - $start > $budget) {
                break;
            }
            // 并发推（curl_multi）：单块往返里握手占了大部分时间，
            // 串行实测只有 250KB/s；6 路并发在 Hostinger 上能跑满，再高容易被 WAF 限流。
            $batch = self::push_batch($job, $secret, self::BATCH);
            if (is_array($batch) && $batch) {
                $before = (int) $job['seq'];
                while (isset($batch[$job['seq']])) {
                    $job['sent'] += (int) $batch[$job['seq']];
                    $job['seq']++;
                }
                if ((int) $job['seq'] === $before) {
                    // 下一块始终没通过（crc 不符 / 被主机拦截）：计数重试，否则会原地死循环
                    $job['retry'] = (int) $job['retry'] + 1;
                    if ($job['retry'] > self::MAX_RETRY) {
                        fclose($fh);
                        return self::push_fail($job, '第 ' . $job['seq'] . ' 块连续 ' . self::MAX_RETRY
                            . ' 次校验不通过，请检查目标站 WAF / post_max_size 设置');
                    }
                    self::save_job($job);
                    continue;
                }
                $job['retry'] = 0;
                if ($job['seq'] % 25 < 3) {
                    $job['log'][] = '已推 ' . $job['seq'] . '/' . $job['blocks'] . ' 块（' . WPBK_Util::bytes($job['sent']) . '）';
                    $job['log'] = array_slice($job['log'], -8);
                }
                self::save_job($job);
                continue;
            }
            fseek($fh, $job['seq'] * $job['block']);
            $bin = fread($fh, $job['block']);
            if ($bin === false || $bin === '') {
                fclose($fh);
                return self::push_fail($job, '读取第 ' . $job['seq'] . ' 块失败');
            }
            $crc = hash('crc32b', $bin);
            $r = wp_remote_post(self::endpoint($job['base'], '/push/chunk', $job['style']), [
                'timeout' => 60,
                'headers' => ['X-WPBK-Key' => $secret, 'Accept' => 'application/json'],
                'body' => ['key' => $secret, 'id' => $job['id'], 'seq' => $job['seq'],
                    'enc' => 'b64', 'data' => self::b64($bin)],
            ]);
            $code = is_wp_error($r) ? 0 : (int) wp_remote_retrieve_response_code($r);
            $body = is_wp_error($r) ? null : json_decode((string) wp_remote_retrieve_body($r), true);
            $ok = $code === 200 && is_array($body) && !empty($body['ok']);
            $why = '';
            if (!$ok) {
                $why = is_wp_error($r) ? $r->get_error_message()
                    : (!is_array($body) ? ('HTTP ' . $code . '，返回不是 JSON')
                        : (!empty($body['message']) ? (string) $body['message'] : ('HTTP ' . $code)));
            } elseif (isset($body['crc']) && (string) $body['crc'] !== $crc) {
                // 旧版目标站不返回 crc：没这个字段就按老规矩只认写入成功，避免和新旧混搭打架
                // 目标站写进去的字节和我们发的不是一份：内容被截断/改写了，重传这一块
                $ok = false;
                $why = '第 ' . $job['seq'] . ' 块内容校验不符（crc 不一致），已重传';
            }
            if (!$ok) {
                $job['retry'] = (int) $job['retry'] + 1;
                if ($job['retry'] > self::MAX_RETRY) {
                    fclose($fh);
                    return self::push_fail($job, '第 ' . $job['seq'] . ' 块连续失败：' . $why);
                }
                self::save_job($job);
                break;   // 下一轮重试同一块，进度不丢
            }
            $job['retry'] = 0;
            $job['seq']++;
            $job['sent'] += strlen($bin);
            if ($job['seq'] % 25 === 0) {
                $job['log'][] = '已推 ' . $job['seq'] . '/' . $job['blocks'] . ' 块（' . WPBK_Util::bytes($job['sent']) . '）';
                $job['log'] = array_slice($job['log'], -8);
            }
            self::save_job($job);
        }
        fclose($fh);

        if ($job['seq'] >= $job['blocks']) {
            $job['phase'] = 'done_remote';
            $r = wp_remote_post(self::endpoint($job['base'], '/push/done', $job['style']), [
                'timeout' => 600,
                'headers' => ['X-WPBK-Key' => $secret, 'Accept' => 'application/json'],
                'body' => ['key' => $secret, 'id' => $job['id'], 'sha' => $job['sha']],
            ]);
            $body = is_wp_error($r) ? null : json_decode((string) wp_remote_retrieve_body($r), true);
            if (is_wp_error($r) || (int) wp_remote_retrieve_response_code($r) !== 200 || empty($body['ok'])) {
                $why = is_wp_error($r) ? $r->get_error_message()
                    : (is_array($body) && !empty($body['message']) ? $body['message'] : ('HTTP ' . wp_remote_retrieve_response_code($r)));
                return self::push_fail($job, '收尾失败：' . $why);
            }
            $job['phase'] = 'done';
            $job['remote_file'] = (string) $body['file'];
            $job['restored'] = !empty($body['restored']);
            $job['log'][] = '已完成：目标站收到 ' . $body['file'] . '（sha256 一致）'
                . (!empty($body['restored']) ? '，已自动恢复' : '');
            self::save_job($job);
            WPBK_Util::log('线上克隆：' . $job['file'] . ' 已送达 ' . $job['base']);
        }
        return self::public_job($job);
    }

    /**
     * 并发推一批分块。返回 [seq => 字节数]（只含 HTTP 200 的块）；不可用时返回 null 退回串行。
     * 目标站按 seq 命名落盘，乱序到达也没关系；没被确认的块下次重推会覆盖，无害。
     */
    private static function push_batch(array $job, $secret, $limit = 3)
    {
        if (!function_exists('curl_multi_init') || (defined('WPBK_TEST_NO_CURL') && WPBK_TEST_NO_CURL)) {
            return null;
        }
        $url = self::endpoint($job['base'], '/push/chunk', $job['style']);
        $fh = @fopen($job['path'], 'rb');
        if (!$fh) {
            return null;
        }
        $mh = curl_multi_init();
        $hs = [];
        for ($i = 0; $i < $limit; $i++) {
            $seq = (int) $job['seq'] + $i;
            if ($seq >= (int) $job['blocks']) {
                break;
            }
            fseek($fh, $seq * (int) $job['block']);
            $bin = fread($fh, (int) $job['block']);
            if ($bin === false || $bin === '') {
                break;
            }
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => http_build_query([
                    'key' => $secret, 'id' => $job['id'], 'seq' => $seq,
                    'enc' => 'b64', 'data' => self::b64($bin),
                ]),
                CURLOPT_HTTPHEADER => [
                    'X-WPBK-Key: ' . $secret,
                    'Accept: application/json',
                    'Content-Type: application/x-www-form-urlencoded',
                ],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_TIMEOUT => 90,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
            ]);
            curl_multi_add_handle($mh, $ch);
            $hs[$seq] = [$ch, strlen($bin), hash('crc32b', $bin)];
        }
        fclose($fh);
        if (!$hs) {
            curl_multi_close($mh);
            return null;
        }
        do {
            $st = curl_multi_exec($mh, $running);
            if ($running) {
                curl_multi_select($mh, 1.0);
            }
        } while ($running && $st === CURLM_OK);
        $ok = [];
        foreach ($hs as $seq => $h) {
            $code = (int) curl_getinfo($h[0], CURLINFO_HTTP_CODE);
            $body = json_decode((string) curl_multi_getcontent($h[0]), true);
            // 只看 HTTP 200 不够：WAF 拦截页也是 200，块会「成功」但内容不对
            if ($code === 200 && is_array($body) && !empty($body['ok'])
                && (!isset($body['crc']) || (string) $body['crc'] === $h[2])) {
                $ok[$seq] = $h[1];
            }
            curl_multi_remove_handle($mh, $h[0]);
            curl_close($h[0]);
        }
        curl_multi_close($mh);
        return $ok;
    }

    private static function push_fail(array $job, $msg)
    {
        $job['phase'] = 'error';
        $job['error'] = $msg;
        $job['log'][] = '失败：' . $msg;
        self::save_job($job);
        WPBK_Util::log('线上克隆失败：' . $msg);
        return self::public_job($job);
    }

    public static function push_abort()
    {
        $job = self::push_job();
        if ($job) {
            // 顺手让目标站把半截分块清掉，不留垃圾
            $secret = self::unseal((string) $job['secret']);
            wp_remote_post(self::endpoint($job['base'], '/push/abort', $job['style']), [
                'timeout' => 20,
                'headers' => ['X-WPBK-Key' => $secret],
                'body' => ['key' => $secret, 'id' => $job['id']],
            ]);
        }
        delete_option(self::OPT_PUSH);
        return ['ok' => true];
    }

    private static function public_job(array $job)
    {
        $pct = $job['size'] > 0 ? min(100, round($job['sent'] / $job['size'] * 100)) : 0;
        $elapsed = max(1, time() - (int) $job['started']);
        return [
            'ok' => true,
            'id' => $job['id'],
            'phase' => $job['phase'],
            'error' => $job['error'],
            'file' => $job['file'],
            'base' => $job['base'],
            'seq' => (int) $job['seq'],
            'blocks' => (int) $job['blocks'],
            'sent' => (int) $job['sent'],
            'sent_human' => WPBK_Util::bytes((int) $job['sent']),
            'size' => (int) $job['size'],
            'size_human' => WPBK_Util::bytes((int) $job['size']),
            'percent' => $pct,
            'speed' => WPBK_Util::bytes((int) ($job['sent'] / $elapsed)) . '/s',
            'remote_file' => $job['remote_file'] ?? '',
            'restored' => !empty($job['restored']),
            'log' => $job['log'],
        ];
    }

    /** 只允许推 wpbk-backups 里真实存在的 zip，防路径穿越 */
    public static function safe_zip($file)
    {
        $file = basename((string) $file);
        if (!preg_match('/\.zip$/i', $file)) {
            return '';
        }
        $path = WPBK_Util::ensure_backup_dir() . '/' . $file;
        return is_file($path) ? $path : '';
    }

    // ---------------- 密钥存储（源站持久化，避免明文躺在 options 里） ----------------

    private static function seal($plain)
    {
        $plain = (string) $plain;
        $key = hash('sha256', wp_salt('auth'), true);
        if (function_exists('openssl_encrypt')) {
            $iv = random_bytes(12);
            $tag = '';
            $ct = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
            if ($ct !== false) {
                return 'g1:' . bin2hex($iv . $tag . $ct);
            }
        }
        // 兜底：按位异或（安全强度弱于 AES，但绝不落明文）
        $out = '';
        for ($i = 0, $n = strlen($plain); $i < $n; $i++) {
            $out .= chr(ord($plain[$i]) ^ ord($key[$i % 32]));
        }
        return 'x1:' . bin2hex($out);
    }

    private static function unseal($sealed)
    {
        $sealed = (string) $sealed;
        $key = hash('sha256', wp_salt('auth'), true);
        if (strpos($sealed, 'g1:') === 0) {
            $raw = (string) pack('H*', substr($sealed, 3));
            if (strlen($raw) < 29) {
                return '';
            }
            $iv = substr($raw, 0, 12);
            $tag = substr($raw, 12, 16);
            $ct = substr($raw, 28);
            $pt = openssl_decrypt($ct, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
            return $pt === false ? '' : $pt;
        }
        if (strpos($sealed, 'x1:') === 0) {
            $raw = (string) pack('H*', substr($sealed, 3));
            $out = '';
            for ($i = 0, $n = strlen($raw); $i < $n; $i++) {
                $out .= chr(ord($raw[$i]) ^ ord($key[$i % 32]));
            }
            return $out;
        }
        // 兼容：万一存的是明文十六进制
        return preg_match('/^[a-f0-9]{64}$/', $sealed) ? $sealed : '';
    }

    private static function to_bytes($v)
    {
        $v = trim((string) $v);
        if ($v === '' || $v === '-1') {
            return 0;
        }
        $n = (int) $v;
        switch (strtolower(substr($v, -1))) {
            case 'g':
                $n *= 1024;
            // no break
            case 'm':
                $n *= 1024;
            // no break
            case 'k':
                $n *= 1024;
        }
        return $n;
    }
}
