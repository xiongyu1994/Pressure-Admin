#!/usr/bin/env bash
# ============================================================
# 检验平台备份脚本（数据库 + 报告文件，双轨保留）
#
# 设计目标：报告至少留存两年，同时近期数据可快速回滚。
#   - 数据库：每日 dump（留 KEEP_DAILY_DB 天）+ 每月快照（留 KEEP_MONTHLY 个月）
#   - 报告文件：每月固化一个归档包（留 KEEP_MONTHLY 个月，>= 两年）
#               当月未归档的报告另做每日临时快照（留 KEEP_DAILY_SNAP 天）
#   - 报告一旦生成即永久留存，本脚本只备份、从不删除源报告文件
#
# 用法：
#   cp deploy/backup.env.example deploy/backup.env   # 按实际填写
#   bash deploy/inspection-backup.sh --dry-run       # 演练，只打印不落盘
#   bash deploy/inspection-backup.sh                 # 正式执行
#
# 定时任务（crontab -e，每天 02:10 执行）：
#   10 2 * * * /bin/bash /var/www/inspection-api/deploy/inspection-backup.sh >> /var/log/inspection-backup.log 2>&1
# ============================================================
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ENV_FILE="${BACKUP_ENV_FILE:-${SCRIPT_DIR}/backup.env}"
DRY_RUN=0
[ "${1:-}" = "--dry-run" ] && DRY_RUN=1

log() { printf '[%s] %s\n' "$(date '+%Y-%m-%d %H:%M:%S')" "$*"; }
die() { log "ERROR: $*"; exit 1; }

# ---------- 载入配置 ----------
[ -f "$ENV_FILE" ] || die "缺少配置文件 ${ENV_FILE}（请从 backup.env.example 复制并填写）"
# shellcheck disable=SC1090
set -a; . "$ENV_FILE"; set +a

: "${API_DIR:?backup.env 未设置 API_DIR}"
: "${REPORT_DIR:?backup.env 未设置 REPORT_DIR}"
: "${BACKUP_ROOT:?backup.env 未设置 BACKUP_ROOT}"
: "${DB_NAME:?backup.env 未设置 DB_NAME}"
: "${DB_USER:?backup.env 未设置 DB_USER}"

KEEP_DAILY_DB="${KEEP_DAILY_DB:-30}"
KEEP_DAILY_SNAP="${KEEP_DAILY_SNAP:-2}"
KEEP_MONTHLY="${KEEP_MONTHLY:-26}"
MIN_FREE_GB="${MIN_FREE_GB:-20}"
DB_HOST="${DB_HOST:-127.0.0.1}"
DB_PORT="${DB_PORT:-3306}"

STAMP="$(date +%Y%m%d_%H%M%S)"
YM="$(date +%Y%m)"
DAY="$(date +%Y%m%d)"

DB_DAILY="${BACKUP_ROOT}/db/daily"
DB_MONTHLY="${BACKUP_ROOT}/db/monthly"
RPT_MONTHLY="${BACKUP_ROOT}/reports/monthly"
RPT_CUR="${BACKUP_ROOT}/reports/current"

# ---------- 单实例锁（防止多个 cron 重叠） ----------
mkdir -p "$BACKUP_ROOT"
LOCK_DIR="${BACKUP_ROOT}/.backup.lock.d"
if command -v flock >/dev/null 2>&1; then
  exec 9>"${BACKUP_ROOT}/.backup.lock"
  if ! flock -n 9; then
    log "已有备份任务在运行，本次跳过"
    exit 0
  fi
else
  # 无 flock 的环境（如 Git Bash）用 mkdir 原子锁降级
  if ! mkdir "$LOCK_DIR" 2>/dev/null; then
    log "已有备份任务在运行，本次跳过"
    exit 0
  fi
  trap 'rmdir "$LOCK_DIR" 2>/dev/null || true' EXIT
fi

run() {
  if [ "$DRY_RUN" -eq 1 ]; then
    log "[DRY-RUN] $*"
  else
    eval "$@"
  fi
}

# ---------- 定位 mysqldump ----------
if [ -z "${MYSQLDUMP:-}" ]; then
  MYSQLDUMP="$(command -v mysqldump || true)"
  [ -z "$MYSQLDUMP" ] && MYSQLDUMP="$(command -v mariadb-dump || true)"
fi
[ -z "$MYSQLDUMP" ] && die "找不到 mysqldump，请在 backup.env 指定 MYSQLDUMP 绝对路径"

[ -d "$REPORT_DIR" ] || die "报告目录不存在：${REPORT_DIR}"

# ---------- 磁盘空间护栏：空间不足时宁可中止，也不要把磁盘写满拖垮业务 ----------
check_free_space() {
  local path="$1" avail_kb avail_gb
  [ -d "$path" ] || return 0
  avail_kb="$(df -Pk "$path" 2>/dev/null | awk 'NR==2 {print $4}')"
  [ -n "$avail_kb" ] || { log "WARN: 无法读取 ${path} 的磁盘剩余空间"; return 0; }
  avail_gb=$((avail_kb / 1024 / 1024))
  log "磁盘检查 ${path}：可用约 ${avail_gb}GB（阈值 ${MIN_FREE_GB}GB）"
  if [ "$avail_gb" -lt "$MIN_FREE_GB" ]; then
    if [ "$DRY_RUN" -eq 1 ]; then
      log "[DRY-RUN] 空间低于阈值，正式执行会中止"
    else
      die "磁盘可用空间不足（${avail_gb}GB < ${MIN_FREE_GB}GB），已中止备份以避免撑爆磁盘。请先清理旧备份或扩容。"
    fi
  fi
}
check_free_space "$BACKUP_ROOT"
check_free_space "$REPORT_DIR"

log "备份开始${DRY_RUN:+（演练模式）} DB=${DB_NAME} 报告目录=${REPORT_DIR}"
for d in "$DB_DAILY" "$DB_MONTHLY" "$RPT_MONTHLY" "$RPT_CUR"; do run "mkdir -p '$d'"; done

# ---------- 1. 数据库每日 dump ----------
DB_FILE="${DB_DAILY}/db_${STAMP}.sql.gz"
log "导出数据库 -> ${DB_FILE}"
if [ "$DRY_RUN" -eq 0 ]; then
  # 密码走临时配置，避免出现在命令行/ps 中
  CNF="$(mktemp)"; chmod 600 "$CNF"
  printf '[client]\nhost=%s\nport=%s\nuser=%s\npassword=%s\n' \
    "$DB_HOST" "$DB_PORT" "$DB_USER" "${DB_PASS:-}" > "$CNF"
  trap 'rm -f "$CNF"' EXIT
  # --single-transaction 保证 InnoDB 一致性快照，不加锁业务表
  "$MYSQLDUMP" --defaults-extra-file="$CNF" --default-character-set=utf8mb4 \
    --single-transaction --routines --triggers --events --hex-blob \
    "$DB_NAME" | gzip -c > "$DB_FILE.tmp"
  [ -s "$DB_FILE.tmp" ] || die "数据库 dump 为空，备份失败"
  gzip -t "$DB_FILE.tmp" || die "数据库 dump 压缩包校验失败"
  mv "$DB_FILE.tmp" "$DB_FILE"
  rm -f "$CNF"
  trap - EXIT
fi

# ---------- 2. 数据库月度快照（每月 1 号） ----------
DB_MON_FILE="${DB_MONTHLY}/db_${YM}.sql.gz"
if [ -f "$DB_MON_FILE" ]; then
  log "本月数据库快照已存在，跳过：${DB_MON_FILE}"
else
  log "固化月度数据库快照 -> ${DB_MON_FILE}"
  if [ "$DRY_RUN" -eq 0 ]; then run "cp '$DB_FILE' '$DB_MON_FILE'"; fi
fi

# ---------- 3. 报告：把已结束的月份目录固化为月度归档 ----------
# 校验报告路径形如 uploads/report/202612/；只归档"上个月及更早"，
# 当月目录仍在增长，交给每日临时快照兜底。
shopt -s nullglob
for dir in "$REPORT_DIR"/[0-9][0-9][0-9][0-9][0-9][0-9]; do
  [ -d "$dir" ] || continue
  m="$(basename "$dir")"
  [ "$m" = "$YM" ] && continue          # 当月跳过
  arc="${RPT_MONTHLY}/report_${m}.tar.gz"
  if [ -f "$arc" ]; then
    log "月份 ${m} 已归档，跳过"
    continue
  fi
  log "归档月份 ${m} -> ${arc}"
  run "tar -czf '${arc}.tmp' -C '$REPORT_DIR' '$m' && mv '${arc}.tmp' '$arc'"
done

# ---------- 4. 报告：呼吸阀报告按站点目录单独归档（文件名不带年月） ----------
BREATH_DIR="${REPORT_DIR}/breath"
if [ -d "$BREATH_DIR" ]; then
  BARC="${RPT_MONTHLY}/breath_${YM}.tar.gz"
  if [ -f "$BARC" ]; then
    log "本月呼吸阀报告已归档，跳过：${BARC}"
  else
    log "归档呼吸阀报告 -> ${BARC}"
    run "tar -czf '${BARC}.tmp' -C '$REPORT_DIR' breath && mv '${BARC}.tmp' '$BARC'"
  fi
fi

# ---------- 5. 报告：当月临时快照（每日覆盖保留，防当月数据丢失） ----------
CUR_TMP="${RPT_CUR}/current_${DAY}.tar.gz"
CUR_TARGETS=()
[ -d "${REPORT_DIR}/${YM}" ] && CUR_TARGETS+=("$YM")
[ -d "$BREATH_DIR" ] && CUR_TARGETS+=("breath")
if [ "${#CUR_TARGETS[@]}" -gt 0 ]; then
  log "当月报告临时快照 -> ${CUR_TMP}"
  args=()
  for t in "${CUR_TARGETS[@]}"; do args+=("$t"); done
  if [ "$DRY_RUN" -eq 0 ]; then
    tar -czf "${CUR_TMP}.tmp" -C "$REPORT_DIR" "${args[@]}" && mv "${CUR_TMP}.tmp" "$CUR_TMP"
  else
    log "[DRY-RUN] tar -czf '${CUR_TMP}' -C '$REPORT_DIR' ${args[*]}"
  fi
fi

# ---------- 6. 保留策略清理 ----------
prune_count() {
  # 保留最新 N 个匹配文件，删除其余（按文件名排序，时间戳命名天然有序）
  local dir="$1" pattern="$2" keep="$3" label="$4"
  local total del
  [ -d "$dir" ] || { log "${label}：目录不存在，跳过"; return; }
  total="$(find "$dir" -maxdepth 1 -type f -name "$pattern" | wc -l)"
  if [ "$total" -le "$keep" ]; then
    log "${label}：${total} 份，未超过 ${keep}，无需清理"
    return
  fi
  del=$((total - keep))
  log "${label}：${total} 份，清理最旧 ${del} 份（保留 ${keep}）"
  if [ "$DRY_RUN" -eq 0 ]; then
    find "$dir" -maxdepth 1 -type f -name "$pattern" | sort | head -n "$del" | while read -r f; do
      rm -f -- "$f"
    done
  fi
}

prune_age() {
  local dir="$1" pattern="$2" days="$3" label="$4"
  [ -d "$dir" ] || { log "${label}：目录不存在，跳过"; return; }
  log "${label}：清理 ${days} 天前的备份"
  if [ "$DRY_RUN" -eq 0 ]; then
    find "$dir" -maxdepth 1 -type f -name "$pattern" -mtime "+${days}" -print -delete
  fi
}

prune_age "$DB_DAILY"   'db_*.sql.gz'           "$KEEP_DAILY_DB"  "每日数据库"
prune_age "$RPT_CUR"    'current_*.tar.gz'      "$KEEP_DAILY_SNAP" "当月临时快照"
prune_count "$DB_MONTHLY" 'db_*.sql.gz'          "$KEEP_MONTHLY"   "月度数据库快照"
prune_count "$RPT_MONTHLY" 'report_*.tar.gz'     "$KEEP_MONTHLY"   "月度报告归档"
prune_count "$RPT_MONTHLY" 'breath_*.tar.gz'     "$KEEP_MONTHLY"   "呼吸阀报告归档"

log "备份结束"
log "目录：${BACKUP_ROOT}"
[ "$DRY_RUN" -eq 1 ] && log "本次为演练模式，未实际写入/删除任何文件"
exit 0
