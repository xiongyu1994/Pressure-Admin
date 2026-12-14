<?php
/** 系统账号管理（权限由 index.php 路由表统一校验：system:user / system:user:*） */

function api_sysuser_list()
{
    [$page, $limit, $offset] = page_params();

    // 站点隔离：非超管只能看到本站点的账号（超管不过滤）
    $where = 'is_del = 0' . site_scope('');
    $params = [];
    foreach (['name' => 'name', 'account' => 'account', 'phone' => 'phone', 'unitName' => 'unit_name'] as $key => $col) {
        $v = trim((string) param($key, ''));
        if ($v !== '') {
            $where .= " AND $col LIKE ?";
            $params[] = "%$v%";
        }
    }
    $status = param('status', null);
    if ($status !== null && $status !== '') {
        $where .= ' AND status = ?';
        $params[] = (int) $status;
    }

    // 服务端排序（表格 remote 模式）：仅白名单字段，默认按 id 升序
    $sortMap = ['id' => 'id', 'lastTime' => 'last_time'];
    $sortField = (string) param('sortField', '');
    $sortOrder = strtolower((string) param('sortOrder', '')) === 'desc' ? 'DESC' : 'ASC';
    $orderBy = isset($sortMap[$sortField]) ? ($sortMap[$sortField] . ' ' . $sortOrder) : 'id ASC';

    $total = q_scalar("SELECT COUNT(*) FROM sys_user WHERE $where", $params);
    $rows = q_all(
        "SELECT id, account, name, phone, unit_name, site, site_id, identity, sign, status, last_time, last_ip, create_time
         FROM sys_user WHERE $where ORDER BY $orderBy LIMIT $limit OFFSET $offset",
        $params
    );

    // 站点名称以 site 表为准（历史数据的 site 文本可能已改名，仅作兜底展示）
    $siteNames = [];
    foreach (q_all('SELECT id, name FROM site WHERE is_del = 0') as $sr) {
        $siteNames[(int) $sr['id']] = $sr['name'];
    }

    $list = array_map(function ($r) use ($siteNames) {
        $sid = isset($r['site_id']) ? (int) $r['site_id'] : 0;
        return [
            'id'        => (int) $r['id'],
            'account'   => $r['account'],
            'name'      => $r['name'],
            'phone'     => $r['phone'],
            'unitName'  => $r['unit_name'],
            'site'      => $sid > 0 && isset($siteNames[$sid])
                ? $siteNames[$sid]
                : (trim((string) ($r['identity'] ?? '')) === '超级管理员'
                    ? '全部站点'
                    : (isset($r['site']) ? (string) $r['site'] : '')),
            'siteId'    => $sid,
            'identity'  => $r['identity'],
            'sign'      => $r['sign'] ? true : false,
            'signImg'   => (string) $r['sign'],
            'status'    => (int) $r['status'] === 1,
            'lastTime'  => $r['last_time'],
            'lastIp'    => $r['last_ip'],
            'createTime'=> $r['create_time'],
        ];
    }, $rows);

    ok(page_data($list, $total, $page, $limit));
}

/** 站点名称（可逗号分隔）→ 站点 id；找不到返回 0（兼容旧版前端只传名称） */
function site_id_by_names($site)
{
    $names = array_values(array_filter(array_map('trim', explode(',', (string) $site))));
    if (!$names) return 0;
    $ph = implode(',', array_fill(0, count($names), '?'));
    return (int) q_scalar("SELECT id FROM site WHERE is_del = 0 AND name IN ($ph) ORDER BY id LIMIT 1", $names);
}

function api_sysuser_add()
{
    $account = trim((string) param('account', ''));
    $password = (string) param('password', '');
    $name = trim((string) param('name', ''));
    if (!$account || !$password || !$name) err('账号、密码、姓名为必填');

    if (q_scalar('SELECT COUNT(*) FROM sys_user WHERE account = ? AND is_del = 0', [$account])) {
        err('账号已存在');
    }

    $identity = (string) param('identity', '检验人员');
    if ($identity === '超级管理员' && !can_manage_super_admin()) {
        err('只有超级管理员可以创建超级管理员账号', 403);
    }

    // 超级管理员不绑定站点，全站点数据可见
    $siteId = $identity === '超级管理员' ? 0 : (int) param('siteId', 0);
    if (!$siteId && $identity !== '超级管理员') $siteId = site_id_by_names((string) param('site', ''));
    if (user_site_ids() && $identity !== '超级管理员') $siteId = current_site_id();   // 站点管理员只能在本站点下建账号
    $siteName = $siteId > 0 ? (string) q_scalar('SELECT name FROM site WHERE id = ? AND is_del = 0', [$siteId]) : '';

    $id = q_insert('sys_user', [
        'account'    => $account,
        'password'   => md5($password),
        'name'       => $name,
        'phone'      => (string) param('phone', ''),
        'unit_name'  => (string) param('unitName', ''),
        'site'       => $siteName,
        'site_id'    => $siteId,
        'identity'   => $identity,
        'permissions'=> identity_default_perms($identity),
        'sign'       => (string) param('sign', ''),
        'status'     => (int) param('status', 1) === 0 ? 0 : 1,
    ]);
    ok(['id' => $id]);
}

/** 身份 → 默认权限集合（新建账号按身份授予，可在权限设置中再调整） */
function identity_default_perms($identity)
{
    $map = [
        '超级管理员' => '*',
        '管理员'   => '*',
        '录入人员' => 'dashboard,commission,commission:add,commission:add:submit,commission:add:valve,commission:list,commission:list:view,commission:list:add,commission:list:edit,commission:list:sign,commission:list:precheck',
        '检验人员' => 'dashboard,workorder,workorder:wait,workorder:wait:submit,workorder:inspection,workorder:inspection:result,workorder:all',
        '审核员'   => 'dashboard,commission,commission:list,commission:list:view,commission:list:approve,commission:list:reject,workorder,workorder:all',
        '打印人员' => 'dashboard,workorder,workorder:print,workorder:print:print,workorder:print:export,workorder:all,workorder:all:print,workorder:all:export',
        '录入审核' => 'dashboard,commission,commission:add,commission:add:submit,commission:add:valve,commission:list,commission:list:view,commission:list:add,commission:list:edit,commission:list:approve,commission:list:reject,workorder,workorder:wait,workorder:inspection',
    ];
    return isset($map[$identity]) ? $map[$identity] : 'dashboard';
}

function api_sysuser_update()
{
    $id = (int) param('id', 0);
    if (!$id) err('缺少参数 id');
    $existing = q_one('SELECT site_id, identity FROM sys_user WHERE id = ?', [$id]) ?: [];
    assert_site_owner($existing, '账号不存在或无权操作');

    $identity = param('identity') !== null
        ? (string) param('identity')
        : (string) ($existing['identity'] ?? '检验人员');
    if ($identity === '超级管理员' && !can_manage_super_admin()) {
        err('只有超级管理员可以创建或修改超级管理员账号', 403);
    }

    $data = [];
    foreach (['name', 'phone', 'unit_name', 'site', 'identity', 'permissions', 'sign', 'status'] as $snake) {
        $camel = lcfirst(str_replace('_', '', ucwords($snake, '_')));
        $v = param($camel, param($snake));
        if ($v !== null) $data[$snake] = $v;
    }
    // 站点归属：传 siteId 时同步写入 site 列（名称展示用）
    if (param('siteId') !== null || param('site') !== null || $identity === '超级管理员') {
        $siteId = $identity === '超级管理员' ? 0 : (int) param('siteId', 0);
        if (!$siteId && $identity !== '超级管理员') $siteId = site_id_by_names((string) param('site', ''));
        if (user_site_ids() && $identity !== '超级管理员') $siteId = current_site_id();  // 站点管理员不能把账号挪到别的站点
        $data['site_id'] = $siteId;
        $data['site'] = $siteId > 0
            ? (string) q_scalar('SELECT name FROM site WHERE id = ? AND is_del = 0', [$siteId])
            : '';
    }
    // 可选改密
    $password = (string) param('password', '');
    if ($password !== '') $data['password'] = md5($password);
    // 签名图片（base64 dataurl 存路径或直接存字符串，演示存字符串）
    if ($data) {
        q_update('sys_user', $data, 'id = ?', [$id]);
    }
    ok(null);
}

function api_sysuser_delete()
{
    $id = (int) param('id', 0);
    if (!$id) err('缺少参数 id');
    if ((int) $id === 1) err('内置管理员不可删除');
    assert_site_owner(q_one('SELECT site_id FROM sys_user WHERE id = ?', [$id]) ?: [], '账号不存在或无权操作');
    q_update('sys_user', ['is_del' => 1, 'login_token' => '', 'token_expire' => 0], 'id = ?', [$id]);
    ok(null);
}

/** 启用 / 停用 */
function api_sysuser_status()
{
    $id = (int) param('id', 0);
    $status = (int) param('status', 1);
    if (!$id) err('缺少参数 id');
    if ((int) $id === 1) err('内置管理员不可停用');
    assert_site_owner(q_one('SELECT site_id FROM sys_user WHERE id = ?', [$id]) ?: [], '账号不存在或无权操作');
    q_update('sys_user', [
        'status' => $status ? 1 : 0,
        'login_token' => '',
        'token_expire' => 0,
    ], 'id = ?', [$id]);
    ok(null);
}

/** 获取账号手机签名二维码地址 GET /sysuser/sign_qrcode?id=xx（与委托单签名同一 sign.php 页面） */
function api_sysuser_sign_qrcode()
{
    $id = (int) param('id', 0);
    if (!$id) err('缺少参数 id');
    assert_site_owner(q_one('SELECT site_id FROM sys_user WHERE id = ?', [$id]) ?: [], '账号不存在或无权操作');
    $row = q_one('SELECT id, account, name, unit_name, sign, sign_token, sign_time FROM sys_user WHERE id = ? AND is_del = 0', [$id]);
    if (!$row) err('账号不存在');

    // 每次获取二维码都刷新令牌并置为「待签」：只有本次扫码后提交的签名才算完成
    $token = bin2hex(random_bytes(16));
    q_update('sys_user', [
        'sign_token'      => $token,
        'sign_token_time' => date('Y-m-d H:i:s'),
        'sign_pending'    => 1,
    ], 'id = ?', [$id]);

    // SIGN_BASE_URL 已含 /inspection-api 路径，不能再拼 dir；自动拼接时才补脚本目录
    if (defined('SIGN_BASE_URL') && SIGN_BASE_URL) {
        $base = rtrim(SIGN_BASE_URL, '/');
    } else {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host = $scheme . '://' . $_SERVER['HTTP_HOST'];
        $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/');
        $base = $host . $dir;
    }
    $url = $base . '/sign.php?t=' . $token;

    ok([
        'url'      => $url,
        'token'    => $token,
        'name'     => $row['name'],
        'signed'   => !empty($row['sign']),
        'signTime' => (string) $row['sign_time'],
    ]);
}

/** 查询账号签名状态（PC 端轮询用） GET /sysuser/sign_status?id=xx */
function api_sysuser_sign_status()
{
    $id = (int) param('id', 0);
    if (!$id) err('缺少参数 id');
    assert_site_owner(q_one('SELECT site_id FROM sys_user WHERE id = ?', [$id]) ?: [], '账号不存在或无权操作');
    $row = q_one('SELECT sign, sign_time, sign_pending FROM sys_user WHERE id = ? AND is_del = 0', [$id]);
    if (!$row) err('账号不存在');
    // 已有历史签名但本次扫码还在等签（sign_pending=1）时不算完成，避免重新签名被立即判成功
    $signed = !empty($row['sign']) && (int) $row['sign_pending'] === 0;
    ok([
        'signed'   => $signed,
        'signTime' => (string) $row['sign_time'],
        'signImg'  => (string) $row['sign'],
    ]);
}
