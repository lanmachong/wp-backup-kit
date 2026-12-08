<?php
defined('ABSPATH') || exit;

/**
 * 引用采集：把站点真正渲染出来的图片抓出来，作为克隆包的唯一依据。
 *
 * 为什么不用数据库文本：
 *   实测同一个站，扫 DB 里的 URL 字符串只覆盖 629/933，按附件 ID 展开又膨胀到 2 GB。
 *   只有按页面渲染结果采（src/srcset/data-src/data-bg/内联 style/CSS url()）才准。
 */
class WPBK_Harvester
{
    const STATE_OPTION = 'wpbk_harvest_state';
    const CACHE_OPTION = 'wpbk_keep_cache';

    private $cap;
    private $timeout;

    public function __construct($cap = 1920, $timeout = 20)
    {
        $this->cap = (int) $cap;
        $this->timeout = (int) $timeout;
    }

    public function reset()
    {
        delete_option(self::STATE_OPTION);
    }

    public function state()
    {
        $s = get_option(self::STATE_OPTION);
        if (!is_array($s)) {
            $s = ['urls' => null, 'idx' => 0, 'refs' => [], 'refs_p' => [], 'pages' => 0, 'timeouts' => 0, 'done' => false, 'started' => time()];
        }
        return $s;
    }

    private function save(array $s)
    {
        update_option(self::STATE_OPTION, $s, false);
    }

    /** sitemap 优先，失败退回「首页 + 已发布内容固定链接」 */
    private function collect_urls()
    {
        $urls = [];
        $resp = wp_remote_get(home_url('/wp-sitemap.xml'), ['timeout' => $this->timeout, 'redirection' => 3]);
        if (!is_wp_error($resp) && wp_remote_retrieve_response_code($resp) === 200) {
            $body = wp_remote_retrieve_body($resp);
            preg_match_all('#<loc>([^<]+)</loc>#', $body, $m);
            $maps = $m[1];
            if ($maps && strpos($maps[0], 'wp-sitemap') !== false) {
                foreach ($maps as $map) {
                    $r = wp_remote_get($map, ['timeout' => $this->timeout]);
                    if (!is_wp_error($r) && wp_remote_retrieve_response_code($r) === 200) {
                        preg_match_all('#<loc>([^<]+)</loc>#', wp_remote_retrieve_body($r), $mm);
                        $urls = array_merge($urls, $mm[1]);
                    }
                }
            } else {
                $urls = $maps;
            }
        }
        if (!$urls) {
            $urls[] = home_url('/');
            $posts = get_posts([
                'post_type' => ['post', 'page', 'product', 'portfolio'],
                'post_status' => 'publish',
                'numberposts' => 300,
                'fields' => 'ids',
            ]);
            foreach ($posts as $id) {
                $urls[] = get_permalink($id);
            }
            $cats = get_terms(['taxonomy' => ['product_cat', 'category'], 'hide_empty' => true]);
            foreach ((array) $cats as $c) {
                if (!is_wp_error($c) && !empty($c->term_id)) {
                    $link = get_term_link($c);
                    if (!is_wp_error($link)) {
                        $urls[] = $link;
                    }
                }
            }
        }
        $urls = array_values(array_unique(array_filter($urls, function ($u) {
            return strpos($u, 'wp-sitemap') === false;
        })));
        return $urls;
    }

    /** 扫本地 CSS 里的 url()，补 HTML 采不到的背景图 */
    private function scan_local_css()
    {
        $refs = [];
        $roots = [
            WPBK_Util::uploads_dir() . '/*/*/*.css',
            WPBK_Util::uploads_dir() . '/*/*.css',
            WPBK_Util::uploads_dir() . '/*.css',
            WP_CONTENT_DIR . '/themes/*/*.css',
            WP_CONTENT_DIR . '/themes/*/css/*.css',
        ];
        foreach ($roots as $pat) {
            foreach (glob($pat) as $f) {
                if (!is_readable($f) || filesize($f) > 2 * 1024 * 1024) {
                    continue;
                }
                $css = (string) file_get_contents($f);
                if (!preg_match_all('#url\(\s*[\'"]?([^\'")]+)[\'"]?\s*\)#i', $css, $m)) {
                    continue;
                }
                foreach ($m[1] as $u) {
                    if (strpos($u, 'data:') === 0) {
                        continue;
                    }
                    $refs[] = $u;
                }
            }
        }
        return $refs;
    }

    public function harvest($batch = 8, $budget = 12.0)
    {
        $s = $this->state();
        if ($s['done']) {
            return ['done' => true, 'pages' => $s['pages'], 'refs' => count($s['refs'])];
        }
        if ($s['urls'] === null) {
            $s['urls'] = $this->collect_urls();
            $s['css_refs'] = $this->scan_local_css();
            $this->save($s);
            if (!$s['urls']) {
                $s['done'] = true;
                $this->save($s);
                return ['done' => true, 'pages' => 0, 'refs' => 0, 'error' => '没拿到任何 URL（sitemap 关闭且无已发布内容）'];
            }
        }

        $start = microtime(true);
        $consecutive_timeout = 0;
        $processed = 0;

        while ($processed < $batch && $s['idx'] < count($s['urls'])) {
            $url = $s['urls'][$s['idx']];
            $r = wp_remote_get($url, [
                'timeout' => $this->timeout,
                'redirection' => 3,
                'sslverify' => is_ssl(),
                'user-agent' => 'WPBK-Harvester/' . WPBK_VERSION,
            ]);
            if (is_wp_error($r)) {
                if ($r->get_error_message() === 'cURL error 28: Operation timed out' || stripos($r->get_error_message(), 'timed out') !== false) {
                    $s['timeouts']++;
                    $consecutive_timeout++;
                }
                $s['idx']++;
                $processed++;
                if ($consecutive_timeout >= 3) {
                    $this->save($s);
                    return [
                        'done' => false,
                        'pages' => $s['pages'],
                        'refs' => count($s['refs']),
                        'error' => '连续超时，说明这台机器只有 1 个 PHP 进程，自请求会互锁。请改用 WP-CLI 跑采集：wp wpbk harvest',
                    ];
                }
                continue;
            }
            $consecutive_timeout = 0;
            $s['pages']++;
            $this->parse_html(wp_remote_retrieve_body($r), $url, $s['refs'], $s['refs_p']);
            $s['idx']++;
            $processed++;
            if (microtime(true) - $start > $budget) {
                break;
            }
        }
        if ($s['idx'] >= count($s['urls'])) {
            $s['done'] = true;
            // 本地 CSS 的 url() 也并进引用集
            foreach ((array) ($s['css_refs'] ?? []) as $u) {
                $p = $this->url_to_rel($u);
                if ($p !== '' && file_exists(WPBK_Util::abs('wp-content/uploads/' . $p))) {
                    $s['refs'][$p] = 1;
                    $s['refs_p'][$p] = 1;
                }
            }
            unset($s['urls'], $s['css_refs']);
        }
        $this->save($s);
        return [
            'done' => $s['done'],
            'pages' => $s['pages'],
            'refs' => count($s['refs']),
            'progress' => $s['urls'] ? round($s['idx'] / max(1, count($s['urls'])) * 100) : 100,
        ];
    }

    private function parse_html($html, $url, array &$refs, array &$refs_p = null)
    {
        if (!$html) {
            return;
        }
        $html = str_replace(['\\/', '&#038;', '&amp;'], ['/', '&', '&'], $html);
        // 所有 uploads 下的资源引用（src/srcset/data-src/data-bg/style url() 都落在这里）
        $re = '~(?:https?:)?//[^"\'<>\s,()]+?/wp-content/uploads/[^"\'<>\s,()?#]+\.(?:png|jpe?g|webp|gif|svg|avif|mp4|pdf)~i';
        $re_rel = '~["\'(]((?:\.\./)*/?wp-content/uploads/[^"\'<>\s,()?#]+\.(?:png|jpe?g|webp|gif|svg|avif|mp4|pdf))~i';
        foreach ($this->scan_urls($re, $re_rel, $html) as $u) {
            $p = $this->url_to_rel($u);
            if ($p !== '') {
                $refs[$p] = 1;
            }
        }
        if (!is_array($refs_p)) {
            return;
        }
        // srcset 只是「响应式备选」，浏览器按视口挑，缺项会回退到 src；
        // 去掉 srcset/data-srcset 后再抓一遍 = 页面一定会请求的那些地址。
        $nos = preg_replace('#\b(?:data-)?srcset\s*=\s*(["\']).*?\1#is', '', $html);
        foreach ($this->scan_urls($re, $re_rel, (string) $nos) as $u) {
            $p = $this->url_to_rel($u);
            if ($p !== '') {
                $refs_p[$p] = 1;
            }
        }
    }

    /** 按两条正则捞 uploads 地址 */
    private function scan_urls($re, $re_rel, $html)
    {
        $found = [];
        if (preg_match_all($re, $html, $m)) {
            $found = array_merge($found, $m[0]);
        }
        if (preg_match_all($re_rel, $html, $m2)) {
            $found = array_merge($found, $m2[1]);
        }
        return $found;
    }

    /** URL 或相对路径 → uploads 相对路径（去掉域名、查询串、URL 编码） */
    private function url_to_rel($u)
    {
        $u = trim(str_replace(['\\/', '&#038;'], ['/', '&'], $u));
        $path = parse_url($u, PHP_URL_PATH);
        if (!$path) {
            $path = $u;
        }
        $path = urldecode($path);
        $pos = strpos($path, '/wp-content/uploads/');
        if ($pos === false) {
            return '';
        }
        return ltrim(substr($path, $pos + strlen('/wp-content/uploads/')), '/');
    }

    /** 页面「一定会请求」的引用（已剔除 srcset 备选尺寸） */
    public function refs_primary()
    {
        $s = $this->state();
        // 老采集状态里没有这个键：退化成全量引用（跟升级前一致）。
        // 注意键存在但为空数组时是真的「没有硬引用」，不能当成老状态。
        if (!array_key_exists('refs_p', $s)) {
            return array_keys((array) $s['refs']);
        }
        return array_keys((array) $s['refs_p']);
    }

    /** 已采集的引用集合（相对 uploads） */
    public function refs()
    {
        $s = $this->state();
        return array_keys((array) $s['refs']);
    }

    /** 采集是否已经跑完（含「跑了但一页没抓到」的情况） */
    public function is_done()
    {
        $s = $this->state();
        return !empty($s['done']);
    }

    /** 采集完成后缓存 keep_set，体检表就不必每次重爬一遍站 */
    public function cache(array $built, array $meta = [])
    {
        update_option(self::CACHE_OPTION, [
            'time' => time(),
            'ver' => WPBK_VERSION,
            'cap' => $this->cap,
            'host' => home_url(),
            'keep' => $built['keep'],
            'stats' => $built['stats'],
            'pages' => (int) ($meta['pages'] ?? 0),
            'refs' => (int) ($meta['refs'] ?? 0),
        ], false);
        return $built;
    }

    /** 读缓存；cap 或站点变了就视为失效（换域名/换限宽必须重采） */
    public static function cached($cap = 1920)
    {
        $c = get_option(self::CACHE_OPTION);
        if (!is_array($c) || empty($c['keep'])) {
            return null;
        }
        if ((int) ($c['cap'] ?? 0) !== (int) $cap) {
            return null;
        }
        if ((string) ($c['host'] ?? '') !== home_url()) {
            return null;
        }
        // 选图算法升级后旧清单要重采，否则新旧规则混用
        if ((string) ($c['ver'] ?? '') !== WPBK_VERSION) {
            return null;
        }
        return $c;
    }

    public static function clear_cache()
    {
        delete_option(self::CACHE_OPTION);
    }

    /**
     * 从引用集生成 keep_set。
     *
     * 原则：一个附件只带「页面一定会请求的那一张」，别把 srcset 里所有响应式尺寸全塞进来。
     * - src / CSS url() / data-bg 这类直接引用（refs_p）= 硬引用，缺了就是 404，必须带；
     * - srcset 里的其它尺寸只是浏览器按视口挑的备选，缺项时浏览器回退到 src，
     *   顶多清晰度降一档，不会坏图。全带上会让包体翻倍（实测一个站 262MB → 488MB）。
     *
     * $masters_cap > 0 时，额外给每个附件补一张可编辑的大图（母版/-scaled），
     * 供恢复后在编辑器里换尺寸用；默认 0 = 不补，包最小。
     */
    public function build_keep_set($masters_cap = 0)
    {
        $keep = [];
        $stats = ['picked' => 0, 'dropped' => 0, 'bytes' => 0, 'masters' => 0, 'missing' => 0, 'refs' => 0, 'primary' => 0];
        $primary = array_flip($this->refs_primary());
        $groups = [];      // base => ['refs' => [rel...], 'prim' => [rel...]]
        $loose = [];       // 视频/pdf/svg：直接带
        $refs = $this->refs();
        $stats['refs'] = count($refs);

        foreach ($refs as $rel) {
            $rel = ltrim((string) $rel, '/');
            // 兼容：万一把带前缀的地址塞进来（旧采集状态/手工导入），统一剥成 uploads 相对路径
            if (strpos($rel, 'wp-content/uploads/') === 0) {
                $rel = substr($rel, strlen('wp-content/uploads/'));
            }
            if ($rel === '') {
                continue;
            }
            if (!is_file(WPBK_Util::abs('wp-content/uploads/' . $rel))) {
                $stats['missing']++;   // 库里引用了但磁盘上本来就没有，恢复后必然是 404，先记账
                continue;
            }
            $ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
            if (!in_array($ext, ['png', 'jpg', 'jpeg', 'webp', 'gif', 'avif'], true)) {
                $loose[$rel] = true;   // 视频/PDF/SVG 不分尺寸，引用即带
                continue;
            }
            $base = $this->base_of($rel);
            $groups[$base]['refs'][] = $rel;
            if (isset($primary[$rel])) {
                $groups[$base]['prim'][] = $rel;
                $stats['primary']++;
            }
        }

        foreach ($loose as $rel => $_) {
            $keep['wp-content/uploads/' . $rel] = true;
            $stats['picked']++;
            $stats['bytes'] += (int) filesize(WPBK_Util::abs('wp-content/uploads/' . $rel));
        }

        foreach ($groups as $base => $g) {
            // 1.0.1 规则：页面引用到的尺寸**全部保留**（含 srcset 里的响应式尺寸）。
            // 这些图随后统一转 WebP 82，体积靠压缩降下来；只留一张会让 srcset 里其它尺寸 404。
            $cand = array_values(array_unique(array_merge($g['refs'], $this->siblings($base))));
            $picked = array_values(array_unique($g['refs']));
            foreach ($picked as $rel) {
                if ($rel === null) {
                    continue;
                }
                $keep['wp-content/uploads/' . $rel] = true;
                $stats['picked']++;
                $stats['bytes'] += (int) filesize(WPBK_Util::abs('wp-content/uploads/' . $rel));
            }
            $stats['dropped'] += max(0, count($cand) - count($picked));
        }

        if ($masters_cap > 0) {
            foreach (array_keys($groups) as $base) {
                $best = $this->pick_best($this->siblings($base), $masters_cap);
                if (!$best) {
                    continue;
                }
                $key = 'wp-content/uploads/' . $best;
                if (isset($keep[$key])) {
                    continue;
                }
                $keep[$key] = true;
                $stats['masters']++;
                $stats['bytes'] += (int) filesize(WPBK_Util::abs($key));
            }
        }
        return ['keep' => $keep, 'stats' => $stats];
    }

    /** 只在 srcset 出现、没有硬引用的附件：取宽度最小的那张（小屏必用，大屏回退到它也不变形） */
    private function pick_smallest(array $files)
    {
        $best = null;
        $bw = PHP_INT_MAX;
        foreach ($files as $rel) {
            $w = (int) (@getimagesize(WPBK_Util::abs('wp-content/uploads/' . $rel))[0] ?? 0);
            if ($w > 0 && $w < $bw) {
                $bw = $w;
                $best = $rel;
            }
        }
        return $best !== null ? $best : ($files ? $files[0] : null);
    }

    /**
     * 同目录下属于同一个附件的全部文件（母版 + -WxH + -scaled）。
     * 不用通配符拼 "*stem*"，那会把 banner-foo.png 误算进 foo.png。
     */
    private function siblings($base)
    {
        $dir = dirname($base);
        $stem = basename($base);
        $abs_dir = WPBK_Util::abs('wp-content/uploads/' . ($dir === '.' ? '' : $dir));
        if (!is_dir($abs_dir)) {
            return [];
        }
        $re = '#^' . preg_quote($stem, '#') . '(?:-\d+x\d+|-scaled)?\.(?:png|jpe?g|webp|gif|avif)$#i';
        $out = [];
        foreach ((array) scandir($abs_dir) as $name) {
            if ($name === '.' || $name === '..' || !preg_match($re, $name)) {
                continue;
            }
            $out[] = ($dir === '.' ? '' : $dir . '/') . $name;
        }
        return $out;
    }

    private function base_of($rel)
    {
        $dir = dirname($rel);
        $name = basename($rel);
        $stem = pathinfo($name, PATHINFO_FILENAME);
        $stem = preg_replace('#-\d+x\d+$#', '', $stem);
        $stem = preg_replace('#-scaled$#', '', $stem);
        return ($dir === '.' ? '' : $dir . '/') . $stem;
    }

    /** 候选里挑宽度最大的，但不超过 cap；全都超过则挑最小的 */
    private function pick_best(array $files, $cap = null)
    {
        $cap = $cap === null ? $this->cap : (int) $cap;
        $cands = [];
        foreach ($files as $rel) {
            $abs = WPBK_Util::abs('wp-content/uploads/' . $rel);
            $w = 0;
            $info = @getimagesize($abs);
            if ($info) {
                $w = (int) $info[0];
            }
            $cands[] = ['rel' => $rel, 'w' => $w, 's' => (int) @filesize($abs)];
        }
        if (!$cands) {
            return null;
        }
        $under = array_values(array_filter($cands, function ($c) use ($cap) {
            return $c['w'] > 0 && $c['w'] <= $cap;
        }));
        if ($under) {
            usort($under, function ($a, $b) {
                return $b['w'] <=> $a['w'];
            });
            return $under[0]['rel'];
        }
        usort($cands, function ($a, $b) {
            return $a['w'] <=> $b['w'];
        });
        return $cands[0]['rel'];
    }
}
