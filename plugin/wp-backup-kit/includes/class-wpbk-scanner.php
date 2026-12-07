<?php
defined('ABSPATH') || exit;

/**
 * 文件枚举与分类。三种模式只影响"选哪些"，分类规则只有一份。
 */
class WPBK_Scanner
{
    const T_CONFIG  = 'config';   // wp-config.php
    const T_CORE    = 'core';     // wp-admin / wp-includes / 根目录 php
    const T_PLUGINS = 'plugins';
    const T_THEMES  = 'themes';
    const T_MEDIA   = 'media';    // uploads 母版或普通文件
    const T_THUMB   = 'thumb';    // -WxH 衍生物
    const T_SCALED  = 'scaled';   // -scaled
    const T_VIDEO   = 'video';
    const T_DOC     = 'doc';
    const T_CONTENT = 'content';  // wp-content 根下其它文件（object-cache.php 等）
    const T_TRASH   = 'trash';    // 媒体回收站（Media Cleaner / 删除暂存区）
    const T_OLDBK   = 'oldbackup'; // 别的插件留下的历史备份包（wpvivid / ai1wm / updraft…）

    /** 只有自己：任何模式都不能把备份包自己打进去（否则越备越大） */
    const SELF_EXCLUDES = [
        'wp-content/uploads/wpbk-backups/*',
        'wp-content/uploads/wpbk-backups/.tmp/*',
    ];

    /** 主机/系统垃圾：不属于站点内容，任何模式都不打（.git 动辄几百 MB） */
    const ALWAYS_EXCLUDES = [
        '.private/*',
        '.git/*',
        '*/.git/*',
        '.svn/*',
        '.hg/*',
        'node_modules/*',
        '*/node_modules/*',
        '.DS_Store',
        'Thumbs.db',
        'desktop.ini',
    ];

    /** 可再生成：缓存、日志、依赖目录。精简/克隆不要，完整保留 */
    const REGEN_EXCLUDES = [
        'wp-content/cache/*',
        'wp-content/et-cache/*',
        'wp-content/litespeed/*',
        'wp-content/uploads/cache/*',
        'wp-content/uploads/wc-logs/*',
        'wp-content/debug.log',
        'wp-content/upgrade/*',
        'wp-content/upgrade-temp-backup/*',
        '*.log',
        '.git/*',
        'node_modules/*',
        '.DS_Store',
        'Thumbs.db',
    ];

    /**
     * 别人的备份包：备份里套备份等于白烧空间，恢复时还会把一堆旧包再解出来。
     * 所以「完整备份」也不打，只有用户明确勾「包含其他备份包」才进包。
     */
    const BACKUP_EXCLUDES = [
        'wp-content/wpvivid*',
        'wp-content/ai1wm-backups*',
        'wp-content/updraft*',
        'wp-content/wp-snapshots*',
        'wp-content/backups*',
        'wp-content/backup*',
        'wp-content/backupwordpress*',
        'wp-content/duplicator*',
        'wp-content/xcloner*',
        'wp-content/uploads/wpvivid*',
        'wp-content/uploads/backup*',
    ];

    /** 这些桶不打就恢复不出一个能跑的站，界面上锁死不可取消 */
    const REQUIRED_BUCKETS = [
        'wp-admin',
        'wp-includes',
        'wp-content/plugins',
        'wp-content/themes',
        'wp-content/mu-plugins',
    ];

    /**
     * 媒体回收站：插件把「判定未使用的图」移到这里等用户确认删除。
     * 它既不是运行需要的，也不该让备份包翻倍，所以任何模式默认都不打。
     * 用户确实要留（比如想抢救误判的图），在面板勾「包含媒体回收站」即可。
     */
    const TRASH_EXCLUDES = [
        'wp-content/.media-cleaner-*',
        'wp-content/*/.media-cleaner-*',
        'wp-content/uploads/.media-cleaner-*',
        'wp-content/media-cleaner-*',
        'wp-content/.wp-sweep*',
        'wp-content/.trash*',
    ];

    /** 是否把媒体回收站也打进包（面板开关） */
    public static $include_trash = false;

    /** 是否把别的插件的备份包也打进包（面板开关，默认不带） */
    public static $include_backups = false;

    /**
     * 用户自选目录范围：null = 不限（全部按模式规则）；
     * 数组 = 只打这些桶（外加必需桶）。空数组 = 只剩必需桶。
     */
    public static $picked = null;

    /** 光栅图（能生成 -WxH 缩略图的那种） */
    const RASTER_EXT = ['png', 'jpg', 'jpeg', 'webp', 'gif', 'avif', 'bmp', 'tif', 'tiff', 'ico'];

    /** 大件媒体：克隆包里也只按「页面引用」保留 */
    const HEAVY_EXT = ['mp4', 'webm', 'mov', 'm4v', 'pdf', 'doc', 'docx', 'xls', 'xlsx', 'zip', 'rar'];

    /** 归档压缩率（实测：已压缩媒体 ≈1，PHP/CSS/JS ≈0.3），用于「预计包体」 */
    const RATIO = [
        self::T_MEDIA   => 0.99,
        self::T_THUMB   => 0.99,
        self::T_SCALED  => 0.99,
        self::T_VIDEO   => 0.99,
        self::T_DOC     => 0.95,
        self::T_CORE    => 0.28,
        self::T_PLUGINS => 0.30,
        self::T_THEMES  => 0.30,
        self::T_CONFIG  => 0.35,
        self::T_CONTENT => 0.50,
        self::T_TRASH   => 0.99,
        self::T_OLDBK   => 0.99,
    ];

    public static function profiles()
    {
        return [
            'full'  => [
                'label' => '完整备份',
                'desc'  => '照原样整站打包：母版、插件、主题、核心、缓存、日志全带上。用于灾备与可继续编辑的还原点。',
                'roots' => ['*'],
                'types' => null, // null = 全都要
            ],
            'slim'  => [
                'label' => '精简备份',
                'desc'  => '站点原样能跑（插件/主题/核心都带），只砍可再生成的：缩略图、缓存、日志、别人的备份包。',
                'roots' => ['*'],
                'types' => null,
            ],
            'clone' => [
                'label' => '克隆包（最小）',
                'desc'  => '代码齐全能直接跑；uploads 里的 css/字体等运行时资源全带，图片按页面实际引用的尺寸逐张保留（不再压成一张），可另选是否补母版大图。',
                'roots' => ['*'],
                'types' => null,
            ],
        ];
    }

    /** 分类：只按路径判断，不做 IO */
    public static function classify($rel)
    {
        $rel = ltrim(str_replace('\\', '/', $rel), '/');
        $ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));

        if ($rel === 'wp-config.php' || preg_match('#^wp-config-[^/]+\.php$#', $rel)) {
            return self::T_CONFIG;
        }
        // 回收站/旧备份包要排在 uploads 之前判断，否则 uploads 下的这类目录会被当成普通媒体
        if (self::is_trash($rel)) {
            return self::T_TRASH;
        }
        if (self::is_backup($rel)) {
            return self::T_OLDBK;
        }
        if (strpos($rel, 'wp-content/uploads/') === 0) {
            if (preg_match('#-\d+x\d+\.(png|jpe?g|webp|gif|avif)$#i', $rel)) {
                return self::T_THUMB;
            }
            if (preg_match('#-scaled\.(png|jpe?g|webp)$#i', $rel)) {
                return self::T_SCALED;
            }
            if (in_array($ext, ['mp4', 'webm', 'mov', 'm4v'], true)) {
                return self::T_VIDEO;
            }
            if (in_array($ext, ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'zip', 'rar'], true)) {
                return self::T_DOC;
            }
            return self::T_MEDIA;
        }
        if (strpos($rel, 'wp-content/plugins/') === 0) {
            return self::T_PLUGINS;
        }
        if (strpos($rel, 'wp-content/themes/') === 0) {
            return self::T_THEMES;
        }
        if (strpos($rel, 'wp-content/') === 0) {
            if (strpos($rel, 'wp-content/languages/') === 0) {
                return self::T_CONTENT;
            }
            return self::T_CONTENT;
        }
        return self::T_CORE;
    }

    private static function matches(array $pats, $rel)
    {
        foreach ($pats as $pat) {
            if (fnmatch($pat, $rel, FNM_CASEFOLD)) {
                return true;
            }
            // 「wp-content/wpvivid*」「*.log」这类要能命中子目录
            if (substr($pat, -1) === '*' && strpos($rel, rtrim($pat, '*')) === 0) {
                return true;
            }
            if (substr($pat, 0, 2) === '*/' && fnmatch('*' . substr($pat, 1), $rel, FNM_CASEFOLD)) {
                return true;
            }
        }
        return false;
    }

    /** 是否必须排除（备份包自己） */
    public static function is_self($rel)
    {
        return self::matches(self::SELF_EXCLUDES, $rel);
    }

    /** 是否属于媒体回收站 */
    public static function is_trash($rel)
    {
        return self::matches(self::TRASH_EXCLUDES, $rel);
    }

    /** 是否属于「可再生成」 */
    public static function is_regen($rel)
    {
        return self::matches(self::REGEN_EXCLUDES, $rel);
    }

    /** 是否属于「别的插件的备份包」 */
    public static function is_backup($rel)
    {
        return self::matches(self::BACKUP_EXCLUDES, $rel);
    }

    /** 是否属于系统/主机垃圾（任何模式都不打） */
    public static function is_always($rel)
    {
        return self::matches(self::ALWAYS_EXCLUDES, $rel);
    }

    /** 桶级判断：桶名本身要能命中目录型规则（如 wp-content/cache/*） */
    private static function bucket_hit($bucket, array $pats)
    {
        return self::matches($pats, $bucket) || self::matches($pats, $bucket . '/__wpbk__');
    }

    /** 该桶是否属于「不打就跑不起来」 */
    public static function bucket_required($bucket)
    {
        if (in_array($bucket, self::REQUIRED_BUCKETS, true)) {
            return true;
        }
        // 根目录散文件（wp-config.php / index.php / .htaccess）与 wp-content 根散文件
        // （object-cache.php / advanced-cache.php）体量小却是启动必需，锁死不让取消
        if ($bucket === '#root' || $bucket === 'wp-content/#files') {
            return true;
        }
        // 其余单段桶（wp-admin / wp-includes / 根目录里的目录名）
        if (strpos($bucket, '/') === false) {
            return true;
        }
        // wp-content 根下的单文件（object-cache.php、advanced-cache.php）；目录不算必需，
        // 否则 wp-content/wpvividbackups 这类也会被误判成「不可取消」
        if (strpos($bucket, 'wp-content/') === 0
            && strpos(substr($bucket, 11), '/') === false
            && preg_match('#\.php$#i', $bucket)) {
            return true;
        }
        return false;
    }

    /**
     * 用户自选范围：picked 为 null 时不做限制；
     * 否则只放行 picked 里的桶（前缀匹配）+ 必需桶。
     */
    public static function in_scope($rel)
    {
        if (self::$picked === null) {
            return true;
        }
        $bucket = self::bucket($rel);
        if (self::bucket_required($bucket)) {
            return true;
        }
        foreach (self::$picked as $p) {
            $p = trim((string) $p, '/');
            if ($p === '' || strpos($p, '..') !== false) {
                continue;
            }
            if ($bucket === $p || strpos($bucket, $p . '/') === 0) {
                return true;
            }
        }
        return false;
    }

    /** 按模式过滤，返回是否要打包该文件 */
    public static function wanted($rel, $profile, $keep_set = null)
    {
        if (self::is_self($rel)) {
            return false;
        }
        if (self::is_always($rel)) {
            return false;
        }
        // 别的插件的备份包：备份里套备份等于白烧空间，任何模式默认都不带
        if (!self::$include_backups && self::is_backup($rel)) {
            return false;
        }
        // 媒体回收站：任何模式默认不带（否则 2 GB 垃圾让备份包翻倍）
        if (!self::$include_trash && self::is_trash($rel)) {
            return false;
        }
        // 用户自选目录之外的一律不打
        if (!self::in_scope($rel)) {
            return false;
        }
        // 完整备份：除了自己的备份目录，什么都照打（缓存和日志也在内）
        if ($profile === 'full' || !isset(self::profiles()[$profile])) {
            return true;
        }
        if (self::is_regen($rel)) {
            return false;
        }
        $type = self::classify($rel);

        // 精简：只砍缩略图衍生物；母版与 -scaled 都留（-scaled 是 WP 记录的主文件名，删了要改元数据）
        if ($profile === 'slim') {
            return $type !== self::T_THUMB;
        }

        // 克隆：代码/配置全留（不然恢复后跑不起来）；图片按页面实际引用的尺寸保留
        if ($profile === 'clone') {
            // 采集失败兜底（站上没什么可爬的页面 / 自请求互锁 / 前台 301）：
            // 宁可包大一点，也不能静默把媒体全丢了——那种包恢复后整站图片 404。
            if (is_array($keep_set) && !empty($keep_set['__wpbk_all_media__'])
                && strpos($rel, 'wp-content/uploads/') === 0) {
                return true;
            }
            $type = self::classify($rel);
            // uploads 下的 css/js/字体/json/map/svg 是插件或主题生成的运行时资源
            // （Elementor 的 post-<id>.css、WooCommerce 的样式、自定义字体都在这里）。
            // 它们体量小、丢了页面立刻变形，所以克隆包一律原样带，不走「引用清单」。
            if ($type === self::T_MEDIA || $type === self::T_THUMB || $type === self::T_SCALED) {
                $ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
                if (!in_array($ext, self::RASTER_EXT, true) && !in_array($ext, self::HEAVY_EXT, true)) {
                    return true;
                }
            }
            if (is_array($keep_set) && isset($keep_set[$rel])) {
                return true;
            }
            return !in_array($type, [self::T_MEDIA, self::T_THUMB, self::T_SCALED, self::T_VIDEO, self::T_DOC], true);
        }

        return true;
    }

    /** 遍历根目录，回调拿相对路径与大小 */
    public static function walk($roots, callable $cb)
    {
        foreach ($roots as $root) {
            $abs = ($root === '*') ? ABSPATH : (strpos($root, '/') === false && strpos($root, '*') === false
                ? WPBK_Util::abs($root) : null);

            if ($abs && !is_dir($abs) && file_exists($abs)) {
                $rel = WPBK_Util::rel($abs);
                $cb($rel, (int) filesize($abs));
                continue;
            }

            $pattern = $abs ? $abs : WPBK_Util::abs($root);
            $matches = glob($pattern, GLOB_BRACE);
            if (!$matches) {
                continue;
            }
            foreach ($matches as $m) {
                if (is_file($m)) {
                    $cb(WPBK_Util::rel($m), (int) filesize($m));
                    continue;
                }
                if (!is_dir($m)) {
                    continue;
                }
                self::walk_dir($m, $cb);
            }
        }
    }

    private static function walk_dir($dir, callable $cb)
    {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY
        );
        foreach ($it as $f) {
            /** @var SplFileInfo $f */
            if (!$f->isFile()) {
                continue;
            }
            $cb(WPBK_Util::rel($f->getPathname()), (int) $f->getSize());
        }
    }

    /**
     * 估算：返回 [文件数, 原始体积, 预计包体, 按类型统计, 目录明细]
     * $all 把「被排除的」也记下来，界面才能告诉用户「这个目录为什么没进包」。
     */
    public static function estimate($profile, $keep_set = null)
    {
        $cfg = self::profiles()[$profile] ?? self::profiles()['full'];
        $total = 0;
        $bytes = 0;
        $packed = 0;
        $by = [];
        $all = [];
        $trash = ['count' => 0, 'bytes' => 0];
        $old = ['count' => 0, 'bytes' => 0];
        self::walk($cfg['roots'], function ($rel, $size) use (&$total, &$bytes, &$packed, &$by, &$all, &$trash, &$old, $profile, $keep_set) {
            $k = self::bucket($rel);
            if (!isset($all[$k])) {
                $all[$k] = ['count' => 0, 'bytes' => 0, 'packed' => 0, 'skip' => 0, 'skip_bytes' => 0];
            }
            if (!self::wanted($rel, $profile, $keep_set)) {
                $all[$k]['skip']++;
                $all[$k]['skip_bytes'] += $size;
                // 被排除的大件单独计数，界面上要说清楚「为什么不进包」
                if (!self::$include_trash && self::is_trash($rel) && !self::is_self($rel)) {
                    $trash['count']++;
                    $trash['bytes'] += $size;
                } elseif (!self::$include_backups && self::is_backup($rel) && !self::is_self($rel)) {
                    $old['count']++;
                    $old['bytes'] += $size;
                }
                return;
            }
            $t = self::classify($rel);
            $total++;
            $bytes += $size;
            $pack = (int) round($size * (self::RATIO[$t] ?? 0.9));
            $packed += $pack;
            if (!isset($by[$t])) {
                $by[$t] = ['count' => 0, 'bytes' => 0];
            }
            $by[$t]['count']++;
            $by[$t]['bytes'] += $size;
            $all[$k]['count']++;
            $all[$k]['bytes'] += $size;
            $all[$k]['packed'] += $pack;
        });
        uasort($all, function ($a, $b) {
            return $b['bytes'] <=> $a['bytes'];
        });
        $dirs = [];
        foreach ($all as $k => $v) {
            if ($v['count'] === 0 && $v['skip'] === 0) {
                continue;
            }
            $meta = self::dir_meta($k);
            // 本插件自己的备份目录、系统垃圾：永远打不进去，列出来只会让人误以为能勾
            if ($v['count'] === 0 && in_array($meta['kind'], ['self', 'always'], true)) {
                continue;
            }
            $dirs[$k] = $v + $meta;
        }
        return [
            'count' => $total,
            'bytes' => $bytes,
            'packed' => $packed,
            'by_type' => $by,
            'top_dirs' => array_slice(array_filter($dirs, function ($v) {
                return $v['count'] > 0;
            }), 0, 8, true),
            'dirs' => $dirs,
            'trash' => $trash,
            'oldbackup' => $old,
        ];
    }

    /** 桶的性质：给界面决定「能不能取消 / 默认勾不勾」 */
    private static function dir_meta($bucket)
    {
        // 本插件备份 / 系统垃圾优先级最高：它们永远进不了包，不能标成「必需」误导用户
        if (self::bucket_hit($bucket, self::SELF_EXCLUDES)) {
            return ['kind' => 'self', 'required' => false];
        }
        if (self::bucket_hit($bucket, self::ALWAYS_EXCLUDES)) {
            return ['kind' => 'always', 'required' => false];
        }
        $required = self::bucket_required($bucket);
        $kind = 'optional';
        if ($required) {
            $kind = 'required';
        } elseif (self::bucket_hit($bucket, self::TRASH_EXCLUDES)) {
            $kind = 'trash';
        } elseif (self::bucket_hit($bucket, self::BACKUP_EXCLUDES)) {
            $kind = 'oldbackup';
        } elseif (self::bucket_hit($bucket, self::REGEN_EXCLUDES)) {
            $kind = 'regen';
        }
        return ['kind' => $kind, 'required' => $required];
    }

    /**
     * 体积归因用的目录桶（也是「自选目录」的勾选单位）：
     * - 根目录散文件 → #root（wp-config.php 等，必需）
     * - wp-content 根散文件 → wp-content/#files
     * - uploads 按二级目录（年/月等）；uploads 根散文件 → wp-content/uploads/#files
     * - 其余按 wp-content/xxx
     */
    public static function bucket($rel)
    {
        if (strpos($rel, '/') === false) {
            return '#root';
        }
        if (strpos($rel, 'wp-content/uploads/') === 0) {
            $rest = substr($rel, strlen('wp-content/uploads/'));
            return strpos($rest, '/') === false
                ? 'wp-content/uploads/#files'
                : 'wp-content/uploads/' . strtok($rest, '/');
        }
        $parts = explode('/', $rel);
        if ($parts[0] === 'wp-content') {
            return count($parts) >= 3 ? 'wp-content/' . $parts[1] : 'wp-content/#files';
        }
        return $parts[0];
    }

    /** 生成待打包清单（jsonl），返回文件路径 */
    public static function write_list($profile, $keep_set, $out_file)
    {
        $cfg = self::profiles()[$profile] ?? self::profiles()['full'];
        $fh = fopen($out_file, 'wb');
        $n = 0;
        self::walk($cfg['roots'], function ($rel, $size) use ($fh, &$n, $profile, $keep_set) {
            if (!self::wanted($rel, $profile, $keep_set)) {
                return;
            }
            fwrite($fh, json_encode(['r' => $rel, 's' => $size, 't' => self::classify($rel)]) . "\n");
            $n++;
        });
        fclose($fh);
        return $n;
    }
}
