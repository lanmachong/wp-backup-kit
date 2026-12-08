# WP 备份工具箱 v1.0.1 · 前后端接口契约

> 前端（`views/panel.php` + `assets/admin.css` + `assets/admin.js`）只依赖本文。
> 后端（`includes/*.php`）按本文实现。任何一方要改字段，先改本文。

## 0. 通用约定

- 所有请求：`POST` → `admin-ajax.php`，参数 `action=wpbk_xxx`，**必须带 `nonce`**（`WPBK.nonce`）。
- 成功：`{"success":true,"data":{...}}`
- 失败：`{"success":false,"data":{"message":"可直接显示给用户的中文错误"}}`
- 长任务统一四件套：`*_start` → 循环 `*_step` → `*_status`（刷新页面后接管）→ `*_abort`。
- `*_step` 每次最多跑约 12 秒，返回当前进度；`done:true` 时同一响应里带 `result`。

前端请求封装（admin.js 里实现）：

```js
function api(action, data) {
  return jQuery.post(WPBK.ajax, Object.assign({action: action, nonce: WPBK.nonce}, data || {}))
    .then(function (r) {
      if (!r || !r.success) { throw new Error((r && r.data && r.data.message) || '请求失败'); }
      return r.data;
    });
}
```

---

## 1. 站点与体检

### `wpbk_info`
无入参。用于面板初始化。

```js
{
  version: "1.0.1",
  php: "8.1.27",
  memory_limit: "256M",
  free_space: 12884901888,       // 字节
  uploads_size: 1073741824,
  webp: { ok: true, engine: "imagick" },   // engine: imagick | gd | null
  zip: true,                      // ZipArchive 可用
  admin: { id: 1, name: "ceshi" },
  profiles: [ {key:"full", label:"完整备份", desc:"..."}, ... ],
  packages: [                     // 已有备份包（按时间倒序）
    { file:"wpbk-slim-20261208-051922-0eb56d.zip", profile:"slim",
      size: 383000000, created: 1796700000, valid: true }
  ],
  receiving: { enabled: true, count: 0, last: null }   // 接收端记录
}
```

### `wpbk_selftest`
无入参。跑「网址替换」6 个用例 + 「WebP 能力」探测。

```js
{
  url:  { pass: 6, total: 6, cases: [ {name:"普通串", ok:true, note:""}, ... ] },
  webp: { ok: true, engine: "imagick", note: "支持 quality 82 写入" }
}
```

---

## 2. 备份（三档：full / slim / clone）

### `wpbk_scan` — 入参 `{profile}`
扫描当前站，返回体积预估（**不写盘**）。

```js
{
  profile: "clone",
  files: 23572,
  bytes: 674000000,           // 将要打包的原始体积
  by: { media: 420000000, plugins: 88000000, themes: 61000000, core: 52000000, other: 53000000 },
  top_dirs: [ {path:"wp-content/uploads/2026/12", bytes: 210000000, files: 8100}, ... ],
  estimate_zip: 286000000,     // 按压缩率估算
  estimate_webp: 120000000,    // 仅 clone：再按 WebP 82 估算
  need_harvest: true,          // 仅 clone：需要先采集页面引用
  harvested: false
}
```

### `wpbk_harvest` — 采集页面引用（clone 必需，slim/full 不调）
无入参。同步执行（大站最多 20-40 秒），返回：

```js
{ pages: 29, refs: 1720, missing: 0, note: "深入采集完成" }
```

### `wpbk_backup_start` — 入参 `{profile, include_trash?:0|1}`
```js
{ started: true, job: { id, profile, phase:"scan" } }
```

### `wpbk_backup_step` — 无入参
```js
{
  done: false,
  phase: "webp" | "db" | "files" | "finalize",
  progress: 42,                 // 0-100
  files: 12000, total_files: 23572,
  done_bytes: 120000000, total_bytes: 674000000,
  note: "WebP 转码 3120/4180",
  result: null                  // done:true 时填
}
```
`result`：
```js
{
  file: "wpbk-clone-20261208-140000-abc123.zip",
  size: 118000000,
  entries: 21003,
  profile: "clone",
  webp: { converted: 4180, failed: 3, skipped: 12 },
  verify: { in_pack: 1720, expected: 1720, missing: 0, missing_refs: [] },
  seconds: 214
}
```

### `wpbk_backup_status` — 无入参
```js
{ active: true, job: { ...同上 step 的字段... } }
```

### `wpbk_backup_abort` — 无入参 → `{aborted:true}`

### `wpbk_pkg_delete` — 入参 `{file}`
### `wpbk_pkg_verify` — 入参 `{file}`
```js
{ verify: { in_pack: 1720, expected: 1720, missing: 0,
            webp: { converted: 4180, failed: 3, missing_refs: [] } } }
```

> 下载与上传仍走 `admin-post.php`（`wpbk_download` / `wpbk_delete` / `wpbk_upload`），前端直接用链接 / 表单，不经过 ajax。

---

## 3. 恢复

### `wpbk_restore_start` — 入参 `{file, files:1, db:1, reset:0}`
`reset:1` = 展开前清空 uploads/plugins/themes（**默认 0**）。

```js
{ started: true, phase: "manifest", opts: {file, files, db, reset} }
```

### `wpbk_restore_step` / `wpbk_restore_status` / `wpbk_restore_abort`
```js
{
  done: false,
  phase: "files" | "db" | "post" | "done",
  progress: 61,
  written: 18000,
  sql_stmts: 138,
  url_rewrites: 4210,          // 占位符替换次数
  authors_mapped: 13,
  reset_deleted: 0,
  errors: 0,
  note: "写入文件 18000/28893",
  result: { files: 28893, sql: 138, url_rewrites: 4210, authors: 13, errors: 0, seconds: 190 }
}
```

---

## 4. 清空网站 / 回滚（门槛：输入确认词）

确认词：中文 `确认清空` / `确认回滚`；英文 `CONFIRM PURGE` / `CONFIRM ROLLBACK`。任一匹配即通过（大小写与首尾空格忽略）。

### `wpbk_gate_status` — 无入参
```js
{
  snapshot: { exists: true, time: 1796700000, size: 134000000, files: 23572 },
  last_op: "purge" | "restore" | "push" | null,
  words: { purge: "确认清空", rollback: "确认回滚" }
}
```

### `wpbk_gate_purge_start` — 入参 `{confirm, snapshot:1}`
先做快照（`snapshot:1`），再清空。清空范围 = SPEC 第 7 节范围 A。

```js
{ started: true, phase: "snapshot" }
```

### `wpbk_gate_purge_step` / `wpbk_gate_status`（复用同一个 status）
```js
{
  done: false, phase: "snapshot" | "db" | "files" | "done",
  progress: 20,
  snapshot: { done: true, size: 134000000 },
  deleted_files: 18000,
  cleared_tables: 12,
  errors: 0,
  result: { deleted_files: 23572, cleared_tables: 12, snapshot_size: 134000000, seconds: 88 }
}
```

### `wpbk_gate_rollback_start` — 入参 `{confirm}`
```js
{ started: true, phase: "db" }
```
### `wpbk_gate_rollback_step` / `wpbk_gate_status`
```js
{ done: true, phase: "done", progress: 100, restored_files: 120, errors: 0,
  result: { files: 120, sql: 96, seconds: 40 } }
```

> 任务互斥：同一时间只允许一个任务（备份 / 恢复 / 清空 / 回滚 / 直推）。冲突时返回
> `{success:false, data:{message:"当前有任务在进行（备份 42%），请先等待或中止"}}`。

---

## 5. 线上克隆（直推，不落 zip）

### `wpbk_peer_info` — 无入参
```js
{
  pair: "https://example.com||64位hex",     // 本机作为接收端的配对串
  secret_masked: "a1b2…9f0e",
  receiving: { enabled: true, count: 3, last: { time: 1796700000, from: "lush-blue-ram-29", bytes: 118000000, ok: true } },
  records: [ { time, from, bytes, ok, note } ]   // 最近 10 条
}
```

### `wpbk_peer_rotate` — 无入参 → `{pair: "..."}`（作废旧密钥）
### `wpbk_peer_receiving` — 入参 `{enabled:0|1}` → `{enabled:bool}`

### `wpbk_peer_test` — 入参 `{pair}`
```js
{ ok: true, target: "https://example.com", version: "1.0.1", disk_free: 12884901888, ms: 320 }
```

### `wpbk_push_start` — 入参 `{pair, purge:0|1}`
**入参里没有 file**：源站按 clone 规则边扫、边转码、边分块推。

```js
{ started: true, phase: "probe", job: { id, profile:"clone", total_bytes: 674000000 } }
```

### `wpbk_push_step`
```js
{
  done: false,
  phase: "scan" | "harvest" | "webp" | "db" | "files" | "commit" | "done",
  progress: 35,
  sent_bytes: 41000000, total_bytes: 118000000,
  chunks: 20, total_chunks: 57,
  note: "推送文件 8120/21003",
  speed: 620000,                     // 字节/秒
  result: { bytes: 118000000, chunks: 57, files: 21003, seconds: 190, target: "https://example.com" }
}
```

### `wpbk_push_status` / `wpbk_push_abort` — 同四件套

---

## 6. 更新

### `wpbk_update_check` → `{current:"1.0.1", latest:"1.0.1", has_update:false, notes:"", url:""}`
### `wpbk_update_do` → `{updated:true, version:"1.0.1"}`
