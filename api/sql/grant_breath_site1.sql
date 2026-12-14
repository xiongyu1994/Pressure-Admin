-- 授予各站点全部人员访问呼吸阀报告 Demo 页面的 breath 权限
-- 权限模型：user_permissions() 优先用账号绑定角色的权限，否则用账号自身 permissions。
-- 因此角色和账号两边都追加，保证无论是否绑角色、角色权限是否被改都可见。
-- 注意：数据隔离由后端 site_scope / 令牌按站点校验保证，给 breath 菜单权限不破坏隔离。
-- 幂等：仅当权限串中不含独立 breath 标识时追加；'*' 账号无需追加。

-- 1) 所有业务站点（site_id>0）的角色
UPDATE sys_role
SET permissions = CASE
    WHEN permissions = '*' THEN permissions
    WHEN permissions = '' THEN 'breath'
    WHEN CONCAT(',', permissions, ',') LIKE '%,breath,%' THEN permissions
    ELSE CONCAT(permissions, ',breath')
  END
WHERE site_id > 0 AND is_del = 0;

-- 2) 所有业务站点账号自身权限（含 role_id=0 的管理员）
UPDATE sys_user
SET permissions = CASE
    WHEN permissions = '*' THEN permissions
    WHEN permissions = '' THEN 'breath'
    WHEN CONCAT(',', permissions, ',') LIKE '%,breath,%' THEN permissions
    ELSE CONCAT(permissions, ',breath')
  END
WHERE site_id > 0 AND is_del = 0;

-- 3) 清除这些账号登录态，强制重新登录以加载新权限
UPDATE sys_user SET login_token = '', token_expire = 0 WHERE site_id > 0 AND is_del = 0;
