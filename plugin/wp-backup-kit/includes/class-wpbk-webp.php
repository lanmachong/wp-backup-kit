<?php
/**
 * WebP 转码引擎（1.0.1）
 *
 * 只在「克隆」档使用：JPEG / PNG / 静态 GIF → WebP 82，不留原图。
 * 设计原则：
 *  - 转成功才改引用（映射表驱动），转失败/不划算的一律保留原文件原名 → 永远不会断链
 *  - 转完必须回读校验：能解码、宽高与原图一致，否则丢弃 webp 保留原图
 *  - 主机不支持 WebP 时整体不转，只在结果里报数，绝不改任何文件名
 */
defined('ABSPATH') || exit;

class WPBK_WebP
{
    /** 目标质量（SPEC 2.1） */
    const QUALITY = 82;

    /** 超过这个像素数不转，避免 1 张图吃满内存 */
    const MAX_PIXELS = 48000000; // 48MP

    /** 可转的源扩展名 */
    const SRC_EXT = ['jpg', 'jpeg', 'png', 'gif', 'bmp', 'tif', 'tiff'];

    /** 转出来比原图大超过这个比例，就放弃转码（保留原图更小） */
    const WORSE_RATIO = 1.02;

    private static $engine = false;

    /** 探测引擎：imagick | gd | null */
    public static function engine()
    {
        if (self::$engine !== false) {
            return self::$engine;
        }
        self::$engine = null;
        if (class_exists('Imagick')) {
            try {
                $fmts = @Imagick::queryFormats('WEBP');
                if (is_array($fmts) && !empty($fmts)) {
                    self::$engine = 'imagick';
                }
            } catch (Throwable $e) {
                // 继续尝试 GD
            }
        }
        if (!self::$engine && function_exists('imagewebp') && function_exists('imagecreatefromstring')) {
            $info = function_exists('gd_info') ? @gd_info() : [];
            if (!empty($info['WebP Support'])) {
                self::$engine = 'gd';
            }
        }
        return self::$engine;
    }

    public static function supported()
    {
        return self::engine() !== null;
    }

    /** 该 uploads 相对路径是否属于「会被转」的类型（只看扩展名，不做 IO） */
    public static function convertible($rel)
    {
        $ext = strtolower(pathinfo((string) $rel, PATHINFO_EXTENSION));
        return in_array($ext, self::SRC_EXT, true);
    }

    /** 转码后的相对路径：只换扩展名 */
    public static function target_rel($rel)
    {
        $rel = (string) $rel;
        return preg_replace('/\.(jpe?g|png|gif|bmp|tiff?)$/i', '.webp', $rel);
    }

    /**
     * 单文件转码。$src 绝对路径，$dst 绝对路径（目录不存在会创建）。
     * 返回 ['ok'=>bool, 'note'=>string, 'bytes'=>int, 'w'=>int, 'h'=>int]
     */
    public static function convert($src, $dst, $quality = self::QUALITY)
    {
        if (!is_file($src)) {
            return self::fail('源文件不存在');
        }
        $engine = self::engine();
        if (!$engine) {
            return self::fail('主机不支持 WebP');
        }
        $info = @getimagesize($src);
        if (!$info || empty($info[0]) || empty($info[1])) {
            return self::fail('无法识别图片');
        }
        $w = (int) $info[0];
        $h = (int) $info[1];
        if ($w * $h > self::MAX_PIXELS) {
            return self::fail('像素过大（' . $w . 'x' . $h . '）');
        }
        $src_bytes = (int) @filesize($src);

        wp_mkdir_p(dirname($dst));
        if (is_file($dst)) {
            @unlink($dst);
        }

        $ok = false;
        if ($engine === 'imagick') {
            try {
                $im = new Imagick($src);
                // 多帧（动图）不转：转成静态会让轮播/表情变死图
                if ($im->getNumberImages() > 1) {
                    $im->clear();
                    return self::fail('动图不转');
                }
                $im->setImageFormat('webp');
                $im->setImageCompressionQuality((int) $quality);
                // PNG 的透明通道在 WebP 里是 alpha，无需特殊处理；去掉元数据省体积
                $im->stripImage();
                $ok = (bool) $im->writeImage($dst);
                $im->clear();
                $im->destroy();
            } catch (Throwable $e) {
                $ok = false;
            }
        } else {
            $raw = @file_get_contents($src);
            $img = $raw !== false ? @imagecreatefromstring($raw) : false;
            if ($img) {
                if (!imageistruecolor($img) && function_exists('imagepalettetotruecolor')) {
                    @imagepalettetotruecolor($img);
                }
                $ok = (bool) @imagewebp($img, $dst, (int) $quality);
                @imagedestroy($img);
            }
        }

        if (!$ok || !is_file($dst) || (int) @filesize($dst) < 64) {
            @unlink($dst);
            return self::fail('编码失败');
        }

        // 回读校验：能解码 + 宽高一致
        $chk = @getimagesize($dst);
        if (!$chk || (int) $chk[0] !== $w || (int) $chk[1] !== $h) {
            @unlink($dst);
            return self::fail('校验失败（尺寸不符或无法解码）');
        }

        $dst_bytes = (int) @filesize($dst);
        // 小图转 webp 反而更大：保留原图，不改名（引用侧天然一致）
        if ($src_bytes > 0 && $dst_bytes > $src_bytes * self::WORSE_RATIO) {
            @unlink($dst);
            return self::fail('转码后更大，保留原图');
        }

        return ['ok' => true, 'note' => '', 'bytes' => $dst_bytes, 'w' => $w, 'h' => $h];
    }

    private static function fail($note)
    {
        return ['ok' => false, 'note' => $note, 'bytes' => 0, 'w' => 0, 'h' => 0];
    }

    /**
     * 文本里的图片引用改名。$map = ['wp-content/uploads/2026/12/foo.jpg' => '.../foo.webp', ...]
     *
     * 只替换 map 里明确存在的路径，绝不做全局扩展名替换——转失败的文件必须保持原引用。
     * 用「正则找候选 + 后缀索引查表」而不是「拿几千个键逐个 str_replace」：
     *  - 完整 URL、站内路径、uploads 相对路径（2025/01/x.jpg）、裸文件名（sizes[].file）
     *    四种形态都能命中，靠后缀索引覆盖，一次 O(1)
     *  - 命中只替换「尾部这段路径」，前缀一律原样保留：
     *    否则 __WPBK_HOME__/wp-content/uploads/a.jpg 会被整段吞掉，域名占位符丢失，
     *    恢复时这段地址再也改不回目标站。
     *  - JSON 的 \/ 转义形态按原样还原为 \/ 形式
     */
    public static function rewrite($text, array $map, $idx = null)
    {
        if ($text === '' || empty($map)) {
            return $text;
        }
        $pattern = '#[A-Za-z0-9_\-./\\\\%\x{4e00}-\x{9fa5}]+\.(?:jpe?g|png|gif|bmp|tiff?)#iu';
        if (!preg_match_all($pattern, $text, $m)) {
            return $text;
        }
        if ($idx === null) {
            $idx = self::basename_index($map);
        }
        $out = '';
        $last = 0;
        foreach ($m[0] as $hit) {
            $pos = strpos($text, $hit, $last);
            if ($pos === false) {
                continue;
            }
            $out .= substr($text, $last, $pos - $last);
            $last = $pos + strlen($hit);
            $out .= self::resolve_hit($hit, $idx);
        }
        $out .= substr($text, $last);
        return $out;
    }

    /**
     * 建「后缀索引」：把每个映射键的各级后缀都收进去，
     * 这样 2025/01/x.jpg、x.jpg、uploads/2025/01/x.jpg 都能直接查到新值。
     * 同名文件（不同月份同名）扩展名改法一致，冲突无副作用。
     */
    public static function basename_index(array $map)
    {
        $idx = [];
        foreach ($map as $old => $new) {
            $old = (string) $old;
            $new = (string) $new;
            if ($old === '' || $new === '') {
                continue;
            }
            if (!isset($idx[$old])) {
                $idx[$old] = $new;
            }
            $len = strlen($old);
            for ($i = 0; $i < $len; $i++) {
                if ($old[$i] !== '/') {
                    continue;
                }
                $suf = substr($old, $i + 1);
                // 新值与旧值只有扩展名不同，同一偏移切出来的后缀必然对应
                if ($suf !== '' && !isset($idx[$suf])) {
                    $idx[$suf] = substr($new, $i + 1);
                }
            }
        }
        return $idx;
    }

    /** 单个候选串查表：最长命中优先；只替换尾部路径，保留前缀（域名占位符） */
    private static function resolve_hit($hit, array $idx)
    {
        $escaped = strpos($hit, '\\/') !== false;
        $plain = $escaped ? str_replace('\\/', '/', $hit) : $hit;

        $probe = $plain;
        $new = null;
        $guard = 0;
        while ($guard++ < 32) {
            if (isset($idx[$probe])) {
                $new = $idx[$probe];
                break;
            }
            $p = strpos($probe, '/');
            if ($p === false) {
                break;
            }
            $probe = substr($probe, $p + 1);
            if ($probe === '') {
                break;
            }
        }
        if ($new === null) {
            return $hit;
        }
        // 命中的是 $probe 这一段（在 $hit 里处于末尾），前缀原样留下
        $tail = $escaped ? str_replace('/', '\\/', $probe) : $probe;
        $keep = strlen($hit) - strlen($tail);
        $prefix = $keep > 0 ? substr($hit, 0, $keep) : '';
        $repl = $escaped ? str_replace('/', '\\/', (string) $new) : (string) $new;
        return $prefix . $repl;
    }

    /** 自检：造一张小图转一遍，验证引擎可用 */
    public static function selftest()
    {
        $engine = self::engine();
        if (!$engine) {
            return ['ok' => false, 'engine' => null, 'note' => '主机不支持 WebP（Imagick 与 GD 均不可用）'];
        }
        $dir = WPBK_Util::tmp_dir() . '/webp-selftest';
        wp_mkdir_p($dir);
        $src = $dir . '/src.png';
        $dst = $dir . '/dst.webp';

        $made = false;
        if ($engine === 'imagick') {
            try {
                $im = new Imagick();
                $im->newImage(64, 32, new ImagickPixel('#ff5e2b'));
                $im->setImageFormat('png');
                $made = (bool) $im->writeImage($src);
                $im->clear();
            } catch (Throwable $e) {
                $made = false;
            }
        }
        if (!$made && function_exists('imagecreatetruecolor')) {
            $img = @imagecreatetruecolor(64, 32);
            if ($img) {
                $c = @imagecolorallocate($img, 255, 94, 43);
                @imagefilledrectangle($img, 0, 0, 63, 31, $c);
                $made = (bool) @imagepng($img, $src);
                @imagedestroy($img);
            }
        }
        if (!$made) {
            return ['ok' => false, 'engine' => $engine, 'note' => '无法生成测试图'];
        }

        $r = self::convert($src, $dst, self::QUALITY);
        @unlink($src);
        @unlink($dst);
        return [
            'ok' => !empty($r['ok']),
            'engine' => $engine,
            'note' => !empty($r['ok'])
                ? '支持 quality ' . self::QUALITY . ' 写入，回读校验通过'
                : ('转码失败：' . $r['note']),
        ];
    }
}
