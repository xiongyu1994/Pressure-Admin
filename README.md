# 安全阀检验数字管理平台（B 端后台）

面向安全阀校验业务的数字化管理后台，覆盖「委托送检 → 检验工单流转 → 报告打印 → 台账归档」全流程，同时提供呼吸阀调校报告 Demo 提交、站点多租户隔离与按钮级权限控制。

## 技术栈

| 层 | 技术 |
|---|---|
| 前端框架 | Vue 3（`<script setup>`）+ Vite 5 |
| UI 组件 | Naive UI + `@vicons/ionicons5` |
| 状态 / 路由 | Pinia、Vue Router（Hash 模式） |
| 图表 / 文档 | ECharts、xlsx、pdf-lib、qrcode |
| 后端 | 原生 PHP（无框架）+ PDO + MySQL |
| 报告生成 | docx 模板占位符替换，可选转 PDF（LibreOffice / Word COM） |

## 目录结构

```
admin-system/
├── src/                      # 前端源码
│   ├── main.js               # 应用入口：Pinia / Router / Naive UI / v-perm 指令
│   ├── App.vue
│   ├── router/index.js       # 静态路由 + 动态权限路由树（含按钮级 meta.buttons）
│   ├── layout/               # 主框架：侧边栏、顶栏、面包屑、标签页
│   ├── views/                # 业务页面（按模块分目录）
│   │   ├── login/            # 登录
│   │   ├── dashboard/        # 工作台（统计卡片、图表、排行榜）
│   │   ├── commission/       # 委托单：现场送检 / 送检列表 / 收费列表
│   │   ├── workorder/        # 工单流转：校验退回 / 待检验 / 检验中 / 待审核 / 待审批 / 待打印 / 已完成 / 全站点已完成
│   │   ├── valve/            # 安全阀库：新增 / 列表
│   │   ├── customer/         # 客户（使用单位）管理
│   │   ├── breath/           # 呼吸阀调校报告 Demo（提交记录 + 提交表单）
│   │   └── system/           # 系统管理：站点 / 模版 / 账号 / 权限 / 菜单 / 收费标准
│   ├── components/           # 复用组件
│   │   ├── commission/       # 阀门表单、委托单详情、选择弹窗等
│   │   ├── workorder/        # 工单表格、详情、曲线、提交结果弹窗
│   │   └── common/
│   ├── store/                # Pinia：user / permission / menu / app / role / business
│   ├── utils/                # request 封装、权限指令、错误提示、打印、ECharts、MD5
│   └── styles/               # 全局 SCSS 与变量
├── api/                      # 后端接口（PHP）
│   ├── index.php             # 统一入口 + 路由表（路由 => 方法/鉴权/处理器/权限）
│   ├── config.php            # 数据库、Token、上传密钥等配置（支持环境变量覆盖）
│   ├── controllers/          # 业务控制器，按模块拆分
│   ├── lib/                  # 公共库：db / resp / auth / site / mapper / docx 模板引擎等
│   ├── sql/                  # 建表初始化与增量迁移脚本
│   ├── uploads/              # 上传资源：模板（tpl）、签名图片（sign）
│   ├── report.php 等         # 报告 / 台账 / 委托单等文档输出独立入口
│   └── breath_report.php     # 呼吸阀报告在线预览 / 下载 / 二维码
├── deploy/                   # 部署与运维脚本（Linux 一键部署、Windows 部署清单、Nginx、备份）
├── public/                   # 静态资源与导入模板
├── .env.development          # 开发环境接口地址
├── .env.test                 # 测试环境接口地址
├── .env.production           # 生产环境接口地址（同域 /inspection-api）
└── vite.config.js            # 别名 @、SCSS 全局变量、开发端口 5174
```

## 快速开始

```bash
# 1. 安装依赖
npm install

# 2. 准备后端
#    将 api/ 放到 phpstudy 站点目录（如 D:\phpstudy_pro\WWW\inspection-api）
#    在 phpMyAdmin 导入 api/sql/init.sql，并按需执行 sql/ 下的迁移脚本
#    按实际环境修改 api/config.php 中的数据库账号密码

# 3. 启动前端（默认连 http://localhost/inspection-api）
npm run dev
```

默认地址 `http://localhost:5174`，登录账号见数据库初始化脚本。

### 构建脚本

| 命令 | 说明 |
|---|---|
| `npm run dev` | 开发运行，连本地后端 |
| `npm run dev:test` | 开发运行，连测试服务器 |
| `npm run build` | 生产打包（同域 `/inspection-api`） |
| `npm run build:local` | 打包，连本地后端 |
| `npm run build:test` | 打包，连测试后端 |

接口地址由 `VITE_API_BASE` 决定，按 `--mode` 自动读取对应 `.env.*` 文件。

## 功能模块

- **工作台**：统计概览、趋势图表、检验员 / 单位排行榜。
- **委托单管理**：现场送检录入、送检列表（审核 / 退回 / 预检 / 付费 / 手机扫码签名 / 打印 / 批量导出）、收费列表。
- **检验管理**：工单按状态流转——校验退回、待检验、检验中、待审核、待审批、待打印、已完成；支持报告 / 记录 / 台账打印导出。
- **安全阀管理**：安全阀库新增、编辑、删除、导入与导出。
- **客户管理**：使用单位维护、重置客户密码。
- **呼吸阀报告 Demo**：后端下发字段元数据动态渲染表单，提交后生成 Word 报告，支持在线预览、下载、二维码分享与删除（按站点隔离）。
- **系统管理**：站点、模版、系统账号、权限（角色）、菜单显隐、收费标准。

## 权限体系

- 权限标识粒度：`模块:页面:按钮`，如 `commission:list:approve`。
- 前端：`src/router/index.js` 中每个页面声明 `meta.permission`，按钮声明 `meta.buttons`；登录后服务端权限同步 → `permission` store 过滤路由树 → 只注册可见页面。按钮级用 `v-perm` 指令或 `hasPerm()` 控制。
- 后端：`api/index.php` 路由表第四列即所需权限，入口统一校验；支持 `*` 全权与前缀通配。
- 站点隔离：普通账号固定所属站点，超级管理员可跨站点操作；`meta.superOnly` 页面（如「全站点已完成」）仅超级管理员可见。

## 接口约定

```
统一响应：{ "code": 0, "message": "ok", "data": ... }   // code = 0 表示成功
鉴权方式：请求头 Authorization: Bearer <token>（或参数 token）
路由形式：{API_BASE}/commission/list（伪静态）
兜底形式：{API_BASE}/index.php?s=commission/list
```

前端统一通过 `src/utils/request.js` 调用，自动拼接 `API_BASE`、附加 token 并处理错误提示。

## 部署

- **Linux**：参考 `deploy/deploy.sh`、`deploy/nginx-inspection.conf`、`deploy/php-fpm-inspection.conf.example`，配套 `backup.sh`、`sync-db.sh`。
- **Windows Server**：参考 `deploy/WINDOWS部署清单.md`（phpstudy + Word/WPS COM 转 PDF 的完整步骤）。
- 部署前请修改 `api/config.php` 中数据库账号密码，并通过环境变量覆盖 `INSPECTION_BREATH_UPLOAD_KEY` 等敏感配置。

## 备份与恢复（报告留存两年）

`deploy/inspection-backup.sh` 是面向长期留存的备份脚本，与旧的全量 `backup.sh` 并存：

- **数据库**：每日 dump 保留 30 天，每月固化一份快照保留 26 个月。
- **报告文件**：校验报告按 `YYYYMM` 月份目录归档、呼吸阀报告按站点目录归档，每月一份、保留 26 个月（≥ 两年）；当月未归档的报告另做每日临时快照（默认 2 天，可通过 `KEEP_DAILY_SNAP` 调整）。
- 报告源文件**只备份、不删除**；归档包按月份幂等生成，重复执行不会重复打包。
- 脚本内置磁盘空间护栏：可用空间低于 `MIN_FREE_GB`（默认 20GB）时中止备份，避免备份本身把磁盘写满。

### 容量规划（重要）

按 2 年 23GB 估算约 **1GB/月**。注意磁盘上的真实占用是"两份"：

| 占用来源 | 增长方式 | 稳态大小（2 年后） |
|---|---|---|
| 报告源文件 `uploads/report/` | 永久增长，不删除 | 23GB 并持续每月 +1GB |
| 月度归档 + 临时快照 `BACKUP_ROOT/` | 26 个月封顶 | 约 26–32GB |

合计约 50GB，因此系统盘（常见 50GB）会在两年左右满盘。三种应对：

1. **首选：挂独立数据盘**。把 `REPORT_DIR` 与 `BACKUP_ROOT` 指向独立盘（建议 ≥ 200GB）。1GB/月下 200GB 可用十余年，且无需改代码。
2. **收紧灾备副本**：源文件本身已永久留存、满足"至少两年"，月度归档只是灾备。把 `KEEP_MONTHLY` 从 26 调到 12–13，备份占用直接减半；`KEEP_DAILY_SNAP` 保持 2 即可。
3. **冷热分层（长期）**：超过 12 个月的归档包转存对象存储（COS 深度归档约 ¥0.01/GB/月），本地只留近一年；需要恢复时按月份 tar 包取回。此方案需配合报告接口从归档读取旧报告。

磁盘用量可在任意时刻检查：

```bash
df -h "$BACKUP_ROOT" "$REPORT_DIR"
du -sh "$BACKUP_ROOT"/* "$REPORT_DIR"/* 2>/dev/null
```

使用步骤：

```bash
# 1. 配置（含数据库密码，backup.env 已被 .gitignore 忽略）
cp deploy/backup.env.example deploy/backup.env
vim deploy/backup.env          # 改 API_DIR / REPORT_DIR / BACKUP_ROOT / 数据库账号

# 2. 演练（只打印不落盘，确认路径和逻辑）
bash deploy/inspection-backup.sh --dry-run

# 3. 正式执行一次
bash deploy/inspection-backup.sh

# 4. 加入定时任务（每天 02:10）
crontab -e
# 10 2 * * * /bin/bash /var/www/inspection-api/deploy/inspection-backup.sh >> /var/log/inspection-backup.log 2>&1
```

`BACKUP_ROOT` 建议挂独立数据盘，避免报告备份撑满 50G 系统盘。恢复时：
- 数据库：`gunzip -c db/monthly/db_YYYYMM.sql.gz | mysql -u用户 -p 数据库名`
- 报告：从 `reports/monthly/report_YYYYMM.tar.gz` 解压对应月份目录回 `uploads/report/`。
