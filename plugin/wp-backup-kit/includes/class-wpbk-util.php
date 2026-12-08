<?php
defined('ABSPATH') || exit;

/**
 * 路径、单位、锁、日志、临时目录等基础工具。
 */
class WPBK_Util
{
    public static function on_activate()
    {
        self::ensure_backup_dir();
        if (!wp_next_scheduled('wpbk_cleanup')) {
            wp_schedule_event(time() + 3600, 'daily', 'wpbk_cleanup');
        }
    }

    public static function ensure_backup_dir()
    {
        $dir = WPBK_BACKUP_DIR;
        if (!is_dir($dir)) {
            wp_mkdir_p($dir);
        }
        // 备份包不能被公网直接下载，只允许插件自己读
        if (!file_exists($dir . '/index.php')) {
            @file_put_contents($dir . '/index.php', "<?php // Silence is golden.\n");
        }
        if (!file_exists($dir . '/.htaccess')) {
            @file_put_contents($dir . '/.htaccess', "Require all denied\nDeny from all\n");
        }
        return $dir;
    }

    public static function tmp_dir()
    {
        $dir = self::ensure_backup_dir() . '/.tmp';
        if (!is_dir($dir)) {
            wp_mkdir_p($dir);
        }
        return $dir;
    }

    /** 字节数转可读单位 */
    public static function bytes($n)
    {
        $n = (float) $n;
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = 0;
        while ($n >= 1024 && $i < count($units) - 1) {
            $n /= 1024;
            $i++;
        }
        return ($i === 0 ? (int) $n : round($n, $i === 1 ? 0 : 1)) . ' ' . $units[$i];
    }

    /** 相对 ABSPATH 的路径，统一用正斜杠 */
    public static function rel($abs)
    {
        $abs = str_replace('\\', '/', $abs);
        $base = str_replace('\\', '/', ABSPATH);
        if (strpos($abs, $base) === 0) {
            return ltrim(substr($abs, strlen($base)), '/');
        }
        return $abs;
    }

    public static function abs($rel)
    {
        return rtrim(str_replace('\\', '/', ABSPATH), '/') . '/' . ltrim(str_replace('\\', '/', $rel), '/');
    }

    /** uploads 相对路径（例如 2026/10/a.png），非 uploads 返回空串 */
    public static function uploads_rel($abs)
    {
        $rel = self::rel($abs);
        $pre = 'wp-content/uploads/';
        return strpos($rel, $pre) === 0 ? substr($rel, strlen($pre)) : '';
    }

    public static function uploads_dir()
    {
        $u = wp_get_upload_dir();
        return rtrim(str_replace('\\', '/', $u['basedir']), '/');
    }

    /**
     * 备份包占用空间。
     * 不查 disk_free_space()：它返回整个文件系统分区，共享主机上所有站点共用，
     * 与面板给出的配额无关，显示出来只会误导，所以只报自己实际占了多少。
     */
    public static function space()
    {
        $dir = self::ensure_backup_dir();
        $free = @disk_free_space(WP_CONTENT_DIR);
        $total = @disk_total_space(WP_CONTENT_DIR);
        return [
            'backups' => self::dir_size($dir),
            'free' => $free === false ? 0 : (int) $free,
            'total' => $total === false ? 0 : (int) $total,
        ];
    }

    /** 目录内文件合计（递归；备份目录文件不多，代价可接受） */
    public static function dir_size($dir)
    {
        if (!is_dir($dir)) {
            return 0;
        }
        $sum = 0;
        foreach (new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY
        ) as $f) {
            /** @var SplFileInfo $f */
            if ($f->isFile()) {
                $sum += (int) $f->getSize();
            }
        }
        return $sum;
    }


    /** 简单互斥锁：同一时刻只允许一个任务写包 */
    public static function lock($name, $ttl = 300)
    {
        $key = 'wpbk_lock_' . $name;
        $cur = get_option($key);
        if ($cur && (time() - (int) $cur) < $ttl) {
            return false;
        }
        update_option($key, time(), false);
        return true;
    }

    public static function unlock($name)
    {
        delete_option('wpbk_lock_' . $name);
    }

    public static function log($msg)
    {
        $f = self::ensure_backup_dir() . '/wpbk.log';
        if (file_exists($f) && filesize($f) > 2 * 1024 * 1024) {
            @rename($f, $f . '.1');
        }
        @file_put_contents($f, '[' . date('Y-m-d H:i:s') . '] ' . $msg . PHP_EOL, FILE_APPEND);
    }

    public static function tail_log($lines = 80)
    {
        $f = self::ensure_backup_dir() . '/wpbk.log';
        if (!file_exists($f)) {
            return [];
        }
        $size = filesize($f);
        $fh = fopen($f, 'rb');
        $read = min($size, 64 * 1024);
        fseek($fh, -$read, SEEK_END);
        $buf = fread($fh, $read);
        fclose($fh);
        $all = preg_split('/\r\n|\n/', trim((string) $buf));
        return array_slice($all, -$lines);
    }

    /** 删除目录内过期临时文件 */
    public static function clean_tmp($older_than = 86400)
    {
        $dir = self::tmp_dir();
        foreach ((array) glob($dir . '/*') as $f) {
            if (is_file($f) && (time() - filemtime($f)) > $older_than) {
                @unlink($f);
            }
        }
    }
}
