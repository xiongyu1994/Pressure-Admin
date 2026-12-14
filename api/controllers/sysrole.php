<?php
/** 角色权限设置（权限由 index.php 路由表统一校验：system:role / system:role:*）
 *
 *  角色按站点隔离：每个站点各自一套角色（sys_role.site_id），
 *  站点管理员只能查看/修改本站点角色，改权限不影响其它站点。
 */

function role_row($r)
{
    return [
        'id'          => (int) $r['id'],
        'siteId'      => (int) ($r['site_id'] ?? 0),
        'siteName'    => isset($r['site_name']) ? (string) $r['site_name'] : '',
        'name'        => $r['name'],
        'label'       => $r['label'],
        'remark'      => $r['remark'],
        'permissions' => $r['permissions'] === '*'
            ? ['*']
            : array_values(array_filter(array_map('trim', explode(',', $r['permissions'] ?: '')))),
        'builtIn'     => (int) $r['built_in'] === 1,
        'userCount'   => (int) q_scalar('SELECT COUNT(*) FROM sys_user WHERE role_id = ? AND is_del = 0', [$r['id']]),
    ];
}

/** GET /system/role/list {siteId?} */
function api_sysrole_list()
{
    // 站点隔离：非超管只看本站点角色；超管可按站点筛选
    $where = ['r.is_del = 0' . site_scope_on('r.site_id')];
    $args = [];
    $siteId = (int) param('siteId', 0);
    if ($siteId) {
        $where[] = 'r.site_id = ?';
        $args[] = $siteId;
    }
    // 内置角色按固定顺序展示：管理员、录入人员、检验人员、审核员、打印人员、录入审核
    $order = "FIELD(r.label,'管理员','录入人员','检验人员','审核员','打印人员','录入审核')";
    $rows = q_all(
        'SELECT r.*, s.name AS site_name FROM sys_role r LEFT JOIN site s ON s.id = r.site_id AND s.is_del = 0'
        . ' WHERE ' . implode(' AND ', $where)
        . ' ORDER BY r.site_id, r.built_in DESC, IF(' . $order . ' = 0, 99, ' . $order . '), r.id',
        $args
    );
    ok(array_map('role_row', $rows));
}

/** POST /system/role/add {siteId, label, name, remark} */
function api_sysrole_add()
{
    $label = trim((string) param('label', ''));
    $name = trim((string) param('name', ''));
    if ($label === '' || $name === '') err('角色名称和角色标识为必填');

    // 站点归属：非超管只能在本站点下建角色；超管须指定站点
    $siteId = (int) param('siteId', 0);
    if (user_site_ids()) $siteId = current_site_id();
    if (!$siteId) err('请选择站点');

    // super_admin 角色名会被识别为超级管理员身份，仅超管可使用
    if ($name === 'super_admin' && !can_manage_super_admin()) err('该角色标识为系统保留，禁止使用', 403);

    if (q_scalar('SELECT COUNT(*) FROM sys_role WHERE name = ? AND site_id = ? AND is_del = 0', [$name, $siteId])) {
        err('角色标识已存在');
    }
    $id = q_insert('sys_role', [
        'name'        => $name,
        'label'       => $label,
        'remark'      => (string) param('remark', ''),
        'permissions' => 'dashboard',
        'built_in'    => 0,
        'site_id'     => $siteId,
    ]);
    ok(['id' => $id]);
}

/** POST /system/role/update {id, label?, name?, remark?} */
function api_sysrole_update()
{
    $id = (int) param('id', 0);
    if (!$id) err('缺少参数 id');
    $row = q_one('SELECT * FROM sys_role WHERE id = ? AND is_del = 0', [$id]);
    if (!$row) err('角色不存在');
    assert_site_owner($row, '角色不存在或无权操作');

    $data = [];
    foreach (['label', 'name', 'remark'] as $key) {
        $v = param($key);
        if ($v !== null && trim((string) $v) !== '') $data[$key] = trim((string) $v);
    }
    if (isset($data['name'])) {
        if ($data['name'] === 'super_admin' && !can_manage_super_admin()) err('该角色标识为系统保留，禁止使用', 403);
        if ($data['name'] !== $row['name']) {
            if (q_scalar('SELECT COUNT(*) FROM sys_role WHERE name = ? AND site_id = ? AND id <> ? AND is_del = 0', [$data['name'], $row['site_id'], $id])) {
                err('角色标识已存在');
            }
        }
    }
    if ($data) q_update('sys_role', $data, 'id = ?', [$id]);
    ok(null);
}

/** POST /system/role/permissions {id, permissions: [..] } 保存勾选的权限标识 */
function api_sysrole_permissions()
{
    $id = (int) param('id', 0);
    if (!$id) err('缺少参数 id');
    $row = q_one('SELECT * FROM sys_role WHERE id = ? AND is_del = 0', [$id]);
    if (!$row) err('角色不存在');
    assert_site_owner($row, '角色不存在或无权操作');

    $perms = param('permissions', null);
    if (!is_array($perms)) err('权限参数格式错误');
    $perms = array_values(array_unique(array_filter(array_map('trim', $perms))));

    // 按前端勾选结果保存（内置角色也允许取消勾选部分按钮权限，不再强制 '*'）
    $value = implode(',', $perms);
    q_update('sys_role', ['permissions' => $value], 'id = ?', [$id]);

    // 权限变更后使该角色其它关联账号的登录态失效，重新登录生效；
    // 排除当前操作人自己，否则保存成功的同时会把自己的 token 清空，后续请求全部 401
    // （角色已按站点隔离，这里只影响本站点该角色的账号）
    $me = current_user(false);
    $meId = $me ? (int) $me['id'] : 0;
    q_update('sys_user', ['login_token' => '', 'token_expire' => 0], 'role_id = ? AND id <> ?', [$id, $meId]);
    ok(null);
}

/** POST /system/role/delete {id} */
function api_sysrole_delete()
{
    $id = (int) param('id', 0);
    if (!$id) err('缺少参数 id');
    $row = q_one('SELECT * FROM sys_role WHERE id = ? AND is_del = 0', [$id]);
    if (!$row) err('角色不存在');
    assert_site_owner($row, '角色不存在或无权操作');
    if ((int) $row['built_in'] === 1) err('内置角色不可删除');

    q_update('sys_role', ['is_del' => 1], 'id = ?', [$id]);
    // 关联账号回退为使用自身 permissions
    q_update('sys_user', ['role_id' => 0], 'role_id = ?', [$id]);
    ok(null);
}

/** 为站点初始化一套与系统身份对应的内置角色（新建站点时调用） */
function site_seed_builtin_roles($siteId)
{
    $siteId = (int) $siteId;
    if ($siteId <= 0) return;
    if (q_scalar('SELECT COUNT(*) FROM sys_role WHERE site_id = ? AND is_del = 0', [$siteId])) return; // 已初始化过
    $roles = [
        ['admin', '管理员', '拥有系统全部权限', '*', 1],
        ['input', '录入人员', '送检信息录入与签名相关权限',
         'dashboard,commission,commission:add,commission:add:submit,commission:add:valve,commission:list,commission:list:view,commission:list:add,commission:list:edit,commission:list:sign,commission:list:precheck', 0],
        ['inspector', '检验人员', '业务操作权限（可检验/打印，无审核、删除与系统写权限）',
         'dashboard,commission,commission:add,commission:add:submit,commission:add:valve,commission:list,commission:list:view,commission:list:print,commission:list:pending,workorder,workorder:view,workorder:reject,workorder:reject:resubmit,workorder:wait,workorder:wait:submit,workorder:inspection,workorder:inspection:result,workorder:audit,workorder:audit:pass,workorder:audit:reject,workorder:approval,workorder:approval:pass,workorder:approval:reject,workorder:print,workorder:print:print,workorder:print:export,workorder:all,workorder:all:print,workorder:all:export,system,system:user', 0],
        ['auditor', '审核员', '委托单审核相关权限',
         'dashboard,commission,commission:list,commission:list:view,commission:list:approve,commission:list:reject,workorder,workorder:all', 0],
        ['printer', '打印人员', '标签与报告打印相关权限',
         'dashboard,workorder,workorder:print,workorder:print:print,workorder:print:export,workorder:all,workorder:all:print,workorder:all:export', 0],
        ['input_audit', '录入审核', '录入与审核权限合集',
         'dashboard,commission,commission:add,commission:add:submit,commission:add:valve,commission:list,commission:list:view,commission:list:add,commission:list:edit,commission:list:approve,commission:list:reject,workorder,workorder:wait,workorder:inspection', 0],
    ];
    foreach ($roles as [$name, $label, $remark, $perms, $builtIn]) {
        q_insert('sys_role', [
            'name'        => $name,
            'label'       => $label,
            'remark'      => $remark,
            'permissions' => $perms,
            'built_in'    => $builtIn,
            'site_id'     => $siteId,
        ]);
    }
}
