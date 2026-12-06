#!/usr/bin/env bash
# wp-backup-kit 发版脚本
# 用法：GH_TOKEN=<你的token> ./scripts/release.sh 0.1.16 "变更说明"
# 前提：token 至少有 Contents 读写权限；本机代理走 socks5://127.0.0.1:10808
set -euo pipefail

VER="${1:?用法: release.sh <版本号> [变更说明]}"
MSG="${2:-release v$VER}"
PXY="socks5://127.0.0.1:10808"
REPO="lanmachong/wp-backup-kit"
: "${GH_TOKEN:?请设置 GH_TOKEN 环境变量}"

cd "$(dirname "$0")/.."

# 1. 打包
python _lab/pack.py

# 2. 提交 + tag + 推送
git add -A plugin/ scripts/
git diff --cached --quiet || git commit -m "v$VER：$MSG"
git tag "v$VER" 2>/dev/null || echo "tag v$VER 已存在，跳过"
git -c http.proxy=$PXY push "https://lanmachong:$GH_TOKEN@github.com/$REPO.git" main "v$VER"

# 3. 创建 Release（若已有则跳过）并传 zip
CREATE=$(curl -s --socks5-hostname 127.0.0.1:10808 -X POST \
  -H "Authorization: Bearer $GH_TOKEN" -H "Accept: application/vnd.github+json" \
  "https://api.github.com/repos/$REPO/releases" \
  -d "{\"tag_name\":\"v$VER\",\"name\":\"v$VER $MSG\",\"draft\":false,\"prerelease\":false}")
RID=$(echo "$CREATE" | python -c "import json,sys; print(json.load(sys.stdin).get('id',''))")
if [ -n "$RID" ]; then
  curl -s --socks5-hostname 127.0.0.1:10808 -X POST \
    -H "Authorization: Bearer $GH_TOKEN" -H "Content-Type: application/zip" \
    --data-binary @"dist/wp-backup-kit-$VER.zip" \
    "https://uploads.github.com/repos/$REPO/releases/$RID/assets?name=wp-backup-kit-$VER.zip" \
    | python -c "import json,sys; d=json.load(sys.stdin); print('asset:', d.get('name') or d.get('message'))"
else
  echo "Release 已存在（CI 可能已建好），只补传资产："
  REL=$(curl -s --socks5-hostname 127.0.0.1:10808 -H "Authorization: Bearer $GH_TOKEN" \
    "https://api.github.com/repos/$REPO/releases/tags/v$VER")
  RID=$(echo "$REL" | python -c "import json,sys; print(json.load(sys.stdin).get('id',''))")
  [ -n "$RID" ] && curl -s --socks5-hostname 127.0.0.1:10808 -X POST \
    -H "Authorization: Bearer $GH_TOKEN" -H "Content-Type: application/zip" \
    --data-binary @"dist/wp-backup-kit-$VER.zip" \
    "https://uploads.github.com/repos/$REPO/releases/$RID/assets?name=wp-backup-kit-$VER.zip" \
    | python -c "import json,sys; d=json.load(sys.stdin); print('asset:', d.get('name') or d.get('message'))"
fi

echo "完成：https://github.com/$REPO/releases/tag/v$VER"
