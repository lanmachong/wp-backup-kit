# WP 备份工具箱

自研 WordPress 备份插件。核心命题：**备份包为什么越来越大**——先用真实站点备份反推体积构成，再据此设计插件的压缩策略、排除规则与分卷方案。

## 当前进度

- 已完成 Hostinger 站点 wpvivid 备份包（14 分卷 / 2.6 GB）的体积归因分析
- 结论：uploads 占 95%，其中 WP 自动缩略图占 46%，PNG 单张 4.6~7.9 MB，zip 对已压缩媒体几乎无效
- 待办：按分析结论落地插件（STORE 已压缩文件、缩略图可选排除、增量与断点续传）

## 目录

| 路径 | 说明 |
|---|---|
| `_lab/` | 备份包体积分析脚本与中间结果（parse / analyze / estimate / imgstat） |
| `*.part0xx.zip` | 分析样本，14 分卷共 2.6 GB，勿提交版本库 |

## 命名

- 目录（地址）：`wp-backup-kit`
- 显示名：`17 WP 备份工具箱`（`desktop.ini` 中的 `LocalizedResourceName`）

## 插件（v0.1.10）

- 源码：`plugin/wp-backup-kit/`（当前 v0.1.10）
- 安装包：`dist/wp-backup-kit-0.1.10.zip`
- 离线自测：`php tests/harness.php`（28 项）、`php tests/integration.php`（24 项）
- 当前能力：扫描预估 / 三种模式打包 / 校验 / 下载 / 修剪附件元数据；一键恢复尚未实现
