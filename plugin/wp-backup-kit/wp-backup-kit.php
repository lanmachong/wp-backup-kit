<?php
/**
 * Plugin Name: WP 备份工具箱
 * Plugin URI:  https://github.com/lanmachong/wp-backup-kit
 * Description: 让 WordPress 备份「更小、更快、不断链」。完整 / 精简 / 克隆三档体积共用一套流式引擎，目录自选，恢复可断点续跑且不必重新登录。<br>
 *              · <strong>三档体积</strong>：完整（原图 + 缩略图，灾备可编辑）｜精简（去缩略图、缓存、日志等可再生数据）｜克隆（只留前端引用的图并压缩，适合网站移植）。<br>
 *              · <strong>目录自选</strong>：扫描结果即备份范围，勾选才打包，实时预估体积，不为空目录背整包。<br>
 *              · <strong>一键恢复</strong>：分批执行、断点续跑；源站链接换占位符，恢复时按目标站做序列化安全的替换，换域名不断链。<br>
 *              · <strong>重置网站</strong>：输入 reset 把站点还原到初始状态，插件和主题（含未激活的）原样保留，可一键回滚。<br>
 *              · <strong>线上克隆</strong>：两端密钥配对，无需账号密码；按克隆模式边扫边推，不生成中间包，支持测试连接与中止。<br>
 *              面板支持一键更新。PHP 7.4+ / WordPress 6.0+。
 * Update URI:  https://github.com/lanmachong/wp-backup-kit
 * Version:     1.0.12
 * Author:      懒码虫
 * License:     GPL-2.0-or-later
 * Text Domain: wp-backup-kit
 * Requires PHP: 7.4
 * Requires at least: 6.0
 */

defined('ABSPATH') || exit;

define('WPBK_VERSION', '1.0.12');
define('WPBK_FILE', __FILE__);
define('WPBK_DIR', plugin_dir_path(__FILE__));
define('WPBK_URL', plugin_dir_url(__FILE__));
define('WPBK_BACKUP_DIR', WP_CONTENT_DIR . '/uploads/wpbk-backups');

require_once WPBK_DIR . 'includes/class-wpbk-util.php';
require_once WPBK_DIR . 'includes/class-wpbk-url.php';
require_once WPBK_DIR . 'includes/class-wpbk-webp.php';
require_once WPBK_DIR . 'includes/class-wpbk-scanner.php';
require_once WPBK_DIR . 'includes/class-wpbk-archiver.php';
require_once WPBK_DIR . 'includes/class-wpbk-dumper.php';
require_once WPBK_DIR . 'includes/class-wpbk-harvester.php';
require_once WPBK_DIR . 'includes/class-wpbk-job.php';
require_once WPBK_DIR . 'includes/class-wpbk-restore.php';
require_once WPBK_DIR . 'includes/class-wpbk-gate.php';
require_once WPBK_DIR . 'includes/class-wpbk-peer.php';
require_once WPBK_DIR . 'includes/class-wpbk-admin.php';
require_once WPBK_DIR . 'includes/class-wpbk-api.php';
require_once WPBK_DIR . 'includes/class-wpbk-cli.php';
require_once WPBK_DIR . 'includes/class-wpbk-updater.php';

register_activation_hook(__FILE__, ['WPBK_Util', 'on_activate']);
register_deactivation_hook(__FILE__, function () {
    wp_clear_scheduled_hook('wpbk_cleanup');
});
add_action('wpbk_cleanup', function () {
    WPBK_Util::clean_tmp();
});

add_action('plugins_loaded', function () {
    // 线上克隆的 REST 路由必须在所有请求上注册：REST 请求里 is_admin() 是 false，
    // 放进去就会出现「No route was found matching the URL and request method」。
    WPBK_Peer::init();
    // 恢复自驱动：REST 端点要在所有请求上注册（导库后用户表都被替换了，
    // 靠 cookie 的自驱会 403），所以放 is_admin() 外面
    WPBK_Restore::boot();
    if (is_admin()) {
        WPBK_Admin::init();
        WPBK_API::init();
        WPBK_Updater::init();
    }
    if (defined('WP_CLI') && WP_CLI) {
        WPBK_CLI::init();
    }
});
