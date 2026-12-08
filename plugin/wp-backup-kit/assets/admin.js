(function ($) {
  const post = (action, data) =>
    $.post(WPBK.ajax, $.extend({ action: action, nonce: WPBK.nonce }, data || {}));

  const human = (b) => {
    b = +b || 0;
    if (b < 1024) return b + ' B';
    if (b < 1048576) return (b / 1024).toFixed(0) + ' KB';
    if (b < 1073741824) return (b / 1048576).toFixed(1) + ' MB';
    return (b / 1073741824).toFixed(2) + ' GB';
  };

  // 目录表：每一行就是备份范围，勾选即生效，表尾实时合计
  let DIRS = null;

  function pickSum() {
    if (!DIRS) return;
    let n = 0, files = 0, raw = 0, packed = 0, empty = 0;
    $('.wpbk-pick:checked').each(function () {
      const v = DIRS[$(this).data('dir')];
      if (!v) return;
      n++;
      if (v.count > 0) { files += v.count; raw += v.bytes || 0; packed += v.packed || 0; } else { empty++; }
    });
    $('#wpbk-pick-files').text(files);
    $('#wpbk-pick-raw').text(human(raw));
    $('#wpbk-pick-packed').text(human(packed));
    $('#wpbk-pick-note').text(n + ' 个目录' + (empty ? '（其中 ' + empty + ' 个当前模式下无可打包文件）' : ''));
    $('#wpbk-start-est').text('当前范围预计 ' + human(packed) + ' · ' + files + ' 个文件（不含数据库）');
  }

  function setPicks(fn) {
    $('.wpbk-pick').each(function () {
      if (this.disabled) return;      // 必需项锁死
      const k = $(this).data('dir');
      $(this).prop('checked', !!fn(k, DIRS[k]));
    });
    pickSum();
  }

  function pickPayload() {
    if (!DIRS) return {};           // 没扫过就按模式默认，不要凭空传空清单
    const arr = [];
    $('.wpbk-pick:checked').each(function () { arr.push($(this).data('dir')); });
    return { pick_mode: 'custom', pick: arr };
  }

  const KIND_TAG = {
    required: '必需', self: '本插件备份', always: '系统垃圾',
    trash: '回收站', oldbackup: '旧备份包', regen: '可再生成', optional: ''
  };
  const NICE = {
    '#root': '根目录文件（wp-config.php / index.php 等）',
    'wp-content/#files': 'wp-content 根下文件（object-cache.php 等）',
    'wp-content/uploads/#files': 'uploads 根下散文件'
  };

  // 1. 扫描
  function renderScan(d) {
    let html = '<table class="widefat striped wpbk-tbl"><thead><tr><th>模式</th><th>文件数</th><th>原始体积</th>' +
      '<th title="按实测压缩率折算：已压缩媒体≈1，PHP/CSS/JS≈0.3">预计包体</th></tr></thead><tbody>';
    Object.keys(d.profiles).forEach(function (k) {
      const p = d.profiles[k];
      if (p.pending) {
        html += '<tr><td><b>' + p.label + '</b><br><code>' + k + '</code></td>' +
          '<td colspan="3" class="wpbk-hint">需先采集前端引用（要爬一遍站，点下面的「测算克隆包」）</td></tr>';
      } else {
        html += '<tr><td><b>' + p.label + '</b><br><code>' + k + '</code></td><td>' + p.files + '</td>' +
          '<td>' + p.human + '</td><td><b>' + p.packed_human + '</b></td></tr>';
      }
    });
    html += '</tbody></table>';
    html += '<p class="wpbk-hint">原始体积 = 文件实际字节；预计包体 = 按压缩率折算后的大小。数据库另算：约 ' + human(d.db) + '</p>';

    // 备份范围表：目录 + 勾选 + 合计
    DIRS = (d.dirs && Object.keys(d.dirs).length) ? d.dirs : null;
    if (DIRS) {
      const from = d.scope_from;
      const cur = $('input[name=wpbk-profile]:checked').val();
      html += '<div class="wpbk-scope-hd"><b>备份范围</b>（勾选即生效，取消的目录整个不进包）' +
        '<span class="wpbk-hint">' + (from && from !== cur
          ? '该模式还没采集，下面按「完整备份」口径展示，先点「测算克隆包」才准'
          : '按当前模式口径测算') + '</span></div>';
      html += '<p class="wpbk-row wpbk-scope-btns">' +
        '<button type="button" class="button button-small" id="wpbk-pick-default">按模式默认</button>' +
        '<button type="button" class="button button-small" id="wpbk-pick-all">全选</button>' +
        '<button type="button" class="button button-small" id="wpbk-pick-none">仅必需</button>' +
        '<span class="wpbk-hint">灰色为必需项，不打包就跑不起来</span></p>';
      html += '<div class="wpbk-dirs"><table class="widefat striped wpbk-tbl wpbk-dirtbl"><thead><tr>' +
        '<th style="width:32px"></th><th>目录</th><th>文件</th><th>体积</th><th>预计包体</th><th>占全站</th><th>说明</th>' +
        '</tr></thead><tbody>';
      Object.keys(DIRS).forEach(function (k) {
        const v = DIRS[k];
        const on = v.count > 0;
        let note = KIND_TAG[v.kind] || '';
        if (v.count > 0 && v.skip > 0) {
          note += (note ? ' · ' : '') + '另有 ' + v.skip + ' 个按规则不打包';
        } else if (v.count === 0 && v.skip > 0) {
          note += (note ? ' · ' : '') + '当前模式下 ' + v.skip + ' 个文件不打包';
        }
        const pct = d.profiles.full && d.profiles.full.bytes
          ? Math.round((v.count ? v.bytes : 0) / d.profiles.full.bytes * 100) : 0;
        html += '<tr' + (v.required ? ' class="wpbk-req"' : '') + '><td><input type="checkbox" class="wpbk-pick" data-dir="' + k + '"' +
          (on ? ' checked' : '') + (v.required ? ' disabled' : '') + '></td>' +
          '<td><code>' + (NICE[k] || k) + '</code></td>' +
          '<td>' + v.count + '</td>' +
          '<td>' + (v.count ? human(v.bytes) : '<span class="wpbk-hint">' + (v.skip ? human(v.skip_bytes) : '—') + '</span>') + '</td>' +
          '<td>' + (v.count ? human(v.packed) : '—') + '</td>' +
          '<td>' + (pct ? pct + '%' : '—') + '</td>' +
          '<td>' + (note ? '<span class="wpbk-hint">' + note + '</span>' : '') + '</td></tr>';
      });
      html += '</tbody><tfoot><tr class="wpbk-total"><td></td><td><b>合计</b> <span id="wpbk-pick-note" class="wpbk-hint"></span></td>' +
        '<td><b id="wpbk-pick-files">0</b></td><td><b id="wpbk-pick-raw">0</b></td>' +
        '<td><b id="wpbk-pick-packed">0</b></td><td colspan="2" class="wpbk-hint">不含数据库（约 ' + human(d.db) + '）</td></tr></tfoot></table></div>';
    } else {
      html += '<p class="wpbk-hint">没有可选的目录数据。</p>';
    }

    const full = d.profiles.full;
    if (full) {
      const t = full.by_type || {};
      const label = { core: '核心', plugins: '插件', themes: '主题', media: '母版图', thumb: '缩略图', scaled: 'scaled 主图', video: '视频', doc: '文档', config: '配置', content: '其它（语言包等）' };
      const parts = Object.keys(t).sort(function (a, b) { return t[b].bytes - t[a].bytes; })
        .map(function (k) { return (label[k] || k) + ' ' + t[k].count + ' 个 / ' + human(t[k].bytes); });
      if (parts.length) html += '<p class="wpbk-hint">' + parts.join(' · ') + '</p>';
      if (full.trash && full.trash.count) {
        html += '<p class="wpbk-hint wpbk-err">已排除媒体回收站：' + full.trash.count + ' 个文件 / ' +
          human(full.trash.bytes) + '。这类目录是插件把「判定未使用」的图挪出来的暂存区，要一起打包请勾选「包含媒体回收站」。</p>';
      }
      if (full.oldbackup && full.oldbackup.count) {
        html += '<p class="wpbk-hint wpbk-err">已排除其他备份包：' + full.oldbackup.count + ' 个文件 / ' +
          human(full.oldbackup.bytes) + '（wpvivid 等旧备份，备份里套备份没有意义）。要一起打包请勾选「包含其他备份包」。</p>';
      }
    }

    if (d.harvest) {
      // 时间一律以服务器为准（服务端已格式化好，前端不再转时区）
      const htime = d.harvest.time_human || (new Date(d.harvest.time * 1000).toISOString().replace('T', ' ').slice(0, 16) + '（UTC）');
      html += '<p class="wpbk-hint">引用清单采集于 ' + htime +
        '：' + d.harvest.pages + ' 页 / ' + d.harvest.refs + ' 条引用 → 保留 ' + d.harvest.picked + ' 张图</p>';
    }
    html += '<p class="wpbk-row"><button class="button" id="wpbk-measure">' +
      (d.harvest ? '重新测算克隆包' : '测算克隆包') + '</button>' +
      '<span class="wpbk-hint">只爬站统计，不写包，不落盘</span></p>';
    html += '<div id="wpbk-measure-result" class="wpbk-result"></div>';
    $('#wpbk-scan-result').html(html);
    pickSum();
  }

  function scan(extra) {
    const btn = $('#wpbk-scan').prop('disabled', true).text('扫描中…');
    $('#wpbk-scan-result').html('<p class="wpbk-hint">正在遍历文件，站点大时需要十几秒…</p>');
    post('wpbk_scan', {
      cap: $('#wpbk-cap').val(),
      profile: $('input[name=wpbk-profile]:checked').val(),
      trash: $('#wpbk-trash').is(':checked') ? 1 : 0,
      backups: $('#wpbk-backups').is(':checked') ? 1 : 0
    })
      .done(function (res) {
        if (!res.success) {
          $('#wpbk-scan-result').html('<p class="wpbk-err">' + (res.data && res.data.message || '扫描失败') + '</p>');
          return;
        }
        renderScan(res.data);
        if (extra) $('#wpbk-scan-result').prepend(extra);
      })
      .fail(function () {
        $('#wpbk-scan-result').html('<p class="wpbk-err">请求失败，可能被安全插件拦截或超时，建议改用 WP-CLI：wp wpbk scan</p>');
      })
      .always(function () {
        btn.prop('disabled', false).text('重新扫描');
      });
  }

  $('#wpbk-scan').on('click', scan);

  // 网址替换自检：用假域名验证编解码，不碰真实数据
  $('#wpbk-selftest').on('click', function () {
    const $btn = $(this).prop('disabled', true).text('自检中…');
    const $box = $('#wpbk-selftest-result').html('<p class="wpbk-hint">正在跑用例…</p>');
    post('wpbk_selftest', {})
      .done(function (res) {
        if (!res.success) { $box.html('<p class="wpbk-err">' + ((res.data && res.data.message) || '自检失败') + '</p>'); return; }
        const d = res.data;
        let html = '<p class="' + (d.fail ? 'wpbk-err' : '') + '">' +
          (d.fail ? '有 ' + d.fail + ' 项没通过，换域名会出问题，先别打包。' : '全部 ' + d.pass + ' 项通过，编解码可信。') + '</p>' +
          '<table class="wpbk-table"><tbody>';
        (d.cases || []).forEach(function (c) {
          html += '<tr><td>' + (c.ok ? '✅' : '❌') + '</td><td>' + c.case + '</td><td><code>' +
            String(c.detail || '').replace(/</g, '&lt;') + '</code></td></tr>';
        });
        $box.html(html + '</tbody></table>');
      })
      .fail(function () { $box.html('<p class="wpbk-err">请求失败，可能被安全插件拦截</p>'); })
      .always(function () { $btn.prop('disabled', false).text('网址替换自检'); });
  });

  // 目录表是动态渲染的，事件全部委托到 document
  $(document).on('click', '#wpbk-pick-default', function () {
    setPicks(function (k, v) { return v && v.count > 0; });
  });
  $(document).on('click', '#wpbk-pick-all', function () {
    setPicks(function () { return true; });
  });
  $(document).on('click', '#wpbk-pick-none', function () {
    setPicks(function () { return false; });
  });
  $(document).on('change', '.wpbk-pick', pickSum);

  // 两个「包含」开关会改变全站口径，扫描数据就过期了
  $('#wpbk-trash, #wpbk-backups').on('change', function () {
    if (DIRS) $('#wpbk-pick-note').text('开关已改，重新扫描后合计才准');
  });

  // 换模式后目录口径不同（精简去缩略图、克隆只留引用图），必须重扫
  $('input[name=wpbk-profile]').on('change', function () {
    if (!DIRS) return;
    DIRS = null;
    $('#wpbk-scan-result').prepend('<p class="wpbk-hint wpbk-err">模式已切换，点「重新扫描」刷新目录口径与体积（当前合计作废）。</p>');
    if ($('#wpbk-pick-note').length) $('#wpbk-pick-note').text('模式已切换，请重新扫描');
    $('#wpbk-start-est').text('');
  });

  // 测算克隆包：采集 → 生成保留清单 → 按清单重新估算
  $(document).on('click', '#wpbk-measure', function () {
    const $b = $(this).prop('disabled', true).text('采集中…');
    const $out = $('#wpbk-measure-result').html('<p class="wpbk-hint">正在读取 sitemap 并抓取页面…</p>');
    post('wpbk_measure_start', { cap: $('#wpbk-cap').val() })
      .done(function (res) {
        if (!res.success) { $out.html('<p class="wpbk-err">' + (res.data && res.data.message || '启动失败') + '</p>'); $b.prop('disabled', false).text('重新测算克隆包'); return; }
        measureStep();
      })
      .fail(function () { $out.html('<p class="wpbk-err">启动请求失败</p>'); $b.prop('disabled', false).text('重新测算克隆包'); });

    function measureStep() {
      post('wpbk_measure_step')
        .done(function (res) {
          if (!res.success) {
            $out.html('<p class="wpbk-err">' + (res.data && res.data.message || '采集中断') + '</p>');
            $b.prop('disabled', false).text('重新测算克隆包');
            return;
          }
          const d = res.data;
          if (!d.done) {
            $out.html('<p class="wpbk-hint">已抓 ' + d.pages + ' 页 / ' + d.refs + ' 条引用（' + d.progress + '%）…</p>');
            setTimeout(measureStep, 300);
            return;
          }
          const msg = '<p><b>克隆包预计 ' + d.packed_human + '</b>（原始 ' + d.human + '，' + d.files + ' 个文件）· ' +
            d.pages + ' 页 / ' + d.refs + ' 条引用 → 保留 ' + d.picked +
            ' 张图（丢弃 ' + d.dropped + ' 个尺寸），图片合计 ' + d.image_bytes + '</p>';
          $b.prop('disabled', false).text('重新测算克隆包');
          scan(msg);
        })
        .fail(function () {
          $out.html('<p class="wpbk-err">请求中断，可改用 WP-CLI：wp wpbk harvest && wp wpbk scan</p>');
          $b.prop('disabled', false).text('重新测算克隆包');
        });
    }
  });

  // 换限宽后旧清单失效，提示重测
  $('#wpbk-cap').on('change', function () {
    if ($('#wpbk-measure').length) {
      $('#wpbk-measure-result').html('<p class="wpbk-hint">限宽已改，需重新测算才会按新宽度选图。</p>');
    }
  });

  // 2. 备份
  let running = false;
  let reloaded = false;
  function step() {
    post('wpbk_step')
      .done(function (res) {
        if (!res.success) {
          stop(res.data && res.data.message || '步骤失败');
          return;
        }
        paint(res.data, true);
        if (res.data.phase === 'done' || res.data.phase === 'error') {
          stop();
        } else {
          setTimeout(step, 300);
        }
      })
      .fail(function () { stop('请求中断'); });
  }

  function paint(s, allowReload) {
    $('#wpbk-progress-card').show();
    $('#wpbk-phase').text(s.phase);
    $('#wpbk-bar-fill').css('width', (s.progress || 0) + '%');
    let text = '进度 ' + s.progress + '% · 文件 ' + s.files_done + '/' + s.files_total + ' · 已写 ' + human(s.bytes);
    if (s.phase === 'error') text = '出错：' + (s.error || '未知');
    if (s.phase === 'done') text = '完成：' + (s.archive || '') + ' · ' + human(s.bytes);
    $('#wpbk-progress-text').text(text);
    if (s.log) $('#wpbk-log').text(s.log.join('\n'));
    if (s.phase === 'done' || s.phase === 'error') {
      $('#wpbk-resume-row').toggle(s.phase === 'error');
    }
    // 只允许「本次任务跑到完成」触发一次刷新，避免每次进页面都重载（会闪）
    if (s.phase === 'done' && allowReload && !reloaded) {
      reloaded = true;
      setTimeout(function () { location.reload(); }, 1500);
    }
  }

  function stop(msg) {
    running = false;
    $('#wpbk-start').prop('disabled', false);
    $('#wpbk-abort').prop('disabled', true);
    if (msg) $('#wpbk-progress-text').append(' · ' + msg);
  }

  $('#wpbk-start').on('click', function () {
    if (running) return;
    const profile = $('input[name=wpbk-profile]:checked').val();
    const cap = $('#wpbk-cap').val();
    running = true;
    $(this).prop('disabled', true);
    $('#wpbk-abort').prop('disabled', false);
    $('#wpbk-progress-card').show();
    $('#wpbk-bar-fill').css('width', '0%');
    $('#wpbk-progress-text').text('启动中…');
    post('wpbk_start', $.extend({
      profile: profile,
      cap: cap,
      trash: $('#wpbk-trash').is(':checked') ? 1 : 0,
      backups: $('#wpbk-backups').is(':checked') ? 1 : 0
    }, pickPayload()))
      .done(function (res) {
        if (!res.success) { stop(res.data && res.data.message || '启动失败'); return; }
        step();
      })
      .fail(function () { stop('启动请求失败'); });
  });

  $('#wpbk-abort').on('click', function () {
    post('wpbk_abort').always(function () {
      running = false;
      $('#wpbk-progress-text').text('已中止');
      setTimeout(function () { location.reload(); }, 800);
    });
  });

  // 3. 校验
  $(document).on('click', '.wpbk-verify', function () {
    const f = $(this).data('file');
    const $btn = $(this).prop('disabled', true).text('校验中…');
    post('wpbk_verify', { file: f })
      .done(function (res) {
        if (!res.success) { alert(res.data && res.data.message || '校验失败'); return; }
        const d = res.data;
        let msg = '包内条目 ' + d.entries + ' 个\n';
        const m = d.manifest;
        if (m) {
          msg += '模式 ' + m.profile + ' / 生成 ' + m.created + ' / ' + m.bytes + '\n';
          if (m.scope) {
            const s = m.scope;
            msg += '范围：' + (s.picked === null ? '全站（按模式规则）' : s.picked.length + ' 个自选目录') +
              (s.include_trash ? ' + 媒体回收站' : '') + (s.include_backups ? ' + 其他备份包' : '') + '\n';
          }
          if (m.verify) {
            msg += '引用自检：' + m.verify.in_pack + '/' + m.verify.expected + ' 个页面引用文件在包内' +
              (m.verify.missing_count ? '（缺 ' + m.verify.missing_count + ' 个）' : '') + '\n';
          }
          if (m.dirs) {
            const keys = Object.keys(m.dirs).slice(0, 6);
            msg += '包内目录：' + keys.map(function (k) {
              return k + '(' + m.dirs[k].count + '/' + m.dirs[k].human + ')';
            }).join('，') + (Object.keys(m.dirs).length > 6 ? ' 等' : '') + '\n';
          }
        }
        msg += d.missing_count ? '缺失 ' + d.missing_count + ' 个，例如：\n' + d.missing.slice(0, 5).join('\n') : '校验通过，无缺失';
        alert(msg);
      })
      .always(function () { $btn.prop('disabled', false).text('校验'); });
  });

  // 4. 修剪元数据
  $('#wpbk-prune').on('click', function () {
    if (!confirm('只修改附件元数据，不会删除图片。继续？')) return;
    const $b = $(this).prop('disabled', true).text('处理中…');
    post('wpbk_prune')
      .done(function (res) {
        $('#wpbk-prune-result').html('<p>' + ((res.data && res.data.message) || '完成') + '</p>');
      })
      .always(function () { $b.prop('disabled', false).text('修剪附件元数据'); });
  });

  // 5. 恢复
  let restoring = false;
  let rDone = false;
  let rReauth = false;

  // ---- 恢复向导：三步切换 ----
  function setStep(n) {
    const $card = $('#wpbk-restore-card');
    if (!$card.length) return;
    $card.attr('data-step', n);
    $card.find('.wpbk-step').hide();
    $card.find('[data-step-pane="' + n + '"]').show();
    $card.find('.wpbk-stepper li').each(function () {
      const s = parseInt($(this).attr('data-step-dot'), 10);
      $(this).toggleClass('is-active', s === n).toggleClass('is-done', s < n);
    });
  }

  function escapeHtml(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  function refreshSummary() {
    const files = $('#wpbk-r-files').is(':checked');
    const db = $('#wpbk-r-db').is(':checked');
    const snap = $('#wpbk-r-snap').is(':checked');
    const rep = $('#wpbk-r-replace-admin').is(':checked');
    const $opt = $('#wpbk-restore-file option:selected');
    $('#wpbk-sum-file').text($('#wpbk-restore-file').val() ? $opt.text() : '—');
    $('#wpbk-sum-what').text([files ? '文件' : '', db ? '数据库' : ''].filter(Boolean).join(' + ') || '（未选择）');
    $('#wpbk-sum-user').text(rep
      ? '用包里的账号密码，恢复后自动以包内管理员身份登录'
      : '保留本站账号密码，恢复完成后自动登录，不用重新输密码');
    $('#wpbk-sum-snap').text(snap
      ? '恢复前自动快照，效果不满意可一键回到恢复前'
      : '未开启快照——恢复后无法一键回滚');
  }

  $(function () {
    if (!$('#wpbk-restore-card').length) return;
    $('#wpbk-step-next').on('click', function () {
      if (!$('#wpbk-restore-file').val()) { alert('先选一个备份包（或先上传一个）'); return; }
      refreshSummary();
      setStep(2);
    });
    $('#wpbk-step-back').on('click', function () { setStep(1); });
    $('#wpbk-step-restart').on('click', function () { setStep(1); });
    $('#wpbk-r-files, #wpbk-r-db, #wpbk-r-snap, #wpbk-r-replace-admin').on('change', refreshSummary);
    refreshSummary();
  });

  function rPaint(d, opts) {
    opts = opts || {};
    setStep(3);
    $('#wpbk-restore-progress').show();
    $('#wpbk-r-bar').css('width', (d.progress || 0) + '%');
    let t = '进度 ' + d.progress + '% · 已写 ' + d.written + '/' + d.total + ' 个文件';
    if (d.phase === 'reset_files') t = '重置式恢复：清理包外旧文件（已删 ' + (d.reset_deleted || 0) + ' 个，详见日志）…';
    if (d.phase === 'db') t = '进度 ' + d.progress + '% · 导入数据库，已执行 ' + d.db_stmts + ' 条 SQL';
    if (d.phase === 'reset_db') t = '重置式恢复：清理包外旧表（已删 ' + (d.tables_dropped || 0) + ' 张）…';
    if (d.phase === 'users') t = '写回本站账号与登录态（已恢复 ' + (d.users_restored || 0) + ' 个）…';
    if (d.phase === 'finalize') t = '收尾：刷新缓存、对齐站点地址、重建登录态…';
    if (d.phase === 'done') t = '恢复完成';
    if (d.phase === 'error') t = '恢复出错，已停下（可查看下面的日志）';
    if (d.errs && d.errs.length) t += ' · ' + d.errs.length + ' 个文件异常';
    if (d.db_errs && d.db_errs.length) t += ' · ' + d.db_errs.length + ' 条 SQL 报错';
    $('#wpbk-r-text').text(t);
    if (d.log && d.log.length) $('#wpbk-r-log').text(d.log.join('\n'));

    // 后端已重建登录 cookie（本站账号或包内管理员）：刷新页面换新 nonce 继续跑
    if (d.reauth_user && !rReauth && !opts.noReauth) {
      rReauth = true;
      $('#wpbk-r-title').text('正在切换账号');
      $('#wpbk-r-text').text('已自动登录（无需重新输密码），页面刷新后继续恢复…');
      setTimeout(function () { location.reload(); }, 1500);
      return;
    }

    if (d.phase === 'done' || d.phase === 'error') {
      restoring = false;
      $('#wpbk-r-title').text(d.phase === 'done' ? '恢复完成' : '恢复出错');
      $('#wpbk-restore-go').prop('disabled', false);
      $('#wpbk-restore-abort').prop('disabled', true).hide();
      $('#wpbk-step-restart').show();
      $('#wpbk-r-done').show();
      $('#wpbk-r-bar').css('width', '100%');
      if (d.phase === 'done') {
        $('#wpbk-r-done-text').html(escapeHtml(
          '已恢复 ' + (d.written || 0) + ' 个文件、' + (d.db_stmts || 0) + ' 条 SQL。'
          + (d.reauth_user ? '已自动登录（不用重新输密码）。' : '')
          + (d.reset_deleted ? '清理旧文件 ' + d.reset_deleted + ' 个。' : '')
          + (d.tables_dropped ? '删旧表 ' + d.tables_dropped + ' 张。' : '')
        ) + '<br>' + escapeHtml(d.note || ''));
      } else {
        $('#wpbk-r-done-text').text('恢复中途出错。可按下面的日志排查；若已恢复了大半，建议直接再恢复一次（支持断点续跑）。');
      }
      if (d.phase === 'done' && d.rollback && d.rollback.available) {
        snapPaint(d.rollback);
      } else {
        $('#wpbk-snap-info').text(d.phase === 'done' ? '本次恢复没有可用的自动快照（未勾选「恢复前自动快照」）。' : '');
      }
      if (opts.alert && !rDone) {
        rDone = true;
        let msg = '恢复' + (d.phase === 'done' ? '完成' : '出错') + '。\n文件 ' + d.written + '/' + d.total + '，SQL ' + d.db_stmts + ' 条。';
        if (d.errs && d.errs.length) msg += '\n文件异常：\n' + d.errs.slice(0, 5).join('\n');
        if (d.db_errs && d.db_errs.length) msg += '\nSQL 报错：\n' + d.db_errs.slice(0, 5).join('\n');
        if (d.note) msg += '\n' + d.note;
        if (d.phase === 'done') msg += '\n\n提示：若前台仍跳到旧地址，是浏览器缓存了之前的 301 跳转，清一下浏览器缓存或用无痕窗口访问即可。';
        alert(msg);
      }
      // 完成后不再自动整页刷新：结果就展示在第三页，避免「刚进插件又在恢复」的错觉
    } else {
      $('#wpbk-r-title').text('恢复进行中');
      $('#wpbk-r-done').hide();
      $('#wpbk-restore-abort').prop('disabled', false).show();
      $('#wpbk-step-restart').hide();
    }
  }

  function rStep() {
    post('wpbk_restore_step')
      .done(function (res) {
        if (!res.success) {
          const m = (res.data && res.data.message) || '';
          // 导库覆盖 wp_usermeta（含 session tokens）会挤掉当前登录会话：403/nonce 失效
          // 不是恢复失败，刷新页面重新登录后续跑（状态在服务端，断点续传）
          if (res.status === 403 || /nonce|会话|expired/i.test(m)) { rResume(); return; }
          rPaint({ phase: 'error', progress: 100, written: 0, total: 0, db_stmts: 0, db_errs: [], errs: [m || '步骤失败'] }, { alert: true });
          return;
        }
        try { sessionStorage.removeItem('wpbk_r_resume'); } catch (err) {}
        rPaint(res.data, { alert: true, reload: true });
        if (['reset_files', 'files', 'db', 'reset_db', 'users', 'finalize'].indexOf(res.data.phase) >= 0) {
          setTimeout(rStep, 400);
        }
      })
      .fail(function () {
        // 网络/服务器抖动同理：刷新续跑；已重试过一次还失败才报真失败
        rResume('请求中断');
      });
  }

  function rResume(why) {
    let resumed = false;
    try { resumed = sessionStorage.getItem('wpbk_r_resume') === '1'; } catch (err) {}
    if (resumed) {
      rPaint({ phase: 'error', progress: 100, written: 0, total: 0, db_stmts: 0, db_errs: [], errs: [(why ? why + '，且刷新后仍失败：' : '刷新后仍失败：') + '请重新登录后再进本页，恢复会从断点自动继续'] }, { alert: true });
      return;
    }
    try { sessionStorage.setItem('wpbk_r_resume', '1'); } catch (err) {}
    $('#wpbk-r-text').text('会话或连接中断（导数据库的正常现象），正在刷新页面继续…');
    setTimeout(function () { location.reload(); }, 1200);
  }

  $('#wpbk-restore-go').on('click', function () {
    if (restoring) return;
    const file = $('#wpbk-restore-file').val();
    if (!file) { alert('先选一个备份包'); return; }
    const files = $('#wpbk-r-files').is(':checked');
    const db = $('#wpbk-r-db').is(':checked');
    const reset = $('#wpbk-r-reset').is(':checked');
    const snap = $('#wpbk-r-snap').is(':checked');
    const repAdmin = $('#wpbk-r-replace-admin').is(':checked');
    if (!files && !db) { alert('至少要恢复文件或数据库中的一项'); return; }
    if (reset && !files) { alert('重置式恢复需要同时恢复文件（清残留是对着包里的清单清的）'); return; }
    const warn = '即将用「' + file + '」覆盖本站' +
      (files ? '文件' : '') + (files && db ? '和' : '') + (db ? '数据库' : '') + '。\n' +
      (reset ? '【重置式】会先删掉包里没有的旧文件与旧表再导入——旧主题、旧插件、旧媒体只要不在包里就会被清掉！\n' : '') +
      '这会替换现有内容和设置，无法撤销。\n' +
      (db && repAdmin ? '注意：已勾选「用包里的账号密码替换本站账号」，恢复后以包内管理员身份自动登录（无需手动重登），本站原账号密码会被替换；中途页面会自动刷新一次。\n\n' : '\n') +
      '确定继续？';
    if (!confirm(warn)) return;
    if (!confirm('再确认一次：现在开始恢复 ' + file + '？')) return;

    restoring = true;
    rDone = false;
    rReauth = false;
    setStep(3);
    $('#wpbk-r-done').hide();
    $('#wpbk-r-title').text('准备恢复');
    $(this).prop('disabled', true);
    $('#wpbk-restore-abort').prop('disabled', false);
    $('#wpbk-restore-progress').show();
    $('#wpbk-r-bar').css('width', '0%');
    $('#wpbk-r-log').text('');
    if (snap) {
      snapRun(file, files, db, reset, $('#wpbk-r-config').is(':checked') ? 1 : 0, repAdmin);
    } else {
      restoreRun(file, files, db, reset, $('#wpbk-r-config').is(':checked') ? 1 : 0, repAdmin);
    }
  });

  // 恢复前快照：先对当前站做一次完整备份并登记为恢复点，done 后自动接着跑恢复
  function snapRun(file, files, db, reset, config, repAdmin) {
    try { sessionStorage.setItem('wpbk_snap_pend', JSON.stringify({ file: file, files: files, db: db, reset: reset, config: config, repAdmin: repAdmin })); } catch (err) {}
    $('#wpbk-r-text').text('正在做恢复前快照（完整备份当前站，完成后自动开始恢复）…');
    post('wpbk_start', { profile: 'full', cap: 1920, trash: 0, backups: 0, snapshot: 1 })
      .done(function (res) {
        if (!res.success) {
          restoreFail(res.data && res.data.message || '快照启动失败');
          return;
        }
        snapStep(file, files, db, reset, config, repAdmin);
      })
      .fail(function () { restoreFail('快照启动请求失败'); });
  }

  function snapStep(file, files, db, reset, config, repAdmin) {
    post('wpbk_step')
      .done(function (res) {
        if (!res.success) { restoreFail((res.data && res.data.message) || '快照步骤失败'); return; }
        const d = res.data;
        $('#wpbk-r-bar').css('width', (d.progress || 0) + '%');
        $('#wpbk-r-text').text('恢复前快照：' + (d.progress || 0) + '% · 文件 ' + (d.files_done || 0) + '/' + (d.files_total || 0) + ' · 已写 ' + human(d.bytes));
        if (d.log && d.log.length) $('#wpbk-r-log').text(d.log.join('\n'));
        if (d.phase === 'done') {
          // 快照完成（后端已登记恢复点），接着跑真正的恢复
          try { sessionStorage.removeItem('wpbk_snap_pend'); } catch (err) {}
          $('#wpbk-r-text').text('快照完成，开始恢复…');
          restoreRun(file, files, db, reset, config, repAdmin);
        } else if (d.phase === 'error') {
          restoreFail('快照失败：' + (d.error || '未知'));
        } else {
          setTimeout(function () { snapStep(file, files, db, reset, config, repAdmin); }, 400);
        }
      })
      .fail(function () { restoreFail('快照请求中断'); });
  }

  function restoreRun(file, files, db, reset, config, repAdmin) {
    post('wpbk_restore_start', {
      file: file,
      files: files ? 1 : 0,
      db: db ? 1 : 0,
      config: config ? 1 : 0,
      reset: reset ? 1 : 0,
      replace_admin: repAdmin ? 1 : 0
    })
      .done(function (res) {
        if (!res.success) {
          restoreFail((res.data && res.data.message) || '启动失败');
          return;
        }
        rPaint(res.data, {});
        rStep();
      })
      .fail(function () { restoreFail('启动请求失败'); });
  }

  function restoreFail(msg) {
    restoring = false;
    rDone = true;
    $('#wpbk-restore-go').prop('disabled', false);
    $('#wpbk-restore-abort').prop('disabled', true);
    $('#wpbk-r-text').text(msg);
  }

  // 快照卡片：restore_status 的 rollback 字段驱动
  function snapPaint(p) {
    const $info = $('#wpbk-snap-info');
    const $rb = $('#wpbk-rollback');
    const $drop = $('#wpbk-snap-drop');
    if (p && p.available) {
      $info.html('有快照：<code>' + p.file + '</code> · ' + human(p.size) + ' · ' +
        new Date(p.time * 1000).toLocaleString() + '（服务器时间）——恢复效果不满意时，用它回到恢复前。');
      $rb.prop('disabled', false);
      $drop.prop('disabled', false);
    } else {
      $info.text('当前没有恢复前快照。下次恢复时勾选「恢复前自动快照」即可生成。');
      $rb.prop('disabled', true);
      $drop.prop('disabled', true);
    }
  }

  // 一键回滚：用快照包覆盖当前站的文件和数据库
  $('#wpbk-rollback').on('click', function () {
    if (restoring) return;
    if (!confirm('回滚会用「恢复前快照」覆盖本站现有文件和数据库，回到这次导入之前的状态。\n快照之后你在站上做的任何改动都会被抹掉。\n\n确定回滚？')) return;
    if (!confirm('再确认一次：现在回滚到恢复前？')) return;
    restoring = true;
    rDone = false;
    $('#wpbk-rollback').prop('disabled', true);
    $('#wpbk-restore-go').prop('disabled', true);
    $('#wpbk-restore-abort').prop('disabled', false);
    $('#wpbk-restore-progress').show();
    $('#wpbk-r-bar').css('width', '0%');
    $('#wpbk-r-log').text('');
    $('#wpbk-r-text').text('回滚中：回到恢复前的状态…');
    openTab('restore');
    post('wpbk_rollback')
      .done(function (res) {
        if (!res.success) {
          restoreFail((res.data && res.data.message) || '回滚启动失败');
          $('#wpbk-rollback').prop('disabled', false);
          return;
        }
        rPaint(res.data, {});
        rStep();
      })
      .fail(function () { restoreFail('回滚请求失败'); });
  });

  $('#wpbk-snap-drop').on('click', function () {
    if (!confirm('删除快照登记？快照包本身仍在历史备份列表里，可手动下载或删除。')) return;
    post('wpbk_rollback_drop').done(function () { snapPaint(null); });
  });

  $('#wpbk-restore-abort').on('click', function () {
    if (!confirm('中止恢复？已覆盖的文件不会回滚。')) return;
    // 快照阶段中止的是备份任务；恢复阶段中止的是恢复任务。两个都发，哪个在跑停哪个。
    try { sessionStorage.removeItem('wpbk_snap_pend'); } catch (err) {}
    post('wpbk_restore_abort').always(function () {
      post('wpbk_abort').always(function () {
        restoring = false;
        $('#wpbk-r-text').text('已中止');
        $('#wpbk-restore-go').prop('disabled', false);
        $('#wpbk-restore-abort').prop('disabled', true);
        $('#wpbk-rollback').prop('disabled', false);
      });
    });
  });

  // 历史表里的「恢复」按钮：切到恢复 tab，选中对应包
  $(document).on('click', '.wpbk-restore-pick', function () {
    const f = $(this).data('file');
    const $sel = $('#wpbk-restore-file');
    if (!$sel.find('option[value="' + f + '"]').length) {
      $sel.append('<option></option>').val(f).find('option:last').text(f);
    }
    $sel.val(f).trigger('change');
    openTab('restore');
    refreshSummary();
    setStep(2);
  });

  // ---------- tab 切换：备份 / 恢复 ----------
  function openTab(name) {
    $('.wpbk-tabs .nav-tab').removeClass('nav-tab-active')
      .filter('[data-pane="' + name + '"]').addClass('nav-tab-active');
    $('#wpbk-tab-backup, #wpbk-tab-restore, #wpbk-tab-peer').hide();
    $('#wpbk-tab-' + name).show();
    if (name === 'peer') peerInfo();
  }
  $(document).on('click', '.wpbk-tabs .nav-tab', function (e) {
    e.preventDefault();
    openTab($(this).data('pane'));
  });

  // 上传备份包：先直传；若被主机 WAF 拦（裸 403/404，备份包含 PHP 源码易触发规则）
  // 自动无缝切分块上传——每块转成十六进制文本过 admin-ajax，WAF 看到的只是无语义字符序列
  $('#wpbk-upload-form').on('submit', function (e) {
    e.preventDefault();
    const input = document.getElementById('wpbk-upload');
    if (!input.files.length) {
      $('#wpbk-up-text').text('先选一个 zip 文件');
      $('#wpbk-up-progress').show();
      return;
    }
    const $btn = $('#wpbk-upload-go').prop('disabled', true).text('上传中…');
    const file = input.files[0];
    $('#wpbk-up-fill').css('width', '0%');
    $('#wpbk-up-text').text('0%');
    $('#wpbk-up-progress').show();
    // 这台主机之前被 WAF 拦过直传：直接走分块，不把整个包白传一遍再重传
    let forceChunk = false;
    try { forceChunk = localStorage.getItem('wpbk_up_chunk') === '1'; } catch (err) {}
    if (forceChunk) { chunkedUpload(file); return; }
    const fd = new FormData(this);
    fd.set('xhr', '1');
    $('#wpbk-up-fill').css('width', '0%');
    $('#wpbk-up-text').text('0%');
    $('#wpbk-up-progress').show();
    const xhr = new XMLHttpRequest();
    xhr.open('POST', this.action);
    xhr.responseType = 'text';
    xhr.upload.onprogress = function (ev) {
      if (ev.lengthComputable) {
        const pct = Math.round(ev.loaded / ev.total * 100);
        $('#wpbk-up-fill').css('width', pct + '%');
        // 100% 只代表浏览器交完货；服务器还要落盘/校验，文案要跟上
        $('#wpbk-up-text').text(pct >= 100 ? '已传完，服务器处理中（落盘 + 校验 manifest）…'
          : pct + '%（' + human(ev.loaded) + ' / ' + human(ev.total) + '）');
      }
    };
    xhr.onload = function () {
      let resp = null;
      try { resp = JSON.parse(xhr.responseText); } catch (err) { resp = null; }
      if (resp && resp.success) { upDone(resp); return; }
      if (!resp && (xhr.status === 403 || xhr.status === 404)) {
        // 主机 WAF 按内容把直传拦了：记住这台主机的脾气，以后直接走分块，不再整包白传一遍
        try { localStorage.setItem('wpbk_up_chunk', '1'); } catch (err) {}
        chunkedUpload(file);
        return;
      }
      let msg = (resp && resp.data && resp.data.message) ? resp.data.message : '';
      if (!msg) {
        if (xhr.status === 413) msg = '请求实体过大，超过主机的 post_max_size / web 服务器限制';
        else if (xhr.status === 0) msg = '上传被中断（网络断开或服务器超时）';
        else {
          const m = String(xhr.responseText || '').match(/<p>([^<]{5,300})<\/p>/);
          msg = m ? m[1] : '上传失败（HTTP ' + xhr.status + '）';
        }
      }
      upFail(msg);
    };
    xhr.onerror = function () {
      upFail('网络错误，上传未完成。文件已保留，可直接重试');
    };
    xhr.send(fd);
  });

  function upDone(resp) {
    $('#wpbk-upload-go').prop('disabled', false).text('上传');
    $('#wpbk-up-fill').css('width', '100%');
    $('#wpbk-up-text').text('上传完成：' + resp.data.file + ' · ' + resp.data.human);
    // 动态把新包插进下拉框，不用整页刷新
    const $sel = $('#wpbk-restore-file');
    const f = resp.data.file;
    if (!$sel.find('option[value="' + f + '"]').length) {
      const label = f + ' · ' + resp.data.human;
      const $opt = $('<option></option>').val(f).text(label).attr('value', f);
      $sel.prepend($opt);
    }
    $sel.val(f).trigger('change');
  }
  function upFail(msg) {
    $('#wpbk-upload-go').prop('disabled', false).text('上传');
    $('#wpbk-up-text').html('<span class="wpbk-err">' + msg + '</span>');
    // 文件保留在输入框里，修好环境直接再点「上传」即可，不用重新选
  }

  // 分块上传兜底：init 领会话 → 3 路并发逐块 POST → done 合并校验入库
  function chunkedUpload(file) {
    $('#wpbk-up-text').text('已改用分块上传…');
    $.post(WPBK.ajax, { action: 'wpbk_up_init', nonce: WPBK.nonce })
      .done(function (res) {
        if (!res.success) { upFail((res.data && res.data.message) || '分块上传启动失败'); return; }
        const sid = res.data.sid;
        const step = res.data.chunk || 2097152;
        const total = Math.ceil(file.size / step) || 1;
        const CONC = 3; // 3 路并发：单连接跑不满主机带宽，多路能把速度提上去
        let nextSeq = 0;
        let doneCnt = 0;
        let failed = false;
        const tick = function () {
          const pct = Math.min(100, Math.round(doneCnt / total * 100));
          $('#wpbk-up-fill').css('width', pct + '%');
          $('#wpbk-up-text').text('分块上传 ' + pct + '%（' + doneCnt + ' / ' + total + ' 块 · ' + CONC + ' 路并发）');
        };
        const finish = function () {
          $('#wpbk-up-text').text('分块传完，服务器合并 + 校验 manifest…');
          $.post(WPBK.ajax, { action: 'wpbk_up_done', nonce: WPBK.nonce, sid: sid, count: total, name: file.name })
            .done(function (r2) {
              if (r2.success) upDone(r2);
              else upFail((r2.data && r2.data.message) || '收尾失败');
            })
            .fail(function () { upFail('收尾请求失败，文件已传完，可重试'); });
        };
        const worker = function () {
          if (failed || nextSeq >= total) return;
          const seq = nextSeq++;
          const blob = file.slice(seq * step, (seq + 1) * step);
          const fr = new FileReader();
          fr.onload = function () {
            // 字节 → 十六进制文本（分批拼接避免大字符串卡顿）
            const bytes = new Uint8Array(fr.result);
            let hex = '';
            for (let i = 0; i < bytes.length; i += 0x8000) {
              hex += Array.prototype.map.call(bytes.subarray(i, i + 0x8000),
                function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
            }
            $.post(WPBK.ajax, { action: 'wpbk_up_chunk', nonce: WPBK.nonce, sid: sid, seq: seq, data: hex })
              .done(function (r) {
                if (failed) return;
                if (!r.success) { failed = true; upFail((r.data && r.data.message) || '分块上传失败'); return; }
                doneCnt++;
                tick();
                if (doneCnt === total) finish();
                else worker();
              })
              .fail(function (r) {
                if (failed) return;
                failed = true;
                upFail('分块上传中断（HTTP ' + (r.status || '?') + '）。文件已保留，点「上传」可重试');
              });
          };
          fr.onerror = function () { failed = true; upFail('读取本地文件失败'); };
          fr.readAsArrayBuffer(blob);
        };
        tick();
        worker(); worker(); worker();
      })
      .fail(function () { upFail('分块上传启动请求失败，可重试'); });
  }

  // 上传后回跳：自动选中刚上传的包
  $(function () {
    const q = new URLSearchParams(location.search).get('wpbk_file');
    if (q) {
      const $sel = $('#wpbk-restore-file');
      if ($sel.find('option[value="' + q + '"]').length) {
        $sel.val(q).trigger('change');
        openTab('restore');
      }
    }
    $('#wpbk-restore-file').on('change', function () {
      $('#wpbk-restore-est').text($(this).val() ? '将用这个包覆盖本站' : '');
    });
  });

  // 恢复任务在跑时刷新页面：接着轮询；已完成则只静态展示；顺带渲染快照卡片
  $(function () {
    if (!$('#wpbk-restore-card').length) return;
    post('wpbk_restore_status').done(function (res) {
      if (!res.success || !res.data) return;
      const d = res.data;
      snapPaint(d.rollback);
      if (['reset_files', 'files', 'db', 'reset_db', 'users', 'finalize'].indexOf(d.phase) >= 0) {
        openTab('restore');
        restoring = true;
        $('#wpbk-restore-progress').show();
        $('#wpbk-restore-go').prop('disabled', true);
        $('#wpbk-restore-abort').prop('disabled', false);
        rPaint(d, {});
        setTimeout(rStep, 300);
      } else if (d.phase === 'done') {
        // 已完成：静态展示结果卡片即可，绝不自动刷新（防止「刚进插件又在恢复」的错觉）
        rPaint(d, { noReauth: true });
        $('#wpbk-restore-progress').show();
      } else if (d.phase === 'none') {
        // 恢复还没开始但快照备份在跑（快照中途刷新过页面）：接管快照轮询，跑完自动续恢复
        post('wpbk_status').done(function (r2) {
          const j = r2.data || {};
          if (!r2.success || !j.snapshot || ['harvest', 'list', 'db', 'files', 'finalize'].indexOf(j.phase) < 0) return;
          let p = null;
          try { p = JSON.parse(sessionStorage.getItem('wpbk_snap_pend') || 'null'); } catch (err) {}
          openTab('restore');
          restoring = true;
          setStep(3);
          $('#wpbk-restore-go').prop('disabled', true);
          $('#wpbk-restore-abort').prop('disabled', false);
          $('#wpbk-restore-progress').show();
          if (!p) { restoreFail('快照还在跑，但页面刷新丢了恢复参数；等快照跑完请在历史备份里手动选它恢复'); return; }
          snapStep(p.file, p.files, p.db, p.reset, p.config, p.repAdmin);
        });
      }
    });
  });

  // 页面刷新后若还有未完成任务，自动接管；已完成就只展示结果，不再轮询/刷新
  $(function () {
    if ($('#wpbk-progress-card').is(':visible')) {
      post('wpbk_status').done(function (res) {
        if (!res.success || !res.data) return;
        const d = res.data;
        if (['harvest', 'list', 'db', 'files', 'finalize'].indexOf(d.phase) >= 0) {
          openTab('backup');
          running = true;
          $('#wpbk-start').prop('disabled', true);
          $('#wpbk-abort').prop('disabled', false);
          paint(d, false);
          setTimeout(step, 200);
        }
        // done / error：保持静态展示，绝不自动 reload（之前就是这个循环让页面一直闪）
      });
    }
  });

  // 中断后的继续 / 放弃
  $('#wpbk-resume').on('click', function () {
    if (running) return;
    running = true;
    $(this).prop('disabled', true);
    $('#wpbk-start').prop('disabled', true);
    $('#wpbk-abort').prop('disabled', false);
    step();
  });
  $('#wpbk-abort2').on('click', function () {
    if (!confirm('放弃这个未完成的任务并清理临时文件？已写的半成品包会被删除。')) return;
    post('wpbk_abort').always(function () { location.reload(); });
  });

  // 检查 GitHub 更新（绕过缓存）
  $('#wpbk-check-update').on('click', function () {
    const btn = $(this).prop('disabled', true).text('检查中…');
    post('wpbk_check_update').always(function () { btn.prop('disabled', false).text('检查更新'); })
      .done(function (res) {
        const d = res.data || {};
        if (!res.success || !d.api_ok) {
          $('#wpbk-update-note').html('<span class="wpbk-err">连不上 GitHub 或没有可用的 Release，稍后再试</span>');
          return;
        }
        $('#wpbk-update-note').html(d.has_update
          ? '新版本 <b>v' + d.latest + '</b> 可用（当前 v' + d.installed + '） <button class="button button-small" id="wpbk-do-update">一键更新</button>'
          : '已是最新版本 v' + d.installed);
      })
      .fail(function () {
        $('#wpbk-update-note').html('<span class="wpbk-err">请求失败</span>');
      });
  });

  // 面板内直接升级：不等插件页的更新提示（WP 自家检查有 12 小时冷却，经常不显示）
  $(document).on('click', '#wpbk-do-update', function () {
    $(this).prop('disabled', true).text('更新中…');
    $.post(WPBK.ajax, { action: 'wpbk_do_update', nonce: WPBK.nonce })
      .done(function (res) {
        const d = res.data || {};
        if (res.success && d.ok) {
          $('#wpbk-update-note').html('✅ 已更新到 <b>v' + d.version + '</b>，刷新页面加载新版。'
            + '<button class="button button-small" onclick="location.reload()">刷新</button>');
        } else {
          $('#wpbk-update-note').html('<span class="wpbk-err">' + ((d && d.message) || '更新失败，请去插件页手动更新') + '</span>');
        }
      })
      .fail(function () {
        $('#wpbk-update-note').html('<span class="wpbk-err">更新请求失败，请去插件页手动更新</span>');
      });
  });

  // ---------- 线上克隆：两端配对 / 分块推送 ----------
  let pushBusy = false;

  function peerInfo() {
    post('wpbk_peer_info').done(function (r) {
      if (!r.success) return;
      const d = r.data;
      $('#wpbk-pair').val(d.pair || '');
      $('#wpbk-peer-restore').prop('checked', !!d.restore);
      $('#wpbk-peer-meta').text('本机可用空间 ' + d.free_human + '，单包上限 ' + d.max_human
        + '（插件 v' + d.self_version + '）。');
      const $tb = $('#wpbk-recv-table tbody').empty();
      if (!d.recv || !d.recv.length) {
        $tb.append('<tr><td colspan="5" class="wpbk-hint">还没有接收记录。</td></tr>');
        return;
      }
      d.recv.forEach(function (m) {
        const t = new Date((m.created || 0) * 1000);
        $tb.append($('<tr>')
          .append($('<td>').text(m.name || '—'))
          .append($('<td>').text((m.from || '').replace(/^https?:\/\//, '')))
          .append($('<td>').text((m.percent || 0) + '%（' + (m.got || 0) + '/' + (m.blocks || 0) + ' 块）'))
          .append($('<td>').text(human(m.size)))
          .append($('<td>').text(t.toLocaleString())));
      });
    });
  }

  function copyText(text, $btn) {
    const done = function () {
      const old = $btn.text();
      $btn.text('已复制');
      setTimeout(function () { $btn.text(old); }, 1500);
    };
    if (navigator.clipboard && window.isSecureContext) {
      navigator.clipboard.writeText(text).then(done, function () { fallback(); });
    } else { fallback(); }
    function fallback() {
      const el = document.createElement('textarea');
      el.value = text;
      document.body.appendChild(el);
      el.select();
      try { document.execCommand('copy'); done(); } catch (e) { window.prompt('手动复制这串：', text); }
      document.body.removeChild(el);
    }
  }

  $(document).on('click', '#wpbk-pair-copy', function () {
    copyText($('#wpbk-pair').val(), $(this));
  });

  $(document).on('click', '#wpbk-pair-reset', function () {
    if (!confirm('换密钥后，旧配对串立刻失效（正在推的对方会断）。继续？')) return;
    post('wpbk_peer_secret', { reset: 1 }).done(function (r) {
      if (r.success) {
        $('#wpbk-pair').val(r.data.pair);
        $('#wpbk-push-note').text('本机密钥已更换，请把新配对串给要推过来的那台站。');
      }
    });
  });

  $(document).on('change', '#wpbk-peer-restore', function () {
    const on = $(this).is(':checked');
    post('wpbk_peer_restore', { on: on ? 1 : 0 }).done(function (r) {
      if (!r.success) { alert('设置没保存成功，刷新后再试'); return; }
      $('#wpbk-push-note').text(on ? '已开启：对方推完就自动恢复本机' : '已关闭：包会保存到历史备份，等你手动恢复');
    });
  });

  $(document).on('click', '#wpbk-push-test', function () {
    const $btn = $(this).prop('disabled', true).text('连接中…');
    post('wpbk_peer_test', { pair: $('#wpbk-push-pair').val() })
      .done(function (r) {
        if (!r.success) {
          $('#wpbk-push-note').html('<span class="wpbk-err">' + ((r.data && r.data.message) || '连接失败') + '</span>');
          return;
        }
        const d = r.data;
        $('#wpbk-push-note').html('连上了：<b>' + (d.name || d.site) + '</b> · 插件 v' + d.version
          + ' · WP ' + d.wp + ' · 已发布内容 ' + d.published + ' 篇 · 可用空间 ' + d.free_human
          + (d.restore ? ' · <span class="wpbk-err">对方已开自动恢复</span>' : ' · 对方需手动恢复'));
      })
      .fail(function () { $('#wpbk-push-note').html('<span class="wpbk-err">请求失败，检查网络或被主机拦截</span>'); })
      .always(function () { $btn.prop('disabled', false).text('测试连接'); });
  });

  function pushPaint(d) {
    $('#wpbk-push-bar').css('width', (d.percent || 0) + '%');
    let msg = (d.phase === 'done' ? '✅ 推送完成：' : '')
      + d.sent_human + ' / ' + d.size_human + '（' + (d.percent || 0) + '%，第 ' + d.seq + '/' + d.blocks + ' 块）'
      + ' · ' + d.speed;
    if (d.phase === 'done') msg += ' · 目标站已有 ' + d.remote_file + (d.restored ? '（已自动恢复）' : '（去对方站手动点恢复）');
    if (d.phase === 'error') msg = '推送中断：' + d.error;
    $('#wpbk-push-text').text(msg);
    if (d.log && d.log.length) $('#wpbk-push-log').text(d.log.join('\n'));
  }

  function pushStep() {
    if (!pushBusy) return;
    post('wpbk_push_step', { budget: 8 }).done(function (r) {
      if (!r.success) {
        pushBusy = false;
        $('#wpbk-push-text').html('<span class="wpbk-err">' + ((r.data && r.data.message) || '推送失败') + '</span>');
        return;
      }
      pushPaint(r.data);
      if (r.data.phase === 'done' || r.data.phase === 'error') { pushBusy = false; return; }
      setTimeout(pushStep, 200);
    }).fail(function () {
      // 单个请求超时/断线不算失败：下一轮从当前块继续
      if (pushBusy) setTimeout(pushStep, 1500);
    });
  }

  $(document).on('click', '#wpbk-push-start', function () {
    const pair = $('#wpbk-push-pair').val();
    const file = $('#wpbk-push-file').val();
    if (!pair) { $('#wpbk-push-note').html('<span class="wpbk-err">先填目标站配对串</span>'); return; }
    if (!file) { $('#wpbk-push-note').html('<span class="wpbk-err">先选要推送的包</span>'); return; }
    const $btn = $(this).prop('disabled', true).text('推送中…');
    post('wpbk_push_start', { pair: pair, file: file })
      .done(function (r) {
        if (!r.success) {
          $('#wpbk-push-note').html('<span class="wpbk-err">' + ((r.data && r.data.message) || '启动失败') + '</span>');
          $btn.prop('disabled', false).text('开始推送');
          return;
        }
        pushPaint(r.data);
        pushBusy = true;
        setTimeout(pushStep, 100);
      })
      .fail(function () {
        $('#wpbk-push-note').html('<span class="wpbk-err">启动请求失败</span>');
        $btn.prop('disabled', false).text('开始推送');
      });
  });

  $(document).on('click', '#wpbk-push-abort', function () {
    pushBusy = false;
    post('wpbk_push_abort', {}).done(function () {
      $('#wpbk-push-text').text('已中止，目标站的半截分块已清理。');
      $('#wpbk-push-start').prop('disabled', false).text('开始推送');
    });
  });

  // 面板一打开就把推送进度接管过来（上次没推完的，能接着看）
  post('wpbk_push_status').done(function (r) {
    if (r.success && r.data && r.data.phase && r.data.phase !== 'idle') {
      pushPaint(r.data);
      if (r.data.phase !== 'done' && r.data.phase !== 'error') {
        pushBusy = true;
        $('#wpbk-push-start').prop('disabled', true).text('推送中…');
        setTimeout(pushStep, 300);
      }
    }
  });
})(jQuery);
