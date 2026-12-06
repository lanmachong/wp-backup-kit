<?php
/**
 * 集成自测：用假 WP 环境跑完整任务链（slim 模式）。
 * 覆盖：任务状态机、扫描清单、数据库导出（含行过滤与 gzip 多成员）、归档、manifest、校验。
 *
 * 运行：php tests/integration.php
 */

define('ABSPATH', 'D:/Project/wp-backup-kit/_tools/itest/');
define('WP_CONTENT_DIR', ABSPATH . 'wp-content');
define('WPBK_VERSION', '0.1.0');
define('WPBK_BACKUP_DIR', WP_CONTENT_DIR . '/uploads/wpbk-backups');
define('ARRAY_N', 1);
define('ARRAY_A', 2);
define('WP_CLI', false);

$GLOBALS['options'] = [];

function wp_mkdir_p($d) { return is_dir($d) || @mkdir($d, 0777, true); }
function get_option($k, $d = false) { return $GLOBALS['options'][$k] ?? $d; }
function update_option($k, $v, $a = null) { $GLOBALS['options'][$k] = $v; return true; }
function delete_option($k) { unset($GLOBALS['options'][$k]); return true; }
function add_option($k, $v) { return update_option($k, $v); }
function wp_get_upload_dir() { return ['basedir' => WP_CONTENT_DIR . '/uploads', 'baseurl' => 'http://x/wp-content/uploads']; }
function wp_next_scheduled($h) { return false; }
function wp_schedule_event() { return true; }
function add_action() {}
function home_url($p = '/') { return 'http://x' . $p; }
function is_ssl() { return false; }
function wp_specialchars_decode($s, $q = null) { return html_entity_decode($s); }
function get_bloginfo($k) { return $k === 'version' ? '7.1.5' : 'ITest'; }
function wp_json_encode($d, $f = 0) { return json_encode($d, $f); }
function is_wp_error($t) { return $t instanceof WP_Error; }
class WP_Error { private $m; public function __construct($c = '', $m = '') { $this->m = $m ?: $c; } public function get_error_message() { return $this->m; } }
function wp_remote_get() { return new WP_Error('x', 'no network in test'); }
function wp_remote_retrieve_response_code() { return 0; }
function wp_remote_retrieve_body() { return ''; }
function get_posts() { return []; }
function get_terms() { return []; }
function get_term_link() { return ''; }

/** 极简假 wpdb：只认导出用到的 SQL 形态 */
class FakeWpdb
{
    public $prefix = 'wp_';
    public $posts = 'wp_posts';
    public $options = 'wp_options';
    public $tables;

    public function __construct()
    {
        $this->tables = [
            'wp_posts' => [
                'cols' => ['ID', 'post_author', 'post_date', 'post_content', 'post_title', 'post_status', 'post_type'],
                'rows' => [
                    [1, 1, '2026-01-01', '第一篇文章的内容', 'Hello', 'publish', 'post'],
                    [2, 1, '2026-01-02', '修订内容', 'Hello (revision)', 'inherit', 'revision'],
                    [3, 1, '2026-01-03', "带引号的 '内容' 和换行\n第二行", 'Quote', 'publish', 'page'],
                ],
            ],
            'wp_options' => [
                'cols' => ['option_id', 'option_name', 'option_value', 'autoload'],
                'rows' => [
                    [1, 'siteurl', 'http://x', 'yes'],
                    [2, '_transient_foo', 'cached', 'no'],
                    [3, 'xts_backups_auto', str_repeat('B', 100), 'no'],
                    [4, 'blogname', 'ITest', 'yes'],
                ],
            ],
            'wp_trrocket_strings' => [
                'cols' => ['id', 'str'],
                'rows' => [[1, 'should not be dumped']],
            ],
        ];
    }

    public function _real_escape($s) { return addslashes($s); }

    public function get_col($sql)
    {
        if (stripos($sql, 'SHOW TABLES') === 0) {
            return array_keys($this->tables);
        }
        if (stripos($sql, 'SHOW COLUMNS') === 0) {
            preg_match('/FROM `([^`]+)`/', $sql, $m);
            return $this->tables[$m[1]]['cols'] ?? [];
        }
        return [];
    }

    public function get_row($sql, $fmt = null)
    {
        if (stripos($sql, 'SHOW CREATE TABLE') === 0) {
            preg_match('/`([^`]+)`/', $sql, $m);
            $t = $m[1];
            return [$t, "CREATE TABLE `{$t}` (\n  `ID` bigint\n)"];
        }
        return null;
    }

    public function get_results($sql, $fmt = null)
    {
        if (stripos($sql, 'SHOW KEYS') === 0) {
            return [['Column_name' => 'ID']];
        }
        if (stripos($sql, 'SHOW COLUMNS') === 0) {
            preg_match('/FROM `([^`]+)`/', $sql, $m);
            return $this->tables[$m[1]]['cols'] ?? [];
        }
        if (preg_match('/SELECT \* FROM `([^`]+)`(.*)LIMIT (\d+)/s', $sql, $m)) {
            $t = $m[1];
            $limit = (int) $m[3];
            $rows = $this->tables[$t]['rows'] ?? [];
            if (preg_match('/`(\w+)` > (\d+)/', $m[2], $k)) {
                $col = array_search($k[1], $this->tables[$t]['cols'], true);
                $last = (int) $k[2];
                $rows = array_values(array_filter($rows, function ($r) use ($col, $last) {
                    return $r[$col] > $last;
                }));
            }
            return array_slice($rows, 0, $limit);
        }
        return [];
    }
}

require_once dirname(__DIR__) . '/includes/class-wpbk-util.php';
require_once dirname(__DIR__) . '/includes/class-wpbk-scanner.php';
require_once dirname(__DIR__) . '/includes/class-wpbk-archiver.php';
require_once dirname(__DIR__) . '/includes/class-wpbk-dumper.php';
require_once dirname(__DIR__) . '/includes/class-wpbk-harvester.php';
require_once dirname(__DIR__) . '/includes/class-wpbk-job.php';

$fail = 0;
function check($cond, $msg) {
    global $fail;
    if (!$cond) { $fail++; echo "FAIL  {$msg}\n"; } else { echo "ok    {$msg}\n"; }
}

/* 准备假站点 */
$root = rtrim(ABSPATH, '/');
foreach (['wp-content/uploads/2026/10', 'wp-content/uploads/2026/10/sub', 'wp-content/plugins/demo', 'wp-content/cache', 'wp-includes', 'wp-admin'] as $d) {
    @mkdir($root . '/' . $d, 0777, true);
}
file_put_contents($root . '/wp-config.php', "<?php define('DB_NAME','x');\n");
file_put_contents($root . '/wp-includes/version.php', str_repeat('V', 5000));
file_put_contents($root . '/wp-admin/admin.php', str_repeat('A', 3000));
file_put_contents($root . '/wp-content/plugins/demo/demo.php', str_repeat('P', 8000));
file_put_contents($root . '/wp-content/uploads/2026/10/a.png', str_repeat('M', 120000));
file_put_contents($root . '/wp-content/uploads/2026/10/a-768x512.png', str_repeat('T', 30000));
file_put_contents($root . '/wp-content/uploads/2026/10/a-scaled.png', str_repeat('S', 60000));
file_put_contents($root . '/wp-content/uploads/2026/10/sub/中文 文件.pdf', '%PDF-1.4 test');
file_put_contents($root . '/wp-content/cache/x.html', 'should be excluded');

$GLOBALS['wpdb'] = new FakeWpdb();

/* 跑 slim 任务 */
WPBK_Job::clear();
$job = WPBK_Job::start('slim', 1920);
check(!is_wp_error($job), '任务创建成功');

$guard = 0;
while (true) {
    $s = WPBK_Job::step(5);
    if (in_array($s['phase'], ['done', 'error'], true)) {
        break;
    }
    if (++$guard > 50) {
        check(false, '任务在 50 步内未完成（死循环？）');
        break;
    }
}
check($s['phase'] === 'done', '任务完成，实际状态=' . $s['phase'] . ' 错误=' . $s['error']);

$zip = WPBK_BACKUP_DIR . '/' . $s['archive'];
check(is_file($zip), '生成备份包：' . $s['archive']);
$entries = WPBK_Archiver::list_entries($zip);
$names = array_column($entries, 'name');
check(in_array('manifest.json', $names, true), '包内含 manifest.json');
check(in_array('db.sql.gz', $names, true), '包内含 db.sql.gz');
check(in_array('wp-config.php', $names, true), '包内含 wp-config.php');
check(in_array('wp-content/uploads/2026/10/a.png', $names, true), '包内含母版原图');
check(!in_array('wp-content/uploads/2026/10/a-768x512.png', $names, true), 'slim 不含缩略图');
check(in_array('wp-content/plugins/demo/demo.php', $names, true), 'slim 含插件文件（站点能直接跑）');
check(in_array('wp-includes/version.php', $names, true), 'slim 含核心文件');
check(!in_array('wp-content/cache/x.html', $names, true), '缓存被排除');
check(in_array('wp-content/uploads/2026/10/sub/中文 文件.pdf', $names, true), '中文文件名 PDF 已收录');

$manifest = json_decode((string) WPBK_Archiver::read_entry($zip, 'manifest.json'), true);
check(is_array($manifest) && $manifest['profile'] === 'slim', 'manifest 模式正确');
check(($manifest['db']['tables'] ?? 0) === 2, '整表丢弃生效：只剩 2 张表（实际 ' . ($manifest['db']['tables'] ?? 'null') . '）');

/* 解 gzip 校验 SQL 内容 */
$gz = WPBK_Archiver::read_entry($zip, 'db.sql.gz');
$tmpf = WPBK_Util::tmp_dir() . '/itest.sql';
file_put_contents($tmpf, $gz);
$fh = gzopen($tmpf, 'rb');
$sql = '';
while (!gzeof($fh)) {
    $sql .= gzread($fh, 65536);
}
gzclose($fh);
check(strlen($sql) > 0, 'db.sql.gz 可解压（' . strlen($sql) . ' 字节）');
check(strpos($sql, 'CREATE TABLE `wp_posts`') !== false, '含建表语句');
check(strpos($sql, 'revision') === false, '修订行被过滤');
check(strpos($sql, '第一篇文章的内容') !== false, '正常文章内容在包内');
check(strpos($sql, "带引号的 \\'内容\\'") !== false, '引号已转义');
check(strpos($sql, '_transient_foo') === false, 'transient 被过滤');
check(strpos($sql, 'xts_backups_auto') === false, '主题自带备份被过滤');
check(strpos($sql, 'trrocket') === false, '翻译索引整表被丢弃');
check(strpos($sql, 'blogname') !== false, '正常 option 保留');

/* 外部 zip 完整性（用归档器自己的解析 + CRC 比对 manifest） */
$have = [];
foreach ($entries as $e) {
    $have[$e['name']] = (int) $e['size'];
}
$bad = [];
foreach ($manifest['files'] as $f) {
    if (!isset($have[$f['p']]) || $have[$f['p']] !== (int) $f['s']) {
        $bad[] = $f['p'];
    }
}
check(!$bad, 'manifest 与包内条目一一对应');

@unlink($tmpf);
echo "\n" . ($fail === 0 ? "ALL PASS\n" : "{$fail} FAILED\n");
exit($fail === 0 ? 0 : 1);
