<?php
defined('ABSPATH') || exit;

class WPBK_CLI
{
    public static function init()
    {
        WP_CLI::add_command('wpbk', __CLASS__);
    }

    /**
     * 体检：各模式体积预估
     *
     * ## OPTIONS
     * [--profile=<profile>]
     * : full | slim | clone | all（默认 all）
     * [--cap=<px>]
     * : 克隆包按哪个限宽读缓存，默认 1920
     * [--dirs]
     * : 顺带打印每个目录桶的体积与性质
     */
    public function scan($args, $assoc)
    {
        $only = $assoc['profile'] ?? 'all';
        $cap = (int) ($assoc['cap'] ?? 0);
        $hcache = WPBK_Harvester::cached($cap);
        foreach (WPBK_Scanner::profiles() as $key => $p) {
            if ($only !== 'all' && $only !== $key) {
                continue;
            }
            if ($key === 'clone' && !$hcache) {
                WP_CLI::log(sprintf('%-8s %-10s 未采集：先跑 wp wpbk harvest', $key, $p['label']));
                continue;
            }
            $est = WPBK_Scanner::estimate($key, $key === 'clone' ? $hcache['keep'] : null);
            WP_CLI::log(sprintf('%-8s %-10s %6d 个文件  原始 %s  预计包体 %s', $key, $p['label'], $est['count'], WPBK_Util::bytes($est['bytes']), WPBK_Util::bytes($est['packed'])));
            foreach ($est['by_type'] as $t => $v) {
                WP_CLI::log(sprintf('         └ %-10s %5d 个  %s', $t, $v['count'], WPBK_Util::bytes($v['bytes'])));
            }
            if (isset($assoc['dirs'])) {
                foreach ($est['dirs'] as $d => $v) {
                    WP_CLI::log(sprintf('         %-46s %6d 个  %10s  [%s%s]', $d, $v['count'], WPBK_Util::bytes($v['bytes']), $v['kind'], $v['skip'] ? ' / 跳过 ' . $v['skip'] : ''));
                }
            }
            if (!empty($est['oldbackup']['count'])) {
                WP_CLI::log(sprintf('         (已排除其他备份包 %d 个 / %s)', $est['oldbackup']['count'], WPBK_Util::bytes($est['oldbackup']['bytes'])));
            }
        }
    }

    /**
     * 采集前端引用（克隆包用）
     *
     * ## OPTIONS
     * [--cap=<px>]
     * : 额外补母版大图的最大边，0 = 不补（默认 0）
     */
    public function harvest($args, $assoc)
    {
        $cap = (int) ($assoc['cap'] ?? 0);
        $h = new WPBK_Harvester($cap);
        $h->reset();
        $guard = 0;
        do {
            $r = $h->harvest(10, 20);
            if (!empty($r['error'])) {
                WP_CLI::error($r['error']);
            }
            WP_CLI::log(sprintf('已抓 %d 页 / %d 条引用', $r['pages'], $r['refs']));
            if (++$guard > 500) {
                WP_CLI::error('页数异常，已停止');
            }
        } while (!$r['done']);

        $built = $h->build_keep_set($cap);
        $h->cache($built, ['pages' => $r['pages'], 'refs' => $r['refs']]);
        $bytes = 0;
        foreach ($built['keep'] as $rel => $_) {
            $abs = WPBK_Util::abs($rel);
            $bytes += is_file($abs) ? filesize($abs) : 0;
        }
        WP_CLI::success(sprintf('保留 %d 个页面引用文件 + %d 张母版，共 %s；接着跑 wp wpbk scan 看整包体积', $built['stats']['picked'], (int) ($built['stats']['masters'] ?? 0), WPBK_Util::bytes($bytes)));
    }

    /**
     * 生成备份包
     *
     * ## OPTIONS
     * [--profile=<profile>]
     * : full | slim | clone（默认 slim）
     * [--cap=<px>]
     * : 克隆包额外补母版大图的最大边（默认 0 = 不补）
     * [--include-trash]
     * : 把媒体回收站（Media Cleaner 私有目录）也打进包，默认不打
     * [--include-backups]
     * : 把 wpvivid / All-in-One 等旧备份包也打进包，默认不打
     * [--pick=<dirs>]
     * : 只备份这些目录桶，逗号分隔（如 uploads/2026,wp-content/uploads）；缺省 = 全站
     */
    public function backup($args, $assoc)
    {
        $profile = $assoc['profile'] ?? 'slim';
        $cap = (int) ($assoc['cap'] ?? 0);
        $pick = isset($assoc['pick'])
            ? array_values(array_filter(array_map('trim', explode(',', (string) $assoc['pick']))))
            : null;
        WPBK_Job::clear();
        $job = WPBK_Job::start($profile, $cap, isset($assoc['include-trash']), $pick, isset($assoc['include-backups']));
        if (is_wp_error($job)) {
            WP_CLI::error($job->get_error_message());
        }
        $last = '';
        while (true) {
            $s = WPBK_Job::step(20);
            $line = sprintf('[%s] %d%%  %d/%d 文件  %s', $s['phase'], $s['progress'], $s['files_done'], $s['files_total'], WPBK_Util::bytes($s['bytes']));
            if ($line !== $last) {
                WP_CLI::log($line);
                $last = $line;
            }
            if (in_array($s['phase'], ['done', 'error'], true)) {
                if ($s['phase'] === 'error') {
                    WP_CLI::error($s['error']);
                }
                WP_CLI::success('备份完成：' . $s['archive'] . ' ' . WPBK_Util::bytes($s['bytes']));
                return;
            }
        }
    }

    public function status()
    {
        $job = WPBK_Job::get();
        if (!$job) {
            WP_CLI::log('空闲');
            return;
        }
        WP_CLI::log(wp_json_encode(WPBK_Job::status($job), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }

    public function abort()
    {
        WPBK_Job::abort();
        WP_CLI::success('已中止');
    }

    /**
     * 恢复备份包
     *
     * ## OPTIONS
     * <file>
     * : 备份包文件名（在 wp-content/uploads/wpbk-backups 下）
     * [--no-files]
     * : 只导数据库，不覆盖文件
     * [--no-db]
     * : 只覆盖文件，不导数据库
     * [--with-config]
     * : 连 wp-config.php 一起恢复（换站时慎用）
     * [--reset]
     * : 重置式恢复——先删掉包里没有的旧文件与旧表再导入（旧主题/插件/媒体不在包里就会被清掉）
     * [--replace-admin]
     * : 用包里的账号密码替换本站管理员（默认保留本站账号密码与登录状态）
     * [--yes]
     * : 跳过确认
     */
    public function restore($args, $assoc)
    {
        $path = WPBK_BACKUP_DIR . '/' . basename($args[0]);
        if (!is_file($path)) {
            WP_CLI::error('文件不存在：' . $path);
        }
        $opts = [
            'files' => !isset($assoc['no-files']),
            'db' => !isset($assoc['no-db']),
            'config' => isset($assoc['with-config']),
            'reset' => isset($assoc['reset']),
            'replace_admin' => isset($assoc['replace-admin']),
        ];
        WP_CLI::confirm('恢复会用这个包覆盖本站' . ($opts['files'] ? '文件和' : '') . ($opts['db'] ? '数据库' : '')
            . ($opts['reset'] ? '，【重置式】会先删掉包里没有的旧文件与旧表' : '')
            . '，继续？', $assoc);
        WPBK_Restore::clear();
        $s = WPBK_Restore::start($path, $opts);
        if (is_wp_error($s)) {
            WP_CLI::error($s->get_error_message());
        }
        while (true) {
            $r = WPBK_Restore::step(15);
            WP_CLI::log(sprintf('[%s] %d%%  文件 %d/%d  SQL %d 条', $r['phase'], $r['progress'], $r['written'], $r['total'], $r['db_stmts']));
            if (in_array($r['phase'], ['done', 'error'], true)) {
                if ($r['errs']) {
                    WP_CLI::warning('文件异常 ' . count($r['errs']) . ' 个：' . implode(' | ', array_slice($r['errs'], 0, 3)));
                }
                if ($r['db_errs']) {
                    WP_CLI::warning('SQL 报错 ' . count($r['db_errs']) . ' 条：' . implode(' | ', array_slice($r['db_errs'], 0, 3)));
                }
                if ($r['phase'] === 'error') {
                    WP_CLI::error('恢复失败');
                }
                if (!empty($r['note'])) {
                    WP_CLI::log($r['note']);
                }
                WP_CLI::success('恢复完成：' . $r['written'] . ' 个文件，' . $r['db_stmts'] . ' 条 SQL');
                return;
            }
        }
    }

    /**
     * 校验备份包完整性
     *
     * ## OPTIONS
     * <file>
     * : 备份包文件名
     */
    public function verify($args)
    {
        $path = WPBK_BACKUP_DIR . '/' . basename($args[0]);
        if (!is_file($path)) {
            WP_CLI::error('文件不存在：' . $path);
        }
        $entries = WPBK_Archiver::list_entries($path);
        $manifest = json_decode((string) WPBK_Archiver::read_entry($path, 'manifest.json'), true);
        if (!$manifest) {
            WP_CLI::error('包内没有 manifest.json，可能是不完整的包');
        }
        $have = [];
        foreach ($entries as $e) {
            $have[$e['name']] = (int) $e['size'];
        }
        $missing = [];
        foreach ((array) $manifest['files'] as $f) {
            if (!isset($have[$f['p']]) || $have[$f['p']] !== (int) $f['s']) {
                $missing[] = $f['p'];
            }
        }
        WP_CLI::log('条目 ' . count($entries) . ' / 清单 ' . count($manifest['files']) . ' 个文件');
        if ($missing) {
            WP_CLI::warning('缺失 ' . count($missing) . ' 个，例如：' . implode(', ', array_slice($missing, 0, 5)));
            return;
        }
        WP_CLI::success('校验通过');
    }
}
