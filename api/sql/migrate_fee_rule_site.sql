-- 收费标准按站点隔离
-- 背景：fee_rule 原为全局共用一套；现改为每个站点独立维护，
--       非超管只看/改本站点，超级管理员看全部。
-- 执行：在目标库执行一次即可（可重复，已做存在性判断由 DDL 报错体现）。

ALTER TABLE `fee_rule` ADD COLUMN `site_id` INT NOT NULL DEFAULT 1 COMMENT '所属站点id' AFTER `id`;
ALTER TABLE `fee_rule` ADD KEY `idx_site` (`site_id`);

-- 存量规则默认归站点1（武汉翼华）。若某站有专属标准，迁移后由超管在界面调整归属。
UPDATE `fee_rule` SET `site_id` = 1 WHERE `site_id` IS NULL OR `site_id` = 0;
