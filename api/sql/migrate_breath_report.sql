-- 呼吸阀调校报告 Demo 提交记录表
-- 用于后台 demo 表单提交：保存 23 个 breath_ 字段（JSON）与生成的 docx 路径
-- 按 site_id 做站点隔离；后台列表按 site_scope 过滤
CREATE TABLE IF NOT EXISTS `breath_report` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `site_id` INT NOT NULL DEFAULT 0 COMMENT '所属站点',
  `report_no` VARCHAR(100) NOT NULL DEFAULT '' COMMENT '报告编号 breath_report_no',
  `cust_name` VARCHAR(255) NOT NULL DEFAULT '' COMMENT '使用单位 breath_cust_name',
  `data` TEXT COMMENT '全部字段 JSON（键名 breath_xxx）',
  `docx_path` VARCHAR(500) NOT NULL DEFAULT '' COMMENT '生成的报告 docx 相对路径',
  `create_by` VARCHAR(50) NOT NULL DEFAULT '' COMMENT '提交人账号',
  `create_time` DATETIME DEFAULT CURRENT_TIMESTAMP,
  `is_del` TINYINT NOT NULL DEFAULT 0,
  KEY `idx_site` (`site_id`),
  KEY `idx_report_no` (`report_no`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='呼吸阀调校报告提交记录（Demo）';
