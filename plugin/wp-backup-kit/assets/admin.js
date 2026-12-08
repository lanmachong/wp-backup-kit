/**
 * WP 备份工具箱 · 后台面板脚本
 * 只依赖 jQuery 与 WPBK（后端 localize 的 ajax 地址 / nonce）。
 * 所有接口调用严格按 CONTRACT.md，不自己发明 action。
 */
(function ($) {
    'use strict';

    var W = window.WPBK || {};
    var $wrap = $('.wpbk-wrap');
    if (!$wrap.length || !W.ajax) {
        return;
    }

    /* ============================================================
     * 一、基础工具
     * ========================================================== */

    // 契约第 0 节的通用请求封装：失败一律 throw Error(message)
    function api(action, data) {
        return $.post(W.ajax, $.extend({ action: action, nonce: W.nonce }, data || {}))
            .then(function (r) {
                if (!r || !r.success) {
                    throw new Error((r && r.data && r.data.message)
                        || '服务端返回失败但未给出原因，请看面板「运行日志」');
                }
                return r.data;
            });
    }

    function human(bytes) {
        bytes = parseFloat(bytes) || 0;
        if (bytes < 1024) {
            return Math.round(bytes) + ' B';
        }
        if (bytes < 1048576) {
            return (bytes / 1024).toFixed(0) + ' KB';
        }
        if (bytes < 1073741824) {
            return (bytes / 1048576).toFixed(1) + ' MB';
        }
        return (bytes / 1073741824).toFixed(2) + ' GB';
    }

    function esc(s) {
        return String(s === null || s === undefined ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    function pad2(n) {
        return (n < 10 ? '0' : '') + n;
    }

    function now() {
        var d = new Date();
        return pad2(d.getHours()) + ':' + pad2(d.getMinutes()) + ':' + pad2(d.getSeconds());
    }

    // 服务器时间戳 → 本地可读（统一走浏览器时区）
    function fmtTime(ts) {
        ts = parseInt(ts, 10);
        if (!ts) {
            return '—';
        }
        var d = new Date(ts * 1000);
        return d.getFullYear() + '-' + pad2(d.getMonth() + 1) + '-' + pad2(d.getDate())
            + ' ' + pad2(d.getHours()) + ':' + pad2(d.getMinutes());
    }

    // 日志抽屉：只追加新内容，相同文案不重复刷屏
    var lastLog = {};
    function pushLog(sel, text) {
        var $log = $(sel);
        if (!$log.length || !text) {
            return;
        }
        if (lastLog[sel] === text) {
            return;
        }
        lastLog[sel] = text;
        $log.append('<span class="wpbk-ts">[' + now() + ']</span>' + esc(text) + '\n');
        $log.scrollTop($log[0].scrollHeight);
    }
    function clearLog(sel) {
        lastLog[sel] = '';
        $(sel).empty();
    }

    /**
     * 统一进度渲染。
     * @param {string} el     进度块选择器（内部含 .wpbk-progress-fill 等）
     * @param {number} percent 0-100
     * @param {string} phaseText 阶段文字
     * @param {string} noteText  进度说明
     * @param {string} [state]   '' | 'ok' | 'err'
     */
    function paintProgress(el, percent, phaseText, noteText, state) {
        var $p = $(el);
        if (!$p.length) {
            return;
        }
        percent = Math.max(0, Math.min(100, Math.round(parseFloat(percent) || 0)));
        $p.addClass('is-on');
        $p.find('.wpbk-progress-fill').css('width', percent + '%');
        $p.find('.wpbk-progress-pct').text(percent + '%');
        $p.find('.wpbk-progress-phase').text(phaseText || '');
        var $note = $p.find('.wpbk-progress-note').removeClass('is-err is-ok');
        if (state === 'err') {
            $note.addClass('is-err');
        } else if (state === 'ok') {
            $note.addClass('is-ok');
        }
        $note.text(noteText || '');
    }

    var PHASES = {
        probe: '探测目标', scan: '扫描', harvest: '采集引用', list: '列目录',
        manifest: '读清单', snapshot: '做快照', webp: '转 WebP', db: '数据库',
        files: '文件', commit: '提交', post: '收尾', finalize: '收尾', done: '完成'
    };
    function phaseText(p) {
        return PHASES[p] || (p || '');
    }

    /**
     * 长任务统一驱动器。
     * opts: { startAction, stepAction, statusAction, abortAction,
     *         startBtn, abortBtn, isActive, onStart, onStep, onDone, onError, onAbort, onIdle }
     */
    function runner(opts) {
        var self = { running: false, aborted: false };

        function busy(on) {
            if (opts.startBtn) {
                $(opts.startBtn).prop('disabled', !!on);
            }
            if (opts.abortBtn) {
                $(opts.abortBtn).prop('disabled', !on);
            }
        }

        function settle() {
            self.running = false;
            busy(false);
            if (opts.onSettle) {
                opts.onSettle();
            }
        }

        function fail(err) {
            settle();
            var msg = (err && err.message) ? err.message : '请求中断，请稍后重试';
            if (opts.onError) {
                opts.onError(msg);
            }
        }

        // 每次 step 直接链式下一轮：后端每轮约 12 秒，不需要前端空转等待
        function loop() {
            if (self.aborted || !self.running) {
                return;
            }
            api(opts.stepAction).then(function (d) {
                if (self.aborted) {
                    return;
                }
                d = d || {};
                if (opts.onStep) {
                    opts.onStep(d);
                }
                if (d.done) {
                    settle();
                    if (opts.onDone) {
                        opts.onDone(d.result || {}, d);
                    }
                    return;
                }
                loop();
            }, fail);
        }

        self.run = function (data) {
            if (self.running) {
                return self;
            }
            self.running = true;
            self.aborted = false;
            busy(true);
            if (opts.onStart) {
                opts.onStart();
            }
            api(opts.startAction, data).then(function (d) {
                if (opts.onStep) {
                    opts.onStep(d || {});
                }
                loop();
            }, fail);
            return self;
        };

        // 接管上次没跑完的任务（刷新页面后的续跑入口）
        self.resume = function () {
            if (self.running || !opts.statusAction) {
                return self;
            }
            api(opts.statusAction).then(function (d) {
                if (self.running) {
                    return;
                }
                var active = opts.isActive ? !!opts.isActive(d) : !!(d && d.active);
                if (!active) {
                    if (opts.onIdle) {
                        opts.onIdle(d || {});
                    }
                    return;
                }
                self.running = true;
                self.aborted = false;
                busy(true);
                var job = (d && d.job) ? d.job : d;
                if (opts.onStep) {
                    opts.onStep(job || {});
                }
                loop();
            }, function () {
                // 接管失败不打扰用户，正常使用即可
            });
            return self;
        };

        self.abort = function () {
            if (!self.running) {
                return self;
            }
            self.aborted = true;
            settle();
            if (opts.abortAction) {
                api(opts.abortAction).then(function () {
                    if (opts.onAbort) {
                        opts.onAbort(null);
                    }
                }, function (err) {
                    if (opts.onAbort) {
                        opts.onAbort(err);
                    }
                });
            }
            return self;
        };

        return self;
    }

    /* ============================================================
     * 二、页签
     * ========================================================== */

    function openPane(name) {
        var $tabs = $wrap.find('.wpbk-tabs .nav-tab');
        if (!$tabs.filter('[data-pane="' + name + '"]').length) {
            name = 'backup';
        }
        $tabs.removeClass('nav-tab-active').filter('[data-pane="' + name + '"]').addClass('nav-tab-active');
        $wrap.find('.wpbk-pane').removeClass('is-on').filter('[data-pane="' + name + '"]').addClass('is-on');
        try {
            localStorage.setItem('wpbk_pane', name);
        } catch (e) {
            // 隐私模式下 localStorage 可能不可用，忽略
        }
    }

    $wrap.on('click', '.wpbk-tabs .nav-tab', function (e) {
        e.preventDefault();
        openPane($(this).attr('data-pane'));
    });

    /* ============================================================
     * 三、模式与体积
     * ========================================================== */

    var MODE_LABEL = {};
    $wrap.find('.wpbk-mode').each(function () {
        var $m = $(this);
        MODE_LABEL[$m.find('input').val()] = $.trim($m.find('.wpbk-mode-label').text());
    });

    function modeSync() {
        var v = $wrap.find('input[name="wpbk-profile"]:checked').val() || 'slim';
        $wrap.find('.wpbk-mode').each(function () {
            var $m = $(this);
            $m.toggleClass('is-on', $m.find('input').val() === v);
        });
    }

    $wrap.on('change', 'input[name="wpbk-profile"]', modeSync);

    /* ============================================================
     * 四、站点体检（扫描 / 自检）
     * ========================================================== */

    function renderScan(d) {
        d = d || {};
        var rows = [
            ['模式', MODE_LABEL[d.profile] || d.profile || '—'],
            ['文件数', (d.files || 0) + ' 个'],
            ['原始体积', human(d.bytes)],
            ['预计打包后', human(d.estimate_zip)]
        ];
        if (d.estimate_webp) {
            rows.push(['再转 WebP 后', human(d.estimate_webp)]);
        }
        if (d.need_harvest) {
            rows.push(['页面引用', d.harvested ? '已采集' : '未采集（备份时会自动先采集）']);
        }

        var html = '<table class="widefat striped wpbk-table"><tbody>';
        rows.forEach(function (r) {
            html += '<tr><th style="width:150px">' + esc(r[0]) + '</th><td>' + esc(r[1]) + '</td></tr>';
        });
        html += '</tbody></table>';

        var by = d.by || {};
        var labels = { media: '媒体', plugins: '插件', themes: '主题', core: '核心', other: '其他' };
        var parts = [];
        Object.keys(by).forEach(function (k) {
            var v = by[k];
            var bytes = (v && typeof v === 'object') ? v.bytes : v;
            parts.push((labels[k] || k) + ' ' + human(bytes));
        });
        if (parts.length) {
            html += '<p class="wpbk-hint">' + esc(parts.join(' · ')) + '</p>';
        }

        if (d.top_dirs && d.top_dirs.length) {
            var dirs = d.top_dirs.slice(0, 5).map(function (t) {
                return t.path + '（' + human(t.bytes) + '，' + (t.files || 0) + ' 个文件）';
            });
            html += '<p class="wpbk-hint">最占地方的目录：' + esc(dirs.join('；')) + '</p>';
        }

        $('#wpbk-scan-result').html(html);
    }

    $('#wpbk-scan').on('click', function () {
        var $btn = $(this).prop('disabled', true).text('扫描中…');
        var profile = $wrap.find('input[name="wpbk-profile"]:checked').val() || 'slim';
        var $out = $('#wpbk-scan-result').html('<p class="wpbk-hint">正在遍历文件，站点大时要十几秒…</p>');
        api('wpbk_scan', { profile: profile }).then(function (d) {
            renderScan(d);
        }, function (err) {
            $out.html('<p class="wpbk-hint is-err wpbk-err">' + esc(err.message) + '</p>');
        }).then(function () {
            $btn.prop('disabled', false).text('重新扫描');
        });
    });

    function renderSelftest(d) {
        d = d || {};
        var url = d.url || {};
        var webp = d.webp || {};
        var total = parseInt(url.total, 10) || 0;
        var pass = parseInt(url.pass, 10) || 0;
        var allOk = total > 0 && pass === total;

        var html = '<p class="wpbk-hint"><span class="wpbk-tag ' + (allOk ? 'wpbk-tag-ok' : 'wpbk-tag-bad') + '">'
            + (allOk ? '换址用例全部通过' : '有用例没过') + '</span> '
            + esc('网址替换 ' + pass + '/' + total) + '</p>';

        if (url.cases && url.cases.length) {
            html += '<table class="widefat striped wpbk-table"><tbody>';
            url.cases.forEach(function (c) {
                html += '<tr><td style="width:28px">' + (c.ok ? '✓' : '✗') + '</td>'
                    + '<td>' + esc(c.name || '') + '</td>'
                    + '<td class="wpbk-hint">' + esc(c.note || '') + '</td></tr>';
            });
            html += '</tbody></table>';
        }

        html += '<p class="wpbk-hint"><span class="wpbk-tag ' + (webp.ok ? 'wpbk-tag-ok' : 'wpbk-tag-bad') + '">'
            + 'WebP ' + (webp.ok ? '可用' : '不可用') + '</span> '
            + esc((webp.engine || '没有可用引擎') + (webp.note ? ' · ' + webp.note : '')) + '</p>';

        $('#wpbk-selftest-result').html(html);
    }

    $('#wpbk-selftest').on('click', function () {
        var $btn = $(this).prop('disabled', true).text('自检中…');
        var $out = $('#wpbk-selftest-result').html('<p class="wpbk-hint">正在跑用例…</p>');
        api('wpbk_selftest').then(function (d) {
            renderSelftest(d);
        }, function (err) {
            $out.html('<p class="wpbk-hint wpbk-err">' + esc(err.message) + '</p>');
        }).then(function () {
            $btn.prop('disabled', false).text('网址与 WebP 自检');
        });
    });

    /* ============================================================
     * 五、备份包列表
     * ========================================================== */

    function dlUrl(file) {
        var nonce = $wrap.attr('data-pkg-nonce') || '';
        var base = W.post || ($wrap.attr('data-post') || '');
        return base + '?action=wpbk_download&file=' + encodeURIComponent(file)
            + (nonce ? '&_wpnonce=' + encodeURIComponent(nonce) : '');
    }

    function renderPackages(list) {
        var $tb = $('#wpbk-pkg-table tbody').empty();

        if (!list || !list.length) {
            $tb.append('<tr class="wpbk-empty"><td colspan="6" class="wpbk-hint">还没有备份包，先在上面点「开始备份」。</td></tr>');
            renderRestoreOptions([]);
            return;
        }

        list.forEach(function (p) {
            var file = p.file || '';
            var label = MODE_LABEL[p.profile] || p.profile || '—';
            var ok = !!p.valid;

            var $ops = $('<td>').addClass('wpbk-col-ops');
            if (ok) {
                $('<a>').addClass('button button-small').attr('href', dlUrl(file)).text('下载').appendTo($ops);
                $('<button type="button">').addClass('button button-small wpbk-pkg-verify')
                    .attr('data-file', file).text('自检').appendTo($ops);
            }
            $('<button type="button">').addClass('button button-small button-link-delete wpbk-pkg-delete')
                .attr('data-file', file).text('删除').appendTo($ops);

            $('<tr>').attr('data-file', file)
                .append($('<td>').append($('<code>').text(file)))
                .append($('<td>').text(label))
                .append($('<td>').text(human(p.size)))
                .append($('<td>').text(fmtTime(p.created)))
                .append($('<td>').append($('<span>')
                    .addClass('wpbk-tag ' + (ok ? 'wpbk-tag-ok' : 'wpbk-tag-bad'))
                    .text(ok ? '可用' : '缺失')))
                .append($ops)
                .appendTo($tb);
        });

        renderRestoreOptions(list);
    }

    function renderRestoreOptions(list) {
        var $sel = $('#wpbk-restore-file');
        if (!$sel.length) {
            return;
        }
        var cur = $sel.val();
        $sel.empty().append($('<option>').attr('value', '').text('— 选择一个备份包 —'));
        (list || []).forEach(function (p) {
            var text = (p.file || '') + ' · ' + human(p.size) + ' · ' + fmtTime(p.created)
                + (p.valid ? '' : '（文件缺失）');
            $('<option>').attr('value', p.file || '').text(text).appendTo($sel);
        });
        if (cur) {
            $sel.val(cur);
        }
    }

    $wrap.on('click', '.wpbk-pkg-delete', function () {
        var file = $(this).attr('data-file');
        if (!window.confirm('确定删除这个备份包？\n' + file + '\n\n删除后无法恢复。')) {
            return;
        }
        var $btn = $(this).prop('disabled', true);
        api('wpbk_pkg_delete', { file: file }).then(function () {
            $('#wpbk-pkg-note').text('已删除：' + file);
            loadInfo();
        }, function (err) {
            $('#wpbk-pkg-note').addClass('wpbk-err').text(err.message);
        }).then(function () {
            $btn.prop('disabled', false);
        });
    });

    $wrap.on('click', '.wpbk-pkg-verify', function () {
        var file = $(this).attr('data-file');
        var $btn = $(this).prop('disabled', true).text('自检中…');
        var $note = $('#wpbk-pkg-note').removeClass('wpbk-err').text('正在打开包核对引用…');
        api('wpbk_pkg_verify', { file: file }).then(function (d) {
            var v = (d && d.verify) || {};
            var text = '包内 ' + (v.in_pack || 0) + '/' + (v.expected || 0) + ' 个页面引用的文件都在';
            if (v.missing) {
                $note.addClass('wpbk-err');
                text += '，缺 ' + v.missing + ' 个';
                if (v.missing_refs && v.missing_refs.length) {
                    text += '：' + v.missing_refs.slice(0, 3).join('，');
                }
            } else {
                text += '，缺失 0';
            }
            var webp = v.webp || {};
            if (webp.converted || webp.failed) {
                text += '；WebP 转了 ' + (webp.converted || 0) + ' 张，失败 ' + (webp.failed || 0) + ' 张';
            }
            $note.text(text);
        }, function (err) {
            $note.addClass('wpbk-err').text(err.message);
        }).then(function () {
            $btn.prop('disabled', false).text('自检');
        });
    });

    /* ============================================================
     * 六、备份任务
     * ========================================================== */

    function backupNote(d) {
        var parts = [];
        if (d.note) {
            parts.push(d.note);
        }
        if (d.total_files) {
            parts.push('文件 ' + (d.files || 0) + '/' + d.total_files);
        }
        if (d.total_bytes) {
            parts.push('已处理 ' + human(d.done_bytes) + ' / ' + human(d.total_bytes));
        }
        return parts.join(' · ');
    }

    var backup = runner({
        startAction: 'wpbk_backup_start',
        stepAction: 'wpbk_backup_step',
        statusAction: 'wpbk_backup_status',
        abortAction: 'wpbk_backup_abort',
        startBtn: '#wpbk-backup-start',
        abortBtn: '#wpbk-backup-abort',
        onStep: function (d) {
            paintProgress('#wpbk-backup-prog', d.progress, phaseText(d.phase), backupNote(d));
            pushLog('#wpbk-backup-log', (phaseText(d.phase) || '') + ' ' + (d.progress || 0) + '% ' + backupNote(d));
        },
        onDone: function (res) {
            var text = '完成：' + (res.file || '') + ' · ' + human(res.size)
                + ' · ' + (res.entries || 0) + ' 个条目 · 用时 ' + (res.seconds || 0) + ' 秒';
            if (res.webp && (res.webp.converted || res.webp.failed)) {
                text += ' · WebP 转 ' + res.webp.converted + ' 张（失败 ' + res.webp.failed + '）';
            }
            if (res.verify) {
                text += ' · 缺失引用 ' + (res.verify.missing || 0) + ' 个';
            }
            paintProgress('#wpbk-backup-prog', 100, '完成', text, 'ok');
            pushLog('#wpbk-backup-log', '✔ ' + text);
            loadInfo();
        },
        onError: function (msg) {
            paintProgress('#wpbk-backup-prog', 0, '失败', msg, 'err');
            pushLog('#wpbk-backup-log', '✘ ' + msg);
        },
        onSettle: function () {
            gateSync();
        },
        onAbort: function () {
            paintProgress('#wpbk-backup-prog', 0, '已中止', '任务已中止，已经写好的成品包不会被删。');
            pushLog('#wpbk-backup-log', '任务已中止');
            loadInfo();
        }
    });

    $('#wpbk-backup-start').on('click', function () {
        var profile = $wrap.find('input[name="wpbk-profile"]:checked').val() || 'slim';
        clearLog('#wpbk-backup-log');
        paintProgress('#wpbk-backup-prog', 0, '准备中', '正在启动备份…');
        backup.run({
            profile: profile,
            include_trash: $('#wpbk-trash').is(':checked') ? 1 : 0
        });
    });

    $('#wpbk-backup-abort').on('click', function () {
        backup.abort();
    });

    /* ============================================================
     * 七、恢复任务
     * ========================================================== */

    function restoreNote(d) {
        var parts = [];
        if (d.note) {
            parts.push(d.note);
        }
        if (d.written) {
            parts.push('已写文件 ' + d.written);
        }
        if (d.sql_stmts) {
            parts.push('SQL ' + d.sql_stmts + ' 条');
        }
        if (d.url_rewrites) {
            parts.push('换址 ' + d.url_rewrites + ' 处');
        }
        if (d.reset_deleted) {
            parts.push('清掉旧文件 ' + d.reset_deleted + ' 个');
        }
        if (d.errors) {
            parts.push('错误 ' + d.errors + ' 个');
        }
        return parts.join(' · ');
    }

    var restore = runner({
        startAction: 'wpbk_restore_start',
        stepAction: 'wpbk_restore_step',
        statusAction: 'wpbk_restore_status',
        abortAction: 'wpbk_restore_abort',
        startBtn: '#wpbk-restore-start',
        abortBtn: '#wpbk-restore-abort',
        onStep: function (d) {
            paintProgress('#wpbk-restore-prog', d.progress, phaseText(d.phase), restoreNote(d));
            pushLog('#wpbk-restore-log', (phaseText(d.phase) || '') + ' ' + (d.progress || 0) + '% ' + restoreNote(d));
        },
        onDone: function (res) {
            var text = '恢复完成：文件 ' + (res.files || 0) + ' 个 · SQL ' + (res.sql || 0)
                + ' 条 · 换址 ' + (res.url_rewrites || 0) + ' 处 · 作者映射 ' + (res.authors || 0)
                + ' · 错误 ' + (res.errors || 0) + ' · 用时 ' + (res.seconds || 0) + ' 秒';
            paintProgress('#wpbk-restore-prog', 100, '完成', text, 'ok');
            pushLog('#wpbk-restore-log', '✔ ' + text);
            loadGate();
        },
        onError: function (msg) {
            paintProgress('#wpbk-restore-prog', 0, '失败', msg, 'err');
            pushLog('#wpbk-restore-log', '✘ ' + msg);
        },
        onAbort: function () {
            paintProgress('#wpbk-restore-prog', 0, '已中止', '已中止。已覆盖的文件不会自动还原，需要时用回滚。');
            pushLog('#wpbk-restore-log', '任务已中止');
            loadGate();
        }
    });

    $('#wpbk-restore-start').on('click', function () {
        var file = $('#wpbk-restore-file').val();
        var files = $('#wpbk-r-files').is(':checked') ? 1 : 0;
        var db = $('#wpbk-r-db').is(':checked') ? 1 : 0;
        var reset = $('#wpbk-r-reset').is(':checked') ? 1 : 0;

        if (!file) {
            paintProgress('#wpbk-restore-prog', 0, '', '先选一个备份包。', 'err');
            return;
        }
        if (!files && !db) {
            paintProgress('#wpbk-restore-prog', 0, '', '文件和数据库至少选一项。', 'err');
            return;
        }
        clearLog('#wpbk-restore-log');
        paintProgress('#wpbk-restore-prog', 0, '准备中', '正在启动恢复：' + file);
        restore.run({ file: file, files: files, db: db, reset: reset });
    });

    $('#wpbk-restore-abort').on('click', function () {
        restore.abort();
    });

    /* ============================================================
     * 八、危险区：重置 / 回滚
     * ========================================================== */

    var snapReady = false;
    var purgeRef = null;
    var rollbackRef = null;

    function gateSync() {
        $wrap.find('.wpbk-word').each(function () {
            var $i = $(this);
            var word = $i.attr('data-word') || '';
            var val = $.trim($i.val() || '');
            var ok = !!word && (val === word || val.toUpperCase() === word.toUpperCase());
            var $btn = $($i.attr('data-btn'));
            if (!$btn.length) {
                return;
            }
            var needSnap = $i.attr('data-need-snap') === '1';
            var busyHere = (purgeRef && purgeRef.running && $i.attr('data-btn') === '#wpbk-purge-start')
                || (rollbackRef && rollbackRef.running && $i.attr('data-btn') === '#wpbk-rollback-start');
            $btn.prop('disabled', !ok || (needSnap && !snapReady) || !!busyHere);
        });
    }

    $wrap.on('input change', '.wpbk-word', gateSync);

    function loadGate() {
        var $info = $('#wpbk-snap-info');
        api('wpbk_gate_status').then(function (d) {
            d = d || {};
            var s = d.snapshot || {};
            snapReady = !!s.exists;
            if (snapReady) {
                var ops = { purge: '重置网站', restore: '恢复', push: '线上直推' };
                $info.addClass('is-on').text('快照时间 ' + fmtTime(s.time) + ' · ' + human(s.size)
                    + ' · ' + (s.files || 0) + ' 个文件'
                    + (d.last_op ? '（上次操作：' + (ops[d.last_op] || d.last_op) + '）' : ''));
            } else {
                $info.removeClass('is-on').text('暂无快照。做过一次恢复 / 重置 / 直推之后才会生成。');
            }
            if (d.words) {
                if (d.words.purge) {
                    $('#wpbk-purge-word').attr('data-word', d.words.purge).attr('placeholder', '输入：' + d.words.purge);
                }
                if (d.words.rollback) {
                    $('#wpbk-rollback-word').attr('data-word', d.words.rollback).attr('placeholder', '输入：' + d.words.rollback);
                }
            }
            gateSync();
        }, function (err) {
            $info.removeClass('is-on').text('快照状态读取失败：' + err.message);
        });
    }

    // 重置网站：先做快照再重置
    purgeRef = runner({
        startAction: 'wpbk_gate_purge_start',
        stepAction: 'wpbk_gate_purge_step',
        statusAction: 'wpbk_gate_status',
        abortAction: null,
        startBtn: '#wpbk-purge-start',
        isActive: function (d) {
            return !!(d && d.done === false && d.phase && d.phase !== 'idle' && d.phase !== 'done');
        },
        onStep: function (d) {
            var parts = [];
            if (d.note) {
                parts.push(d.note);
            }
            if (d.deleted_files) {
                parts.push('已删文件 ' + d.deleted_files);
            }
            if (d.cleared_tables) {
                parts.push('已清表 ' + d.cleared_tables + ' 张');
            }
            if (d.errors) {
                parts.push('错误 ' + d.errors);
            }
            paintProgress('#wpbk-purge-prog', d.progress, phaseText(d.phase), parts.join(' · '));
            pushLog('#wpbk-purge-log', (phaseText(d.phase) || '') + ' ' + (d.progress || 0) + '% ' + parts.join(' · '));
        },
        onDone: function (res) {
            var text = '重置完成：删掉 ' + (res.deleted_files || 0) + ' 个文件、清掉 '
                + (res.cleared_tables || 0) + ' 张表的数据，快照 ' + human(res.snapshot_size)
                + '，用时 ' + (res.seconds || 0) + ' 秒';
            paintProgress('#wpbk-purge-prog', 100, '完成', text, 'ok');
            pushLog('#wpbk-purge-log', '✔ ' + text);
            $('#wpbk-purge-word').val('');
            loadGate();
        },
        onError: function (msg) {
            paintProgress('#wpbk-purge-prog', 0, '失败', msg, 'err');
            pushLog('#wpbk-purge-log', '✘ ' + msg);
        },
        onSettle: gateSync
    });

    $('#wpbk-purge-start').on('click', function () {
        var word = $.trim($('#wpbk-purge-word').val());
        clearLog('#wpbk-purge-log');
        paintProgress('#wpbk-purge-prog', 0, '准备中', '先做回滚快照，再重置…');
        purgeRef.run({ confirm: word, snapshot: 1 });
    });

    // 回滚
    rollbackRef = runner({
        startAction: 'wpbk_gate_rollback_start',
        stepAction: 'wpbk_gate_rollback_step',
        statusAction: 'wpbk_gate_status',
        abortAction: null,
        startBtn: '#wpbk-rollback-start',
        isActive: function (d) {
            return !!(d && d.done === false && d.phase && d.phase !== 'idle' && d.phase !== 'done');
        },
        onStep: function (d) {
            var parts = [];
            if (d.note) {
                parts.push(d.note);
            }
            if (d.restored_files) {
                parts.push('已还原文件 ' + d.restored_files);
            }
            if (d.errors) {
                parts.push('错误 ' + d.errors);
            }
            paintProgress('#wpbk-rollback-prog', d.progress, phaseText(d.phase), parts.join(' · '));
            pushLog('#wpbk-rollback-log', (phaseText(d.phase) || '') + ' ' + (d.progress || 0) + '% ' + parts.join(' · '));
        },
        onDone: function (res) {
            var text = '回滚完成：文件 ' + (res.files || 0) + ' 个 · SQL ' + (res.sql || 0)
                + ' 条 · 用时 ' + (res.seconds || 0) + ' 秒';
            paintProgress('#wpbk-rollback-prog', 100, '完成', text, 'ok');
            pushLog('#wpbk-rollback-log', '✔ ' + text);
            $('#wpbk-rollback-word').val('');
            loadGate();
        },
        onError: function (msg) {
            paintProgress('#wpbk-rollback-prog', 0, '失败', msg, 'err');
            pushLog('#wpbk-rollback-log', '✘ ' + msg);
        },
        onSettle: gateSync
    });

    $('#wpbk-rollback-start').on('click', function () {
        var word = $.trim($('#wpbk-rollback-word').val());
        clearLog('#wpbk-rollback-log');
        paintProgress('#wpbk-rollback-prog', 0, '准备中', '正在用快照还原…');
        rollbackRef.run({ confirm: word });
    });

    /* ============================================================
     * 九、线上克隆
     * ========================================================== */

    function copyText(text, $btn) {
        var old = $btn.text();
        var done = function () {
            $btn.text('已复制');
            setTimeout(function () {
                $btn.text(old);
            }, 1500);
        };
        var fallback = function () {
            var el = document.createElement('textarea');
            el.value = text;
            el.style.position = 'fixed';
            el.style.left = '-9999px';
            document.body.appendChild(el);
            el.select();
            var ok = false;
            try {
                ok = document.execCommand('copy');
            } catch (e) {
                ok = false;
            }
            document.body.removeChild(el);
            if (ok) {
                done();
            } else {
                window.prompt('这串需要手动复制：', text);
            }
        };
        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(text).then(done, fallback);
        } else {
            fallback();
        }
    }

    function renderRecv(records) {
        var $tb = $('#wpbk-recv-table tbody').empty();
        if (!records || !records.length) {
            $tb.append('<tr class="wpbk-empty"><td colspan="5" class="wpbk-hint">还没有接收记录。</td></tr>');
            return;
        }
        records.forEach(function (r) {
            $('<tr>')
                .append($('<td>').text(fmtTime(r.time)))
                .append($('<td>').text(String(r.from || '').replace(/^https?:\/\//, '') || '—'))
                .append($('<td>').text(human(r.bytes)))
                .append($('<td>').append($('<span>')
                    .addClass('wpbk-tag ' + (r.ok ? 'wpbk-tag-ok' : 'wpbk-tag-bad'))
                    .text(r.ok ? '成功' : '失败')))
                .append($('<td>').addClass('wpbk-hint').text(r.note || ''))
                .appendTo($tb);
        });
    }

    function loadPeer() {
        api('wpbk_peer_info').then(function (d) {
            d = d || {};
            $('#wpbk-pair').val(d.pair || '');
            var rec = d.receiving || {};
            $('#wpbk-receiving').prop('checked', !!rec.enabled);
            $('#wpbk-receiving-note').text(rec.enabled ? '已开启：对方可以推过来。' : '已关闭：对方推过来的请求会被拒绝。');
            renderRecv(d.records || []);
        }, function (err) {
            $('#wpbk-pair').attr('placeholder', '读取失败：' + err.message);
        });
    }

    $('#wpbk-pair-copy').on('click', function () {
        var v = $('#wpbk-pair').val();
        if (!v) {
            return;
        }
        copyText(v, $(this));
    });

    // 换密钥是不可逆操作：按钮点两次才真正执行，不用 confirm 打断
    var rotateArmed = 0;
    $('#wpbk-pair-rotate').on('click', function () {
        var $btn = $(this);
        var tip = $('#wpbk-receiving-note');

        if (!rotateArmed) {
            rotateArmed = 1;
            $btn.text('再点一次换密钥').addClass('wpbk-armed');
            tip.text('换密钥会让旧配对串立刻失效，正在推的对方会断掉。确认就再点一次。');
            setTimeout(function () {
                rotateArmed = 0;
                $btn.text('换密钥').removeClass('wpbk-armed');
            }, 5000);
            return;
        }

        rotateArmed = 0;
        $btn.prop('disabled', true).text('换密钥').removeClass('wpbk-armed');
        api('wpbk_peer_rotate').then(function (d) {
            $('#wpbk-pair').val((d && d.pair) || '');
            tip.removeClass('wpbk-err').text('密钥已更换，把新的配对串给要推过来的那台站。');
        }, function (err) {
            tip.addClass('wpbk-err').text(err.message);
        }).then(function () {
            $btn.prop('disabled', false);
        });
    });

    $('#wpbk-receiving').on('change', function () {
        var $c = $(this);
        var want = $c.is(':checked');
        $c.prop('disabled', true);
        api('wpbk_peer_receiving', { enabled: want ? 1 : 0 }).then(function (d) {
            var on = (d && typeof d.enabled !== 'undefined') ? !!d.enabled : want;
            $c.prop('checked', on);
            $('#wpbk-receiving-note').text(on ? '已开启：对方可以推过来。' : '已关闭：对方推过来的请求会被拒绝。');
        }, function (err) {
            $c.prop('checked', !want);
            $('#wpbk-receiving-note').addClass('wpbk-err').text(err.message);
        }).then(function () {
            $c.prop('disabled', false);
        });
    });

    $('#wpbk-push-test').on('click', function () {
        var pair = $.trim($('#wpbk-push-pair').val());
        var $msg = $('#wpbk-push-msg').removeClass('wpbk-err');
        if (!pair) {
            $msg.addClass('wpbk-err').text('先把目标站的配对串粘进来（地址||密钥）。');
            return;
        }
        var $btn = $(this).prop('disabled', true).text('连接中…');
        $msg.text('正在连接目标站…');
        api('wpbk_peer_test', { pair: pair }).then(function (d) {
            d = d || {};
            $msg.html('连上了：' + esc(d.target || '') + ' · 插件 v' + esc(d.version || '')
                + ' · 可用空间 ' + esc(human(d.disk_free)) + ' · 往返 ' + (d.ms || 0) + ' ms');
        }, function (err) {
            $msg.addClass('wpbk-err').text(err.message);
        }).then(function () {
            $btn.prop('disabled', false).text('测试连接');
        });
    });

    var push = runner({
        startAction: 'wpbk_push_start',
        stepAction: 'wpbk_push_step',
        statusAction: 'wpbk_push_status',
        abortAction: 'wpbk_push_abort',
        startBtn: '#wpbk-push-start',
        abortBtn: '#wpbk-push-abort',
        onStep: function (d) {
            var parts = [];
            if (d.note) {
                parts.push(d.note);
            }
            if (d.total_bytes) {
                parts.push(human(d.sent_bytes) + ' / ' + human(d.total_bytes));
            }
            if (d.total_chunks) {
                parts.push('第 ' + (d.chunks || 0) + '/' + d.total_chunks + ' 块');
            }
            if (d.speed) {
                parts.push(human(d.speed) + '/秒');
            }
            paintProgress('#wpbk-push-prog', d.progress, phaseText(d.phase), parts.join(' · '));
            pushLog('#wpbk-push-log', (phaseText(d.phase) || '') + ' ' + (d.progress || 0) + '% ' + parts.join(' · '));
        },
        onDone: function (res) {
            var text = '直推完成：' + human(res.bytes) + ' · ' + (res.files || 0) + ' 个文件 / '
                + (res.chunks || 0) + ' 块 · 用时 ' + (res.seconds || 0) + ' 秒 · 目标 '
                + (res.target || '');
            paintProgress('#wpbk-push-prog', 100, '完成', text, 'ok');
            pushLog('#wpbk-push-log', '✔ ' + text);
            $('#wpbk-push-msg').removeClass('wpbk-err').text('已推完并写在目标站。目标站前台建议先看一眼，再继续改内容。');
        },
        onError: function (msg) {
            paintProgress('#wpbk-push-prog', 0, '失败', msg, 'err');
            pushLog('#wpbk-push-log', '✘ ' + msg);
        },
        onAbort: function () {
            paintProgress('#wpbk-push-prog', 0, '已中止', '已中止，目标站未完成的分块会被清理。');
            pushLog('#wpbk-push-log', '任务已中止');
        }
    });

    $('#wpbk-push-start').on('click', function () {
        var pair = $.trim($('#wpbk-push-pair').val());
        if (!pair) {
            $('#wpbk-push-msg').addClass('wpbk-err').text('先把目标站的配对串粘进来（地址||密钥）。');
            return;
        }
        clearLog('#wpbk-push-log');
        paintProgress('#wpbk-push-prog', 0, '准备中', '正在探测目标站…');
        $('#wpbk-push-msg').removeClass('wpbk-err').text('');
        push.run({ pair: pair });
    });

    $('#wpbk-push-abort').on('click', function () {
        push.abort();
    });

    // 线上克隆：一个卡片，按角色切换源站 / 目标站
    function switchPeerRole(role) {
        $('.wpbk-peer-role').each(function () {
            var $this = $(this);
            if ($this.attr('data-for') === role) {
                $this.show();
            } else {
                $this.hide();
            }
        });
        if (role === 'target') {
            loadPeer();
        }
    }
    $('#wpbk-peer-role').on('change', function () {
        switchPeerRole($(this).val());
    });

    /* ============================================================
     * 十、面板初始化
     * ========================================================== */

    function loadInfo() {
        api('wpbk_info').then(function (d) {
            d = d || {};
            if (d.version) {
                $('#wpbk-version').text('v' + d.version);
            }
            if (typeof d.free_space !== 'undefined') {
                $('#wpbk-disk-free').text(human(d.free_space));
            }
            if (typeof d.disk_total !== 'undefined' && d.disk_total) {
                $('#wpbk-disk-total').text(human(d.disk_total));
            }
            if (d.packages) {
                renderPackages(d.packages);
            }
            var bits = [];
            if (d.php) {
                bits.push('PHP ' + d.php);
            }
            if (d.memory_limit) {
                bits.push('内存上限 ' + d.memory_limit);
            }
            if (typeof d.uploads_size !== 'undefined' && d.uploads_size) {
                bits.push('uploads ' + human(d.uploads_size));
            }
            if (d.webp) {
                bits.push('WebP ' + (d.webp.ok ? '可用（' + (d.webp.engine || '?') + '）' : '不可用'));
            }
            if (typeof d.zip !== 'undefined') {
                bits.push('ZipArchive ' + (d.zip ? '可用' : '不可用'));
            }
            if (bits.length) {
                $('#wpbk-env-note').text('本机环境：' + bits.join(' · '));
            }
        }, function (err) {
            $('#wpbk-pkg-note').addClass('wpbk-err').text('读取站点信息失败：' + err.message);
        });
    }

    $('#wpbk-check-update').on('click', function () {
        var $btn = $(this).prop('disabled', true).text('检查中…');
        var $note = $('#wpbk-update-note').removeClass('wpbk-err').text('');
        api('wpbk_update_check').then(function (d) {
            d = d || {};
            var cur = d.installed || '';
            if (d.api_ok === false) {
                $note.addClass('wpbk-err').text('连不上 GitHub 更新接口（可能是主机出站限制），无法确认是否有新版本。当前 v' + cur + '，可到仓库 Releases 页手动下载 zip。');
                return;
            }
            if (d.has_update) {
                $note.text('发现新版本 v' + (d.latest || '') + '（当前 v' + cur + '） ');
                $('<button type="button" class="button button-small">').text('立即更新')
                    .on('click', function () {
                        doUpdate($(this));
                    })
                    .appendTo($note);
            } else {
                $note.text('已是最新版本 v' + cur);
            }
        }, function (err) {
            $note.addClass('wpbk-err').text(err.message);
        }).then(function () {
            $btn.prop('disabled', false).text('检查更新');
        });
    });

    function doUpdate($btn) {
        $btn.prop('disabled', true).text('更新中…');
        var $note = $('#wpbk-update-note');
        api('wpbk_update_do').then(function (d) {
            $note.removeClass('wpbk-err').text('已更新到 v' + ((d && d.version) || '') + '，刷新页面加载新版。 ');
            $('<button type="button" class="button button-small">').text('刷新')
                .on('click', function () {
                    window.location.reload();
                })
                .appendTo($note);
            $btn.remove();
        }, function (err) {
            $note.addClass('wpbk-err').text(err.message);
            $btn.prop('disabled', false).text('立即更新');
        });
    }

    $(function () {
        var saved = 'backup';
        try {
            saved = localStorage.getItem('wpbk_pane') || 'backup';
        } catch (e) {
            saved = 'backup';
        }
        openPane(saved);
        modeSync();
        loadInfo();
        loadGate();
        loadPeer();
        switchPeerRole($('#wpbk-peer-role').val() || 'source');

        // 接管上次没跑完的任务：刷新页面后照样能接着跑
        backup.resume();
        restore.resume();
        push.resume();
        purgeRef.resume();
        rollbackRef.resume();
    });
})(jQuery);
