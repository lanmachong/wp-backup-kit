<?php
/**
 * 打包档位扩展入口。
 *
 * 设计原则：不碰备份、恢复、迁移的流程代码，只在「文件进 zip 之前」插一刀。
 * 所以原版档 = 一个字节都不改，随时可以切回去。
 */

if (!defined('ABSPATH')) {
    return;
}

define('WPBK_PACK_DIR', dirname(__FILE__));
define('WPBK_PACK_MENU', 'wpbk-pack');

require_once WPBK_PACK_DIR . '/includes/class-wpbk-pack.php';

/**
 * 接管 zip 实现类。
 * 优先级 20：必须晚于 WPvivid 自己在 class-wpvivid.php:225 注册的同名过滤器。
 */
add_filter('wpvivid_get_zip_object_class_ex', 'wpbk_pack_zip_class', 20, 2);

function wpbk_pack_zip_class($class, $options = array())
{
    if (!WPBK_Pack::active()) {
        return $class;
    }
    if (!class_exists('WPBK_Zip_Filter')) {
        require_once WPBK_PACK_DIR . '/includes/class-wpbk-zip-filter.php';
    }
    return 'WPBK_Zip_Filter';
}

// ------------------------------------------------------------------ 语言

/**
 * WPvivid 自带语言包里没有中文，原版靠 wordpress.org 自动下发。
 * 改版换了目录名，WP 不会再认，所以把中文包随插件带上，并按需强制加载。
 */
add_filter('plugin_locale', 'wpbk_pack_plugin_locale', 10, 2);

function wpbk_pack_plugin_locale($locale, $domain)
{
    if ($domain !== 'wpvivid-backuprestore') {
        return $locale;
    }
    // 站点本来就是中文（含 zh_Hans / zh_Hant）→ 统一用简体包
    if (stripos($locale, 'zh') === 0) {
        return 'zh_CN';
    }
    // 站点不是中文，但用户勾了“强制中文”
    if (get_option('wpbk_pack_force_zh', 1)) {
        return 'zh_CN';
    }
    return $locale;
}

// ------------------------------------------------------------------ 后台页面

add_action('admin_menu', 'wpbk_pack_admin_menu', 20);

function wpbk_pack_admin_menu()
{
    add_submenu_page(
        'WPvivid',
        '打包档位',
        '打包档位',
        'manage_options',
        WPBK_PACK_MENU,
        'wpbk_pack_render_page',
        6
    );
}

add_action('admin_post_wpbk_pack_save', 'wpbk_pack_handle_save');
add_action('admin_post_wpbk_pack_reindex', 'wpbk_pack_handle_reindex');

function wpbk_pack_handle_save()
{
    if (!current_user_can('manage_options')) {
        wp_die('权限不足');
    }
    check_admin_referer('wpbk_pack_save');

    $mode = isset($_POST['wpbk_pack_mode']) ? sanitize_text_field(wp_unslash($_POST['wpbk_pack_mode'])) : 'full';
    if (!in_array($mode, array('full', 'slim', 'clone'), true)) {
        $mode = 'full';
    }
    update_option(WPBK_Pack::OPT_MODE, $mode);
    update_option(WPBK_Pack::OPT_DEFLATE, empty($_POST['wpbk_pack_deflate']) ? 0 : 1);
    update_option(WPBK_Pack::OPT_ORPHAN, empty($_POST['wpbk_pack_drop_orphan']) ? 0 : 1);
    update_option(WPBK_Pack::OPT_ORIGINAL, empty($_POST['wpbk_pack_drop_original']) ? 0 : 1);
    update_option(WPBK_Pack::OPT_THEME_DEMO, empty($_POST['wpbk_pack_drop_theme_demo']) ? 0 : 1);
    update_option(WPBK_Pack::OPT_SELF, empty($_POST['wpbk_pack_drop_self']) ? 0 : 1);
    update_option('wpbk_pack_force_zh', empty($_POST['wpbk_pack_force_zh']) ? 0 : 1);
    WPBK_Pack::clear_ref_index();

    wp_safe_redirect(add_query_arg(
        array('page' => WPBK_PACK_MENU, 'saved' => 1),
        admin_url('admin.php')
    ));
    exit;
}

function wpbk_pack_handle_reindex()
{
    if (!current_user_can('manage_options')) {
        wp_die('权限不足');
    }
    check_admin_referer('wpbk_pack_reindex');
    WPBK_Pack::clear_ref_index();
    $index = WPBK_Pack::ref_index(true);

    wp_safe_redirect(add_query_arg(
        array('page' => WPBK_PACK_MENU, 'reindexed' => count($index)),
        admin_url('admin.php')
    ));
    exit;
}

function wpbk_pack_render_page()
{
    if (!current_user_can('manage_options')) {
        return;
    }

    $mode      = WPBK_Pack::mode();
    $deflate   = WPBK_Pack::deflate();
    $orphan    = (bool) get_option(WPBK_Pack::OPT_ORPHAN, 1);
    $original  = (bool) get_option(WPBK_Pack::OPT_ORIGINAL, 0);
    $theme_demo = (bool) get_option(WPBK_Pack::OPT_THEME_DEMO, 1);
    $self_drop  = (bool) get_option(WPBK_Pack::OPT_SELF, 1);
    $force_zh  = (bool) get_option('wpbk_pack_force_zh', 1);
    $stats     = WPBK_Pack::get_stats();

    $modes = array(
        'full'  => array('原版备份', '完整 uploads 原图 + 缩略图 + 缓存，任何场景都能恢复，包最大。等同于 WPvivid 原生行为。'),
        'slim'  => array('精简备份', '在原版基础上丢掉可再生数据：缩略图、缓存、日志、旧备份包、升级残留。适合日常灾备。'),
        'clone' => array('克隆备份', '在精简基础上丢掉孤儿文件（数据库里没有任何引用的 uploads 文件）。适合把站点搬到新主机。'),
    );
    ?>
    <div class="wrap">
        <h1>打包档位</h1>

        <?php if (!empty($_GET['saved'])) : ?>
            <div class="notice notice-success is-dismissible"><p>已保存。下一次备份/迁移生效。</p></div>
        <?php endif; ?>

        <?php if (!empty($_GET['reindexed'])) : ?>
            <div class="notice notice-success is-dismissible">
                <p>引用索引已重建，共收录 <?php echo (int) $_GET['reindexed']; ?> 个被引用的文件名。</p>
            </div>
        <?php endif; ?>

        <div class="notice notice-info">
            <p><strong>只改打包内容，不改备份/恢复逻辑。</strong>
                生成的仍是标准 zip 包，WPvivid 的恢复、迁移、回滚流程完全不变。
                “原版”档时本扩展不参与任何过滤。</p>
        </div>

        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <?php wp_nonce_field('wpbk_pack_save'); ?>
            <input type="hidden" name="action" value="wpbk_pack_save">

            <h2 class="title">选择档位</h2>
            <table class="form-table" role="presentation">
                <?php foreach ($modes as $key => $info) : ?>
                    <tr>
                        <th scope="row" style="width:160px;">
                            <label>
                                <input type="radio" name="wpbk_pack_mode" value="<?php echo esc_attr($key); ?>"
                                    <?php checked($mode, $key); ?>>
                                <strong><?php echo esc_html($info[0]); ?></strong>
                            </label>
                        </th>
                        <td><p style="margin:0;color:#50575e;"><?php echo esc_html($info[1]); ?></p></td>
                    </tr>
                <?php endforeach; ?>
            </table>

            <h2 class="title">附加开关</h2>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row">zip 内部压缩</th>
                    <td>
                        <label>
                            <input type="checkbox" name="wpbk_pack_deflate" value="1" <?php checked($deflate); ?>>
                            让 PclZip 也做压缩（仅服务器没有 ZipArchive 时才有关）
                        </label>
                        <p class="description">
                            WPvivid 优先用 PHP 的 ZipArchive，<b>默认就压缩</b>；只有 ZipArchive 不可用时
                            才回退到 PclZip，而 PclZip 那条路写死了“只存不压”。这个开关只影响回退路径。
                            图片/视频本来就压不动，开了收益主要在 PHP/CSS/JS/SQL。
                        </p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">孤儿文件</th>
                    <td>
                        <label>
                            <input type="checkbox" name="wpbk_pack_drop_orphan" value="1" <?php checked($orphan); ?>>
                            克隆档剔除孤儿文件（仅图片/文档/压缩包类，且确认数据库里无引用）
                        </label>
                        <p class="description">
                            只对 <code>wp-content/uploads/</code> 下扩展名属图片/音视频/文档/压缩包的文件生效；
                            css/js/php 这类一律保留。判定方式是“文件名是否在数据库中出现过”，宁可多留不误删。
                        </p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">原图</th>
                    <td>
                        <label>
                            <input type="checkbox" name="wpbk_pack_drop_original" value="1" <?php checked($original); ?>>
                            克隆档丢弃已被 <code>-scaled</code> 版本替代的原图
                        </label>
                        <p class="description">
                            风险项，默认关。WordPress 大于 2560px 的原图会自动生成 <code>-scaled</code> 版本，
                            前端用的就是它；丢掉原图一般不影响页面，但会失去“下载原图”和后续重新裁切能力。
                        </p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">主题演示数据</th>
                    <td>
                        <label>
                            <input type="checkbox" name="wpbk_pack_drop_theme_demo" value="1" <?php checked($theme_demo); ?>>
                            剔除主题自带的演示站导入数据（<code>dummy-data</code> 这类）
                        </label>
                        <p class="description">
                            Woodmart 这类主题把十几套演示站的 content.xml 全放在主题目录里，实测能占 140MB+。
                            站点建好之后这些只剩「重新导入演示站」一个用途，剔掉不影响前台。
                        </p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">插件自身</th>
                    <td>
                        <label>
                            <input type="checkbox" name="wpbk_pack_drop_self" value="1" <?php checked($self_drop); ?>>
                            不把备份插件自己打进包
                        </label>
                        <p class="description">
                            WPvivid 会把 <code>plugins/wpbk-engine/</code> 整包带走（含 vendor 库约 12MB），
                            等于每次备份都驮着上一次的自己。恢复时这个目录本来也会被覆盖，留着没意义。
                        </p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">界面语言</th>
                    <td>
                        <label>
                            <input type="checkbox" name="wpbk_pack_force_zh" value="1" <?php checked($force_zh); ?>>
                            后台界面强制中文（插件自带简体中文语言包）
                        </label>
                        <p class="description">
                            WPvivid 原生语言包里没有中文，原版靠 wordpress.org 自动下发；改版换了目录名，
                            WP 不再自动装。关闭此项则跟随站点语言。
                        </p>
                    </td>
                </tr>
            </table>

            <?php submit_button('保存设置'); ?>
        </form>

        <hr>

        <h2 class="title">上次打包统计</h2>
        <?php
        $engine = WPBK_Pack::get_engine();
        $engine_label = $engine === 'ziparchive' ? 'ZipArchive（默认压缩）' : ($engine === 'pclzip' ? 'PclZip（默认只存不压）' : '尚未打包');
        ?>
        <table class="widefat striped" style="max-width:640px;margin-bottom:12px;">
            <tbody>
            <tr><td style="width:140px;">打包引擎</td><td><?php echo esc_html($engine_label); ?></td></tr>
            <tr><td>过滤状态</td><td>
                <?php if ($mode === 'full') : ?>
                    <span style="color:#646970;">原版档 · 本扩展不参与过滤</span>
                <?php else : ?>
                    <span style="color:#00a32a;font-weight:600;">已接管 · 每次打包日志里会出现 [打包档位:<?php echo esc_html(WPBK_Pack::mode_label()); ?>]</span>
                <?php endif; ?>
            </td></tr>
            <tr><td>文件版本</td><td>
                <?php
                /*
                 * 自检：WordPress 更新插件时偶尔跳过已存在文件，导致「版本号是新的、
                 * 但某个关键文件还是旧的」。这时候档位设置看着正常，实际过滤不生效，
                 * 只能靠备份日志慢慢对。这里直接把三个关键文件的状态摊开。
                 */
                $wpbk_files = array(
                    'includes/new_backup/class-wpvivid-backup-task_2.php' => array('清单 / 分卷过滤', 'WPBK_Pack::keep($src)'),
                    'includes/new_backup/class-wpvivid-zip.php'           => array('打包入口过滤', 'WPBK_Pack::filter_list'),
                    'includes/class-wpbk-pack.php'                        => array('三档判定', 'flush_cache_scan'),
                );
                foreach ($wpbk_files as $rel => $spec) :
                    $full = WPVIVID_PLUGIN_DIR . '/' . $rel;
                    $ok   = false;
                    if (is_file($full)) {
                        $src = @file_get_contents($full);
                        $ok  = ($src !== false && strpos($src, $spec[1]) !== false);
                    }
                    ?>
                    <div>
                        <?php if (!is_file($full)) : ?>
                            <span style="color:#d63638;font-weight:600;">缺失</span>
                        <?php elseif ($ok) : ?>
                            <span style="color:#00a32a;font-weight:600;">✓</span>
                        <?php else : ?>
                            <span style="color:#d63638;font-weight:600;">✗ 旧版</span>
                        <?php endif; ?>
                        <?php echo esc_html($spec[0]); ?>
                        <code style="font-size:11px;"><?php echo esc_html($rel); ?></code>
                        <?php if (is_file($full)) : ?>
                            <span style="color:#646970;"><?php echo esc_html(size_format(filesize($full), 2)); ?></span>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
                <p class="description" style="margin-top:6px;">
                    出现「✗ 旧版」说明插件文件没覆盖成功：后台更新插件时偶尔会跳过已存在文件。
                    把插件停用后<b>删除</b>再重新上传，或者直接用新 zip 覆盖安装。删除不会清备份目录。
                </p>
            </td></tr>
            </tbody>
        </table>
        <?php if (empty($stats)) : ?>
            <p>还没有在精简/克隆档下打过包。</p>
        <?php else : ?>
            <table class="widefat striped" style="max-width:640px;">
                <tbody>
                <tr><td>时间</td><td><?php echo esc_html(date_i18n('Y-m-d H:i:s', (int) $stats['time'])); ?></td></tr>
                <tr><td>档位</td><td><?php echo esc_html(WPBK_Pack::mode_label($stats['mode'])); ?></td></tr>
                <tr><td>入包文件</td><td><?php echo (int) $stats['kept_files']; ?> 个 / <?php echo esc_html(size_format($stats['kept_bytes'], 2)); ?></td></tr>
                <tr><td>跳过文件</td><td><?php echo (int) $stats['skipped_files']; ?> 个 / <?php echo esc_html(size_format($stats['skipped_bytes'], 2)); ?></td></tr>
                </tbody>
            </table>
        <?php endif; ?>

        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-top:12px;">
            <?php wp_nonce_field('wpbk_pack_reindex'); ?>
            <input type="hidden" name="action" value="wpbk_pack_reindex">
            <?php submit_button('重建引用索引', 'secondary', 'submit', false); ?>
            <span class="description" style="margin-left:10px;">
                改了内容、删了文章后重建一次，克隆档的孤儿判定才准。索引缓存 12 小时。
            </span>
        </form>
    </div>
    <?php
}
