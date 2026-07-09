#!/usr/bin/env bash
#
# 打包 calDav 插件为 dist/calDav.zip —— 解压后即得 plugins/calDav/。
# 只包含运行所需文件(app.php / package.json / readme.md / lib / i18n),
# 排除 legacy-python、.git、dist、build.sh 等开发/归档内容。
#
set -euo pipefail
cd "$(dirname "$0")"

PLUGIN_ID="calDav"
OUT="dist"
STAGE="$OUT/$PLUGIN_ID"
ZIP="$OUT/$PLUGIN_ID.zip"

# 校验 package.json 的 id 与目录名一致(装上去若不一致会加载不了)
if command -v php >/dev/null 2>&1; then
  ID=$(php -r '$j=json_decode(file_get_contents("package.json"),true); echo isset($j["id"])?$j["id"]:"";')
  [ "$ID" = "$PLUGIN_ID" ] || { echo "package.json id=$ID 与 $PLUGIN_ID 不一致"; exit 1; }
fi

rm -rf "$STAGE" "$ZIP"
mkdir -p "$STAGE"

cp app.php package.json readme.md "$STAGE"/
cp -r lib i18n "$STAGE"/

# 清理可能混入的开发残留
find "$STAGE" -name '.DS_Store' -delete 2>/dev/null || true
find "$STAGE" -name '*.log' -delete 2>/dev/null || true

# 优先用 zip, 否则回退 python3
if command -v zip >/dev/null 2>&1; then
  ( cd "$OUT" && zip -r -q "$PLUGIN_ID.zip" "$PLUGIN_ID" )
elif command -v python3 >/dev/null 2>&1; then
  python3 - "$OUT" "$PLUGIN_ID" <<'PY'
import sys, os, zipfile
out, pid = sys.argv[1], sys.argv[2]
root = os.path.join(out, pid)
with zipfile.ZipFile(os.path.join(out, pid + '.zip'), 'w', zipfile.ZIP_DEFLATED) as z:
    for dp, _, fs in os.walk(root):
        for f in fs:
            full = os.path.join(dp, f)
            z.write(full, os.path.relpath(full, out))
PY
else
  echo "需要 zip 或 python3 才能打包"; exit 1
fi

rm -rf "$STAGE"
echo "已生成: $ZIP"
if command -v unzip >/dev/null 2>&1; then unzip -l "$ZIP"; fi
