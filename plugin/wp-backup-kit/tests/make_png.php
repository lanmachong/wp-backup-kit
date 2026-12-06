<?php
/** 生成最小合法 PNG（纯色），用于离线测试尺寸挑选 */
function mkpng($path, $w, $h)
{
    $raw = '';
    $row = str_repeat("\x00", $w * 3 + 1); // filter byte + 全黑像素
    for ($y = 0; $y < $h; $y++) {
        $raw .= $row;
    }
    $idat = gzcompress($raw, 9);
    $chunk = function ($type, $data) {
        return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    };
    $png = "\x89PNG\r\n\x1a\n"
        . $chunk('IHDR', pack('NNCCCCC', $w, $h, 8, 2, 0, 0, 0))
        . $chunk('IDAT', $idat)
        . $chunk('IEND', '');
    @mkdir(dirname($path), 0777, true);
    file_put_contents($path, $png);
    return $png;
}
