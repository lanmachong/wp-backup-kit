<?php
/**
 * Plugin Name: WP 备份工具箱
 * Plugin URI:  https://github.com/lanmachong/wp-backup-kit
 * Description: 体积小、速度快、引用不断链的 WordPress 备份工具。完整 / 精简 / 克隆三种模式，支持在线恢复（可断点续跑）与面板一键更新。
 * Update URI:  https://github.com/lanmachong/wp-backup-kit
 * Version:     1.0.3
 * Author:      懒码虫
 * License:     GPL-2.0-or-later
 * Text Domain: wp-backup-kit
 * Requires PHP: 7.4
 * Requires at least: 6.0
 */

defined('ABSPATH') || exit;

define('WPBK_VERSION', '1.0.3');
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
    if (is_admin()) {
        WPBK_Admin::init();
        WPBK_API::init();
        WPBK_Updater::init();
    }
    if (defined('WP_CLI') && WP_CLI) {
        WPBK_CLI::init();
    }
});
