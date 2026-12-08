<?php
defined('ABSPATH') || exit;

/**
 * 任务状态机：prepare → harvest → list → db → files → finalize
 * 每个 step 有时间预算，AJAX 反复调用推进，超时/中断都能从断点续。
 */
class WPBK_Job
{
    const OPTION = 'wpbk_job';

    public static function get()
    {
        $j = get_option(self::OPTION);
        return is_array($j) ? $j : null;
    }

    public static function save(array $j)
    {
        $j['hb'] = time(); // 心跳：每次写状态都刷新，用于识别僵尸任务
        update_option(self::OPTION, $j, false);
    }

    public static function clear()
    {
        delete_option(self::OPTION);
        WPBK_Util::unlock('job');
    }

    /** 只有真正在跑的阶段才算「占用」；done/error 是历史结果，不能拿来挡别的任务 */
    public static function active()
    {
        $j = self::get();
        if (!$j) {
            return null;
        }
        if (!in_array($j['phase'] ?? '', ['harvest', 'list', 'db', 'files', 'finalize'], true)) {
            return null;
        }
        // 30 分钟无心跳 = 僵尸任务（浏览器关了轮询、或恢复导库把备份时的任务状态带了回来）：
        // 自动清掉，不挡新的备份/恢复。跑着的任务每秒都在写状态，不会误伤。
        if (time() - (int) ($j['hb'] ?? 0) > 1800) {
            self::clear();
            WPBK_Util::log('清理僵尸备份任务状态（超 30 分钟无心跳）');
            return null;
        }
        return $j;
    }

    public static function start($profile, $cap = 1920, $include_trash = false, $pick = null, $include_backups = false, $snapshot = false)
    {
        if (!WPBK_Util::lock('job', 900)) {
            return new WP_Error('busy', '已有任务在跑，稍等或清理锁后再试');
        }
        $dir = WPBK_Util::ensure_backup_dir();
        $id = gmdate('Ymd-His') . '-' . substr(md5(uniqid('', true)), 0, 6);
        $archive = $dir . '/wpbk-' . $profile . '-' . $id . '.zip';
        $tmp = WPBK_Util::tmp_dir() . '/' . $id;

        $job = [
            'id' => $id,
            'profile' => $profile,
            // 恢复前快照：完成后登记为「恢复点」，恢复效果不满意时可一键回滚
            'snapshot' => (bool) $snapshot,
            'cap' => (int) $cap,
            'trash' => (bool) $include_trash,
            'backups' => (bool) $include_backups,
            // null = 全站；数组 = 用户勾选的目录桶
            'pick' => is_array($pick) ? array_values(array_filter(array_map(function ($p) {
                return trim((string) $p, "/ \t");
            }, $pick), 'strlen')) : null,
            'phase' => ($profile === 'clone') ? 'harvest' : 'list',
            'archive' => $archive,
            'tmp_db' => $tmp . '.sql.gz',
            'tmp_state' => $tmp . '.dbstate.json',
            'list_file' => $tmp . '.files.jsonl',
            'list_offset' => 0,
            'files_total' => 0,
            'files_done' => 0,
            'est_bytes' => 0,
            'done_bytes' => 0,
            'keep' => null,
            'stats' => [],
            'created' => time(),
            'error' => '',
        ];
        if ($profile === 'clone') {
            (new WPBK_Harvester($cap))->reset();
        }
        self::save($job);
        WPBK_Util::log('任务创建 ' . $id . ' 模式=' . $profile);
        return $job;
    }

    public static function step($budget = 12.0)
    {
        $job = self::get();
        if (!$job) {
            return ['error' => '没有进行中的任务'];
        }
        // 回收站/旧备份包/自选目录范围随任务走：分步请求不带参数也能保持一致
        WPBK_Scanner::$include_trash = !empty($job['trash']);
        WPBK_Scanner::$include_backups = !empty($job['backups']);
        WPBK_Scanner::$picked = isset($job['pick']) && is_array($job['pick']) ? $job['pick'] : null;
        $start = microtime(true);
        try {
            switch ($job['phase']) {
                case 'harvest':
                    $h = new WPBK_Harvester($job['cap']);
                    $r = $h->harvest(6, max(3, $budget / 2));
                    if (!empty($r['error'])) {
                        $job['error'] = $r['error'];
                        $job['phase'] = 'error';
                        self::save($job);
                        return self::status($job);
                    }
                    if ($r['done']) {
                        // 一页都没抓到 / 引用数为 0：多半是前台 301、自请求互锁或站点本来就空。
                        // 这种时候不能拿「空引用集」当真——否则克隆包会把 uploads 里的图全丢掉。
                        if ((int) $r['refs'] < 3) {
                            $built = [
                                'keep' => ['__wpbk_all_media__' => true],
                                'stats' => ['picked' => 0, 'dropped' => 0, 'bytes' => 0, 'masters' => 0,
                                            'missing' => 0, 'refs' => (int) $r['refs'], 'primary' => 0, 'fallback' => 1],
                            ];
                            WPBK_Util::log('采集只拿到 ' . (int) $r['refs'] . ' 个引用，改用「保留全部媒体」兜底');
                        } else {
                            $built = $h->build_keep_set((int) $job['cap']);
                        }
                        $job['keep'] = $built['keep'];
                        $job['stats']['harvest'] = ['pages' => $r['pages'], 'refs' => $r['refs']] + $built['stats'];
                        $job['phase'] = 'list';
                        // 顺手把清单缓存给体检页，省一次全站重爬
                        $h->cache($built, ['pages' => $r['pages'], 'refs' => $r['refs']]);
                        WPBK_Util::log('采集完成：' . $r['pages'] . ' 页 / ' . $r['refs'] . ' 引用 → 保留 '
                            . $built['stats']['picked'] . ' 个引用文件 + ' . (int) ($built['stats']['masters'] ?? 0)
                            . ' 张母版，' . WPBK_Util::bytes($built['stats']['bytes']));
                    }
                    self::save($job);
                    return self::status($job);

                case 'list':
                    $keep = is_array($job['keep']) ? $job['keep'] : null;
                    $n = WPBK_Scanner::write_list($job['profile'], $keep, $job['list_file']);
                    $est = WPBK_Scanner::estimate($job['profile'], $keep);
                    $job['files_total'] = $n;
                    $job['est_bytes'] = $est['bytes'];
                    $job['stats']['by_type'] = $est['by_type'];
                    $job['phase'] = 'db';
                    self::save($job);
                    WPBK_Util::log('清单生成：' . $n . ' 个文件 / ' . WPBK_Util::bytes($est['bytes']));
                    return self::status($job);

                case 'db':
                    $d = new WPBK_Dumper($job['profile'], $job['tmp_state'], $job['tmp_db']);
                    $r = $d->dump(min(10, $budget));
                    if ($r['done']) {
                        $job['stats']['db'] = ['tables' => $r['tables'], 'rows' => $r['rows'], 'bytes' => (int) @filesize($job['tmp_db'])];
                        $job['phase'] = 'files';
                        WPBK_Util::log('数据库导出完成：' . $r['tables'] . ' 表 / ' . $r['rows'] . ' 行 / ' . WPBK_Util::bytes((int) @filesize($job['tmp_db'])));
                    }
                    self::save($job);
                    return self::status($job);

                case 'files':
                    $job = self::process_files($job, $budget);
                    self::save($job);
                    return self::status($job);

                case 'finalize':
                    $job = self::finalize($job);
                    self::save($job);
                    return self::status($job);

                case 'done':
                    return self::status($job);

                case 'error':
                default:
                    return self::status($job);
            }
        } catch (Throwable $e) {
            $job['error'] = $e->getMessage();
            $job['phase'] = 'error';
            self::save($job);
            WPBK_Util::log('任务异常：' . $e->getMessage());
            return self::status($job);
        }
    }

    private static function process_files(array $job, $budget)
    {
        $arch = (new WPBK_Archiver($job['archive']))->open();
        $needles = WPBK_Url::needles();
        $host_re = WPBK_Url::host_regex();
        $fh = fopen($job['list_file'], 'rb');
        if (!$fh) {
            throw new RuntimeException('待打包清单丢失');
        }
        fseek($fh, (int) $job['list_offset']);
        $start = microtime(true);
        $processed = 0;
        while (($line = fgets($fh)) !== false) {
            $e = json_decode(trim($line), true);
            if (!is_array($e)) {
                continue;
            }
            $abs = WPBK_Util::abs($e['r']);
            if (!is_file($abs)) {
                WPBK_Util::log('跳过丢失文件：' . $e['r']);
            } elseif (self::is_text_asset($e['r'])) {
                // 前端资源里的绝对地址也要换成占位符：uploads 里的 Elementor css、
                // 主题生成的 json、svg 内的 xlink:href，漏一处就是一条指向源站的死链。
                // 只替换数据类文本；.php 一律不动（主题模板里的输出不会被恢复端替换回来）。
                $raw = @file_get_contents($abs);
                $enc = $raw === false ? false : WPBK_Url::encode($raw, $needles, $host_re);
                if ($enc === false || $enc === $raw) {
                    $arch->add_file($e['r'], $abs);
                } else {
                    $arch->add_string($e['r'], $enc, (int) filesize($abs));
                    $job['url_files'] = (int) ($job['url_files'] ?? 0) + 1;
                }
                $job['done_bytes'] += (int) $e['s'];
            } else {
                $arch->add_file($e['r'], $abs);
                $job['done_bytes'] += (int) $e['s'];
            }
            $job['files_done']++;
            $processed++;
            $job['list_offset'] = ftell($fh);
            if (microtime(true) - $start > $budget || $processed >= 400) {
                break;
            }
        }
        $eof = feof($fh);
        fclose($fh);

        if ($eof || $job['files_done'] >= $job['files_total']) {
            $job['phase'] = 'finalize';
        }
        // 每步都把已写字节记下来，方便 UI 显示真实进度
        $job['archive_bytes'] = $arch->size();
        return $job;
    }

    /** 需要做 URL 占位符替换的前端文本资源（.php 永不替换：运行时不会走恢复端还原） */
    private static function is_text_asset($rel)
    {
        static $max = 4194304; // 4MB：再大就不进内存，直接流式塞进包
        $ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
        if (!in_array($ext, ['css', 'json', 'html', 'htm', 'js', 'xml', 'svg', 'txt'], true)) {
            return false;
        }
        $abs = WPBK_Util::abs($rel);
        $size = @filesize($abs);
        return $size !== false && $size > 0 && $size <= $max;
    }

    private static function finalize(array $job)
    {
        $arch = (new WPBK_Archiver($job['archive']))->open();
        $already = array_column($arch->entries(), 'n');
        if (is_file($job['tmp_db']) && !in_array('db.sql.gz', $already, true)) {
            $arch->add_file('db.sql.gz', $job['tmp_db']);
        }
        $entries = $arch->entries();
        $files = [];
        foreach ($entries as $e) {
            if ($e['n'] === 'manifest.json' || $e['n'] === 'db.sql.gz') {
                continue;
            }
            $files[] = [
                'p' => $e['n'],
                's' => (int) $e['s'],
                'c' => sprintf('%08x', $e['c']),
                't' => WPBK_Scanner::classify($e['n']),
            ];
        }
        $verify = self::verify_refs($job, $entries);
        $notes = self::notes($job);
        if (is_array($verify)) {
            $notes[] = $verify['missing_count'] === 0
                ? '引用自检通过：采集到的 ' . $verify['expected'] . ' 个页面引用文件全部在包内。'
                : '引用自检：' . $verify['missing_count'] . ' 个页面引用文件未能进包（例：'
                    . implode('、', array_slice($verify['missing'], 0, 3)) . '），恢复后这些地址会 404。';
        }
        $manifest = [
            'format' => 'wpbk-zip',
            'version' => WPBK_VERSION,
            'profile' => $job['profile'],
            'created' => date('c'),
            // 三档备份都不打包用户表：恢复端据此跳过账号写回，恢复完仍是本站原管理员
            'users' => false,
            'placeholder' => WPBK_Url::MARK,
            'site' => [
                'url' => home_url(),
                'name' => wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES),
                'wp' => get_bloginfo('version'),
                'php' => PHP_VERSION,
                'uploads' => WPBK_Util::uploads_dir(),
            ],
            'db' => $job['stats']['db'] ?? [],
            'counts' => ['files' => count($files), 'bytes' => $job['done_bytes']],
            'files' => $files,
            'harvest' => $job['stats']['harvest'] ?? null,
            'verify' => $verify,
            'scope' => [
                'include_trash' => !empty($job['trash']),
                'include_backups' => !empty($job['backups']),
                'picked' => is_array($job['pick']) ? $job['pick'] : null,
            ],
            'notes' => $notes,
        ];
        $size = $arch->finish($manifest);

        // 清理中间件
        @unlink($job['tmp_db']);
        @unlink($job['tmp_state']);
        @unlink($job['list_file']);

        $hist = get_option('wpbk_history', []);
        array_unshift($hist, [
            'file' => basename($job['archive']),
            'path' => $job['archive'],
            'profile' => $job['profile'],
            'size' => $size,
            'time' => time(),
            'files' => count($files),
            'db' => $job['stats']['db'] ?? [],
            'snapshot' => !empty($job['snapshot']),
        ]);
        update_option('wpbk_history', array_slice($hist, 0, 10), false);

        // 恢复前快照：登记为恢复点（存文件，恢复覆盖 wp_options 也不会丢）
        if (!empty($job['snapshot'])) {
            WPBK_Restore::set_point($job['archive'], $size);
        }

        $job['phase'] = 'done';
        $job['archive_bytes'] = $size;
        WPBK_Util::log('备份完成 ' . basename($job['archive']) . ' ' . WPBK_Util::bytes($size));
        WPBK_Util::unlock('job');
        return $job;
    }

    /**
     * 引用完整性自检：采集到的每一个引用文件，最后是否真的进了包。
     * 克隆包最怕的就是「页面要的图没进包」，这一步把答案写进 manifest，
     * 恢复页和体检页都能直接读，不用等人肉发现 404。
     */
    private static function verify_refs(array $job, array $entries)
    {
        $keep = is_array($job['keep'] ?? null) ? $job['keep'] : [];
        if (!$keep) {
            return null;
        }
        $have = [];
        foreach ($entries as $e) {
            $have[$e['n']] = true;
        }
        unset($keep['__wpbk_all_media__']);
        if (!$keep) {
            return null;
        }
        $missing = [];
        foreach ($keep as $rel => $_) {
            if (!isset($have[$rel])) {
                $missing[] = $rel;
            }
        }
        $out = [
            'expected' => count($keep),
            'in_pack' => count($keep) - count($missing),
            'missing_count' => count($missing),
            'missing' => array_slice($missing, 0, 20),
        ];
        if ($missing) {
            WPBK_Util::log('引用自检：' . count($missing) . ' 个引用文件未进包，例：' . implode('、', array_slice($missing, 0, 3)));
        }
        return $out;
    }

    private static function notes(array $job)
    {
        $n = [];
        if ($job['profile'] === 'clone') {
            $n[] = '克隆包代码齐全（核心/插件/主题），可直接还原成能跑的站。';
            $n[] = '每个附件只带「页面一定会请求的那一张」（src / 内联 style / uploads 内 CSS 的 url() 这类硬引用）；srcset 里的其它响应式尺寸不重复进包——浏览器缺项时会回退到这张，包体不会翻倍。';
            if (!empty($job['stats']['harvest']['fallback'])) {
                $n[] = '注意：这次页面引用采集只拿到 ' . (int) ($job['stats']['harvest']['refs'] ?? 0)
                    . ' 个地址（站点没内容、前台 301 或自请求互锁），已自动改为「保留 uploads 下全部媒体」，避免恢复后整站图片 404。';
            }
            $n[] = 'uploads 下的 css/js/字体/json/svg 等运行时资源一律带上（Elementor 的 post-<id>.css 就在 uploads/elementor/css），否则页面会掉样式。';
            if (!empty($job['cap'])) {
                $n[] = '另按你的选择为每个附件补了一张 ≤' . (int) $job['cap'] . 'px 的母版大图，便于恢复后在编辑器里换尺寸。';
            } else {
                $n[] = '未补母版原图：包最小；若恢复后还要改图/放大，请勾「母版大图」重打一次。';
            }
        }
        if ($job['profile'] === 'slim') {
            $n[] = '插件/主题/核心都在包内，站点可直接还原运行。';
            $n[] = '已剔除缩略图（-WxH），恢复后执行 wp media regenerate 重建；母版与 -scaled 主图保留。';
            $n[] = '已剔除缓存、日志、其他备份包，以及翻译索引/任务队列等可重建表。';
        }
        if ($job['profile'] === 'full') {
            $n[] = '整站原样打包，含缓存与日志。仅排除本插件自己的备份目录。';
        }
        if (empty($job['trash'])) {
            $n[] = '已排除「媒体回收站」（Media Cleaner 等插件把判定未使用的图挪出去的私有目录）。'
                . '这些图前端没有引用；若想一并备份，请在面板勾选「包含媒体回收站」后重跑。';
        } else {
            $n[] = '按你的选择，媒体回收站也打进了包内。';
        }
        if (empty($job['backups'])) {
            $n[] = '已排除其他插件的备份包（wpvivid / All-in-One WP Migration / UpdraftPlus 等）。'
                . '备份里套备份只会让包体翻倍，恢复时还会把旧包再解一遍。';
        } else {
            $n[] = '按你的选择，其他插件的备份包也打进了包内。';
        }
        if (is_array($job['pick'])) {
            $n[] = $job['pick']
                ? '按自选目录范围打包：' . implode('、', array_slice($job['pick'], 0, 12))
                    . (count($job['pick']) > 12 ? ' 等 ' . count($job['pick']) . ' 个目录' : '')
                    . '（插件/主题/核心等必需目录始终包含）。'
                : '按自选目录范围打包：只含必需目录（插件/主题/核心/配置），已取消全部可选目录。';
        }
        if (!empty($job['snapshot'])) {
            $n[] = '这是恢复前自动快照：登记为恢复点后才能开始恢复。恢复效果不满意时，可在面板「恢复前快照」卡片一键回到这个状态。';
        }
        return $n;
    }

    public static function status(array $job)
    {
        $pct = 0;
        if ($job['phase'] === 'done') {
            $pct = 100;
        } elseif ($job['phase'] === 'files' && $job['files_total'] > 0) {
            $pct = min(99, (int) floor($job['files_done'] / $job['files_total'] * 100));
        } elseif ($job['phase'] === 'harvest') {
            $pct = 5;
        } elseif ($job['phase'] === 'list') {
            $pct = 10;
        } elseif ($job['phase'] === 'db') {
            $pct = 15;
        } elseif ($job['phase'] === 'finalize') {
            $pct = 99;
        } elseif ($job['phase'] === 'error') {
            $pct = 100;
        }
        return [
            'phase' => $job['phase'],
            'progress' => $pct,
            'files_total' => (int) $job['files_total'],
            'files_done' => (int) $job['files_done'],
            'bytes' => (int) ($job['archive_bytes'] ?? $job['done_bytes']),
            'est_bytes' => (int) $job['est_bytes'],
            'error' => (string) $job['error'],
            'stats' => $job['stats'],
            'archive' => basename((string) $job['archive']),
            'profile' => $job['profile'],
            'snapshot' => !empty($job['snapshot']),
            'log' => WPBK_Util::tail_log(12),
        ];
    }

    /** 手工中止 */
    public static function abort()
    {
        $job = self::get();
        if (!$job) {
            return;
        }
        @unlink($job['archive']);
        @unlink($job['archive'] . '.state');
        @unlink($job['archive'] . '.entries');
        @unlink($job['tmp_db']);
        @unlink($job['tmp_state']);
        @unlink($job['list_file']);
        self::clear();
        WPBK_Util::log('任务已中止');
    }
}
