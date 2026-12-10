#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_DIR="$(cd "${SCRIPT_DIR}/.." && pwd)"
OUTPUT="${SCRIPT_DIR}/inspection-release.tar.gz"

cd "${PROJECT_DIR}"
npm run build

# 固定纳入的代码/配置（这些会提交到 git）
ITEMS=(
  dist
  api
  .env.production
  deploy/nginx-inspection.conf
  deploy/php-fpm-inspection.conf.example
  deploy/server.env.example
  deploy/deploy.sh
  deploy/backup.sh
  deploy/fonts/99-inspection-simsun.conf
)

# 数据库快照与客户签名图片含真实业务数据，不纳入 git；
# 本机存在则一起打包，缺失时提示如何补齐（换电脑重建发布包时会遇到）。
if [[ -f deploy/inspection-data.sql ]]; then
  ITEMS+=(deploy/inspection-data.sql)
else
  echo "警告：缺少 deploy/inspection-data.sql，发布包将不含数据库快照。"
  echo "      部署前请从本地 MySQL 导出："
  echo "      mysqldump -uroot -p --databases inspection --single-transaction > deploy/inspection-data.sql"
fi

if ! compgen -G 'api/uploads/sign/*.png' > /dev/null; then
  echo "警告：api/uploads/sign 下没有签名图片，报告将缺少签名。"
  echo "      请把本地签名资源放入该目录后再打包。"
fi

tar -czf "${OUTPUT}" "${ITEMS[@]}"

echo "已生成：${OUTPUT}"
