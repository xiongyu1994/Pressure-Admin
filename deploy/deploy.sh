#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_DIR="$(cd "${SCRIPT_DIR}/.." && pwd)"
ENV_FILE="${SCRIPT_DIR}/server.env"
SQL_FILE="${SCRIPT_DIR}/inspection-data.sql"
NGINX_SRC="${SCRIPT_DIR}/nginx-inspection.conf"

API_DIR="/var/www/inspection-api"
WEB_DIR="/usr/share/nginx/html"
FPM_POOL="/etc/php-fpm.d/inspection.conf"
NGINX_CONF="/etc/nginx/conf.d/inspection.conf"

if [[ $EUID -ne 0 ]]; then
  echo "请用 root 或在命令前加 sudo 执行"
  exit 1
fi
if [[ ! -f "${ENV_FILE}" ]]; then
  echo "首次部署：请填写数据库密码（写入 ${ENV_FILE}）"
  read -r -s -p "MySQL root 密码（若 root 免密直接回车）: " ROOT_PASS
  echo
  read -r -s -p "应用数据库密码（留空自动生成）: " APP_PASS
  echo
  if [[ -z "${APP_PASS}" ]]; then
    if command -v openssl >/dev/null 2>&1; then
      APP_PASS="$(openssl rand -hex 16)"
    else
      APP_PASS="$(date +%s | sha256sum | cut -c1-32)"
    fi
    echo "已自动生成应用数据库密码：${APP_PASS}"
  fi
  escape_single_quote() {
    printf '%s' "$1" | sed "s/'/'\\\\''/g"
  }
  ROOT_ESC="$(escape_single_quote "${ROOT_PASS:-}")"
  APP_ESC="$(escape_single_quote "${APP_PASS}")"
  cat > "${ENV_FILE}" <<EOF
DB_NAME=inspection
DB_USER=inspection
DB_PASS='${APP_ESC}'
DB_ROOT_PASS='${ROOT_ESC}'
DB_HOST=127.0.0.1
DB_PORT=3306
SIGN_BASE_URL=http://81.68.126.91/inspection-api
APP_DOMAIN=81.68.126.91
EOF
  chmod 0600 "${ENV_FILE}"
fi
if [[ ! -f "${SQL_FILE}" ]]; then
  echo "缺少数据库导出文件 ${SQL_FILE}"
  exit 1
fi

set -a
# shellcheck disable=SC1090
source "${ENV_FILE}"
set +a

DB_HOST="${DB_HOST:-127.0.0.1}"
DB_PORT="${DB_PORT:-3306}"
DB_NAME="${DB_NAME:-inspection}"
APP_DOMAIN="${APP_DOMAIN:-_}"
SIGN_BASE_URL="${SIGN_BASE_URL:-}"

if command -v dnf >/dev/null 2>&1; then
  PKG="dnf"
elif command -v yum >/dev/null 2>&1; then
  PKG="yum"
else
  echo "当前系统不支持 dnf/yum，请按 TencentOS 实际包管理器调整本脚本"
  exit 1
fi

echo "[1/8] 安装 nginx / PHP / MariaDB / LibreOffice"
${PKG} install -y nginx php php-cli php-fpm php-json php-mysqlnd php-xml php-zip php-mbstring php-gd mariadb-server libreoffice-writer libreoffice-calc rsync
# 中文字体：LibreOffice 生成 PDF 时必须有中文字体，否则汉字显示为方框
for FONT_PKG in wqy-microhei-fonts wqy-zenhei-fonts google-noto-sans-cjk-fonts google-noto-serif-cjk-fonts fonts-noto-cjk; do
  ${PKG} install -y "${FONT_PKG}" >/dev/null 2>&1 || true
done
# 真宋体：校验报告模板用宋体/SimSun，装上后 PDF 字形与 Windows/WPS 一致，避免签名重叠、版式偏移
# simsun.ttc 从 Windows C:\Windows\Fonts\simsun.ttc 复制而来，随 deploy 目录一起上传
FONT_DIR="/usr/share/fonts/inspection"
if [[ -f "${SCRIPT_DIR}/fonts/simsun.ttc" ]]; then
  mkdir -p "${FONT_DIR}"
  cp -f "${SCRIPT_DIR}/fonts/simsun.ttc" "${FONT_DIR}/simsun.ttc"
  chmod 644 "${FONT_DIR}/simsun.ttc"
  echo "      已安装真宋体 simsun.ttc -> ${FONT_DIR}"
else
  echo "      警告：未找到 fonts/simsun.ttc，PDF 将回退到思源宋体（可能与本地版式有差异）"
fi
if [[ -f "${SCRIPT_DIR}/fonts/99-inspection-simsun.conf" ]]; then
  mkdir -p /etc/fonts/conf.d
  cp -f "${SCRIPT_DIR}/fonts/99-inspection-simsun.conf" /etc/fonts/conf.d/99-inspection-simsun.conf
fi
command -v fc-cache >/dev/null 2>&1 && fc-cache -fv >/dev/null 2>&1 || true
# 验证宋体是否真正可用（真宋体应为 SimSun，回退则为 Noto Serif CJK SC）
if command -v fc-match >/dev/null 2>&1; then
  echo "      fc-match 宋体 => $(fc-match -f '%{family}' 宋体)"
fi

echo "[2/8] 启动服务"
DB_SERVICE="mariadb"
if systemctl list-unit-files 2>/dev/null | grep -q '^mysqld.service'; then
  DB_SERVICE="mysqld"
fi
systemctl enable --now "${DB_SERVICE}" nginx php-fpm

echo "[3/8] 初始化数据库（仅在数据库为空时导入）"
MYSQL_ROOT=(mysql -uroot)
if [[ -n "${DB_ROOT_PASS:-}" ]]; then
  MYSQL_ROOT+=(-p"${DB_ROOT_PASS}")
fi
TABLE_COUNT="$("${MYSQL_ROOT[@]}" -N -B -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='${DB_NAME}';" 2>/dev/null || echo 0)"
if [[ "${TABLE_COUNT}" == "0" ]]; then
  "${MYSQL_ROOT[@]}" < "${SQL_FILE}"
  echo "已导入 ${SQL_FILE}"
else
  echo "数据库 ${DB_NAME} 已有 ${TABLE_COUNT} 张表，跳过导入，避免覆盖线上数据"
fi
"${MYSQL_ROOT[@]}" -e "CREATE USER IF NOT EXISTS '${DB_USER}'@'127.0.0.1' IDENTIFIED BY '${DB_PASS}'; GRANT ALL PRIVILEGES ON \`${DB_NAME}\`.* TO '${DB_USER}'@'127.0.0.1'; FLUSH PRIVILEGES;"

echo "[4/8] 部署代码"
mkdir -p "${API_DIR}" "${WEB_DIR}"
mkdir -p "${API_DIR}/uploads/tpl" "${API_DIR}/uploads/report/_queue" "${API_DIR}/uploads/sign" "${API_DIR}/uploads/commission" "${API_DIR}/uploads/ledger"
# API 不使用 --delete，保留云端已上传的签名、模板、报告和缓存
cp -a "${PROJECT_DIR}/api/." "${API_DIR}/"
# 前端每次整体替换
rm -rf "${WEB_DIR:?}/"*
cp -a "${PROJECT_DIR}/dist/." "${WEB_DIR}/"

echo "[5/8] 配置 PHP-FPM 环境变量与独立 socket"
cat > "${FPM_POOL}" <<EOF
[inspection]
user = nginx
group = nginx
listen = /run/php-fpm-inspection.sock
listen.owner = nginx
listen.group = nginx
listen.mode = 0660
pm = dynamic
pm.max_children = 20
pm.start_servers = 4
pm.min_spare_servers = 2
pm.max_spare_servers = 8
php_admin_value[upload_max_filesize] = 20M
php_admin_value[post_max_size] = 22M
php_admin_value[max_execution_time] = 180
env[INSPECTION_DB_HOST] = '${DB_HOST}'
env[INSPECTION_DB_PORT] = '${DB_PORT}'
env[INSPECTION_DB_NAME] = '${DB_NAME}'
env[INSPECTION_DB_USER] = '${DB_USER}'
env[INSPECTION_DB_PASS] = '${DB_PASS}'
env[INSPECTION_SIGN_BASE_URL] = '${SIGN_BASE_URL}'
env[INSPECTION_DEBUG] = 0
EOF
chmod 0644 "${FPM_POOL}"

echo "[6/8] 配置 nginx"
if [[ -f /etc/nginx/conf.d/default.conf ]]; then
  mv -f /etc/nginx/conf.d/default.conf /etc/nginx/conf.d/default.conf.disabled
fi
sed "s/server_name 81\.68\.126\.91 _;/server_name ${APP_DOMAIN};/" "${NGINX_SRC}" > "${NGINX_CONF}"
nginx -t

echo "[7/8] 设置目录权限"
chown -R nginx:nginx "${API_DIR}" "${WEB_DIR}"
chmod -R u+rwX,go+rX "${API_DIR}/uploads"

if command -v getenforce >/dev/null 2>&1 && [[ "$(getenforce)" == "Enforcing" ]]; then
  setsebool -P httpd_can_network_connect_db 1 >/dev/null 2>&1 || true
fi
if command -v firewall-cmd >/dev/null 2>&1 && systemctl is-active --quiet firewalld; then
  firewall-cmd --permanent --add-service=http >/dev/null 2>&1 || true
  firewall-cmd --reload >/dev/null 2>&1 || true
fi

echo "[8/8] 重启服务"
systemctl restart php-fpm
systemctl reload nginx

echo "部署完成：http://${APP_DOMAIN}/"
echo "接口自检：curl -s http://127.0.0.1/inspection-api/login/nonce"
