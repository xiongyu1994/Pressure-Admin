-- =============================================================
-- 角色按站点隔离迁移
-- 之前 sys_role 全平台共用一份：站点2管理员修改「检验人员」等角色权限，
-- 会同步影响武汉翼华（且会清空全站该角色账号的登录态）。
-- 本迁移：sys_role 增加 site_id，为每个站点复制一套同名角色，
-- 并把存量账号的 role_id 重绑到本站点的同名角色上。
-- =============================================================

-- 1) 增加站点字段
ALTER TABLE `sys_role`
  ADD COLUMN `site_id` INT NOT NULL DEFAULT 0 COMMENT '所属站点id' AFTER `built_in`;

-- 2) 存量角色归入最早的站点（武汉翼华）
UPDATE `sys_role` r
JOIN (SELECT MIN(id) AS sid FROM `site` WHERE is_del = 0) t
SET r.site_id = t.sid
WHERE r.site_id = 0 AND r.is_del = 0;

-- 3) 为其余每个启用中的站点复制一套同名角色（幂等：已存在同名角色则跳过）
INSERT INTO `sys_role` (`name`, `label`, `remark`, `permissions`, `built_in`, `site_id`)
SELECT r.name, r.label, r.remark, r.permissions, r.built_in, s.id
FROM `sys_role` r
JOIN `site` s ON s.is_del = 0 AND s.id <> r.site_id
WHERE r.is_del = 0 AND r.site_id > 0
  AND NOT EXISTS (
    SELECT 1 FROM `sys_role` x
    WHERE x.label = r.label AND x.site_id = s.id AND x.is_del = 0
  );

-- 4) 存量账号重绑角色：按「角色名称 + 账号所属站点」匹配
UPDATE `sys_user` u
JOIN `sys_role` o ON o.id = u.role_id AND o.is_del = 0
JOIN `sys_role` n ON n.label = o.label AND n.site_id = u.site_id AND n.is_del = 0
SET u.role_id = n.id
WHERE u.site_id > 0 AND u.role_id > 0;

-- 5) 超级管理员（无站点归属）不绑定角色，走自身 permissions（均为 *）
UPDATE `sys_user` SET `role_id` = 0 WHERE `site_id` = 0 AND `role_id` > 0;
