<?php
/**
 * 离线自测：不依赖 WordPress，用桩函数跑真代码。
 * 运行：php tests/harness.php
 */

define('ABSPATH', str_replace('\\', '/', __DIR__ . '/site') . '/');
define('WP_CONTENT_DIR', ABSPATH . 'wp-content');
define('WPBK_VERSION', '0.1.0');
define('WPBK_BACKUP_DIR', WP_CONTENT_DIR . '/uploads/wpbk-backups');
define('WP_CLI', false);

$GLOBALS['options'] = [];
$GLOBALS['remote'] = [];

function wp_mkdir_p($d) { return is_dir($d) || @mkdir($d, 0777, true); }
function get_option($k, $d = false) { return $GLOBALS['options'][$k] ?? $d; }
function update_option($k, $v, $a = null) { $GLOBALS['options'][$k] = $v; return true; }
function delete_option($k) { unset($GLOBALS['options'][$k]); return true; }
function add_option($k, $v) { return update_option($k, $v); }
function wp_get_upload_dir() { return ['basedir' => WP_CONTENT_DIR . '/uploads', 'baseurl' => 'http://x/wp-content/uploads']; }
function wp_next_scheduled($h) { return false; }
function wp_schedule_event($t, $r, $h) { return true; }
function add_action() {}
function register_activation_hook() {}
function home_url($p = '/') { return 'http://x' . $p; }
function is_ssl() { return false; }
function wp_specialchars_decode($s, $q = null) { return html_entity_decode($s); }
function get_bloginfo($k) { return 'TestSite'; }
function wp_json_encode($d, $f = 0) { return json_encode($d, $f); }
function is_wp_error($t) { return $t instanceof WP_Error; }
class WP_Error { private $m; public function __construct($c = '', $m = '') { $this->m = $m ?: $c; } public function get_error_message() { return $this->m; } }
function wp_remote_get($url, $args = []) {
    $url = preg_replace('#^http://x#', '', $url);
    if (isset($GLOBALS['remote'][$url])) {
        $body = $GLOBALS['remote'][$url];
        return ['body' => $body, 'response' => ['code' => 200]];
    }
    return new WP_Error('timeout', 'timed out');
}
function wp_remote_retrieve_response_code($r) { return $r['response']['code'] ?? 0; }
function wp_remote_retrieve_body($r) { return $r['body'] ?? ''; }
function get_posts($a = []) { return []; }
function get_terms($a = []) { return []; }
function get_term_link($t) { return 'http://x/cat'; }

require_once dirname(__DIR__) . '/includes/class-wpbk-util.php';
require_once dirname(__DIR__) . '/includes/class-wpbk-scanner.php';
require_once dirname(__DIR__) . '/includes/class-wpbk-archiver.php';
require_once dirname(__DIR__) . '/includes/class-wpbk-harvester.php';
require_once dirname(__DIR__) . '/includes/class-wpbk-restore.php';

$fail = 0;
function check($cond, $msg) {
    global $fail;
    if (!$cond) { $fail++; echo "FAIL  {$msg}\n"; } else { echo "ok    {$msg}\n"; }
}

// 每轮从干净的站开始，否则上一轮造的文件会让体积断言漂移
function rrmdir($d) {
    if (!is_dir($d)) { return; }
    foreach (scandir($d) as $f) {
        if ($f === '.' || $f === '..') { continue; }
        $p = $d . '/' . $f;
        is_dir($p) ? rrmdir($p) : @unlink($p);
    }
    @rmdir($d);
}
rrmdir(ABSPATH . 'wp-content/uploads');
rrmdir(ABSPATH . 'wp-content/wpvividbackups');
rrmdir(ABSPATH . 'wp-content/plugins');
rrmdir(ABSPATH . 'wp-admin');

/* ---------- 1. 分类规则 ---------- */
check(WPBK_Scanner::classify('wp-content/uploads/2026/10/a-150x150.png') === 'thumb', '缩略图识别');
check(WPBK_Scanner::classify('wp-content/uploads/2026/10/a-scaled.png') === 'scaled', 'scaled 识别');
check(WPBK_Scanner::classify('wp-content/uploads/2026/10/a.png') === 'media', '母版识别');
check(WPBK_Scanner::classify('wp-content/plugins/woocommerce/a.php') === 'plugins', '插件识别');
check(WPBK_Scanner::classify('wp-admin/index.php') === 'core', '核心识别');
check(WPBK_Scanner::classify('wp-config.php') === 'config', 'wp-config 识别');
check(WPBK_Scanner::classify('wp-content/uploads/2026/10/v.mp4') === 'video', '视频识别');
check(!WPBK_Scanner::wanted('wp-content/cache/a.html', 'slim'), '精简不打包缓存');
check(WPBK_Scanner::wanted('wp-content/cache/a.html', 'full'), '完整备份保留缓存');
check(!WPBK_Scanner::wanted('wp-content/uploads/wpbk-backups/x.zip', 'full'), '任何模式都不打包自己的备份');
check(WPBK_Scanner::wanted('wp-content/uploads/2026/10/a.png', 'slim'), '正常文件不排除');

/* ---------- 媒体回收站（Media Cleaner 私有目录） ---------- */
$trash = 'wp-content/.media-cleaner-private-abc123/2026/10/x.png';
check(WPBK_Scanner::is_trash($trash), '识别媒体回收站目录');
check(WPBK_Scanner::classify($trash) === WPBK_Scanner::T_TRASH, '回收站归为 trash 类型');
check(!WPBK_Scanner::wanted($trash, 'full'), '完整备份默认也不打包回收站');
check(!WPBK_Scanner::wanted($trash, 'slim'), '精简不打包回收站');
check(!WPBK_Scanner::wanted($trash, 'clone'), '克隆不打包回收站');
WPBK_Scanner::$include_trash = true;
check(WPBK_Scanner::wanted($trash, 'full'), '勾选后完整备份包含回收站');
WPBK_Scanner::$include_trash = false;
check(!WPBK_Scanner::is_trash('wp-content/uploads/2026/10/a.png'), '正常图片不算回收站');

/* ---------- 2. 扫描与估算 ---------- */
$site = ABSPATH;
@mkdir($site . 'wp-content/uploads/2026/10', 0777, true);
@mkdir($site . 'wp-content/plugins/demo', 0777, true);
@mkdir($site . 'wp-admin', 0777, true);
file_put_contents($site . 'wp-config.php', "<?php // config\n");
file_put_contents($site . 'wp-content/uploads/2026/10/a.png', str_repeat('A', 300000));
file_put_contents($site . 'wp-content/uploads/2026/10/a-150x150.png', str_repeat('B', 20000));
file_put_contents($site . 'wp-content/uploads/2026/10/a-scaled.png', str_repeat('C', 50000));
file_put_contents($site . 'wp-content/plugins/demo/demo.php', str_repeat('D', 40000));
file_put_contents($site . 'wp-admin/index.php', str_repeat('E', 10000));

$full = WPBK_Scanner::estimate('full');
$slim = WPBK_Scanner::estimate('slim');
check($full['bytes'] > $slim['bytes'], '完整备份应大于精简备份');
check(($slim['by_type']['thumb'] ?? null) === null, '精简模式不含缩略图');
check(isset($slim['by_type']['media']) && isset($slim['by_type']['config']), '精简模式含母版与配置');
check(isset($slim['by_type']['plugins']) && isset($slim['by_type']['core']), '精简模式保留插件与核心（站点能直接跑）');
check(isset($slim['by_type']['scaled']), '精简保留 -scaled（它是 WP 记录的主文件名）');
$files = [
    'wp-config.php' => 16,
    'wp-content/uploads/2026/10/a.png' => 300000,
    'wp-content/uploads/2026/10/a-150x150.png' => 20000,
    'wp-content/uploads/2026/10/a-scaled.png' => 50000,
    'wp-content/plugins/demo/demo.php' => 40000,
    'wp-admin/index.php' => 10000,
];
$expect = 0;
foreach (array_keys($files) as $f) {
    $expect += (int) filesize($site . $f);
}
check($full['bytes'] === $expect, '完整模式体积精确 = ' . $expect);

/* ---------- 2b. 别人的备份包：完整备份也不打，可勾选强制包含 ---------- */
$old = 'wp-content/wpvividbackups/backup_2026-12-01.zip';
check(WPBK_Scanner::is_backup($old), '识别 wpvivid 备份目录');
check(WPBK_Scanner::classify($old) === WPBK_Scanner::T_OLDBK, '旧备份包单独归类');
check(WPBK_Scanner::is_backup('wp-content/uploads/wpvividbackups/x.zip'), '识别 uploads 下的旧备份包');
check(!WPBK_Scanner::wanted($old, 'full'), '完整备份默认不打包别人的备份包');
check(!WPBK_Scanner::wanted($old, 'slim'), '精简默认不打包别人的备份包');
check(!WPBK_Scanner::is_backup('wp-content/plugins/backup-plugin/x.php'), '插件名含 backup 不被误伤');
check(!WPBK_Scanner::is_backup('wp-content/uploads/2026/10/backup-note.jpg'), '普通图片名含 backup 不被误伤');
check(!WPBK_Scanner::wanted('.private/key.txt', 'full'), '主机私有目录任何模式都不打');
check(!WPBK_Scanner::wanted('.git/config', 'full'), '.git 任何模式都不打');
check(!WPBK_Scanner::wanted('wp-content/plugins/demo/node_modules/x.js', 'full'), 'node_modules 不打');
check(WPBK_Scanner::wanted('.well-known/acme-challenge/token', 'full'), 'SSL 验证目录不属于系统垃圾');
WPBK_Scanner::$include_backups = true;
check(WPBK_Scanner::wanted($old, 'full'), '勾选「包含其他备份包」后完整备份带上');
WPBK_Scanner::$include_backups = false;

@mkdir($site . 'wp-content/wpvividbackups', 0777, true);
file_put_contents($site . $old, str_repeat('F', 120000));
$f2 = WPBK_Scanner::estimate('full');
$all = WPBK_Scanner::estimate('full');
check(($f2['dirs']['wp-content/wpvividbackups']['count'] ?? 0) === 0, '目录明细里旧备份包不进包');
check(($f2['dirs']['wp-content/wpvividbackups']['skip'] ?? 0) === 1, '但记下它被跳过（界面要说明原因）');
check(($f2['dirs']['wp-content/wpvividbackups']['kind'] ?? '') === 'oldbackup', '标注为「旧备份包」类型');
check(($f2['oldbackup']['count'] ?? 0) >= 1, '旧备份包体积单独统计');
check($f2['bytes'] === $expect, '旧备份包不影响完整备份体积');

/* ---------- 2c. 目录自选：白名单只做减法，必需目录锁死 ---------- */WPBK_Scanner::$picked = ['wp-content/uploads/2026'];
check(WPBK_Scanner::wanted('wp-content/uploads/2026/10/a.png', 'slim'), '自选包含 uploads/2026');
check(!WPBK_Scanner::wanted('wp-content/uploads/2021/09/b.png', 'slim'), '自选排除 uploads/2021');
check(WPBK_Scanner::wanted('wp-content/plugins/demo/demo.php', 'slim'), '插件属必需，不受自选影响');
check(WPBK_Scanner::wanted('wp-admin/index.php', 'slim'), '核心属必需，不受自选影响');
check(!WPBK_Scanner::wanted('wp-content/languages/zh_CN.mo', 'slim'), '未勾选的语言包不打');
$e3 = WPBK_Scanner::estimate('slim');
check(($e3['dirs']['wp-content/uploads/2026']['count'] ?? 0) === 2, '自选后只算 uploads/2026 的可打文件（精简不含缩略图）');
WPBK_Scanner::$picked = [];
check(WPBK_Scanner::wanted('wp-content/plugins/demo/demo.php', 'slim'), '仅必需时插件仍打');
check(!WPBK_Scanner::wanted('wp-content/uploads/2026/10/a.png', 'slim'), '仅必需时图片不打');
WPBK_Scanner::$picked = null;
check(WPBK_Scanner::wanted('wp-content/uploads/2026/10/a.png', 'slim'), '取消自选后恢复全站');

/* ---------- 3. 归档器：写包 -> 外部工具验包 ---------- */
$zip_path = WPBK_Util::tmp_dir() . '/test.zip';
@unlink($zip_path);
@unlink($zip_path . '.state');
@unlink($zip_path . '.entries');

$arch = (new WPBK_Archiver($zip_path))->open();
$arch->add_string('readme.txt', "hello wpbk\n");
$arch->add_file('wp-content/uploads/2026/10/a.png', $site . 'wp-content/uploads/2026/10/a.png');
$arch->add_file('中文名称/测试.txt', $site . 'wp-config.php');
// 文本类文件应被 deflate：造一个 8KB 重复内容的 php，包里必须明显小于原文件
$code = "<?php\n" . str_repeat("// 这是一行会被压缩的注释\n", 400);
file_put_contents($site . 'wp-content/plugins/demo/big.php', $code);
$before = filesize($zip_path . '.tmp') ?: 0;
$arch->add_file('wp-content/plugins/demo/big.php', $site . 'wp-content/plugins/demo/big.php');
$size1 = $arch->size();
$entries = $arch->entries();
check(count($entries) === 4, '写入 4 个条目');
$total = $arch->finish(['format' => 'wpbk-zip', 'files' => []]);
check($total > $size1, '中央目录追加后体积增大');
check(!file_exists($zip_path . '.state'), '收尾后清理断点文件');

$list = WPBK_Archiver::list_entries($zip_path);
check(count($list) === 5, '自解析中央目录：5 个条目（含 manifest）');
$names = array_column($list, 'name');
check(in_array('manifest.json', $names, true), '包含 manifest.json');
check(in_array('中文名称/测试.txt', $names, true), 'UTF-8 文件名保持完整');
$readme = json_decode((string) WPBK_Archiver::read_entry($zip_path, 'manifest.json'), true);
$back = (string) WPBK_Archiver::read_entry($zip_path, 'wp-content/plugins/demo/big.php');
check($back === $code, 'deflate 条目解压后内容一致');
check(is_array($readme) && $readme['format'] === 'wpbk-zip', '可读回 manifest');

/* ---------- 4. 断点续传：截断后能否回退到完整 entry ---------- */
$partial = WPBK_Util::tmp_dir() . '/resume.zip';
@unlink($partial); @unlink($partial . '.state'); @unlink($partial . '.entries');
$a1 = (new WPBK_Archiver($partial))->open();
$a1->add_string('one.txt', 'first');
$off = $a1->size();
// 模拟写到一半断电：追加垃圾字节
$fh = fopen($partial, 'ab'); fwrite($fh, 'GARBAGE'); fclose($fh);
// 重新打开应回退到 off，并继续追加
$a2 = (new WPBK_Archiver($partial))->open();
check($a2->size() === $off, '续传回退到最后一个完整条目');
$a2->add_string('two.txt', 'second');
$a2->finish(['format' => 'wpbk-zip']);
$names2 = array_column(WPBK_Archiver::list_entries($partial), 'name');
check(in_array('one.txt', $names2, true) && in_array('two.txt', $names2, true), '续传后两个条目都在');

/* ---------- 5. 采集解析：用真实页面 HTML 验正则 ---------- */
$html = file_get_contents(__DIR__ . '/fixtures/page.html');
$h = new WPBK_Harvester(1920);
$ref = new ReflectionMethod('WPBK_Harvester', 'parse_html');
$ref->setAccessible(true);
$refs = [];
$ref->invokeArgs($h, [$html, 'http://x/p/', &$refs]);
check(count($refs) > 0, '从真实页面采到引用：' . count($refs) . ' 条');
$keys = array_keys($refs);
check((bool) preg_grep('#^2026/#', $keys), '采集结果含 uploads 年/月路径');
$bad = array_filter($keys, function ($k) { return strpos($k, 'http') === 0 || strpos($k, '?') !== false; });
check(!$bad, '采集结果已去掉域名与查询串');

/* ---------- 6. 选图：每个附件留一张，且不超过 cap ---------- */
require_once __DIR__ . '/make_png.php';
$u = WP_CONTENT_DIR . '/uploads/2026/10';
mkpng($u . '/pic.png', 3000, 2000);
mkpng($u . '/pic-2560x1707.png', 2560, 1707);
mkpng($u . '/pic-1920x1280.png', 1920, 1280);
mkpng($u . '/pic-768x512.png', 768, 512);
mkpng($u . '/solo.png', 800, 600);

$h2 = new WPBK_Harvester(1920);
update_option(WPBK_Harvester::STATE_OPTION, [
    'urls' => [], 'idx' => 0, 'pages' => 0, 'done' => true,
    'refs' => ['2026/10/pic-768x512.png' => 1, '2026/10/pic-1920x1280.png' => 1, '2026/10/solo.png' => 1],
]);
$built = $h2->build_keep_set();
check(isset($built['keep']['wp-content/uploads/2026/10/pic-1920x1280.png']), '3000px 附件选中 1920 版本');
check(!isset($built['keep']['wp-content/uploads/2026/10/pic.png']), '3000px 母版未被塞进克隆包');
check(isset($built['keep']['wp-content/uploads/2026/10/solo.png']), '小于 cap 的图原样保留');
check($built['stats']['picked'] === 2, '两个附件各留一张');

/* ---------- 7. 克隆包估算：必须按清单算，不能退化成「只剩 wp-config」 ---------- */
mkpng($u . '/banner-pic.png', 900, 600); // 名字里含 pic，但不是同一个附件
$h3 = new WPBK_Harvester(1920);
$b3 = $h3->build_keep_set();
check(!isset($b3['keep']['wp-content/uploads/2026/10/banner-pic.png']), '同名前缀的无关图片不被并入同一附件');

$clone0 = WPBK_Scanner::estimate('clone', null);
check(($clone0['by_type']['media'] ?? null) === null, '空清单时克隆包一个 uploads 图片都不带');
check(isset($clone0['by_type']['plugins']), '空清单时克隆包仍带代码（不然恢复后跑不起来）');
$clone = WPBK_Scanner::estimate('clone', $b3['keep']);
check($clone['count'] === $clone0['count'] + count($b3['keep']), '清单里的图片全部计入克隆包');
check(isset($clone['by_type']['media']), '克隆包按清单带上图片');
check($clone['bytes'] > $clone0['bytes'], '有清单时体积大于空清单');

/* ---------- 8. 采集缓存：换限宽 / 换域名必须失效 ---------- */
$h3->cache($b3, ['pages' => 3, 'refs' => 3]);
$c1 = WPBK_Harvester::cached(1920);
check(is_array($c1) && count($c1['keep']) === count($b3['keep']), '采集结果可缓存并读回');
check(WPBK_Harvester::cached(1600) === null, '换限宽后缓存失效');
WPBK_Harvester::clear_cache();
check(WPBK_Harvester::cached(1920) === null, '清理后缓存为空');

/* ---------- 10. 恢复：流式解包必须与原文件逐字节一致 ---------- */
$rsrc = $u . '/restore-src.txt';
file_put_contents($rsrc, str_repeat("hello restore\n", 5000));
$rzip = WPBK_Util::tmp_dir() . '/t-extract.zip';
@unlink($rzip);
$rarch = (new WPBK_Archiver($rzip))->open();
$rarch->add_file('wp-content/uploads/2026/10/restore-src.txt', $rsrc);
$rarch->add_file('wp-content/uploads/2026/10/banner-pic.png', $u . '/banner-pic.png');
$rarch->finish(['format' => 'wpbk-zip', 'profile' => 'slim', 'files' => []]);
$rents = WPBK_Archiver::list_entries($rzip);
check(count($rents) === 3, 'zip 中央目录读到 3 个条目（含 manifest）');
$rmap = [];
foreach ($rents as $e) { $rmap[$e['name']] = $e; }
check(isset($rmap['wp-content/uploads/2026/10/restore-src.txt']['csize']), '中央目录带压缩后长度');
$rout = WPBK_Util::tmp_dir() . '/out-src.txt';
check(WPBK_Archiver::extract_to($rzip, $rmap['wp-content/uploads/2026/10/restore-src.txt'], $rout) !== false, 'deflate 条目流式解包');

check(md5_file($rout) === md5_file($rsrc), '解出的文本与原文件一致');
$rout2 = WPBK_Util::tmp_dir() . '/out-pic.png';
WPBK_Archiver::extract_to($rzip, $rmap['wp-content/uploads/2026/10/banner-pic.png'], $rout2);
check(md5_file($rout2) === md5_file($u . '/banner-pic.png'), 'STORE 条目解包一致');

/* ---------- 11. 恢复：SQL 切句 ---------- */
$buf = "\n-- -------\n-- Table: wp_options\n-- -------\nDROP TABLE IF EXISTS `wp_options`;\n"
    . "CREATE TABLE `wp_options` (\n  `option_id` bigint,\n  `v` text\n);\n"
    . "INSERT INTO `wp_options` VALUES\n(1,'a'),\n(2,'b');\nINSERT INTO `wp_options` VALUES (3,'半句";
$got = WPBK_Restore::take_statements($buf);
check(count($got) === 3, '切成 3 条完整语句');
check(strpos($got[0], '--') === false && strpos($got[0], 'DROP TABLE') === 0, '注释被剥掉，DROP 打头');
check(strpos($got[1], "\n") !== false && strpos($got[1], 'CREATE TABLE') === 0, '多行 CREATE 完整保留');
check(strpos($got[2], "(2,'b');") !== false, '多值 INSERT 切在真正结尾');
check(strpos($buf, "INSERT INTO `wp_options` VALUES (3") === 0, '未写完的半句留在缓冲区');
check(WPBK_Restore::clean_sql("-- only comment\n\n;") === '', '纯注释/空句返回空');

/* ---------- 9. 前端调用 index.php 不应报错 ---------- */
echo "\n" . ($fail === 0 ? "ALL PASS\n" : "{$fail} FAILED\n");
exit($fail === 0 ? 0 : 1);
