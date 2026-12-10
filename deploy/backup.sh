#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ENV_FILE="${SCRIPT_DIR}/server.env"
BACKUP_DIR="/var/backups/inspection"
DATE="$(date +%Y%m%d_%H%M%S)"

if [[ $EUID -ne 0 ]]; then
  echo "请用 root 或在命令前加 sudo 执行"
  exit 1
fi
if [[ ! -f "${ENV_FILE}" ]]; then
  echo "缺少 ${ENV_FILE}"
  exit 1
fi

set -a
# shellcheck disable=SC1090
source "${ENV_FILE}"
set +a

mkdir -p "${BACKUP_DIR}"
echo "备份代码与上传文件..."
tar -czf "${BACKUP_DIR}/inspection_files_${DATE}.tar.gz" \
  --exclude='inspection-api/uploads/report/_queue/*.job' \
  --exclude='inspection-api/uploads/report/_queue/*.err' \
  --exclude='inspection-api/uploads/report/_queue/_worker.lock' \
  -C /var/www inspection-api \
  -C /usr/share/nginx html

echo "备份数据库..."
mysqldump -u"${DB_USER}" -p"${DB_PASS}" \
  --default-character-set=utf8mb4 \
  --single-transaction --routines --triggers --events --hex-blob \
  "${DB_NAME}" > "${BACKUP_DIR}/inspection_db_${DATE}.sql"

# 保留最近 14 天
find "${BACKUP_DIR}" -type f -mtime +14 -name 'inspection_*' -delete
echo "备份完成：${BACKUP_DIR}"
