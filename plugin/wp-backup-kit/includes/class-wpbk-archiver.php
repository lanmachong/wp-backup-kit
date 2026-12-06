<?php
defined('ABSPATH') || exit;

/**
 * 流式 ZIP 写入器（STORE，不压缩）。
 *
 * 为什么不用 ZipArchive：
 *  - addFile 会把整个文件读进内存，4096px 的大图直接把 memory_limit 打满
 *  - 无法单遍顺序写，中断后只能整包重来
 *
 * 这里用「本地头 + 数据 + 数据描述符 + 尾部中央目录」的写法：
 *  - 内存恒定（1MB 缓冲）
 *  - 每写完一个文件就落一条 entry 记录，可断点续传
 *  - 产出的仍是标准 zip，任何解压工具都能打开检查
 */
class WPBK_Archiver
{
    const FLAG_DATA_DESC = 0x0008;
    const FLAG_UTF8      = 0x0800;
    const METHOD_STORE   = 0;
    const METHOD_DEFLATE = 8;

    /** 超过这个大小就不进内存压缩（避免打满 memory_limit） */
    const DEFLATE_MAX = 4194304;

    /** 值得压缩的文本类扩展名；图片/视频/字体/zip 一律 STORE */
    const DEFLATE_EXT = [
        'php', 'html', 'htm', 'css', 'js', 'json', 'txt', 'xml', 'svg', 'md',
        'po', 'pot', 'sql', 'map', 'csv', 'yml', 'yaml', 'ini', 'scss', 'sass',
        'less', 'ts', 'jsx', 'tsx', 'dist', 'htaccess', 'conf', 'xmlrpc',
    ];

    private $path;
    private $state_path;
    private $entries_path;
    private $fh;
    private $offset = 0;
    private $closed = true;

    public function __construct($path)
    {
        $this->path = $path;
        $this->state_path = $path . '.state';
        $this->entries_path = $path . '.entries';
    }

    public function open()
    {
        $this->offset = 0;
        if (file_exists($this->state_path)) {
            $st = json_decode((string) @file_get_contents($this->state_path), true);
            if (is_array($st) && isset($st['offset'])) {
                $this->offset = (int) $st['offset'];
            }
        }
        $this->fh = @fopen($this->path, 'r+b');
        if (!$this->fh) {
            $this->fh = @fopen($this->path, 'wb');
        }
        if (!$this->fh) {
            throw new RuntimeException('无法写入备份文件：' . $this->path);
        }
        // 上次中断可能停在半个文件，回退到最后一个完整 entry
        if (filesize($this->path) > $this->offset) {
            ftruncate($this->fh, $this->offset);
        }
        fseek($this->fh, $this->offset);
        $this->closed = false;
        return $this;
    }

    public function size()
    {
        return $this->offset;
    }

    private function put($data)
    {
        $len = strlen($data);
        $w = 0;
        while ($w < $len) {
            $n = fwrite($this->fh, substr($data, $w));
            if ($n === false || $n === 0) {
                throw new RuntimeException('写入失败，可能磁盘已满');
            }
            $w += $n;
        }
        $this->offset += $len;
        return $len;
    }

    private function dos_time($ts)
    {
        $d = getdate($ts);
        $time = ($d['hours'] << 11) | ($d['minutes'] << 5) | (int) ($d['seconds'] / 2);
        $date = (($d['year'] - 1980) << 9) | ($d['mon'] << 5) | $d['mday'];
        return [$time, $date];
    }

    private function local_header($name, $mtime, $size = 0, $crc = 0, $use_desc = false, $method = self::METHOD_STORE)
    {
        [$t, $d] = $this->dos_time($mtime);
        $flags = self::FLAG_UTF8 | ($use_desc ? self::FLAG_DATA_DESC : 0);
        $h = pack('VvvvvvVVVvv', 0x04034b50, 20, $flags, $method, $t, $d,
            $use_desc ? 0 : $crc, $use_desc ? 0 : $size, $use_desc ? 0 : $size,
            strlen($name), 0);
        $this->put($h . $name);
    }

    private function descriptor($crc, $csize, $size = null)
    {
        $size = $size === null ? $csize : $size;
        $this->put(pack('VVVV', 0x08074b50, $crc, $csize, $size));
    }

    private static function compressible($name)
    {
        if ($name === 'db.sql.gz' || substr($name, -3) === '.gz') {
            return false;
        }
        return in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::DEFLATE_EXT, true);
    }

    public function add_string($name, $data, $mtime = null)
    {
        $mtime = $mtime ?: time();
        $size = strlen($data);
        if ($size > 1024 && function_exists('gzdeflate')) {
            $packed = gzdeflate($data, 6);
            if ($packed !== false && strlen($packed) < $size * 0.95) {
                return $this->write_deflated($name, $data, $packed, $mtime);
            }
        }
        $crc = crc32($data);
        $start = $this->offset;
        $this->local_header($name, $mtime, $size, $crc, false);
        $this->put($data);
        $this->record($name, $crc, $size, $mtime, $start, self::METHOD_STORE, $size);
        return $size;
    }

    /** 已压缩好的数据：写头 + 压缩流 + 描述符 */
    private function write_deflated($name, $raw, $packed, $mtime)
    {
        $crc = crc32($raw);
        $osize = strlen($raw);
        $csize = strlen($packed);
        $start = $this->offset;
        $this->local_header($name, $mtime, 0, 0, true, self::METHOD_DEFLATE);
        $this->put($packed);
        $this->descriptor($crc, $csize, $osize);
        $this->record($name, $crc, $osize, $mtime, $start, self::METHOD_DEFLATE, $csize);
        return $csize;
    }

    public function add_file($name, $abs)
    {
        if (!is_readable($abs)) {
            throw new RuntimeException('读不到文件：' . $abs);
        }
        $size = (int) filesize($abs);
        $mtime = (int) filemtime($abs) ?: time();

        // 文本类小文件就地 deflate：PHP/CSS/JS 实测能压到三成，媒体一律 STORE
        if ($size > 0 && $size <= self::DEFLATE_MAX && self::compressible($name) && function_exists('gzdeflate')) {
            $raw = @file_get_contents($abs);
            if ($raw !== false && strlen($raw) === $size) {
                $packed = gzdeflate($raw, 6);
                if ($packed !== false && strlen($packed) < $size * 0.95) {
                    return $this->write_deflated($name, $raw, $packed, $mtime);
                }
            }
            unset($raw, $packed);
        }

        $start = $this->offset;
        $this->local_header($name, $mtime, 0, 0, true);

        $h = hash_init('crc32b');
        $fh = fopen($abs, 'rb');
        $written = 0;
        while (!feof($fh)) {
            $buf = fread($fh, 1048576);
            if ($buf === false || $buf === '') {
                break;
            }
            hash_update($h, $buf);
            $this->put($buf);
            $written += strlen($buf);
        }
        fclose($fh);
        $crc = hexdec(hash_final($h));
        $this->descriptor($crc, $written, $written);
        $this->record($name, $crc, $written, $mtime, $start, self::METHOD_STORE, $written);
        return $written;
    }

    private function record($name, $crc, $size, $mtime, $start, $method = self::METHOD_STORE, $csize = null)
    {
        $line = json_encode([
            'n' => $name, 'c' => $crc, 's' => $size, 'm' => $mtime, 'o' => $start,
            'me' => $method, 'cs' => $csize === null ? $size : $csize,
        ]) . "\n";
        @file_put_contents($this->entries_path, $line, FILE_APPEND);
        @file_put_contents($this->state_path, json_encode(['offset' => $this->offset]));
    }

    public function entries()
    {
        if (!file_exists($this->entries_path)) {
            return [];
        }
        $out = [];
        $fh = fopen($this->entries_path, 'rb');
        while (($line = fgets($fh)) !== false) {
            $e = json_decode($line, true);
            if (is_array($e)) {
                $out[] = $e;
            }
        }
        fclose($fh);
        return $out;
    }

    /** 写中央目录并收尾；manifest 作为最后一个 entry */
    public function finish(array $manifest)
    {
        $json = json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->add_string('manifest.json', $json);

        $entries = $this->entries();
        $cd_start = $this->offset;
        $count = 0;
        foreach ($entries as $e) {
            [$t, $d] = $this->dos_time((int) $e['m']);
            $name = $e['n'];
            $method = (int) ($e['me'] ?? self::METHOD_STORE);
            $csize = (int) ($e['cs'] ?? $e['s']);
            $this->put(pack('VvvvvvvVVVvvvvvVV',
                0x02014b50, 20, 20, self::FLAG_UTF8 | self::FLAG_DATA_DESC, $method, $t, $d,
                (int) $e['c'], $csize, (int) $e['s'],
                strlen($name), 0, 0, 0, 0, 0, (int) $e['o']
            ) . $name);
            $count++;
        }
        $cd_size = $this->offset - $cd_start;
        $this->put(pack('VvvvvVVv', 0x06054b50, 0, 0, $count, $count, $cd_size, $cd_start, 0));
        fclose($this->fh);
        $this->closed = true;
        @unlink($this->state_path);
        @unlink($this->entries_path);
        return $this->offset;
    }

    /** 只读：列出 zip 内的条目（自己解析中央目录，不依赖 zip 扩展） */
    public static function list_entries($path)
    {
        if (!file_exists($path)) {
            return [];
        }
        $size = filesize($path);
        $fh = fopen($path, 'rb');
        $tail = 64 * 1024;
        fseek($fh, max(0, $size - $tail));
        $buf = fread($fh, $tail);
        $pos = strrpos($buf, pack('V', 0x06054b50));
        if ($pos === false) {
            fclose($fh);
            return [];
        }
        $eocd = unpack('Vsig/vdisk/vcddisk/vn1/vn2/Vcdsize/Vcdoff/vclen', substr($buf, $pos, 22));
        $cd_off = $eocd['cdoff'];
        fseek($fh, $cd_off);
        $out = [];
        for ($i = 0; $i < $eocd['n2']; $i++) {
            $h = fread($fh, 46);
            if (strlen($h) < 46) {
                break;
            }
            $e = unpack('Vsig/vmade/vneed/vflag/vmethod/vt/vd/Vcrc/Vcsize/Vsize/vnlen/velen/vclen/vdisk/viattr/Vxattr/Voff', $h);
            $name = $e['nlen'] ? fread($fh, $e['nlen']) : '';
            if ($e['elen']) {
                fseek($fh, $e['elen'], SEEK_CUR);
            }
            if ($e['clen']) {
                fseek($fh, $e['clen'], SEEK_CUR);
            }
            $out[] = [
                'name' => $name, 'size' => $e['size'], 'crc' => $e['crc'], 'offset' => $e['off'],
                'csize' => $e['csize'], 'method' => $e['method'], 'mtime' => ($e['d'] << 16) | $e['t'],
            ];
        }
        fclose($fh);
        return $out;
    }

    /**
     * 流式解出单个条目到目标文件：deflate 边读边 inflate，整包不进内存。
     * 返回写入字节数，失败返回 false。
     */
    public static function extract_to($zip, array $e, $dest, $chunk = 262144)
    {
        $fh = fopen($zip, 'rb');
        if (!$fh) {
            return false;
        }
        fseek($fh, (int) $e['offset']);
        $h = fread($fh, 30);
        if (strlen($h) < 30) {
            fclose($fh);
            return false;
        }
        $hdr = unpack('Vsig/vneed/vflag/vmethod/vt/vd/Vcrc/Vcsize/Vsize/vnlen/velen', $h);
        fseek($fh, $hdr['nlen'] + $hdr['elen'], SEEK_CUR);

        $dir = dirname($dest);
        if (!is_dir($dir)) {
            wp_mkdir_p($dir);
        }
        $out = fopen($dest, 'wb');
        if (!$out) {
            fclose($fh);
            return false;
        }

        $left = (int) $e['csize'];
        $method = (int) $e['method'];
        $ctx = $method === self::METHOD_DEFLATE ? inflate_init(ZLIB_ENCODING_RAW) : null;
        $written = 0;
        while ($left > 0) {
            $buf = fread($fh, min($chunk, $left));
            if ($buf === '' || $buf === false) {
                break;
            }
            $left -= strlen($buf);
            if ($method === self::METHOD_DEFLATE) {
                $raw = inflate_add($ctx, $buf, ZLIB_SYNC_FLUSH);
                if ($raw === false) {
                    fclose($fh);
                    fclose($out);
                    @unlink($dest);
                    return false;
                }
                if ($raw !== '') {
                    $written += fwrite($out, $raw);
                }
            } else {
                $written += fwrite($out, $buf);
            }
        }
        if ($method === self::METHOD_DEFLATE) {
            $raw = inflate_add($ctx, '', ZLIB_FINISH);
            if (is_string($raw) && $raw !== '') {
                $written += fwrite($out, $raw);
            }
        }
        fclose($out);
        fclose($fh);
        return $written;
    }

    /** 从 zip 中央目录直接取某条目内容（只用于 manifest 这种小文件） */
    public static function read_entry($path, $want)
    {
        $fh = fopen($path, 'rb');
        foreach (self::list_entries($path) as $e) {
            if ($e['name'] !== $want) {
                continue;
            }
            fseek($fh, $e['offset']);
            $h = fread($fh, 30);
            $hdr = unpack('Vsig/vneed/vflag/vmethod/vt/vd/Vcrc/Vcsize/Vsize/vnlen/velen', $h);
            fseek($fh, $hdr['nlen'] + $hdr['elen'], SEEK_CUR);
            $raw = $e['size'] ? fread($fh, $e['size']) : '';
            fclose($fh);
            if ((int) $hdr['method'] === self::METHOD_DEFLATE && $raw !== '') {
                $out = @gzinflate($raw);
                return $out === false ? $raw : $out;
            }
            return $raw;
        }
        fclose($fh);
        return null;
    }
}
