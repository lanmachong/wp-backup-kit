<?php
/**
 * 后台面板视图（纯模板）。
 * 由 WPBK_Admin::render() include 进来，只读 $ctx 输出 HTML，不含任何业务逻辑。
 *
 * @var array $ctx
 */
defined('ABSPATH') || exit;

$version   = isset($ctx['version']) ? (string) $ctx['version'] : '';
$profiles  = (isset($ctx['profiles']) && is_array($ctx['profiles'])) ? $ctx['profiles'] : [];
$job       = isset($ctx['job']) && is_array($ctx['job']) ? $ctx['job'] : null;
$packages  = (isset($ctx['packages']) && is_array($ctx['packages'])) ? $ctx['packages'] : [];
$space     = (isset($ctx['space']) && is_array($ctx['space'])) ? $ctx['space'] : ['free' => 0, 'total' => 0];
$heal      = (isset($ctx['heal_notes']) && is_array($ctx['heal_notes'])) ? $ctx['heal_notes'] : [];
$pkg_nonce = isset($ctx['pkg_nonce']) ? (string) $ctx['pkg_nonce'] : '';
$post_url  = admin_url('admin-post.php');

$space_free  = isset($space['free']) ? (float) $space['free'] : 0;
$space_total = isset($space['total']) ? (float) $space['total'] : 0;

// 体积格式化（只用于显示，不是业务逻辑）
$fmt = function ($bytes) {
    $bytes = (float) $bytes;
    if ($bytes < 1024) {
        return number_format_i18n($bytes, 0) . ' B';
    }
    if ($bytes < 1048576) {
        return number_format_i18n($bytes / 1024, 0) . ' KB';
    }
    if ($bytes < 1073741824) {
        return number_format_i18n($bytes / 1048576, 1) . ' MB';
    }
    return number_format_i18n($bytes / 1073741824, 2) . ' GB';
};

$job_phase = $job && isset($job['phase']) ? (string) $job['phase'] : '';
$job_pct   = ($job && isset($job['progress'])) ? (int) $job['progress'] : 0;
$job_alive = $job && $job_phase !== '' && $job_phase !== 'done';

$mode_start = isset($profiles['slim']) ? 'slim' : (string) key($profiles);
?>
<div class="wrap wpbk-wrap" data-pkg-nonce="<?php echo esc_attr($pkg_nonce); ?>" data-post="<?php echo esc_url($post_url); ?>">

    <div class="wpbk-head">
        <div class="wpbk-head-main">
            <h1 class="wpbk-title">
                WP 备份工具箱
                <span class="wpbk-badge" id="wpbk-version">v<?php echo esc_html($version); ?></span>
            </h1>
            <p class="wpbk-lead">三档备份共用一套引擎：<b>完整</b>保原图，<b>精简</b>去可重建物，<b>克隆</b>只留页面真正用到的图。</p>
        </div>
        <div class="wpbk-head-side">
            <div class="wpbk-disk">
                <span class="wpbk-hint">物理服务器剩余磁盘</span>
                <b id="wpbk-disk-free"><?php echo esc_html($fmt($space_free)); ?></b>
                <span class="wpbk-hint">/ 共</span>
                <b id="wpbk-disk-total"><?php echo esc_html($fmt($space_total)); ?></b>
            </div>
            <div class="wpbk-update">
                <button type="button" class="button button-small" id="wpbk-check-update">检查更新</button>
                <span class="wpbk-hint" id="wpbk-update-note"></span>
            </div>
        </div>
    </div>

    <h2 class="nav-tab-wrapper wpbk-tabs">
        <a href="#wpbk-pane-backup" class="nav-tab nav-tab-active" data-pane="backup">备份</a>
        <a href="#wpbk-pane-restore" class="nav-tab" data-pane="restore">恢复</a>
        <a href="#wpbk-pane-clone" class="nav-tab" data-pane="clone">线上克隆</a>
    </h2>

    <?php if ($heal) : ?>
        <div class="wpbk-notice">
            <?php foreach ($heal as $note) : ?>
                <p><?php echo esc_html($note); ?></p>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <!-- ================= 备份 ================= -->
    <div class="wpbk-pane is-on" data-pane="backup" id="wpbk-pane-backup">

        <section class="wpbk-card">
            <h2 class="wpbk-card-title">① 站点体检</h2>
            <p class="wpbk-hint">先量一遍：各类文件各占多少、打完包大概多大，再决定砍哪。扫描只读不写，不动任何文件。</p>
            <div class="wpbk-row">
                <button type="button" class="button" id="wpbk-scan">开始扫描</button>
                <button type="button" class="button" id="wpbk-selftest">网址与 WebP 自检</button>
                <span class="wpbk-hint" id="wpbk-site-note">自检用假域名跑一遍换址流程，全绿才说明换域名不会改坏数据。</span>
            </div>
            <p class="wpbk-hint" id="wpbk-env-note"></p>
            <div class="wpbk-result" id="wpbk-scan-result"></div>
            <div class="wpbk-result" id="wpbk-selftest-result"></div>
        </section>

        <section class="wpbk-card">
            <h2 class="wpbk-card-title">② 选择模式</h2>
            <p class="wpbk-hint">体积依次变小，用途不变：三档都能恢复成能正常跑的站。</p>
            <div class="wpbk-modes">
                <?php foreach ($profiles as $key => $p) :
                    $key   = (string) $key;
                    $label = isset($p['label']) ? (string) $p['label'] : $key;
                    $desc  = isset($p['desc']) ? (string) $p['desc'] : '';
                    $on    = ($key === $mode_start);
                    ?>
                    <label class="wpbk-mode<?php echo $on ? ' is-on' : ''; ?>">
                        <input type="radio" name="wpbk-profile" value="<?php echo esc_attr($key); ?>" <?php echo $on ? 'checked' : ''; ?>>
                        <span class="wpbk-mode-body">
                            <b class="wpbk-mode-label"><?php echo esc_html($label); ?></b>
                            <em class="wpbk-mode-desc"><?php echo esc_html($desc); ?></em>
                            <?php if ($key === 'clone') : ?>
                                <span class="wpbk-mode-extra">会先把图片转成 WebP（质量 82），并且不留原图。</span>
                            <?php endif; ?>
                        </span>
                    </label>
                <?php endforeach; ?>
            </div>
            <?php if (!$profiles) : ?>
                <p class="wpbk-hint">还没拿到模式定义，稍后刷新页面。</p>
            <?php endif; ?>
        </section>

        <section class="wpbk-card">
            <h2 class="wpbk-card-title">③ 开始备份</h2>
            <p class="wpbk-hint">点下去就按所选模式扫描、打包、自检。中途可以中止，已写好的成品包不会受影响。</p>
            <div class="wpbk-row">
                <button type="button" class="button button-primary" id="wpbk-backup-start">开始备份</button>
                <button type="button" class="button" id="wpbk-backup-abort" disabled>中止</button>
                <label class="wpbk-check">
                    <input type="checkbox" id="wpbk-trash" value="1">
                    连回收站 / 旧备份包一起打（包会明显变大）
                </label>
            </div>

            <div class="wpbk-progress<?php echo $job_alive ? ' is-on' : ''; ?>" id="wpbk-backup-prog">
                <div class="wpbk-progress-meta">
                    <span class="wpbk-progress-pct"><?php echo esc_html($job_pct); ?>%</span>
                    <span class="wpbk-progress-phase"><?php echo esc_html($job_alive ? $job_phase : ''); ?></span>
                </div>
                <div class="wpbk-progress-track">
                    <div class="wpbk-progress-fill" style="width:<?php echo esc_attr($job_pct); ?>%"></div>
                </div>
                <p class="wpbk-progress-note"><?php
                    if ($job_alive) {
                        echo esc_html('检测到上次未完成的任务（' . $job_phase . ' 阶段），已自动接管，页面刷新后也会接着跑。');
                    }
                    ?></p>
            </div>

            <details class="wpbk-logbox">
                <summary>运行日志</summary>
                <pre class="wpbk-log" id="wpbk-backup-log"></pre>
            </details>
        </section>

        <section class="wpbk-card">
            <h2 class="wpbk-card-title">④ 备份包</h2>
            <p class="wpbk-hint">下载可以拿到本地存档；「自检」会打开包核对引用，缺失引用数为 0 才算这个包可信。</p>
            <div class="wpbk-tablewrap">
                <table class="widefat striped wpbk-table" id="wpbk-pkg-table">
                    <thead>
                        <tr>
                            <th>文件</th>
                            <th>模式</th>
                            <th>大小</th>
                            <th>时间</th>
                            <th>状态</th>
                            <th class="wpbk-col-ops">操作</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (!$packages) : ?>
                        <tr class="wpbk-empty"><td colspan="6" class="wpbk-hint">还没有备份包，先在上面点「开始备份」。</td></tr>
                    <?php else : ?>
                        <?php foreach ($packages as $pkg) :
                            $file  = isset($pkg['file']) ? (string) $pkg['file'] : '';
                            $prof  = isset($pkg['profile']) ? (string) $pkg['profile'] : '';
                            $plabel = isset($profiles[$prof]['label']) ? (string) $profiles[$prof]['label'] : $prof;
                            $psize = isset($pkg['size']) ? (float) $pkg['size'] : 0;
                            $ptime = isset($pkg['created']) ? (int) $pkg['created'] : 0;
                            $ok    = !empty($pkg['valid']);
                            $dl    = $post_url . '?action=wpbk_download&file=' . rawurlencode($file);
                            if ($pkg_nonce !== '') {
                                $dl .= '&_wpnonce=' . rawurlencode($pkg_nonce);
                            }
                            ?>
                            <tr data-file="<?php echo esc_attr($file); ?>">
                                <td><code><?php echo esc_html($file); ?></code></td>
                                <td><?php echo esc_html($plabel); ?></td>
                                <td><?php echo esc_html($fmt($psize)); ?></td>
                                <td><?php echo esc_html($ptime ? date_i18n('Y-m-d H:i', $ptime) : '—'); ?></td>
                                <td>
                                    <?php if ($ok) : ?>
                                        <span class="wpbk-tag wpbk-tag-ok">可用</span>
                                    <?php else : ?>
                                        <span class="wpbk-tag wpbk-tag-bad">缺失</span>
                                    <?php endif; ?>
                                </td>
                                <td class="wpbk-col-ops">
                                    <?php if ($ok) : ?>
                                        <a class="button button-small" href="<?php echo esc_url($dl); ?>">下载</a>
                                        <button type="button" class="button button-small wpbk-pkg-verify" data-file="<?php echo esc_attr($file); ?>">自检</button>
                                    <?php endif; ?>
                                    <button type="button" class="button button-small wpbk-pkg-delete button-link-delete" data-file="<?php echo esc_attr($file); ?>">删除</button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <p class="wpbk-hint" id="wpbk-pkg-note"></p>

            <details class="wpbk-logbox wpbk-logbox-light">
                <summary>上传备份包（从别的站搬过来）</summary>
                <form method="post" action="<?php echo esc_url($post_url); ?>" enctype="multipart/form-data" id="wpbk-upload-form">
                    <input type="hidden" name="action" value="wpbk_upload">
                    <?php wp_nonce_field('wpbk_upload'); ?>
                    <p class="wpbk-row">
                        <input type="file" name="zip" id="wpbk-upload" accept=".zip">
                        <button type="submit" class="button" id="wpbk-upload-go">上传</button>
                        <span class="wpbk-hint">只接受本插件生成的 .zip 包</span>
                    </p>
                </form>
            </details>
        </section>
    </div>

    <!-- ================= 恢复 ================= -->
    <div class="wpbk-pane" data-pane="restore" id="wpbk-pane-restore">

        <section class="wpbk-card">
            <h2 class="wpbk-card-title">① 用备份包恢复</h2>
            <p class="wpbk-hint">选一个包覆盖本站。站点地址会自动对回本站；账号体系不动，恢复完不用重新登录。</p>

            <p class="wpbk-field">
                <label for="wpbk-restore-file" class="wpbk-label">备份包</label>
                <select id="wpbk-restore-file">
                    <option value="">— 选择一个备份包 —</option>
                    <?php foreach ($packages as $pkg) :
                        $file   = isset($pkg['file']) ? (string) $pkg['file'] : '';
                        $psize  = isset($pkg['size']) ? (float) $pkg['size'] : 0;
                        $ptime  = isset($pkg['created']) ? (int) $pkg['created'] : 0;
                        $ok     = !empty($pkg['valid']);
                        $label  = $file . ' · ' . $fmt($psize) . ($ptime ? ' · ' . date_i18n('m-d H:i', $ptime) : '');
                        ?>
                        <option value="<?php echo esc_attr($file); ?>" data-size="<?php echo esc_attr($psize); ?>"><?php echo esc_html($label . ($ok ? '' : '（文件缺失）')); ?></option>
                    <?php endforeach; ?>
                </select>
            </p>

            <div class="wpbk-checks">
                <label class="wpbk-check"><input type="checkbox" id="wpbk-r-files" value="1" checked> 恢复文件</label>
                <label class="wpbk-check"><input type="checkbox" id="wpbk-r-db" value="1" checked> 恢复数据库</label>
                <label class="wpbk-check"><input type="checkbox" id="wpbk-r-reset" value="1"> 展开前清空目标目录（会先删掉包里没有的旧文件）</label>
            </div>

            <div class="wpbk-row">
                <button type="button" class="button button-primary" id="wpbk-restore-start">开始恢复</button>
                <button type="button" class="button" id="wpbk-restore-abort" disabled>中止</button>
            </div>

            <div class="wpbk-progress" id="wpbk-restore-prog">
                <div class="wpbk-progress-meta">
                    <span class="wpbk-progress-pct">0%</span>
                    <span class="wpbk-progress-phase"></span>
                </div>
                <div class="wpbk-progress-track"><div class="wpbk-progress-fill" style="width:0%"></div></div>
                <p class="wpbk-progress-note"></p>
            </div>

            <details class="wpbk-logbox">
                <summary>运行日志</summary>
                <pre class="wpbk-log" id="wpbk-restore-log"></pre>
            </details>
        </section>

        <section class="wpbk-card wpbk-danger">
            <h2 class="wpbk-card-title">② 危险区</h2>
            <p class="wpbk-hint">这两个操作会大范围改动站点，只能在想清楚之后用。都需要输入确认词才能点，按钮解锁只是防手滑，真正的校验在服务端。</p>

            <div class="wpbk-danger-block">
                <h3>重置网站（reset）</h3>
                <p class="wpbk-hint">先把当前站做一份回滚快照，再把内容表与 uploads 清空，还原到初始状态。<strong>插件和主题（包括未激活的）一律保留</strong>，表结构、管理员账号、本插件自身也保留。适合「目标站是带 demo 内容的新站，先清干净再接收」。输入 <code>reset</code> 解锁。</p>
                <div class="wpbk-row">
                    <input type="text" class="wpbk-word" id="wpbk-purge-word" data-word="reset" data-btn="#wpbk-purge-start"
                           placeholder="输入：reset" autocomplete="off" spellcheck="false">
                    <button type="button" class="button button-link-delete" id="wpbk-purge-start" disabled>执行重置</button>
                </div>
                <div class="wpbk-progress" id="wpbk-purge-prog">
                    <div class="wpbk-progress-meta">
                        <span class="wpbk-progress-pct">0%</span>
                        <span class="wpbk-progress-phase"></span>
                    </div>
                    <div class="wpbk-progress-track"><div class="wpbk-progress-fill" style="width:0%"></div></div>
                    <p class="wpbk-progress-note"></p>
                </div>
                <details class="wpbk-logbox">
                    <summary>运行日志</summary>
                    <pre class="wpbk-log" id="wpbk-purge-log"></pre>
                </details>
            </div>

            <div class="wpbk-danger-block">
                <h3>回滚到上一次操作前</h3>
                <p class="wpbk-hint">恢复、重置、直推之前都会自动留一份快照（全量数据库 + 会被改动的那部分文件），只保留最近一份。回滚就是用这份快照把站还原到那次操作之前。</p>
                <p class="wpbk-snap" id="wpbk-snap-info">正在读取快照状态…</p>
                <div class="wpbk-row">
                    <input type="text" class="wpbk-word" id="wpbk-rollback-word" data-word="确认回滚" data-btn="#wpbk-rollback-start" data-need-snap="1"
                           placeholder="输入：确认回滚" autocomplete="off" spellcheck="false">
                    <button type="button" class="button button-link-delete" id="wpbk-rollback-start" disabled>执行回滚</button>
                </div>
                <div class="wpbk-progress" id="wpbk-rollback-prog">
                    <div class="wpbk-progress-meta">
                        <span class="wpbk-progress-pct">0%</span>
                        <span class="wpbk-progress-phase"></span>
                    </div>
                    <div class="wpbk-progress-track"><div class="wpbk-progress-fill" style="width:0%"></div></div>
                    <p class="wpbk-progress-note"></p>
                </div>
                <details class="wpbk-logbox">
                    <summary>运行日志</summary>
                    <pre class="wpbk-log" id="wpbk-rollback-log"></pre>
                </details>
            </div>
        </section>
    </div>

    <!-- ================= 线上克隆 ================= -->
    <div class="wpbk-pane" data-pane="clone" id="wpbk-pane-clone">

        <section class="wpbk-card">
            <h2 class="wpbk-card-title">线上克隆</h2>
            <p class="wpbk-hint">两端装同一个插件，靠一串配对码互相认，不需要 WordPress 账号密码。先选本机角色：</p>

            <p class="wpbk-field">
                <label for="wpbk-peer-role" class="wpbk-label">本机角色</label>
                <select id="wpbk-peer-role">
                    <option value="source">源站 — 把本站推到目标站</option>
                    <option value="target">目标站 — 接收别站推来的整站</option>
                </select>
            </p>

            <div class="wpbk-peer-role" data-for="source">
                <div class="wpbk-warn">
                    直推按克隆规则（转 WebP、不留原图、只留被引用的图）边扫边推，不生成备份包。目标站原有内容会被覆盖；想先清干净再接收，到目标站做一次重置再推。
                </div>
                <p class="wpbk-field">
                    <label for="wpbk-push-pair" class="wpbk-label">目标站配对码</label>
                    <input type="text" id="wpbk-push-pair" placeholder="https://目标站.com||64 位密钥" autocomplete="off" spellcheck="false">
                </p>
                <p class="wpbk-hint">到目标站切到「目标站」角色，复制那串配对码粘到这里。格式：<code>https://目标站||密钥</code></p>
                <div class="wpbk-row">
                    <button type="button" class="button" id="wpbk-push-test">测试连接</button>
                    <button type="button" class="button button-primary" id="wpbk-push-start">开始直推</button>
                    <button type="button" class="button" id="wpbk-push-abort" disabled>中止</button>
                </div>
                <p class="wpbk-hint" id="wpbk-push-msg"></p>

                <div class="wpbk-progress" id="wpbk-push-prog">
                    <div class="wpbk-progress-meta">
                        <span class="wpbk-progress-pct">0%</span>
                        <span class="wpbk-progress-phase"></span>
                    </div>
                    <div class="wpbk-progress-track"><div class="wpbk-progress-fill" style="width:0%"></div></div>
                    <p class="wpbk-progress-note"></p>
                </div>

                <details class="wpbk-logbox">
                    <summary>运行日志</summary>
                    <pre class="wpbk-log" id="wpbk-push-log"></pre>
                </details>
            </div>

            <div class="wpbk-peer-role" data-for="target" style="display:none">
                <p class="wpbk-hint">把下面这串配对码交给源站。配对码等于钥匙：谁拿到谁就能覆盖本机数据，别贴到公开的地方。格式：<code>https://目标站||密钥</code></p>
                <p class="wpbk-field">
                    <label for="wpbk-pair" class="wpbk-label">本机配对码（地址||密钥）</label>
                    <span class="wpbk-inline">
                        <input type="text" id="wpbk-pair" value="" readonly onclick="this.select()" placeholder="正在读取…">
                        <button type="button" class="button" id="wpbk-pair-copy">复制</button>
                        <button type="button" class="button" id="wpbk-pair-rotate">换密钥</button>
                    </span>
                </p>
                <p class="wpbk-hint">换密钥会让旧串立刻失效（正在推的对方会断）。</p>

                <p class="wpbk-row">
                    <label class="wpbk-check">
                        <input type="checkbox" id="wpbk-receiving" value="1">
                        允许接收推送
                    </label>
                    <span class="wpbk-hint" id="wpbk-receiving-note">关掉之后对方推过来的请求会被直接拒绝。</span>
                </p>

                <div class="wpbk-tablewrap">
                    <table class="widefat striped wpbk-table" id="wpbk-recv-table">
                        <thead>
                            <tr>
                                <th>时间</th>
                                <th>来源</th>
                                <th>数据量</th>
                                <th>结果</th>
                                <th>备注</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr class="wpbk-empty"><td colspan="5" class="wpbk-hint">还没有接收记录。</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </section>
    </div>
</div>
