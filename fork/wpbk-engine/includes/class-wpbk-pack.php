<?php
/**
 * 打包档位内核：决定「哪些文件进压缩包」。
 *
 * 三档（只影响打包内容，不影响备份/恢复/迁移流程本身）：
 *   full  原版：完全按 WPvivid 原样打包（一个字节都不动）
 *   slim  精简：去掉可再生数据（缩略图、缓存、日志、旧备份包、升级残留）
 *   clone 克隆：精简 + 去掉未被数据库引用的孤儿文件（可选：丢弃被 -scaled 替代的原图）
 */

if (!defined('ABSPATH')) {
    return;
}

class WPBK_Pack
{
    const OPT_MODE      = 'wpbk_pack_mode';
    const OPT_DEFLATE   = 'wpbk_pack_deflate';      // 1 = zip 内部做 deflate（WPvivid 默认不做）
    const OPT_ORPHAN    = 'wpbk_pack_drop_orphan';  // 1 = 克隆档剔除孤儿文件
    const OPT_ORIGINAL  = 'wpbk_pack_drop_original';// 1 = 克隆档丢弃已被 -scaled 替代的原图
    const OPT_THEME_DEMO = 'wpbk_pack_drop_theme_demo'; // 1 = 剔除主题自带的 demo 导入数据
    const OPT_SELF      = 'wpbk_pack_drop_self';    // 1 = 剔除备份插件自身（避免自噬）
    const OPT_STATS     = 'wpbk_pack_last_stats';
    const OPT_ENGINE    = 'wpbk_pack_zip_engine';   // 上次实际用的打包引擎（ziparchive / pclzip）
    const REF_CACHE_KEY = 'wpbk_ref_index_v1';
    const REF_CACHE_TTL = 43200; // 12 小时
    const BIG_FILE_GUARD = 52428800; // 50MB：超过这个体积的文件不做孤儿剔除

    /** @var array|null 本次请求内的引用索引，避免重复查库 */
    private static $ref_index = null;

    // ---------------------------------------------------------------- 配置

    public static function mode()
    {
        $m = get_option(self::OPT_MODE, 'full');
        return in_array($m, array('full', 'slim', 'clone'), true) ? $m : 'full';
    }

    /**
     * zip 内部是否做 deflate。
     *
     * 默认开：WPvivid 新流程走 ZipArchive 本来就是压缩的，只有 PclZip 那条
     * 写死了「只存不压」。不统一的话，同一份内容换个入口能差一倍体积。
     * 关掉可以让打包快一些、CPU 低一些，代价是包明显变大。
     */
    public static function deflate()
    {
        return (bool) get_option(self::OPT_DEFLATE, 1);
    }

    public static function drop_orphan()
    {
        return self::mode() === 'clone' && (bool) get_option(self::OPT_ORPHAN, 1);
    }

    public static function drop_original()
    {
        return self::mode() === 'clone' && (bool) get_option(self::OPT_ORIGINAL, 0);
    }

    public static function drop_theme_demo()
    {
        return (bool) get_option(self::OPT_THEME_DEMO, 1);
    }

    public static function drop_self()
    {
        return (bool) get_option(self::OPT_SELF, 1);
    }

    /** 是否需要接管打包 */
    public static function active()
    {
        return self::mode() !== 'full' || self::deflate();
    }

    public static function mode_label($mode = null)
    {
        $mode = $mode === null ? self::mode() : $mode;
        $map  = array('full' => '原版', 'slim' => '精简', 'clone' => '克隆');
        return isset($map[$mode]) ? $map[$mode] : $mode;
    }

    // ---------------------------------------------------------------- 判定

    /**
     * 批量过滤（备份任务真正调用的入口）。
     *
     * WPvivid 0.9.140 的 backup task 走 WPvivid_Zip::add_files()，
     * 一批一批地把绝对路径喂进来，这里就是唯一能拦住的地方。
     *
     * @param array  $files     绝对路径列表
     * @param string $zip_label 目标 zip 名，仅用于日志
     * @return array
     */
    public static function filter_list($files, $zip_label = '')
    {
        if (self::mode() === 'full') {
            // 不打这行的话，用户切回原版后日志里毫无档位痕迹，反而不好判断设置有没有存上
            self::log(sprintf('[打包档位:原版] %s 不做过滤', $zip_label ?: '(zip)'));
            return $files;
        }

        self::log(sprintf('[打包档位:%s] 开始打包 %s', self::mode_label(), $zip_label ?: '(zip)'));

        $kept_files = array();
        $kept_bytes = 0;
        $drop_files = 0;
        $drop_bytes = 0;
        $big_drops  = array();

        foreach ((array) $files as $file) {
            $size = @filesize($file);
            if ($size === false) {
                $size = 0;
            }
            if (self::keep($file)) {
                $kept_files[] = $file;
                $kept_bytes  += $size;
            } else {
                $drop_files++;
                $drop_bytes += $size;
                if ($size > 0) {
                    $big_drops[] = array($size, $file);
                }
            }
        }

        if ($drop_files > 0 || $kept_files) {
            self::log(sprintf(
                '[打包档位:%s] %s 保留 %d 个 / %s，跳过 %d 个 / %s',
                self::mode_label(),
                $zip_label ?: '(zip)',
                count($kept_files),
                size_format($kept_bytes, 2),
                $drop_files,
                size_format($drop_bytes, 2)
            ));
        }

        // 跳过的大文件必须留名，否则用户无法核对「被剔掉的 586MB 到底是什么」
        if ($drop_bytes > 100 * 1048576 && $big_drops) {
            usort($big_drops, function ($a, $b) {
                return $b[0] - $a[0];
            });
            $names = array();
            foreach (array_slice($big_drops, 0, 3) as $item) {
                $rel = str_replace(str_replace('\\', '/', WP_CONTENT_DIR) . '/', '', str_replace('\\', '/', $item[1]));
                $names[] = $rel . ' (' . size_format($item[0], 2) . ')';
            }
            self::log('[打包档位] 跳过最大的文件：' . implode(' | ', $names));
        }

        self::add_stats($drop_files, $drop_bytes, count($kept_files), $kept_bytes);

        return array_values($kept_files);
    }

    /** 往 WPvivid 备份日志里写一行（没有日志对象时静默） */
    public static function log($message)
    {
        global $wpvivid_plugin;
        if (isset($wpvivid_plugin) && isset($wpvivid_plugin->wpvivid_log) && method_exists($wpvivid_plugin->wpvivid_log, 'WriteLog')) {
            $wpvivid_plugin->wpvivid_log->WriteLog($message, 'notice');
        }
    }

    /** 记录本次实际使用的 zip 引擎，后台页面据此提示压缩是否本来就有 */
    public static function note_engine($engine)
    {
        if (get_option(self::OPT_ENGINE) !== $engine) {
            update_option(self::OPT_ENGINE, $engine, false);
        }
    }

    public static function get_engine()
    {
        return (string) get_option(self::OPT_ENGINE, '');
    }

    /**
     * 这个文件要不要进包。
     *
     * @param string $path 绝对路径
     * @return bool true = 保留
     */
    public static function keep($path)
    {
        $mode = self::mode();
        if ($mode === 'full') {
            return true;
        }

        $path = str_replace('\\', '/', $path);
        $norm = self::normalize($path);

        // 注意：备份目录由 WPvivid 自己在列文件时排除（class-wpvivid-backup.php:79），
        // 这里绝不能重复排除 —— 数据库导出的 .sql 就跑在备份目录里。

        // 唯一的例外：本插件自身整目录不进包（避免每次备份把自己打包进去）
        if (self::drop_self() && strpos($norm, str_replace('\\', '/', WP_CONTENT_DIR) . '/plugins/wpbk-engine/') === 0) {
            return false;
        }

        /*
         * 铁律一：可执行代码一律进包。
         *
         * 2026-12-09 实测教训：旧规则用 `#/(cache|...)/#i` 这种「路径任意层级出现 cache 就删」的写法，
         * 把 plugins/elementor/modules/interactions/cache/*.php 和 plugins/elementor/core/upgrade/*.php
         * 一起当成缓存剔掉了。它们的体积只有 100KB，但 Elementor 一加载就缺类 fatal，整站 500。
         *
         * 结论：任何按名字模糊匹配的规则，都不允许作用到代码文件上。
         * 这条守卫必须排在所有规则最前面，后面写错也删不掉代码。
         */
        if (preg_match('#\.(php|phtml|inc|htaccess)$#i', $norm)) {
            return true;
        }

        // 1) 可再生数据：缩略图、缓存、日志、旧备份包、升级残留
        if (self::hit_slim_rule($norm)) {
            return false;
        }

        // 2) 主题自带的演示站导入数据（几百万的 content.xml，站点建好后用不上）
        if (self::drop_theme_demo() && self::hit_demo_rule($norm)) {
            return false;
        }

        if ($mode !== 'clone') {
            return true;
        }

        // 2) 孤儿文件：数据库里没有任何引用的 uploads 文件
        if (self::drop_orphan() && self::is_upload_file($norm) && self::is_referable_ext($norm)) {
            /*
             * 有 -scaled 兄弟的原图不算孤儿。
             *
             * WordPress 对超过 2560px 的图会生成 xxx-scaled.jpg，并把 _wp_attached_file 指向它，
             * 原图从此不出现在任何引用里——但它不是垃圾，是用户真正上传的那一张。
             * 丢不丢该由「丢原图」开关说话，不能在孤儿判定里被偷偷吃掉。
             */
            if (!self::has_scaled_sibling($path)) {
                /*
                 * 超大文件不参与孤儿判定。
                 * 一个 300MB+ 的素材被误判成孤儿，代价远大于省下的体积；
                 * 而且这种文件数量极少，剔了也不解决包大问题。
                 */
                if (@filesize($path) > self::BIG_FILE_GUARD) {
                    return true;
                }
                if (!self::is_referenced($norm)) {
                    return false;
                }
            }
        }

        // 3) 原图：已有 -scaled 替代版本时，原图可以不进包
        if (self::drop_original() && self::is_upload_file($norm) && self::has_scaled_sibling($path)) {
            return false;
        }

        return true;
    }

    /** 把自定义 uploads 目录统一映射成 <wp-content>/uploads，规则才好写 */
    private static function normalize($path)
    {
        $base = self::uploads_base();
        if ($base !== '' && $base !== WP_CONTENT_DIR . '/uploads') {
            $path = str_replace($base . '/', WP_CONTENT_DIR . '/uploads/', $path);
        }
        return $path;
    }

    private static function uploads_base()
    {
        static $base = null;
        if ($base !== null) {
            return $base;
        }
        $base = WP_CONTENT_DIR . '/uploads';
        if (function_exists('wp_get_upload_dir')) {
            $dir = wp_get_upload_dir();
            if (!empty($dir['basedir'])) {
                $base = str_replace('\\', '/', $dir['basedir']);
            }
        }
        return $base;
    }

    private static function hit_slim_rule($norm)
    {
        // 只处理 wp-content 以内的文件，插件/主题/核心代码一律不动
        $content = str_replace('\\', '/', WP_CONTENT_DIR);
        if (strpos($norm, $content . '/') !== 0) {
            return false;
        }
        $rel = substr($norm, strlen($content) + 1); // 相对 wp-content 的路径

        static $patterns = null;
        if ($patterns === null) {
            $patterns = array(
                /*
                 * WordPress 派生尺寸：foo-300x200.jpg / foo-768x1024.png
                 * 只认 uploads 下的图片；这是精简档最大的收益项（主站实测 1719 个 / 289.6MB）。
                 */
                '#^uploads/.+-[0-9]+x[0-9]+\.(jpe?g|png|gif|webp|avif|bmp)$#i',

                /*
                 * 缓存目录 —— 必须锚定在具体位置。
                 *
                 * 教训：旧写法是「路径里任意层级出现 cache 就删」，结果命中
                 * plugins/elementor/modules/interactions/cache 和 core/upgrade，
                 * 把 PHP 当缓存删了，Elementor 加载缺类 fatal，整站 500。
                 * 真正的缓存目录只存在于两个地方：wp-content 根下，和 uploads 下。
                 *
                 * 注意不收 uploads/elementor/css：那是页面实际在用的样式表，
                 * 只有 0.3MB，删了首屏会裸奔，收益与风险完全不成比例。
                 */
                '#^(cache|et-cache|wp-rocket-config|wp-rest-cache|wp-fastest-cache|w3tc-cache|w3tc-config|autoptimize|wpfc-minified|breeze-config)/#i',
                '#^uploads/(cache|wpcf7_captcha|wpcf7_uploads|wc-logs|woocommerce_transient_data)/#i',

                // 日志 / 临时文件（守卫已挡住代码文件，这里剩下的都是数据）
                '#\.(log|tmp|bak|old|swp|orig)$#i',
                '#(^|/)(debug\.log|error_log|php_errorlog)$#i',

                /*
                 * 旧备份包 —— 同样锚定。
                 * 注意：不要写 wpvividbackups —— 本站数据库导出的 .sql 就在里面。
                 */
                '#^(ai1wm-backups|updraft|backups|duplicator|supsystic-backup|migration-backup|wp-snapshots)/#i',
                '#^plugins/(ai1wm|updraftplus|backwpup|duplicator|all-in-one-wp-migration)-(backups|logs)/#i',
                '#^uploads/(wpbk-backups|wpbk_backups)/#i',

                /*
                 * 本工具箱早期版本（自研 0.1.x ~ 1.0.x）留下的整站镜像：wp-content/.wpbk-snapshot/files
                 * lush 实测这一项 2774 MB / 7182 个文件，比站点本身还大，纯属自己吃自己。
                 */
                '#^\.wpbk-snapshot/#i',
                '#^\.wpvivid_snapshot/#i',

                // 断点续传分片残留（上传中断后没人清理）
                '#^uploads/\.upload-[a-z0-9]{20,}/#i',
                '#^uploads/(\.tmp|\.peer)/#i',

                // 升级残留：只认 wp-content 根下的 upgrade，不能碰 plugin 内部的 upgrade 目录
                '#^upgrade(-tmp)?/#i',

                // 开发垃圾
                '#(^|/)(\.git|node_modules|\.sass-cache|\.idea|\.vscode)/#i',
            );
        }

        foreach ($patterns as $re) {
            if (preg_match($re, $rel)) {
                return true;
            }
        }

        return false;
    }

    /** 主题自带的演示站导入数据（Woodmart 这类主题能占一半体积） */
    private static function hit_demo_rule($norm)
    {
        $content = str_replace('\\', '/', WP_CONTENT_DIR);
        if (strpos($norm, $content . '/themes/') !== 0) {
            return false;
        }
        return (bool) preg_match(
            '#/(dummy[-_]?data|demo[-_]?data|demo[-_]?content|demo[-_]?import|sample[-_]?data|placeholder[-_]?images)/#i',
            $norm
        );
    }

    private static function is_upload_file($norm)
    {
        return strpos($norm, '/wp-content/uploads/') !== false;
    }

    private static function is_referable_ext($norm)
    {
        return (bool) preg_match(
            '#\.(jpe?g|png|gif|webp|avif|bmp|svg|pdf|mp4|webm|mov|m4v|mp3|m4a|ogg|wav|docx?|xlsx?|pptx?|zip|psd|ai)$#i',
            $norm
        );
    }

    private static function has_scaled_sibling($norm)
    {
        if (!preg_match('#^(.*)\.(jpe?g|png|webp)$#i', $norm, $m)) {
            return false;
        }
        $scaled = $m[1] . '-scaled.' . $m[2];
        return is_file($scaled);
    }

    // ------------------------------------------------------------ 引用索引

    private static function is_referenced($norm)
    {
        $index = self::ref_index();
        $name  = strtolower(basename($norm));
        if (isset($index[$name])) {
            return true;
        }

        // 磁盘上是中文名，数据库里可能是 %XX 编码形式
        $decoded = strtolower(rawurldecode($name));
        return $decoded !== $name && isset($index[$decoded]);
    }

    /**
     * 建/取「数据库里被引用过的文件名」集合（小写 basename => 1）。
     * 故意按 basename 而不是完整路径比对：宁可多留，不可误删。
     */
    public static function ref_index($force = false)
    {
        if (self::$ref_index !== null && !$force) {
            return self::$ref_index;
        }

        if (!$force) {
            $cached = get_transient(self::REF_CACHE_KEY);
            if (is_array($cached)) {
                self::$ref_index = $cached;
                return self::$ref_index;
            }
        }

        global $wpdb;
        $set = array();
        $t0  = microtime(true);

        // 1) 附件主表字段：最权威
        $rows = $wpdb->get_col(
            "SELECT meta_value FROM {$wpdb->postmeta}
             WHERE meta_key IN ('_wp_attached_file','_wp_attachment_metadata','_wp_attachment_backup_sizes')"
        );
        foreach ((array) $rows as $v) {
            self::extract_names($v, $set);
        }

        // 2) 正文 / 摘要 / guid
        $rows = $wpdb->get_col(
            "SELECT post_content FROM {$wpdb->posts} WHERE post_content LIKE '%wp-content/uploads%' LIMIT 200000"
        );
        foreach ((array) $rows as $v) {
            self::extract_names($v, $set);
        }

        // 3) 其它 meta（页面构建器、相册等）分批流式扫，避免一次吃爆内存
        $step   = 5000;
        $offset = 0;
        while (true) {
            $rows = $wpdb->get_col($wpdb->prepare(
                "SELECT meta_value FROM {$wpdb->postmeta}
                 WHERE meta_value LIKE %s LIMIT %d OFFSET %d",
                '%wp-content/uploads%',
                $step,
                $offset
            ));
            if (empty($rows)) {
                break;
            }
            foreach ($rows as $v) {
                self::extract_names($v, $set);
            }
            $offset += $step;
            if (count($rows) < $step) {
                break;
            }
        }

        // 4) options（主题/插件设置里常存图片 URL）
        $rows = $wpdb->get_col(
            "SELECT option_value FROM {$wpdb->options} WHERE option_value LIKE '%wp-content/uploads%' LIMIT 5000"
        );
        foreach ((array) $rows as $v) {
            self::extract_names($v, $set);
        }

        set_transient(self::REF_CACHE_KEY, $set, self::REF_CACHE_TTL);
        self::$ref_index = $set;

        self::log(sprintf(
            '[打包档位] 引用索引：%d 个被引用的文件名，耗时 %.1f 秒',
            count($set),
            microtime(true) - $t0
        ));

        return self::$ref_index;
    }

    /** 从任意字符串（serialize / json / html / 纯 url）里抠出文件名 */
    private static function extract_names($blob, array &$set)
    {
        if (!is_string($blob) || $blob === '') {
            return;
        }
        /*
         * 文件名允许中文等非 ASCII 字符。
         *
         * 旧版用的是 [A-Za-z0-9][A-Za-z0-9._%+\-]*，遇到「荣誉证书1.png」只能抠出「1.png」，
         * 索引里永远没有中文名，于是所有中文名图片都被判成孤儿文件剔掉——页面直接破图。
         * 这里改成「排除路径分隔与常见 HTML/序列化符号」，其余字符一律算文件名。
         * 多抓的后果只是多留文件，方向是安全的；少抓才会误删。
         */
        if (!preg_match_all(
            '~[^\s"\'<>()\[\]{},;|\\\\/*?=&:#]+\.(?:jpe?g|png|gif|webp|avif|bmp|svg|pdf|mp4|webm|mov|m4v|mp3|m4a|ogg|wav|docx?|xlsx?|pptx?|zip|psd|ai)~iu',
            $blob,
            $m
        )) {
            return;
        }
        foreach ($m[0] as $name) {
            $name = trim($name, '.');
            if ($name === '') {
                continue;
            }
            $set[strtolower($name)] = 1;

            // URL 里中文会被编码成 %E8%8D%A3…，解一次一并记下
            $decoded = rawurldecode($name);
            if ($decoded !== $name) {
                $set[strtolower($decoded)] = 1;
            }
        }
    }

    public static function clear_ref_index()
    {
        delete_transient(self::REF_CACHE_KEY);
        self::$ref_index = null;
    }

    // ------------------------------------------------------ 清单阶段诊断
    //
    // 纯粹为了把话说清楚：WPvivid 有几条不同的清单生成路径，补丁有没有跑到
    // 只能靠日志证明。每段清单生成结束打印一行，免得再靠猜。
    private static $scan_kept    = 0;
    private static $scan_dropped = 0;

    public static function count_cache_scan($dropped)
    {
        if ($dropped) {
            self::$scan_dropped++;
        } else {
            self::$scan_kept++;
        }
    }

    public static function flush_cache_scan()
    {
        $kept    = self::$scan_kept;
        $dropped = self::$scan_dropped;
        self::$scan_kept    = 0;
        self::$scan_dropped = 0;

        if ($kept + $dropped === 0) {
            self::log(sprintf(
                '[打包档位:%s] 清单阶段未经过筛选（这段走的是另一条清单路径，靠分卷层兜底）',
                self::mode_label()
            ));
            return;
        }

        self::log(sprintf(
            '[打包档位:%s] 清单阶段：剔除 %d 个，保留 %d 个',
            self::mode_label(),
            $dropped,
            $kept
        ));
    }

    // ---------------------------------------------------------------- 统计

    public static function add_stats($skipped_files, $skipped_bytes, $kept_files, $kept_bytes)
    {
        $s = get_option(self::OPT_STATS, array());
        if (!is_array($s)) {
            $s = array();
        }
        $s['time']          = time();
        $s['mode']          = self::mode();
        $s['skipped_files'] = isset($s['skipped_files']) ? $s['skipped_files'] + $skipped_files : $skipped_files;
        $s['skipped_bytes'] = isset($s['skipped_bytes']) ? $s['skipped_bytes'] + $skipped_bytes : $skipped_bytes;
        $s['kept_files']    = isset($s['kept_files']) ? $s['kept_files'] + $kept_files : $kept_files;
        $s['kept_bytes']    = isset($s['kept_bytes']) ? $s['kept_bytes'] + $kept_bytes : $kept_bytes;
        update_option(self::OPT_STATS, $s, false);
    }

    public static function reset_stats()
    {
        delete_option(self::OPT_STATS);
    }

    public static function get_stats()
    {
        $s = get_option(self::OPT_STATS, array());
        return is_array($s) ? $s : array();
    }
}
