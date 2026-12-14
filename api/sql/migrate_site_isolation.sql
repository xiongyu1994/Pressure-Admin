-- ============================================================
-- 多站点数据隔离迁移
-- 目标：业务数据按站点归属，账号登录只能看到本站点数据
-- 说明：
--   * 业务表新增 site_id（0 = 未归属，迁移后不应存在）
--   * sys_user.site_id：0 且权限为 * 视为超级管理员（可看全部）
--   * c_user.site_id：C 端操作员归属站点
--   * 存量数据统一归属到最早创建的站点（一般是武汉翼华）
-- 执行一次即可，重复执行会因列已存在报错（可忽略 1060 错误码）
-- ============================================================

ALTER TABLE `sys_user`     ADD COLUMN `site_id` INT NOT NULL DEFAULT 0 COMMENT '所属站点id，0=不限制(超管)' AFTER `site`;
ALTER TABLE `c_user`       ADD COLUMN `site_id` INT NOT NULL DEFAULT 0 COMMENT '归属站点id' AFTER `name`;
ALTER TABLE `commission`   ADD COLUMN `site_id` INT NOT NULL DEFAULT 0 COMMENT '归属站点id' AFTER `code`;
ALTER TABLE `workorder`    ADD COLUMN `site_id` INT NOT NULL DEFAULT 0 COMMENT '归属站点id' AFTER `commission_id`;
ALTER TABLE `safety_valve` ADD COLUMN `site_id` INT NOT NULL DEFAULT 0 COMMENT '归属站点id' AFTER `id`;
ALTER TABLE `unit`         ADD COLUMN `site_id` INT NOT NULL DEFAULT 0 COMMENT '归属站点id' AFTER `id`;

ALTER TABLE `sys_user`     ADD KEY `idx_site` (`site_id`);
ALTER TABLE `c_user`       ADD KEY `idx_site` (`site_id`);
ALTER TABLE `commission`   ADD KEY `idx_site` (`site_id`);
ALTER TABLE `workorder`    ADD KEY `idx_site` (`site_id`);
ALTER TABLE `safety_valve` ADD KEY `idx_site` (`site_id`);
ALTER TABLE `unit`         ADD KEY `idx_site` (`site_id`);

-- 存量数据归属到最早创建的站点（当前只有武汉翼华时即站点1）
UPDATE `commission`   SET `site_id` = (SELECT MIN(id) FROM `site` WHERE is_del = 0) WHERE `site_id` = 0;
UPDATE `workorder`    SET `site_id` = (SELECT MIN(id) FROM `site` WHERE is_del = 0) WHERE `site_id` = 0;
UPDATE `safety_valve` SET `site_id` = (SELECT MIN(id) FROM `site` WHERE is_del = 0) WHERE `site_id` = 0;
UPDATE `unit`         SET `site_id` = (SELECT MIN(id) FROM `site` WHERE is_del = 0) WHERE `site_id` = 0;
UPDATE `c_user`       SET `site_id` = (SELECT MIN(id) FROM `site` WHERE is_del = 0) WHERE `site_id` = 0;

-- 普通账号归属站点：先按 site 列的名称精确匹配站点表，
-- 再兜底归属到最早创建的站点（历史数据里站点名称可能已改名，如「武汉翼华技术有限公司」）。
-- 超级管理员（permissions='*'）保持 0 = 可见全部。
UPDATE `sys_user` u JOIN `site` s ON s.`name` = u.`site` AND s.`is_del` = 0
   SET u.`site_id` = s.`id`
 WHERE u.`site_id` = 0 AND u.`site` <> '' AND u.`permissions` <> '*';

UPDATE `sys_user` SET `site_id` = (SELECT MIN(id) FROM `site` WHERE is_del = 0)
 WHERE `site_id` = 0 AND `site` <> '' AND `permissions` <> '*';
