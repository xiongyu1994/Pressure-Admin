#!/usr/bin/env bash
# ============================================================
# 一键同步本地 inspection 数据库到远程服务器
# 用法：bash deploy/sync-db.sh [配置文件路径]
#   默认读取 deploy/sync-db.env（由 sync-db.env.example 复制而来）
# 流程：本地导出 -> 单次 SSH(传SQL + 备份 + 导入 + 校验 + 清理)
# 说明：全程只建立 1 次 SSH 连接，SSH 登录密码只输入 1 次
#       SQL 内容经 base64 通过 stdin 传入远程，不再单独 scp
# ============================================================
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
CONF="${1:-${SCRIPT_DIR}/sync-db.env}"

if [[ ! -f "${CONF}" ]]; then
  echo "错误：缺少配置文件 ${CONF}"
  echo "请先执行：cp deploy/sync-db.env.example deploy/sync-db.env 并填写其中信息"
  exit 1
fi

# 载入配置
set -a
# shellcheck disable=SC1090
source "${CONF}"
set +a

# 默认值
LOCAL_MYSQL_BIN="${LOCAL_MYSQL_BIN:-D:/phpstudy_pro/Extensions/MySQL5.7.26/bin}"
LOCAL_DB_HOST="${LOCAL_DB_HOST:-127.0.0.1}"
LOCAL_DB_PORT="${LOCAL_DB_PORT:-3306}"
LOCAL_DB_NAME="${LOCAL_DB_NAME:-inspection}"
REMOTE_SSH_PORT="${REMOTE_SSH_PORT:-22}"
REMOTE_DB_NAME="${REMOTE_DB_NAME:-${LOCAL_DB_NAME}}"

DUMP="${LOCAL_MYSQL_BIN}/mysqldump.exe"
LOCAL_SQL="${SCRIPT_DIR}/inspection-data.sql"
STAMP="$(date +%Y%m%d_%H%M%S)"
REMOTE_SQL="/tmp/inspection_sync_${STAMP}.sql"
REMOTE_BAK="/tmp/inspection_backup_${STAMP}.sql"

# 单次 SSH 连接：远程脚本经 stdin 传入（bash -s），密码只输一次
SSH=(ssh -p "${REMOTE_SSH_PORT}" -o StrictHostKeyChecking=accept-new "${REMOTE_SSH_USER}@${REMOTE_HOST}")

echo "【配置】本地 ${LOCAL_DB_HOST}:${LOCAL_DB_PORT}/${LOCAL_DB_NAME}  ->  ${REMOTE_SSH_USER}@${REMOTE_HOST}:${REMOTE_DB_NAME}"

# ---- [1/4] 工具检查 ----
[[ -x "${DUMP}" ]] || { echo "错误：找不到 mysqldump：${DUMP}"; exit 1; }
command -v ssh >/dev/null || { echo "错误：需要 ssh（Git Bash 自带）"; exit 1; }
command -v base64 >/dev/null || { echo "错误：需要 base64（Git Bash 自带）"; exit 1; }

# ---- [2/4] 本地导出 ----
echo "[1/4] 导出本地数据库..."
"${DUMP}" -u"${LOCAL_DB_USER}" -p"${LOCAL_DB_PASS}" \
  -h"${LOCAL_DB_HOST}" -P"${LOCAL_DB_PORT}" \
  --default-character-set=utf8mb4 \
  --single-transaction --routines --triggers --events --hex-blob \
  "${LOCAL_DB_NAME}" > "${LOCAL_SQL}" 2>/dev/null \
  || { echo "错误：本地导出失败，请检查 sync-db.env 中的本地数据库账号密码"; exit 1; }
TABLE_COUNT="$(grep -c 'CREATE TABLE' "${LOCAL_SQL}" || true)"
echo "      已导出 ${TABLE_COUNT} 张表 -> ${LOCAL_SQL}"

# ---- [3/4] 单次 SSH：传 SQL + 备份 + 导入 + 校验 + 清理 ----
# 生成一个远程脚本文本：前半段写入本地变量值，后半段是远程执行逻辑
TMP_SCRIPT="$(mktemp)"
{
  printf "SQL_B64='%s'\n" "$(base64 -w0 "${LOCAL_SQL}")"
  printf "R_SQL='%s'\n" "${REMOTE_SQL}"
  printf "R_BAK='%s'\n" "${REMOTE_BAK}"
  printf "R_DB='%s'\n" "${REMOTE_DB_NAME}"
  printf "R_PW='%s'\n" "${REMOTE_ROOT_PASS:-}"
  cat <<'REMOTE'
# ---- 以下在服务器执行 ----
# 远程 MySQL root 密码：有密码时用 MYSQL_PWD 传递，免密则不设置
[ -n "$R_PW" ] && export MYSQL_PWD="$R_PW"

# 写入上传的 SQL（由 stdin 传入的 base64 解码）
if echo "$SQL_B64" | base64 -d > "$R_SQL" 2>/dev/null; then
  echo "UPLOAD_OK"
else
  echo "UPLOAD_FAIL"
fi

# 备份：必须用 mysqldump（mysql 客户端不支持 --single-transaction）
if mysqldump -uroot --default-character-set=utf8mb4 --single-transaction "$R_DB" > "$R_BAK" 2>/dev/null; then
  echo "BAK_OK"
else
  echo "BAK_FAIL"
fi

# 导入（覆盖式）
if mysql -uroot --default-character-set=utf8mb4 "$R_DB" < "$R_SQL"; then
  echo "IMPORT_OK"
else
  echo "IMPORT_FAIL"
fi

# 校验表数
mysql -uroot -N -B -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$R_DB';" 2>/dev/null | sed 's/^/COUNT=/'

# 清理上传的临时 SQL
rm -f "$R_SQL"
REMOTE
} > "${TMP_SCRIPT}"

echo "[2/4] 连接服务器并同步（若提示，输入 SSH 登录密码，仅此一次）..."
REMOTE_OUT="$("${SSH[@]}" 'bash -s' < "${TMP_SCRIPT}" 2>/dev/null)" || {
  echo "错误：SSH 连接或远程执行失败，请检查 SSH 密码/网络"
  rm -f "${TMP_SCRIPT}"
  exit 1
}
rm -f "${TMP_SCRIPT}"

# 解析远程输出
echo "$REMOTE_OUT" | grep -q 'UPLOAD_OK' || { echo "错误：SQL 上传到服务器失败"; echo "$REMOTE_OUT"; exit 1; }
echo "      SQL 已上传"
echo "$REMOTE_OUT" | grep -q 'BAK_OK' \
  && echo "      备份完成 -> ${REMOTE_BAK}" \
  || echo "      警告：备份失败（空库可忽略），数据仍继续导入"
echo "$REMOTE_OUT" | grep -q 'IMPORT_OK' || { echo "错误：导入失败，请检查服务器 MySQL root 权限或数据库名"; echo "$REMOTE_OUT"; exit 1; }
echo "      导入完成"
REMOTE_COUNT="$(echo "$REMOTE_OUT" | grep '^COUNT=' | head -1 | cut -d= -f2)"
REMOTE_COUNT="${REMOTE_COUNT:-0}"

# ---- [4/4] 结果 ----
echo "[3/4] 校验..."
echo "      本地表数：${TABLE_COUNT}　远程表数：${REMOTE_COUNT}"

if [[ "${TABLE_COUNT}" == "${REMOTE_COUNT}" ]]; then
  echo ""
  echo "✅ 同步完成！本地与服务器表数一致，可打开后台验证数据。"
  echo "   远程备份保留在：${REMOTE_BAK}（确认无误后可在服务器 rm -f 删除）"
else
  echo ""
  echo "⚠️ 表数不一致，请登录服务器检查：mysql -uroot -e 'SHOW TABLES FROM ${REMOTE_DB_NAME};'"
  exit 1
fi
