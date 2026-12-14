<?php
/**
 * 多站点数据隔离
 *
 * 规则：
 *  - 仅「超级管理员」身份不限制站点，可查看/修改所有站点数据；
 *  - 其余账号（含持有 * 权限的系统管理员）一律按 sys_user.site_id 限定，
 *    只能看/改本站点业务数据（站点管理、工单、委托单、账号等全部隔离）；
 *  - 账号未分配站点时不返回任何业务数据（宁可看不到，也不越权看到全部）。
 *
 * 业务表归属字段统一为 site_id：commission / workorder / safety_valve / unit。
 * commission_valve、workorder_result 不单独存站点，通过父表关联即可。
 */

/** 是否为「超级管理员」身份（不受站点隔离限制） */
function is_super_admin_user($user)
{
    if (!$user) return false;
    if (trim((string) ($user['identity'] ?? '')) === '超级管理员') return true;
    // 兼容通过角色绑定 super_admin 的账号（即使角色权限后来被改动）
    $roleId = (int) ($user['role_id'] ?? 0);
    if ($roleId > 0) {
        $roleName = q_scalar('SELECT name FROM sys_role WHERE id = ? AND is_del = 0', [$roleId]);
        if ($roleName === 'super_admin') return true;
    }
    return false;
}

/** 平台级管理员：超级管理员身份，或账号/角色本身持有 * 权限（不受站点隔离限制） */
function is_platform_admin_user($user)
{
    if (!$user) return false;
    if (is_super_admin_user($user)) return true;
    if (trim((string) ($user['permissions'] ?? '')) === '*') return true;
    return in_array('*', user_permissions($user), true);
}

/** 是否有权创建/修改「超级管理员」账号：仅超级管理员本人 */
function can_manage_super_admin($user = null)
{
    if ($user === null) $user = current_user(false);
    if (!$user) return false;
    return is_super_admin_user($user);
}

/**
 * 当前登录用户可访问的站点 id 列表
 * @return int[] 空数组 = 不限制（超管）；[-1] = 无站点，什么都看不到
 */
function user_site_ids($user = null)
{
    static $cache = [];
    if ($user === null) {
        $user = current_user(false);
    }
    if (!$user) return [];                       // 未登录的公开接口不做限制

    $uid = (int) ($user['id'] ?? 0);
    if (isset($cache[$uid])) return $cache[$uid];

    // 仅「超级管理员」身份不受站点隔离；系统管理员（含持有 * 权限）同样按自身站点限定
    if (is_super_admin_user($user)) return $cache[$uid] = [];

    // 明确分配了站点 → 只能看本站点
    $sid = (int) ($user['site_id'] ?? 0);
    if ($sid > 0) {
        return $cache[$uid] = [$sid];
    }

    // 兼容历史数据：site 列存的是站点名称（可能逗号分隔多个），按名称回查 id
    $ids = [];
    if (!empty($user['site'])) {
        $names = array_values(array_filter(array_map('trim', explode(',', (string) $user['site']))));
        if ($names) {
            $ph = implode(',', array_fill(0, count($names), '?'));
            foreach (q_all("SELECT id FROM site WHERE is_del = 0 AND name IN ($ph)", $names) as $r) {
                $ids[] = (int) $r['id'];
            }
        }
    }
    if ($ids) return $cache[$uid] = $ids;

    // 未分配站点：仅超级管理员可看全部；其余账号一律返回 [-1]，看不到任何业务数据
    // （宁可看不到，也不越权看到全部）。系统管理员未分配站点时同样无数据，需先补站点归属。
    return $cache[$uid] = [-1];
}

/**
 * 当前账号所属站点名称（前端展示用）
 * 超管未归属具体站点时返回空字符串，由前端显示「全部站点」。
 */
function current_site_name($user = null)
{
    if ($user === null) $user = current_user(false);
    if (!$user) return '';

    $sid = (int) ($user['site_id'] ?? 0);
    if ($sid > 0) {
        $name = q_scalar('SELECT name FROM site WHERE id = ? AND is_del = 0', [$sid]);
        if ($name) return (string) $name;
    }

    // 兼容历史数据：site 列直接存站点名称
    $legacy = trim((string) ($user['site'] ?? ''));
    if ($legacy !== '') {
        $names = array_values(array_filter(array_map('trim', explode(',', $legacy))));
        if ($names) {
            $ph = implode(',', array_fill(0, count($names), '?'));
            $row = q_one("SELECT name FROM site WHERE is_del = 0 AND name IN ($ph) ORDER BY id LIMIT 1", $names);
            if ($row) return (string) $row['name'];
            return $names[0];
        }
    }
    return '';
}

/** 站点过滤 SQL 片段：'' 表示不限制；否则 " AND {别名.}site_id IN (1,2)" */
function site_scope($alias = '')
{
    $ids = user_site_ids();
    if (!$ids) return '';
    $col = $alias === '' ? 'site_id' : rtrim($alias, '.') . '.site_id';
    return ' AND ' . $col . ' IN (' . implode(',', array_map('intval', $ids)) . ')';
}

/** 按任意列做站点过滤（如站点表自身的 site.id） */
function site_scope_on($col)
{
    $ids = user_site_ids();
    if (!$ids) return '';
    return ' AND ' . $col . ' IN (' . implode(',', array_map('intval', $ids)) . ')';
}

/** 新增数据时应写入的站点 id：
 *  1) 账号已归属站点 → 用该站点；
 *  2) 未归属站点的平台管理员 → 优先取请求里的 siteId；
 *  3) 仍未确定 → 取最早启用的站点（避免产生 site_id=0 的孤立数据，谁都看不到）。 */
function current_site_id()
{
    foreach (user_site_ids() as $id) {
        if ($id > 0) return (int) $id;
    }
    $p = (int) param('siteId', 0);
    if ($p > 0) return $p;
    return (int) q_scalar('SELECT id FROM site WHERE is_del = 0 AND status = 1 ORDER BY id LIMIT 1');
}

/** 校验一条记录属于当前用户站点，否则 403 */
function assert_site_owner($row, $msg = '数据不存在或无权访问')
{
    $ids = user_site_ids();
    if (!$ids) return;
    if (!in_array((int) ($row['site_id'] ?? 0), $ids, true)) {
        err($msg, 403);
    }
}

/* ---------------- C 端（校验设备操作员） ---------------- */

/** C 端账号归属站点 id；0 = 未分配 */
function cuser_site_id($cuser)
{
    return (int) ($cuser['site_id'] ?? 0);
}

/** C 端强制要求已分配站点，未分配直接拒绝 */
function c_require_site($cuser)
{
    $sid = cuser_site_id($cuser);
    if ($sid <= 0) {
        err('该账号未分配站点，请联系管理员');
    }
    return $sid;
}
