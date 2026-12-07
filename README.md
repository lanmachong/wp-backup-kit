# WP 备份工具箱（wp-backup-kit）

自研 WordPress 备份插件：**体积小、速度快、引用不断链**。从真实站点的备份体积归因分析出发设计——uploads 占 95%、WP 自动缩略图占 46%、zip 对已压缩媒体几乎无效，因此插件的压缩策略、排除规则都按实测结论来。

> 下载最新版：https://github.com/lanmachong/wp-backup-kit/releases/latest
> 完整功能说明见插件内文档：[plugin/wp-backup-kit/readme.md](plugin/wp-backup-kit/readme.md)

## 特性

- **三种备份模式**：完整（原样全量）/ 精简（砍掉可再生成物）/ 克隆（按页面实际引用的尺寸留图 + 保留 uploads 里的 css/字体，用于快速迁移且恢复后不掉样式）
- **自选目录**：扫描结果的目录表就是备份范围，勾选即打包，实时显示预计包体
- **在线恢复**：解包落盘 + 导库 + 域名对齐 + 保留本站账号（默认不换密码、不踢登录），分步执行可断点续跑；导库导致会话失效时自动刷新续跑，不误报失败
- **恢复后反悔**：恢复前自动快照，效果不行一键回滚；重置式恢复先清掉包里没有的旧文件与旧表再导入
- **上传兜底**：主机 WAF 拦截大包直传（裸 403/404）时，自动切换 3 路并发分块上传，用户无感
- **一键更新**：面板内直接从 GitHub Release 升级，更新后自动重新激活插件
- **站点体检**：三种模式各自多大、按类型拆解、可勾选范围实时合计
- **WP-CLI**：`wp wpbk scan / backup / verify / restore / harvest / abort`

## 三种模式速览

| 内容 | 完整 `full` | 精简 `slim` | 克隆 `clone` |
|---|---|---|---|
| 核心 / 插件 / 主题 / wp-config | ✓ | ✓ | ✓ |
| 母版原图 | ✓ | ✓ | ✗（可勾选补一张） |
| 缩略图 `-WxH` | ✓ | ✗（可重建） | 仅页面引用到的尺寸 |
| 前端用到的图 | ✓ | ✓ | 页面请求过的尺寸逐张保留 |
| 视频 / PDF | ✓ | ✓ | 仅被引用的 |
| uploads 里的 css / js / 字体 / json | ✓ | ✓ | ✓（Elementor 的 post-*.css 在这里，丢了页面掉样式） |
| 数据库 | 全库 | 去修订/回收站/transient | 同精简 |
| 典型包体（589 MB 源站实测） | 587 MB | 292 MB | 250 MB |

## 安装

1. 到 [Releases](https://github.com/lanmachong/wp-backup-kit/releases) 下载最新 zip
2. WordPress 后台 → 插件 → 上传插件 → 启用
3. 左侧菜单出现「WP 备份工具箱」；之后升级直接在面板点「检查更新 → 一键更新」

## 备份包结构

```
manifest.json      清单：文件列表（路径/大小/CRC）、库导出统计、注意事项
db.sql.gz          多成员 gzip，一表一成员，可断点续传
wp-config.php      恢复必需（DB 凭据、salts）
wp-content/...     按模式选出的文件
```

标准 ZIP 容器：已压缩媒体原样 STORE（deflate 只白烧 CPU），文本类 deflate；任何解压工具都能打开检查。

## 目录

| 路径 | 说明 |
|---|---|
| `plugin/wp-backup-kit/` | 插件源码 |
| `_lab/` | 备份包体积分析与 E2E 测试脚本（parse / analyze / repro_restore / e2e_*） |
| `dist/` | 本地打包产物 |
| `tests/` | 离线自测：`php tests/harness.php`、`php tests/integration.php` |

## 版本记录

见 [plugin/wp-backup-kit/readme.md](plugin/wp-backup-kit/readme.md) 的「更新记录」章节（最新 v0.1.29：恢复后反悔——快照回滚 + 重置式恢复）。
