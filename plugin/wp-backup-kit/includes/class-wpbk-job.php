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
                        $built = $h->build_keep_set();
                        $job['keep'] = $built['keep'];
                        $job['stats']['harvest'] = ['pages' => $r['pages'], 'refs' => $r['refs']] + $built['stats'];
                        $job['phase'] = 'list';
                        // 顺手把清单缓存给体检页，省一次全站重爬
                        $h->cache($built, ['pages' => $r['pages'], 'refs' => $r['refs']]);
                        WPBK_Util::log('采集完成：' . $r['pages'] . ' 页 / ' . $r['refs'] . ' 引用 → 保留 ' . $built['stats']['picked'] . ' 张，' . WPBK_Util::bytes($built['stats']['bytes']));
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
        $manifest = [
            'format' => 'wpbk-zip',
            'version' => WPBK_VERSION,
            'profile' => $job['profile'],
            'created' => date('c'),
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
            'scope' => [
                'include_trash' => !empty($job['trash']),
                'include_backups' => !empty($job['backups']),
                'picked' => is_array($job['pick']) ? $job['pick'] : null,
            ],
            'notes' => self::notes($job),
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

    private static function notes(array $job)
    {
        $n = [];
        if ($job['profile'] === 'clone') {
            $n[] = '克隆包代码齐全（核心/插件/主题），可直接还原成能跑的站；图片只含前端被引用的那一张（限宽 ' . (int) $job['cap'] . 'px）。';
            $n[] = '恢复后请执行「修剪附件元数据」，否则 srcset 仍会指向不存在的尺寸。';
            $n[] = '不含母版原图：此包不能用于后续放大、改尺寸或重新裁切。';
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
