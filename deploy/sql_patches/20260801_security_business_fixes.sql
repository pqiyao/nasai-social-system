-- Security and business consistency fixes for existing installations.
ALTER TABLE `py_user`
  MODIFY COLUMN `is_vip` enum('one','two','three') NOT NULL DEFAULT 'three' COMMENT '会员类型:one=会员,two=永久会员,three=非会员';

DROP PROCEDURE IF EXISTS `security_add_column`;
DROP PROCEDURE IF EXISTS `security_add_index`;
DELIMITER $$
CREATE PROCEDURE `security_add_column`(
  IN p_table varchar(64),
  IN p_column varchar(64),
  IN p_ddl text
)
BEGIN
  IF NOT EXISTS (
    SELECT 1 FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = p_table AND column_name = p_column
  ) THEN
    SET @security_ddl = p_ddl;
    PREPARE security_stmt FROM @security_ddl;
    EXECUTE security_stmt;
    DEALLOCATE PREPARE security_stmt;
  END IF;
END$$
CREATE PROCEDURE `security_add_index`(
  IN p_table varchar(64),
  IN p_index varchar(64),
  IN p_ddl text
)
BEGIN
  IF NOT EXISTS (
    SELECT 1 FROM information_schema.statistics
    WHERE table_schema = DATABASE() AND table_name = p_table AND index_name = p_index
  ) THEN
    SET @security_ddl = p_ddl;
    PREPARE security_stmt FROM @security_ddl;
    EXECUTE security_stmt;
    DEALLOCATE PREPARE security_stmt;
  END IF;
END$$
DELIMITER ;

CALL `security_add_column`('py_withdraw', 'asset_source', 'ALTER TABLE `py_withdraw` ADD COLUMN `asset_source` enum(''money'',''from_score'') NOT NULL DEFAULT ''money'' COMMENT ''冻结资产来源'' AFTER `type_name`');

CREATE TABLE IF NOT EXISTS `py_dynamic_cmt` (
  `id` int UNSIGNED NOT NULL AUTO_INCREMENT,
  `comments_id` int UNSIGNED NOT NULL,
  `dynamic_id` int UNSIGNED NOT NULL,
  `user_id` int UNSIGNED NOT NULL,
  `to_user` int UNSIGNED NOT NULL DEFAULT 0,
  `comments` varchar(300) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `createtime` int UNSIGNED NOT NULL,
  PRIMARY KEY (`id`),
  KEY `comments_id` (`comments_id`),
  KEY `dynamic_id` (`dynamic_id`),
  KEY `user_id` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='动态评论回复';

CREATE TABLE IF NOT EXISTS `py_payment_asset_ledger` (
  `id` bigint UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_sn` varchar(100) NOT NULL DEFAULT '',
  `asset_type` varchar(30) NOT NULL DEFAULT '',
  `user_id` int UNSIGNED NOT NULL DEFAULT 0,
  `amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `snapshot` longtext NULL,
  `status` varchar(30) NOT NULL DEFAULT 'granted',
  `createtime` bigint UNSIGNED NOT NULL DEFAULT 0,
  `reversed_at` bigint UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_payment_asset_order_status` (`order_sn`,`status`),
  KEY `idx_payment_asset_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='支付订单资产账本';

CREATE TABLE IF NOT EXISTS `py_payment_risk_hold` (
  `id` bigint UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_sn` varchar(100) NOT NULL DEFAULT '',
  `user_id` int UNSIGNED NOT NULL DEFAULT 0,
  `event_type` varchar(100) NOT NULL DEFAULT '',
  `previous_user_status` varchar(30) NOT NULL DEFAULT 'normal',
  `status` varchar(30) NOT NULL DEFAULT 'open',
  `createtime` bigint UNSIGNED NOT NULL DEFAULT 0,
  `updatetime` bigint UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_payment_risk_order` (`order_sn`),
  KEY `idx_payment_risk_user_status` (`user_id`,`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='支付争议风控冻结';

-- Empty identifiers remain reusable; every non-empty login identifier is unique.
-- Existing duplicate values cause this ALTER to stop instead of silently changing accounts.
CALL `security_add_column`('py_user', 'username_unique', 'ALTER TABLE `py_user` ADD COLUMN `username_unique` varchar(32) GENERATED ALWAYS AS (NULLIF(TRIM(`username`), '''')) STORED');
CALL `security_add_column`('py_user', 'email_unique', 'ALTER TABLE `py_user` ADD COLUMN `email_unique` varchar(100) GENERATED ALWAYS AS (NULLIF(LOWER(TRIM(`email`)), '''')) STORED');
CALL `security_add_column`('py_user', 'mobile_unique', 'ALTER TABLE `py_user` ADD COLUMN `mobile_unique` varchar(32) GENERATED ALWAYS AS (NULLIF(TRIM(`mobile`), '''')) STORED');

-- These unique indexes intentionally fail when historical non-empty duplicates exist.
CALL `security_add_index`('py_user', 'uniq_user_username_nonempty', 'ALTER TABLE `py_user` ADD UNIQUE KEY `uniq_user_username_nonempty` (`username_unique`)');
CALL `security_add_index`('py_user', 'uniq_user_email_nonempty', 'ALTER TABLE `py_user` ADD UNIQUE KEY `uniq_user_email_nonempty` (`email_unique`)');
CALL `security_add_index`('py_user', 'uniq_user_mobile_nonempty', 'ALTER TABLE `py_user` ADD UNIQUE KEY `uniq_user_mobile_nonempty` (`mobile_unique`)');

DROP PROCEDURE IF EXISTS `security_add_column`;
DROP PROCEDURE IF EXISTS `security_add_index`;
