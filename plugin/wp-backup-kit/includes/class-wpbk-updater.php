<?php
/**
 * GitHub Releases 自动更新
 *
 * 仓库公开（lanmachong/wp-backup-kit），发版 = 推 tag → CI 打 zip 挂 Release。
 * 这里只是把 latest release 接进 WordPress 的更新体系：
 * 后台插件页出现「立即更新」按钮，无需手动下载 zip。
 */

class WPBK_Updater
{
    const REPO = 'lanmachong/wp-backup-kit';
    const SLUG = 'wp-backup-kit/wp-backup-kit.php';

    public static function init()
    {
        add_filter('pre_set_site_transient_update_plugins', [__CLASS__, 'inject_update']);
        add_filter('plugins_api', [__CLASS__, 'details'], 20, 3);
        add_filter('upgrader_post_install', [__CLASS__, 'fix_destination'], 10, 3);
        add_action('wp_ajax_wpbk_check_update', [__CLASS__, 'ajax_check']);
        add_action('wp_ajax_wpbk_do_update', [__CLASS__, 'ajax_do_update']);
    }

    /**
     * 取 GitHub 最新 Release。$force = true 绕过缓存（手动「检查更新」用）
     */
    public static function latest($force = false)
    {
        if (!$force) {
            $c = get_transient('wpbk_gh_release');
            // 缓存带生成时的插件版本：升级后自动失效，不残留旧版本号
            if (is_array($c) && ($c['for'] ?? '') === WPBK_VERSION) {
                return $c;
            }
        }
        $r = wp_remote_get('https://api.github.com/repos/' . self::REPO . '/releases/latest', [
            'timeout' => 10,
            'headers' => ['Accept' => 'application/vnd.github+json'],
        ]);
        if (is_wp_error($r) || wp_remote_retrieve_response_code($r) !== 200) {
            return null;
        }
        $d = json_decode(wp_remote_retrieve_body($r), true);
        if (!is_array($d) || empty($d['tag_name'])) {
            return null;
        }
        $package = '';
        foreach ((array) ($d['assets'] ?? []) as $a) {
            if (preg_match('/^wp-backup-kit-[\d.]+\.zip$/', (string) ($a['name'] ?? ''))) {
                $package = (string) $a['browser_download_url'];
                break;
            }
        }
        if ($package === '') {
            return null; // Release 里没挂安装包，不提供更新
        }
        $c = [
            'version' => ltrim((string) $d['tag_name'], 'v'),
            'url' => (string) $d['html_url'],
            'package' => $package,
            'notes' => (string) ($d['body'] ?? ''),
            'for' => WPBK_VERSION,
        ];
        set_transient('wpbk_gh_release', $c, 6 * HOUR_IN_SECONDS);
        return $c;
    }

    /** 是否有新版本；返回 [has_update, version] */
    public static function compare($force = false)
    {
        $rel = self::latest($force);
        if (!$rel) {
            return [false, null, $rel];
        }
        $has = version_compare(WPBK_VERSION, $rel['version'], '<');
        return [$has, $rel['version'], $rel];
    }

    /** 把更新塞进 WordPress 的插件更新 transient */
    public static function inject_update($transient)
    {
        if (!is_object($transient)) {
            return $transient;
        }
        [$has, $ver, $rel] = self::compare();
        if (!$has || !$rel) {
            return $transient;
        }
        $transient->response[self::SLUG] = (object) [
            'slug' => 'wp-backup-kit',
            'plugin' => self::SLUG,
            'new_version' => $ver,
            'url' => $rel['url'],
            'package' => $rel['package'],
            'requires_php' => '7.4',
            'tested' => '6.8',
            // 非 .org 插件的图标只能从这里带上，更新提示行才会显示 logo
            'icons' => [
                'svg' => WPBK_URL . 'assets/icon.svg',
                '2x' => WPBK_URL . 'assets/icon.svg',
                '1x' => WPBK_URL . 'assets/icon.svg',
            ],
        ];
        return $transient;
    }

    /** 插件页「查看版本详细信息」弹窗 */
    public static function details($false, $action, $args)
    {
        if ($action !== 'plugin_information' || ($args->slug ?? '') !== 'wp-backup-kit') {
            return $false;
        }
        $rel = self::latest();
        if (!$rel) {
            return $false;
        }
        return (object) [
            'name' => 'WP 备份工具箱',
            'slug' => 'wp-backup-kit',
            'version' => $rel['version'],
            'download_link' => $rel['package'],
            'homepage' => 'https://github.com/' . self::REPO,
            'icons' => [
                'svg' => WPBK_URL . 'assets/icon.svg',
                '2x' => WPBK_URL . 'assets/icon.svg',
                '1x' => WPBK_URL . 'assets/icon.svg',
            ],
            'sections' => [
                'description' => '三种模式（完整 / 精简 / 克隆）共用一套流式引擎，支持目录自选与一键恢复。',
                'changelog' => '<pre>' . esc_html($rel['notes']) . '</pre>',
            ],
        ];
    }

    /** 安装目录对不上时纠正（GitHub zip 结构变化时的保险） */
    public static function fix_destination($true, $hook_extra, $result)
    {
        if (($hook_extra['plugin'] ?? '') === self::SLUG
            && !empty($result['destination'])
            && basename($result['destination']) !== 'wp-backup-kit') {
            $parent = dirname($result['destination']);
            $new = $parent . '/wp-backup-kit';
            if (!is_dir($new) && rename($result['destination'], $new)) {
                $result['destination'] = $new;
                $result['destination_name'] = 'wp-backup-kit';
            }
        }
        return $true;
    }

    /** 面板「检查更新」按钮的接口 */
    public static function ajax_check()
    {
        WPBK_Admin::guard();
        [$has, $ver, $rel] = self::compare(true);
        if ($has) {
            // 立刻刷新 WP 的更新状态：否则插件页要等 WP 自己的 12 小时 cron 才出现「有更新」提示
            delete_site_transient('update_plugins');
        }
        wp_send_json_success([
            'installed' => WPBK_VERSION,
            'latest' => $ver,
            'has_update' => $has,
            'package' => $rel['package'] ?? null,
            'api_ok' => (bool) $ver,
        ]);
    }

    /** 面板「一键更新」：不等插件页提示，直接从 GitHub 升级 */
    public static function ajax_do_update()
    {
        WPBK_Admin::guard();
        [$has, $ver, $rel] = self::compare(true);
        if (!$has) {
            wp_send_json_error(['message' => '已是最新版本 v' . WPBK_VERSION]);
        }
        // upgrader 家族依赖这些 include（download_url / WP_Filesystem 都在 file.php 里，缺了直接 500）
        require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/misc.php';
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        WP_Filesystem();
        $was_active = is_plugin_active(self::SLUG);
        $skin = new WP_Ajax_Upgrader_Skin();
        $upgrader = new Plugin_Upgrader($skin);
        $r = $upgrader->upgrade(self::SLUG);
        if (!$r || is_wp_error($r)) {
            $msg = is_wp_error($r) ? $r->get_error_message() : implode('; ', $skin->get_errors());
            wp_send_json_error(['message' => '更新失败：' . ($msg ?: '下载或解包出错，请去插件页手动更新')]);
        }
        // 部分主机（如 Hostinger）更新后会自动停用插件：升完立刻拉起来
        if ($was_active && !is_plugin_active(self::SLUG)) {
            activate_plugin(self::SLUG);
        }
        delete_site_transient('update_plugins');
        wp_send_json_success(['ok' => true, 'version' => $ver]);
    }
}
