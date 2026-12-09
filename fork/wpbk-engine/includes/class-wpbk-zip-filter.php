<?php
/**
 * 接管 zip 打包：把「目录清单」展开成「文件清单」，按档位过滤后再交给 WPvivid 原生逻辑打包。
 *
 * 只做两件事：
 *   1. 过滤文件（原版不过滤）
 *   2. 可选把 no_compress 关掉，让 zip 内部真正做 deflate
 * 打包出来的仍是标准 zip，WPvivid 的恢复/迁移流程完全不用改。
 */

if (!defined('ABSPATH')) {
    return;
}

if (!class_exists('WPvivid_PclZip_Class_Ex')) {
    include_once WPVIVID_PLUGIN_DIR . '/includes/class-wpvivid-zipclass.php';
}

/**
 * 继承 WPvivid 实际使用的 Ex 版本，只在其前面插一层文件过滤。
 */
class WPBK_Zip_Filter extends WPvivid_PclZip_Class_Ex
{
    public function zip($name, $files, $options, $json_info = false)
    {
        if (WPBK_Pack::deflate()) {
            $options['compress']['no_compress'] = 0;
        }

        if (WPBK_Pack::mode() !== 'full') {
            $kept    = array();
            $skipped = 0;
            $bytes_skipped = 0;
            $bytes_kept    = 0;

            $all = $this->wpbk_expand($files);

            foreach ($all as $file) {
                $size = @filesize($file);
                if ($size === false) {
                    $size = 0;
                }
                if (WPBK_Pack::keep($file)) {
                    $kept[] = $file;
                    $bytes_kept += $size;
                } else {
                    $skipped++;
                    $bytes_skipped += $size;
                }
            }

            $this->wpbk_log(sprintf(
                '[打包档位:%s] %s 保留 %d 个文件 / %s，跳过 %d 个 / %s',
                WPBK_Pack::mode_label(),
                basename($name),
                count($kept),
                size_format($bytes_kept, 2),
                $skipped,
                size_format($bytes_skipped, 2)
            ));

            WPBK_Pack::add_stats($skipped, $bytes_skipped, count($kept), $bytes_kept);

            if (empty($kept)) {
                // 整包都被过滤掉了：写一个合法的空 zip（22 字节 EOCD），
                // 不能返回成功却留下不存在的文件，否则后续传输/校验会报错。
                $this->wpbk_log('[打包档位] 过滤后没有剩余文件，写入空包 ' . basename($name));
                @file_put_contents($name, "PK\x05\x06" . str_repeat("\x00", 18));
                return array('result' => WPVIVID_SUCCESS, 'file_data' => array(
                    'file_name' => basename($name),
                    'size'      => (int) @filesize($name),
                ));
            }

            $files = array_values($kept);
        }

        // 在包里留个记号，事后拆包能确认这份包是哪个档位打的
        if (is_array($json_info)) {
            $json_info['wpbk_pack_mode']     = WPBK_Pack::mode();
            $json_info['wpbk_pack_filtered'] = WPBK_Pack::mode() !== 'full' ? 1 : 0;
            $json_info['wpbk_pack_deflate']  = WPBK_Pack::deflate() ? 1 : 0;
        }

        return parent::zip($name, $files, $options, $json_info);
    }

    /**
     * 目录 → 文件列表；已是文件的直接保留。
     * 兼容 WPvivid 的上传缓存清单（_file_cache_N.txt）。
     */
    private function wpbk_expand($files)
    {
        $out = array();

        foreach ((array) $files as $entry) {
            if (is_dir($entry)) {
                $this->wpbk_walk($entry, $out);
            } elseif (is_file($entry)) {
                if (preg_match('#_file_cache_[0-9]+\.txt$#i', $entry)) {
                    $this->wpbk_read_cache($entry, $out);
                } else {
                    $out[] = $entry;
                }
            }
        }

        return $out;
    }

    private function wpbk_walk($dir, array &$out)
    {
        $handler = @opendir($dir);
        if ($handler === false) {
            return;
        }
        while (($filename = readdir($handler)) !== false) {
            if ($filename === '.' || $filename === '..') {
                continue;
            }
            $path = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . $filename;
            if (is_dir($path)) {
                if (!is_link($path)) {
                    $this->wpbk_walk($path, $out);
                }
            } elseif (is_file($path) && is_readable($path)) {
                $out[] = $path;
            }
        }
        @closedir($handler);
    }

    private function wpbk_read_cache($file, array &$out)
    {
        if (!is_readable($file)) {
            return;
        }
        $fh = @fopen($file, 'r');
        if (!$fh) {
            return;
        }
        while (($line = fgets($fh)) !== false) {
            $line = trim($line, "\r\n");
            if ($line !== '' && is_file($line)) {
                $out[] = $line;
            }
        }
        fclose($fh);
    }

    private function wpbk_log($message)
    {
        global $wpvivid_plugin;
        if (isset($wpvivid_plugin) && isset($wpvivid_plugin->wpvivid_log) && method_exists($wpvivid_plugin->wpvivid_log, 'WriteLog')) {
            $wpvivid_plugin->wpvivid_log->WriteLog($message, 'notice');
        }
    }
}
