# Windows Server 正式服部署清单

> 安全阀检验数字管理平台 · B 端 + 接口 + C 端同域部署
> 适用场景：Windows Server + phpstudy + 全新空库 + 域名待定（先用 IP）
> 编制日期：2026-12-10

---

## 部署前须知（先看这三条）

1. **Windows 部署和测试服（Linux）完全是两套**，之前 Linux 的 `deploy.sh`、Nginx、php-fpm、LibreOffice、字体映射全部用不上，不要照搬。
2. **选 Windows 的核心价值**：报告转换走 Word/WPS COM，签名版式和你本地 phpstudy 完全一致，不会有 Linux 上签名重叠的问题。代价是服务器要**保持桌面登录状态**。
3. **域名待定不影响上线**：先用公网 IP 跑，将来有域名只改两处（见第 6 步），B 端代码不用动。

本文约定（按你本地习惯，正式服请按实际调整）：

| 项 | 本文示例值 | 说明 |
|---|---|---|
| 公网 IP | `X.X.X.X` | 换成正式服公网 IP |
| 站点根目录 | `D:\phpstudy_pro\WWW` | phpstudy 站点根 |
| B 端前端 | `D:\phpstudy_pro\WWW` | dist 内容直接放根 |
| 后端接口 | `D:\phpstudy_pro\WWW\inspection-api` | api 目录放这里 |
| C 端前端 | `D:\phpstudy_pro\WWW\client` | dist 内容放这里 |
| PHP | `D:\phpstudy_pro\Extensions\php\php7.3.4nts\php.exe` | 需开 com_dotnet |

---

## 第 1 步：基础环境

- [ ] 安装 Windows Server（2019/2022 均可），装好后**保持桌面登录状态**，不要注销/锁屏长期挂机（COM 依赖交互会话）
- [ ] 安装 **phpstudy_pro**，组件选：
  - Web 服务：Nginx 或 Apache 均可
  - PHP：**7.3.4 NTS**（与本地一致，已实测 COM 可用）
  - MySQL：**5.7**
- [ ] 在 php.ini 启用 COM 扩展，去掉分号：
  ```ini
  extension=php_com_dotnet.dll
  ```
  改完重启 Web 服务；在站点放个 `<?php phpinfo(); ?>` 确认 `com_dotnet` 已加载
- [ ] 安装 **WPS Office 或 Microsoft Office**（二选一，worker 会依次尝试 `KWPS.Application` → `Word.Application`）
  - 建议装 WPS，和本地一致；装完打开一次 Word/文字，完成首次激活
- [ ] 中文字体：Windows 自带宋体/仿宋，无需额外安装（这是比 Linux 省事的地方）
- [ ] phpstudy 创建站点，根目录指向 `D:\phpstudy_pro\WWW`，绑定端口 80

---

## 第 2 步：数据库（全新空库）

- [ ] 打开 phpstudy 的 phpMyAdmin，导入 `api/sql/init.sql`
  - 该文件自带：建库 `inspection`、全部表结构、菜单种子、角色种子、默认账号
  - 命令行方式（在 MySQL bin 目录执行）：
    ```bat
    mysql -uroot -p < D:\phpstudy_pro\WWW\inspection-api\sql\init.sql
    ```
- [ ] 导入后验证账号：`sys_user` 表应有以下默认账号
  | 账号 | 密码 | 身份 |
  |---|---|---|
  | `admin` | `admin123` | 管理员（拥有全部权限 `*`） |
- [ ] **立即修改 admin 密码**（新库上线必做）：系统管理 → 系统账号 → 修改 admin，或在数据库执行：
  ```sql
  UPDATE sys_user SET password=MD5('你的新密码') WHERE account='admin';
  ```
- [ ] 确认数据库账号供后端使用：可继续用 root/本地密码，或新建专用账号（记下账号密码填到下一步）

> 说明：全新空库**没有**历史业务数据。若将来要搬测试服/本地数据，用 `deploy/sync-db.sh`（那套是 Linux 目标机的脚本，Windows 目标需改用 phpMyAdmin 导出/导入）。

---

## 第 3 步：后端接口

- [ ] 用 Xftp 把项目 `api/` 整个目录上传到 `D:\phpstudy_pro\WWW\inspection-api\`
  - 目录结构对应：`api/index.php` → `inspection-api/index.php`，`api/lib/` → `inspection-api/lib/`，`api/controllers/` → `inspection-api/controllers/`
  - **不要**传本地的 `api/uploads/` 运行产物（报告、签名、二维码）——全新库不需要，且可能含旧数据
- [ ] 编辑 `inspection-api/config.php`，按需改默认值（文件已支持环境变量优先，未设置时用这里的默认值）：
  ```php
  define('DB_HOST', '127.0.0.1');
  define('DB_PORT', 3306);
  define('DB_NAME', 'inspection');
  define('DB_USER', 'root');           // 改成实际数据库账号
  define('DB_PASS', '123456');         // 改成实际数据库密码
  define('DEBUG', ...);                // 正式上线改为 false（把环境变量 INSPECTION_DEBUG=0，或直接改这行为 false）
  define('SIGN_BASE_URL', '');         // 域名未定先留空：留空会自动按访问时的域名/IP拼接二维码地址
  ```
  > 贴士：`SIGN_BASE_URL` 留空时，手机扫码地址取当前后台访问的 IP，能正常用。将来有域名再填 `http://你的域名/inspection-api`（见第 6 步）。
- [ ] 配置伪静态（把非文件请求路由到 `index.php?s=路由名`，兼容原规则）：
  - **Nginx**（站点配置里加）：
    ```nginx
    location / {
        try_files $uri $uri/ /index.html;
    }
    location ^~ /inspection-api/ {
        try_files $uri $uri/ @api_router;
        location ~ \.php$ { ... 常规 fastcgi 配置 ... }
        location ~ ^/inspection-api/(config\.php|lib/|controllers/|sql/) { deny all; }
    }
    location @api_router {
        rewrite ^/inspection-api/(.*)$ /inspection-api/index.php?s=$1 last;
    }
    ```
  - **Apache**：在 `inspection-api/.htaccess` 配置 rewrite 到 `index.php?s=`
- [ ] 验证接口：浏览器打开 `http://X.X.X.X/inspection-api/login/nonce`，返回正常 JSON 即通

---

## 第 4 步：PDF 转换 worker（Windows 关键步骤）

> 不装这步，报告/台账下载会一直排队或失败。worker 是常驻进程，由计划任务保活。

- [ ] 确认 `php_com_dotnet.dll` 已启用（第 1 步），且 WPS/Office 可正常打开 docx/xlsx
- [ ] **修改 worker 启动脚本路径**（重要！原脚本写死了本地 D 盘路径）：
  打开 `inspection-api/lib/convert_task.vbs`，把里面两个路径改成正式服实际路径：
  ```vbscript
  CreateObject("WScript.Shell").Run """D:\phpstudy_pro\Extensions\php\php7.3.4nts\php.exe"" -f ""D:\phpstudy_pro\WWW\inspection-api\lib\convert_worker.php""", 0, False
  ```
  若正式服 PHP 版本/安装盘符不同，必须改，否则 worker 起不来。
- [ ] 管理员身份打开 PowerShell，执行安装脚本注册计划任务：
  ```powershell
  cd D:\phpstudy_pro\WWW\inspection-api\lib
  Set-ExecutionPolicy -Scope Process -ExecutionPolicy Bypass
  .\install_pdf_worker.ps1
  ```
  成功会提示 `Registered and started task: InspectionPdfWorker`
- [ ] 验证 worker 活着：查看 `inspection-api\uploads\report\_queue\_worker.log`，应看到 `worker 启动，pid=xxxx`，且每 30 秒刷新 `_worker.lock` 心跳
- [ ] 实测一次：后台打开一份委托单 → 打印报告，能正常生成 PDF 即 OK；失败时看 `_worker.log` 和 `.err` 文件
- [ ] **长期注意**：服务器不要注销/切换用户，锁定屏幕可以；重启后计划任务会在登录后自动拉起

---

## 第 5 步：前端部署

### B 端（管理后台）

- [ ] 本地进入 `admin-system`，执行 `npm run build`
  - `.env.production` 已是 `VITE_API_BASE=/inspection-api`（相对路径），**不用改**，天然适配任意 IP/域名
- [ ] 把 `dist/` 里的**内容**（不是 dist 目录本身）用 Xftp 传到 `D:\phpstudy_pro\WWW\`，与 `inspection-api\`、`client\` 同级

### C 端（使用单位/检验人员端）

- [ ] **先改地址再打包**：编辑 `Pressure-monitoring/.env.production`，把测试服 IP 换成正式服：
  ```env
  VITE_API_BASE=http://X.X.X.X/inspection-api
  ```
  （域名待定阶段填 IP；将来有域名改成 `https://你的域名/inspection-api` 重新打包）
- [ ] 进入 `Pressure-monitoring`，执行 `npm run build`
- [ ] 把 `dist/` 内容传到 `D:\phpstudy_pro\WWW\client\`

### 验证

- [ ] 浏览器访问 `http://X.X.X.X/` → B 端登录页（admin / 你改的新密码）
- [ ] 访问 `http://X.X.X.X/client/` → C 端页面
- [ ] 手机扫码签名：后台发起签名，手机扫二维码能打开签名页（走 IP 时手机需和服务器同网或公网可达）

---

## 第 6 步：将来有域名时（现在不用做）

上线后若买了域名，只需改两处，B 端代码完全不动：

1. **后端签名地址**：`inspection-api/config.php` 的 `SIGN_BASE_URL` 填 `https://你的域名/inspection-api`（或设环境变量 `INSPECTION_SIGN_BASE_URL`）
2. **C 端接口地址**：`Pressure-monitoring/.env.production` 改成 `https://你的域名/inspection-api`，重新 `npm run build` 并覆盖 `client/`
3. 额外：域名解析 A 记录指向公网 IP，Web 服务绑定域名，申请 SSL 证书配 HTTPS（配 HTTPS 后上面两个地址要用 `https://`）

---

## 上线验收清单

| 检查项 | 预期 | 通过 |
|---|---|---|
| `http://X.X.X.X/` | B 端登录页正常显示 | ☐ |
| `http://X.X.X.X/inspection-api/login/nonce` | 返回 JSON | ☐ |
| `http://X.X.X.X/client/` | C 端页面正常 | ☐ |
| admin 登录 | 新密码可登录，菜单齐全 | ☐ |
| 新增安全阀 | 数字字段自动两位小数、只能输数字 | ☐ |
| 打印报告 | PDF 正常生成，签名版式与本地一致 | ☐ |
| 手机扫码签名 | 二维码可扫描并打开签名页 | ☐ |
| worker 日志 | `_worker.log` 有启动记录、心跳正常 | ☐ |

---

## 常见坑速查

| 现象 | 原因 | 处理 |
|---|---|---|
| 报告一直转圈/不出 PDF | worker 没起来 | 查 `convert_task.vbs` 路径、`_worker.log`、计划任务是否运行 |
| COM 报 `0x80040154` 类错误 | 未装 WPS/Office 或 com_dotnet 未开 | 装 Office、启用扩展、确认交互登录会话 |
| 服务器重启后报告失效 | 注销了桌面会话 | 重新登录 Windows，计划任务会自动拉起 worker |
| 二维码手机打不开 | `SIGN_BASE_URL` 用了 localhost/内网地址 | 留空或填公网 IP/域名 |
| C 端接口 404/跨域 | `.env.production` 还是测试服 IP | 改成正式服地址重新打包 |
| 接口 500 | config.php 数据库账号密码不对 | 核对 DB_USER / DB_PASS |
| 页面空白 | dist 传错层级 | 传 dist **内容**到站点根，不是 dist 文件夹本身 |
