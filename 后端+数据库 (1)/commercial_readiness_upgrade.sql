-- Commercial readiness upgrade for the existing py_ database.
-- Back up the database first. Run self_hosted_im.sql before this file if chat tables do not exist.
-- If your table prefix is not py_, replace it before execution.

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

DROP PROCEDURE IF EXISTS `commercial_require_chat_tables`;
DELIMITER $$
CREATE PROCEDURE `commercial_require_chat_tables`()
BEGIN
  IF NOT EXISTS (
    SELECT 1 FROM information_schema.tables
    WHERE table_schema = DATABASE() AND table_name = 'py_chat_message'
  ) OR NOT EXISTS (
    SELECT 1 FROM information_schema.tables
    WHERE table_schema = DATABASE() AND table_name = 'py_chat_outbox'
  ) THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Run self_hosted_im.sql before commercial_readiness_upgrade.sql';
  END IF;
END$$
DELIMITER ;
CALL `commercial_require_chat_tables`();
DROP PROCEDURE IF EXISTS `commercial_require_chat_tables`;

CREATE TABLE IF NOT EXISTS `py_payment_event_log` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `provider` varchar(30) NOT NULL DEFAULT '',
  `event_id` varchar(120) NOT NULL DEFAULT '',
  `event_type` varchar(100) NOT NULL DEFAULT '',
  `order_sn` varchar(100) NOT NULL DEFAULT '',
  `external_id` varchar(120) NOT NULL DEFAULT '',
  `status` varchar(30) NOT NULL DEFAULT 'processing',
  `error_message` varchar(1000) NOT NULL DEFAULT '',
  `payload` longtext,
  `received_at` bigint unsigned NOT NULL DEFAULT '0',
  `processed_at` bigint unsigned NOT NULL DEFAULT '0',
  `createtime` bigint unsigned NOT NULL DEFAULT '0',
  `updatetime` bigint unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_provider_event` (`provider`,`event_id`),
  KEY `idx_payment_event_order` (`order_sn`),
  KEY `idx_payment_event_status` (`status`,`received_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='第三方支付事件日志';

CREATE TABLE IF NOT EXISTS `py_payment_outbox` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `dedupe_key` varchar(160) NOT NULL DEFAULT '',
  `order_sn` varchar(100) NOT NULL DEFAULT '',
  `event_type` varchar(50) NOT NULL DEFAULT '',
  `topic` varchar(100) NOT NULL DEFAULT '',
  `payload` longtext,
  `status` varchar(30) NOT NULL DEFAULT 'pending',
  `attempts` int unsigned NOT NULL DEFAULT '0',
  `last_error` varchar(1000) NOT NULL DEFAULT '',
  `available_at` bigint unsigned NOT NULL DEFAULT '0',
  `processed_at` bigint unsigned NOT NULL DEFAULT '0',
  `createtime` bigint unsigned NOT NULL DEFAULT '0',
  `updatetime` bigint unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_payment_outbox_dedupe` (`dedupe_key`),
  KEY `idx_payment_outbox_pending` (`status`,`available_at`),
  KEY `idx_payment_outbox_order` (`order_sn`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='支付副作用补偿队列';

CREATE TABLE IF NOT EXISTS `py_chat_outbox_sequence` (
  `conversation_key` varchar(64) NOT NULL,
  `last_sequence` bigint unsigned NOT NULL DEFAULT '0',
  `createtime` bigint unsigned NOT NULL DEFAULT '0',
  `updatetime` bigint unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`conversation_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='聊天Outbox会话序号';

DROP PROCEDURE IF EXISTS `commercial_add_column`;
DELIMITER $$
CREATE PROCEDURE `commercial_add_column`(
  IN p_table varchar(64),
  IN p_column varchar(64),
  IN p_ddl text
)
BEGIN
  IF EXISTS (
    SELECT 1 FROM information_schema.tables
    WHERE table_schema = DATABASE() AND table_name = p_table
  ) AND NOT EXISTS (
    SELECT 1 FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = p_table AND column_name = p_column
  ) THEN
    SET @commercial_ddl = p_ddl;
    PREPARE commercial_stmt FROM @commercial_ddl;
    EXECUTE commercial_stmt;
    DEALLOCATE PREPARE commercial_stmt;
  END IF;
END$$
DELIMITER ;

CALL `commercial_add_column`('py_chat_outbox', 'event_id', 'ALTER TABLE `py_chat_outbox` ADD COLUMN `event_id` varchar(120) NOT NULL DEFAULT '''' AFTER `id`');
CALL `commercial_add_column`('py_chat_outbox', 'message_id', 'ALTER TABLE `py_chat_outbox` ADD COLUMN `message_id` bigint unsigned NOT NULL DEFAULT ''0'' AFTER `event_id`');
CALL `commercial_add_column`('py_chat_outbox', 'event_type', 'ALTER TABLE `py_chat_outbox` ADD COLUMN `event_type` varchar(30) NOT NULL DEFAULT ''message'' AFTER `message_id`');
CALL `commercial_add_column`('py_chat_outbox', 'conversation_key', 'ALTER TABLE `py_chat_outbox` ADD COLUMN `conversation_key` varchar(64) NULL DEFAULT NULL AFTER `event_type`');
CALL `commercial_add_column`('py_chat_outbox', 'conversation_sequence', 'ALTER TABLE `py_chat_outbox` ADD COLUMN `conversation_sequence` bigint unsigned NULL DEFAULT NULL AFTER `conversation_key`');
CALL `commercial_add_column`('py_chat_outbox', 'payload', 'ALTER TABLE `py_chat_outbox` ADD COLUMN `payload` longtext NULL AFTER `conversation_sequence`');
CALL `commercial_add_column`('py_chat_outbox', 'status', 'ALTER TABLE `py_chat_outbox` ADD COLUMN `status` varchar(20) NOT NULL DEFAULT ''pending'' AFTER `payload`');
CALL `commercial_add_column`('py_chat_outbox', 'attempts', 'ALTER TABLE `py_chat_outbox` ADD COLUMN `attempts` int unsigned NOT NULL DEFAULT ''0'' AFTER `status`');
CALL `commercial_add_column`('py_chat_outbox', 'available_at', 'ALTER TABLE `py_chat_outbox` ADD COLUMN `available_at` bigint unsigned NOT NULL DEFAULT ''0'' AFTER `attempts`');
CALL `commercial_add_column`('py_chat_outbox', 'last_error', 'ALTER TABLE `py_chat_outbox` ADD COLUMN `last_error` varchar(1000) NOT NULL DEFAULT '''' AFTER `available_at`');
CALL `commercial_add_column`('py_chat_outbox', 'result_payload', 'ALTER TABLE `py_chat_outbox` ADD COLUMN `result_payload` longtext NULL AFTER `last_error`');
CALL `commercial_add_column`('py_chat_outbox', 'processed_at', 'ALTER TABLE `py_chat_outbox` ADD COLUMN `processed_at` bigint unsigned NOT NULL DEFAULT ''0'' AFTER `result_payload`');
CALL `commercial_add_column`('py_chat_outbox', 'createtime', 'ALTER TABLE `py_chat_outbox` ADD COLUMN `createtime` bigint unsigned NOT NULL DEFAULT ''0'' AFTER `processed_at`');
CALL `commercial_add_column`('py_chat_outbox', 'updatetime', 'ALTER TABLE `py_chat_outbox` ADD COLUMN `updatetime` bigint unsigned NOT NULL DEFAULT ''0'' AFTER `createtime`');
CALL `commercial_add_column`('py_chat_message', 'client_msg_id', 'ALTER TABLE `py_chat_message` ADD COLUMN `client_msg_id` varchar(80) NOT NULL DEFAULT '''' AFTER `conversation_key`');
CALL `commercial_add_column`('py_chat_delivery_log', 'provider', 'ALTER TABLE `py_chat_delivery_log` ADD COLUMN `provider` varchar(20) NOT NULL DEFAULT '''' AFTER `to_id`');
CALL `commercial_add_column`('py_chat_delivery_log', 'provider_epoch', 'ALTER TABLE `py_chat_delivery_log` ADD COLUMN `provider_epoch` bigint unsigned NOT NULL DEFAULT ''0'' AFTER `provider`');
CALL `commercial_add_column`('py_im_provider_ack', 'identity_mode', 'ALTER TABLE `py_im_provider_ack` ADD COLUMN `identity_mode` varchar(20) NOT NULL DEFAULT ''account'' AFTER `channel`');
DROP PROCEDURE IF EXISTS `commercial_add_column`;

-- Existing rows are renumbered during maintenance before the unique FIFO index is added.
UPDATE `py_chat_outbox`
SET `event_id` = CONCAT('legacy_outbox_', `id`)
WHERE `event_id` IS NULL OR `event_id` = '';

UPDATE `py_chat_message`
SET `client_msg_id` = CONCAT('legacy_', `id`)
WHERE `client_msg_id` IS NULL OR `client_msg_id` = '';

UPDATE `py_chat_outbox` AS o
INNER JOIN `py_chat_message` AS m ON m.`id` = o.`message_id`
SET o.`conversation_key` = m.`conversation_key`
WHERE o.`conversation_key` IS NULL OR o.`conversation_key` = '';

DROP PROCEDURE IF EXISTS `commercial_backfill_chat_outbox_sequence`;
DELIMITER $$
CREATE PROCEDURE `commercial_backfill_chat_outbox_sequence`()
BEGIN
  DECLARE done int DEFAULT 0;
  DECLARE v_id bigint unsigned;
  DECLARE v_key varchar(64);
  DECLARE v_previous_key varchar(64) DEFAULT '';
  DECLARE v_sequence bigint unsigned DEFAULT 0;
  DECLARE outbox_cursor CURSOR FOR
    SELECT `id`, `conversation_key`
    FROM `py_chat_outbox`
    WHERE `conversation_key` IS NOT NULL AND `conversation_key` <> ''
    ORDER BY `conversation_key`, `id`;
  DECLARE CONTINUE HANDLER FOR NOT FOUND SET done = 1;

  OPEN outbox_cursor;
  backfill_loop: LOOP
    FETCH outbox_cursor INTO v_id, v_key;
    IF done = 1 THEN
      LEAVE backfill_loop;
    END IF;
    IF v_key = v_previous_key THEN
      SET v_sequence = v_sequence + 1;
    ELSE
      SET v_previous_key = v_key;
      SET v_sequence = 1;
    END IF;
    UPDATE `py_chat_outbox`
    SET `conversation_sequence` = v_sequence
    WHERE `id` = v_id;
  END LOOP;
  CLOSE outbox_cursor;
END$$
DELIMITER ;

CALL `commercial_backfill_chat_outbox_sequence`();
DROP PROCEDURE IF EXISTS `commercial_backfill_chat_outbox_sequence`;

INSERT INTO `py_chat_outbox_sequence` (`conversation_key`,`last_sequence`,`createtime`,`updatetime`)
SELECT `conversation_key`, MAX(`conversation_sequence`), UNIX_TIMESTAMP(), UNIX_TIMESTAMP()
FROM `py_chat_outbox`
WHERE `conversation_key` IS NOT NULL AND `conversation_key` <> '' AND `conversation_sequence` IS NOT NULL
GROUP BY `conversation_key`
ON DUPLICATE KEY UPDATE
  `last_sequence` = GREATEST(`last_sequence`, VALUES(`last_sequence`)),
  `updatetime` = VALUES(`updatetime`);

DROP PROCEDURE IF EXISTS `commercial_add_index`;
DELIMITER $$
CREATE PROCEDURE `commercial_add_index`(
  IN p_table varchar(64),
  IN p_index varchar(64),
  IN p_ddl text
)
BEGIN
  IF EXISTS (
    SELECT 1 FROM information_schema.tables
    WHERE table_schema = DATABASE() AND table_name = p_table
  ) AND NOT EXISTS (
    SELECT 1 FROM information_schema.statistics
    WHERE table_schema = DATABASE() AND table_name = p_table AND index_name = p_index
  ) THEN
    SET @commercial_ddl = p_ddl;
    PREPARE commercial_stmt FROM @commercial_ddl;
    EXECUTE commercial_stmt;
    DEALLOCATE PREPARE commercial_stmt;
  END IF;
END$$
DELIMITER ;

-- This unique index intentionally fails when historical duplicate order numbers exist.
-- Chat message ids left blank by legacy code were filled from their primary keys above.
-- Resolve remaining genuine duplicates manually before retrying; never delete paid orders or messages automatically.
CALL `commercial_add_index`('py_recharge_order', 'uniq_recharge_order_sn', 'ALTER TABLE `py_recharge_order` ADD UNIQUE KEY `uniq_recharge_order_sn` (`order_sn`)');
CALL `commercial_add_index`('py_recharge_order', 'idx_recharge_paypal_token', 'ALTER TABLE `py_recharge_order` ADD KEY `idx_recharge_paypal_token` (`paypal_token`)');
CALL `commercial_add_index`('py_recharge_order', 'idx_recharge_out_sn', 'ALTER TABLE `py_recharge_order` ADD KEY `idx_recharge_out_sn` (`out_sn`)');
CALL `commercial_add_index`('py_vip_order', 'idx_vip_paypal_token', 'ALTER TABLE `py_vip_order` ADD KEY `idx_vip_paypal_token` (`paypal_token`)');
CALL `commercial_add_index`('py_vip_order', 'idx_vip_out_sn', 'ALTER TABLE `py_vip_order` ADD KEY `idx_vip_out_sn` (`out_sn`)');
CALL `commercial_add_index`('py_visit', 'idx_visit_pair', 'ALTER TABLE `py_visit` ADD KEY `idx_visit_pair` (`from_id`,`to_id`)');
CALL `commercial_add_index`('py_unlock_chat', 'uniq_unlock_chat_pair', 'ALTER TABLE `py_unlock_chat` ADD UNIQUE KEY `uniq_unlock_chat_pair` (`from_id`,`to_id`)');
CALL `commercial_add_index`('py_unlock_weixin', 'uniq_unlock_weixin_pair', 'ALTER TABLE `py_unlock_weixin` ADD UNIQUE KEY `uniq_unlock_weixin_pair` (`from_id`,`to_id`)');
CALL `commercial_add_index`('py_chat_message', 'uniq_sender_client', 'ALTER TABLE `py_chat_message` ADD UNIQUE KEY `uniq_sender_client` (`from_id`,`client_msg_id`)');
CALL `commercial_add_index`('py_chat_message', 'idx_chat_message_sync', 'ALTER TABLE `py_chat_message` ADD KEY `idx_chat_message_sync` (`conversation_key`,`updatetime`,`id`)');
CALL `commercial_add_index`('py_chat_delivery_log', 'idx_delivery_log_cleanup', 'ALTER TABLE `py_chat_delivery_log` ADD KEY `idx_delivery_log_cleanup` (`createtime`,`id`)');
CALL `commercial_add_index`('py_chat_delivery_log', 'idx_delivery_provider_epoch', 'ALTER TABLE `py_chat_delivery_log` ADD KEY `idx_delivery_provider_epoch` (`provider`,`provider_epoch`,`channel`,`event_type`,`status`,`createtime`)');
CALL `commercial_add_index`('py_im_provider_ack', 'idx_provider_ack_cleanup', 'ALTER TABLE `py_im_provider_ack` ADD KEY `idx_provider_ack_cleanup` (`last_seen_at`,`id`)');
CALL `commercial_add_index`('py_chat_message_ack', 'idx_chat_message_ack_cleanup', 'ALTER TABLE `py_chat_message_ack` ADD KEY `idx_chat_message_ack_cleanup` (`received_at`,`id`)');
CALL `commercial_add_index`('py_chat_outbox', 'uniq_chat_outbox_event', 'ALTER TABLE `py_chat_outbox` ADD UNIQUE KEY `uniq_chat_outbox_event` (`event_id`)');
CALL `commercial_add_index`('py_chat_outbox', 'idx_chat_outbox_pending', 'ALTER TABLE `py_chat_outbox` ADD KEY `idx_chat_outbox_pending` (`status`,`available_at`,`id`)');
CALL `commercial_add_index`('py_chat_outbox', 'idx_chat_outbox_stale', 'ALTER TABLE `py_chat_outbox` ADD KEY `idx_chat_outbox_stale` (`status`,`updatetime`,`id`)');
CALL `commercial_add_index`('py_chat_outbox', 'idx_chat_outbox_message', 'ALTER TABLE `py_chat_outbox` ADD KEY `idx_chat_outbox_message` (`message_id`,`event_type`)');
CALL `commercial_add_index`('py_chat_outbox', 'uniq_chat_outbox_conversation_sequence', 'ALTER TABLE `py_chat_outbox` ADD UNIQUE KEY `uniq_chat_outbox_conversation_sequence` (`conversation_key`,`conversation_sequence`)');
DROP PROCEDURE IF EXISTS `commercial_add_index`;

INSERT IGNORE INTO `py_config` (`name`,`group`,`title`,`tip`,`type`,`visible`,`value`,`content`,`rule`,`extend`,`setting`) VALUES
('im_realtime_provider','user','IM实时通道','goeasy=商用主通道，self=自建备用，hybrid=短期灰度双通道','radio','','goeasy','{"self":"自建WebSocket","hybrid":"双通道灰度","goeasy":"GoEasy"}','','',''),
('goeasy_client_host','user','GoEasy客户端Host','与GoEasy应用所属区域保持一致','string','','singapore.goeasy.io','','','',''),
('goeasy_client_appkey','user','GoEasy客户端AppKey','仅填写Professional Client Key，必须配合OTP','password','','','','','',''),
('goeasy_rest_host','user','GoEasy REST Host','与GoEasy应用所属区域保持一致','string','','rest-singapore.goeasy.io','','','',''),
('goeasy_rest_appkey','user','GoEasy REST AppKey','仅后端使用，不得下发客户端','password','','','','','',''),
('goeasy_user_secret','user','GoEasy用户身份密钥','至少32位随机字符，配置后不要随意更换','password','','','','','',''),
('goeasy_otp_secret','user','GoEasy Professional Secret Key','控制台Professional keys中的16字符Secret key，仅服务端生成OTP','password','','','','','',''),
('goeasy_identity_mode','user','GoEasy接收身份模式','正式主通道使用设备级身份；切换前必须发布并覆盖Android 106','radio','','device','{"account":"旧版账号身份(仅迁移)","device":"设备级身份(正式推荐)"}','','',''),
('goeasy_identity_verified_at','user','GoEasy身份验收时间','系统内部状态，请勿手工修改','string','','0','','','',''),
('goeasy_identity_verified_epoch','user','GoEasy身份验收Epoch','系统内部状态，请勿手工修改','string','','0','','','',''),
('goeasy_identity_verified_fingerprint','user','GoEasy身份验收配置指纹','系统内部状态，请勿手工修改','string','','','','','',''),
('goeasy_identity_verification_evidence','user','GoEasy身份验收证据','系统内部状态，请勿手工修改','string','','','','','',''),
('goeasy_promotion_completed_at','user','GoEasy晋级完成时间','系统内部状态，请勿手工修改','string','','0','','','',''),
('goeasy_promotion_source_epoch','user','GoEasy晋级来源Epoch','系统内部状态，请勿手工修改','string','','0','','','',''),
('goeasy_promotion_target_epoch','user','GoEasy晋级目标Epoch','系统内部状态，请勿手工修改','string','','0','','','',''),
('goeasy_promotion_fingerprint','user','GoEasy晋级配置指纹','系统内部状态，请勿手工修改','string','','','','','',''),
('media_allowed_hosts','user','聊天媒体允许域名','多个域名用英文逗号分隔，不要填写协议和路径','string','','','','','',''),
('chat_send_rate_limit','user','每秒聊天发送上限','单用户每秒最大消息条数','number','','10','','digits','',''),
('chat_recall_seconds','user','消息撤回时限/秒','默认120秒，礼物交易消息不可撤回','number','','120','','digits','',''),
('chat_forbidden_words','user','聊天禁词','多个词用英文逗号分隔','text','','','','','',''),
('upload_storage_provider','user','上传存储通道','oss=阿里云OSS，local=服务器本地，只影响新上传文件','radio','','oss','{"oss":"阿里云OSS","local":"本地存储"}','','',''),
('upload_rate_limit','user','每分钟上传次数','单用户每分钟最大上传请求数','number','','20','','digits','',''),
('upload_daily_quota_mb','user','每日上传配额/MB','单用户每日上传总量上限','number','','1024','','digits','',''),
('paypal_mode','recharge_master','PayPal模式','上线前切换live并完成真实小额验收','radio','','sandbox','{"sandbox":"沙箱","live":"正式"}','','',''),
('paypal_client_id','recharge_master','PayPal Client ID','PayPal应用客户端ID','password','','','','','',''),
('paypal_secret','recharge_master','PayPal Secret','PayPal应用服务端密钥','password','','','','','',''),
('paypal_webhook_id','recharge_master','PayPal Webhook ID','必须对应当前正式或沙箱应用','password','','','','','',''),
('paypal_callback_url','recharge_master','PayPal后端回调根地址','例如 https://api.example.com/api/','string','','','','','',''),
('frontend_url','recharge_master','支付结果页根地址','例如 https://www.example.com/','string','','','','','',''),
('paypal_brand_name','recharge_master','PayPal品牌名称','PayPal付款页展示名称','string','','','','','','');

SET FOREIGN_KEY_CHECKS = 1;

-- Verification queries: all duplicate_count values must be zero.
SELECT `order_sn`, COUNT(*) AS duplicate_count
FROM `py_recharge_order`
GROUP BY `order_sn`
HAVING COUNT(*) > 1;

SELECT `from_id`, `to_id`, COUNT(*) AS duplicate_count
FROM `py_unlock_chat`
GROUP BY `from_id`, `to_id`
HAVING COUNT(*) > 1;

SELECT `from_id`, `to_id`, COUNT(*) AS duplicate_count
FROM `py_unlock_weixin`
GROUP BY `from_id`, `to_id`
HAVING COUNT(*) > 1;

SELECT `from_id`, `client_msg_id`, COUNT(*) AS duplicate_count
FROM `py_chat_message`
GROUP BY `from_id`, `client_msg_id`
HAVING COUNT(*) > 1;

SELECT `status`, COUNT(*) AS total FROM `py_payment_event_log` GROUP BY `status`;
SELECT `status`, COUNT(*) AS total FROM `py_payment_outbox` GROUP BY `status`;
SELECT `conversation_key`, `conversation_sequence`, COUNT(*) AS duplicate_count
FROM `py_chat_outbox`
WHERE `conversation_key` IS NOT NULL AND `conversation_sequence` IS NOT NULL
GROUP BY `conversation_key`, `conversation_sequence`
HAVING COUNT(*) > 1;
SELECT COUNT(*) AS outbox_rows_missing_fifo_key
FROM `py_chat_outbox`
WHERE `conversation_key` IS NULL OR `conversation_key` = '' OR `conversation_sequence` IS NULL;
