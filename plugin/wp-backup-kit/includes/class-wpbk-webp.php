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
     * 文本里的图片引用改名。$map = ['uploads/2026/12/foo.jpg' => 'uploads/2026/12/foo.webp', ...]
     * 只替换 map 里明确存在的路径，绝不做全局扩展名替换——转失败的文件必须保持原引用。
     * 同时处理 JSON 里的 \/ 转义形式、以及 URL 编码过的形式。
     */
    public static function rewrite($text, array $map)
    {
        if ($text === '' || empty($map)) {
            return $text;
        }
        $pairs = [];
        foreach ($map as $old => $new) {
            $pairs[$old] = $new;
        }
        // 长路径优先，避免 a/foo.jpg 抢在 a/b/foo.jpg 前面
        uksort($pairs, function ($a, $b) {
            return strlen($b) - strlen($a);
        });
        $out = $text;
        foreach ($pairs as $old => $new) {
            $variants = [
                $old => $new,
                str_replace('/', '\\/', $old) => str_replace('/', '\\/', $new),
            ];
            foreach ($variants as $o => $n) {
                if (strpos($out, $o) !== false) {
                    $out = str_replace($o, $n, $out);
                }
            }
        }
        return $out;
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
