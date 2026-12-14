-- ============================================================
-- 流水号按站点独立递增迁移
-- 背景：多站点隔离后，各站点应使用各自独立的流水号（从 01 起各自递增），
--       同一编号允许出现在不同站点，因此委托单号/开抽流水号的全局唯一约束
--       必须改为「站点 + 编号」复合唯一。
-- 校验编号 workorder.order_code 本身只是普通索引（idx_order_code），无需改动。
-- 执行一次即可；重复执行会因索引不存在报错（可忽略）。
-- ============================================================

-- 1) 委托单号：全局唯一 → 站点内唯一
ALTER TABLE `commission` DROP INDEX `uk_code`;
ALTER TABLE `commission` ADD UNIQUE KEY `uk_code` (`site_id`, `code`);

-- 2) 开抽流水号：全局唯一 → 站点内唯一
ALTER TABLE `commission` DROP INDEX `uk_serial_no`;
ALTER TABLE `commission` ADD UNIQUE KEY `uk_serial_no` (`site_id`, `serial_no`);
