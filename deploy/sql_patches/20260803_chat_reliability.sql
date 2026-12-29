-- Chat reliability upgrade. Back up the database before running this patch.
-- It is safe to run repeatedly; existing rows are preserved.

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

CREATE TABLE IF NOT EXISTS `py_im_provider_ack` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint unsigned NOT NULL DEFAULT '0',
  `installation_id` varchar(80) NOT NULL DEFAULT '',
  `provider` varchar(20) NOT NULL DEFAULT '',
  `provider_epoch` bigint unsigned NOT NULL DEFAULT '0',
  `channel` varchar(20) NOT NULL DEFAULT '',
  `identity_mode` varchar(20) NOT NULL DEFAULT 'account',
  `platform` varchar(20) NOT NULL DEFAULT '',
  `app_version` varchar(50) NOT NULL DEFAULT '',
  `last_seen_at` int unsigned NOT NULL DEFAULT '0',
  `createtime` int unsigned NOT NULL DEFAULT '0',
  `updatetime` int unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_provider_ack` (`user_id`, `installation_id`, `provider`, `provider_epoch`, `channel`),
  KEY `idx_provider_epoch_channel` (`provider`, `provider_epoch`, `channel`, `last_seen_at`),
  KEY `idx_user_seen` (`user_id`, `last_seen_at`),
  KEY `idx_provider_ack_cleanup` (`last_seen_at`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `py_chat_outbox` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `event_id` varchar(120) NOT NULL DEFAULT '',
  `message_id` bigint unsigned NOT NULL DEFAULT '0',
  `event_type` varchar(30) NOT NULL DEFAULT 'message',
  `conversation_key` varchar(64) NULL DEFAULT NULL,
  `conversation_sequence` bigint unsigned NULL DEFAULT NULL,
  `payload` longtext NOT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'pending',
  `attempts` int unsigned NOT NULL DEFAULT '0',
  `available_at` bigint unsigned NOT NULL DEFAULT '0',
  `last_error` varchar(1000) NOT NULL DEFAULT '',
  `result_payload` longtext,
  `processed_at` bigint unsigned NOT NULL DEFAULT '0',
  `createtime` bigint unsigned NOT NULL DEFAULT '0',
  `updatetime` bigint unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_chat_outbox_event` (`event_id`),
  KEY `idx_chat_outbox_pending` (`status`, `available_at`, `id`),
  KEY `idx_chat_outbox_stale` (`status`, `updatetime`, `id`),
  KEY `idx_chat_outbox_message` (`message_id`, `event_type`),
  UNIQUE KEY `uniq_chat_outbox_conversation_sequence` (`conversation_key`, `conversation_sequence`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `py_chat_outbox_sequence` (
  `conversation_key` varchar(64) NOT NULL,
  `last_sequence` bigint unsigned NOT NULL DEFAULT '0',
  `createtime` bigint unsigned NOT NULL DEFAULT '0',
  `updatetime` bigint unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`conversation_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `py_chat_message_ack` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `message_id` bigint unsigned NOT NULL DEFAULT '0',
  `user_id` bigint unsigned NOT NULL DEFAULT '0',
  `installation_id` varchar(80) NOT NULL DEFAULT '',
  `provider` varchar(20) NOT NULL DEFAULT '',
  `provider_epoch` bigint unsigned NOT NULL DEFAULT '0',
  `channel` varchar(20) NOT NULL DEFAULT '',
  `received_at` int unsigned NOT NULL DEFAULT '0',
  `createtime` int unsigned NOT NULL DEFAULT '0',
  `updatetime` int unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_chat_message_ack` (`message_id`,`user_id`,`installation_id`,`provider`,`provider_epoch`,`channel`),
  KEY `idx_chat_message_ack_epoch` (`provider`,`provider_epoch`,`channel`,`received_at`),
  KEY `idx_chat_message_ack_user` (`user_id`,`received_at`),
  KEY `idx_chat_message_ack_cleanup` (`received_at`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP PROCEDURE IF EXISTS `chat_widen_config_name`;
DELIMITER $$
CREATE PROCEDURE `chat_widen_config_name`()
BEGIN
  IF EXISTS (
    SELECT 1
    FROM information_schema.columns
    WHERE table_schema = DATABASE()
      AND table_name = 'py_config'
      AND column_name = 'name'
      AND character_maximum_length < 100
  ) THEN
    ALTER TABLE `py_config`
      MODIFY COLUMN `name` varchar(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT '' COMMENT '变量名';
  END IF;
END$$
DELIMITER ;
CALL `chat_widen_config_name`();
DROP PROCEDURE IF EXISTS `chat_widen_config_name`;

INSERT INTO `py_config` (`name`, `group`, `title`, `tip`, `type`, `visible`, `value`, `content`, `rule`, `extend`, `setting`)
SELECT 'im_realtime_provider', 'user', 'IM实时通道', '只切换实时投递通道，不影响聊天消息入库。self=自建WebSocket，hybrid=双通道灰度，goeasy=GoEasy。', 'radio', '', 'goeasy', '{"self":"自建WebSocket","hybrid":"双通道灰度","goeasy":"GoEasy"}', '', '', ''
WHERE EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'py_config')
  AND NOT EXISTS (SELECT 1 FROM `py_config` WHERE `name` = 'im_realtime_provider');

INSERT INTO `py_config` (`name`, `group`, `title`, `tip`, `type`, `visible`, `value`, `content`, `rule`, `extend`, `setting`)
SELECT 'im_realtime_provider_state', 'user', 'IM通道切换状态', '系统内部状态，请勿手工修改。', 'string', '', 'active', '', '', '', ''
WHERE EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'py_config')
  AND NOT EXISTS (SELECT 1 FROM `py_config` WHERE `name` = 'im_realtime_provider_state');
INSERT INTO `py_config` (`name`, `group`, `title`, `tip`, `type`, `visible`, `value`, `content`, `rule`, `extend`, `setting`)
SELECT 'im_realtime_provider_switch_started_at', 'user', 'IM通道切换开始时间', '系统内部状态，请勿手工修改。', 'number', '', '0', '', 'digits', '', ''
WHERE EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'py_config')
  AND NOT EXISTS (SELECT 1 FROM `py_config` WHERE `name` = 'im_realtime_provider_switch_started_at');
INSERT INTO `py_config` (`name`, `group`, `title`, `tip`, `type`, `visible`, `value`, `content`, `rule`, `extend`, `setting`)
SELECT 'im_realtime_provider_probe_status', 'user', 'IM通道探测状态', '系统内部状态，请勿手工修改。', 'string', '', 'unknown', '', '', '', ''
WHERE EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'py_config')
  AND NOT EXISTS (SELECT 1 FROM `py_config` WHERE `name` = 'im_realtime_provider_probe_status');
INSERT INTO `py_config` (`name`, `group`, `title`, `tip`, `type`, `visible`, `value`, `content`, `rule`, `extend`, `setting`)
SELECT 'im_realtime_provider_probe_at', 'user', 'IM通道探测时间', '系统内部状态，请勿手工修改。', 'number', '', '0', '', 'digits', '', ''
WHERE EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'py_config')
  AND NOT EXISTS (SELECT 1 FROM `py_config` WHERE `name` = 'im_realtime_provider_probe_at');
INSERT INTO `py_config` (`name`, `group`, `title`, `tip`, `type`, `visible`, `value`, `content`, `rule`, `extend`, `setting`)
SELECT 'im_realtime_provider_probe_latency_ms', 'user', 'IM通道探测耗时', '系统内部状态，请勿手工修改。', 'number', '', '0', '', 'digits', '', ''
WHERE EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'py_config')
  AND NOT EXISTS (SELECT 1 FROM `py_config` WHERE `name` = 'im_realtime_provider_probe_latency_ms');
INSERT INTO `py_config` (`name`, `group`, `title`, `tip`, `type`, `visible`, `value`, `content`, `rule`, `extend`, `setting`)
SELECT 'im_realtime_provider_probe_error', 'user', 'IM通道探测错误', '系统内部状态，请勿手工修改。', 'string', '', '', '', '', '', ''
WHERE EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'py_config')
  AND NOT EXISTS (SELECT 1 FROM `py_config` WHERE `name` = 'im_realtime_provider_probe_error');
INSERT INTO `py_config` (`name`, `group`, `title`, `tip`, `type`, `visible`, `value`, `content`, `rule`, `extend`, `setting`)
SELECT 'im_realtime_provider_pending', 'user', 'IM待切换通道', '系统内部状态，请勿手工修改。', 'string', '', '', '', '', '', ''
WHERE EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'py_config')
  AND NOT EXISTS (SELECT 1 FROM `py_config` WHERE `name` = 'im_realtime_provider_pending');
INSERT INTO `py_config` (`name`, `group`, `title`, `tip`, `type`, `visible`, `value`, `content`, `rule`, `extend`, `setting`)
SELECT 'im_realtime_provider_previous', 'user', 'IM前一通道', '系统内部状态，请勿手工修改。', 'string', '', 'goeasy', '', '', '', ''
WHERE EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'py_config')
  AND NOT EXISTS (SELECT 1 FROM `py_config` WHERE `name` = 'im_realtime_provider_previous');
INSERT INTO `py_config` (`name`, `group`, `title`, `tip`, `type`, `visible`, `value`, `content`, `rule`, `extend`, `setting`)
SELECT 'im_realtime_provider_epoch', 'user', 'IM通道配置版本', '系统内部版本，请勿手工修改。', 'number', '', '1', '', 'digits', '', ''
WHERE EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'py_config')
  AND NOT EXISTS (SELECT 1 FROM `py_config` WHERE `name` = 'im_realtime_provider_epoch');
INSERT INTO `py_config` (`name`, `group`, `title`, `tip`, `type`, `visible`, `value`, `content`, `rule`, `extend`, `setting`)
SELECT 'im_realtime_provider_changed_at', 'user', 'IM通道修改时间', '系统内部状态，请勿手工修改。', 'number', '', '0', '', 'digits', '', ''
WHERE EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'py_config')
  AND NOT EXISTS (SELECT 1 FROM `py_config` WHERE `name` = 'im_realtime_provider_changed_at');
INSERT INTO `py_config` (`name`, `group`, `title`, `tip`, `type`, `visible`, `value`, `content`, `rule`, `extend`, `setting`)
SELECT 'im_realtime_provider_last_error', 'user', 'IM通道最近错误', '系统内部状态，请勿手工修改。', 'string', '', '', '', '', '', ''
WHERE EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'py_config')
  AND NOT EXISTS (SELECT 1 FROM `py_config` WHERE `name` = 'im_realtime_provider_last_error');

INSERT INTO `py_config` (`name`, `group`, `title`, `tip`, `type`, `visible`, `value`, `content`, `rule`, `extend`, `setting`)
SELECT 'goeasy_otp_secret', 'user', 'GoEasy Professional Secret Key', '控制台Professional keys中的16字符Secret key，仅服务端生成OTP。', 'password', '', '', '', '', '', ''
WHERE EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'py_config')
  AND NOT EXISTS (SELECT 1 FROM `py_config` WHERE `name` = 'goeasy_otp_secret');

INSERT INTO `py_config` (`name`, `group`, `title`, `tip`, `type`, `visible`, `value`, `content`, `rule`, `extend`, `setting`)
SELECT 'goeasy_identity_mode', 'user', 'GoEasy接收身份模式', '正式主通道使用设备级身份；切换前必须发布并覆盖Android 106。', 'radio', '', 'device', '{"account":"旧版账号身份(仅迁移)","device":"设备级身份(正式推荐)"}', '', '', ''
WHERE EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'py_config')
  AND NOT EXISTS (SELECT 1 FROM `py_config` WHERE `name` = 'goeasy_identity_mode');

INSERT INTO `py_config` (`name`, `group`, `title`, `tip`, `type`, `visible`, `value`, `content`, `rule`, `extend`, `setting`)
SELECT 'goeasy_identity_verified_at', 'user', 'GoEasy身份验收时间', '系统内部状态，请勿手工修改。', 'string', '', '0', '', '', '', ''
WHERE EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'py_config')
  AND NOT EXISTS (SELECT 1 FROM `py_config` WHERE `name` = 'goeasy_identity_verified_at');

INSERT INTO `py_config` (`name`, `group`, `title`, `tip`, `type`, `visible`, `value`, `content`, `rule`, `extend`, `setting`)
SELECT 'goeasy_identity_verified_epoch', 'user', 'GoEasy身份验收Epoch', '系统内部状态，请勿手工修改。', 'string', '', '0', '', '', '', ''
WHERE EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'py_config')
  AND NOT EXISTS (SELECT 1 FROM `py_config` WHERE `name` = 'goeasy_identity_verified_epoch');

INSERT INTO `py_config` (`name`, `group`, `title`, `tip`, `type`, `visible`, `value`, `content`, `rule`, `extend`, `setting`)
SELECT 'goeasy_identity_verified_fingerprint', 'user', 'GoEasy身份验收配置指纹', '系统内部状态，请勿手工修改。', 'string', '', '', '', '', '', ''
WHERE EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'py_config')
  AND NOT EXISTS (SELECT 1 FROM `py_config` WHERE `name` = 'goeasy_identity_verified_fingerprint');

INSERT INTO `py_config` (`name`, `group`, `title`, `tip`, `type`, `visible`, `value`, `content`, `rule`, `extend`, `setting`)
SELECT 'goeasy_identity_verification_evidence', 'user', 'GoEasy身份验收证据', '系统内部状态，请勿手工修改。', 'string', '', '', '', '', '', ''
WHERE EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'py_config')
  AND NOT EXISTS (SELECT 1 FROM `py_config` WHERE `name` = 'goeasy_identity_verification_evidence');

INSERT INTO `py_config` (`name`, `group`, `title`, `tip`, `type`, `visible`, `value`, `content`, `rule`, `extend`, `setting`)
SELECT `name`, 'user', `title`, '系统内部状态，请勿手工修改。', 'string', '', `value`, '', '', '', ''
FROM (
  SELECT 'goeasy_promotion_completed_at' AS `name`, 'GoEasy晋级完成时间' AS `title`, '0' AS `value`
  UNION ALL SELECT 'goeasy_promotion_source_epoch', 'GoEasy晋级来源Epoch', '0'
  UNION ALL SELECT 'goeasy_promotion_target_epoch', 'GoEasy晋级目标Epoch', '0'
  UNION ALL SELECT 'goeasy_promotion_fingerprint', 'GoEasy晋级配置指纹', ''
) AS promotion_config
WHERE EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'py_config')
  AND NOT EXISTS (SELECT 1 FROM `py_config` WHERE `py_config`.`name` = promotion_config.`name`);

DROP PROCEDURE IF EXISTS `chat_add_column`;
DELIMITER $$
CREATE PROCEDURE `chat_add_column`(IN p_table varchar(64), IN p_column varchar(64), IN p_ddl text)
BEGIN
  IF EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = p_table)
     AND NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = p_table AND column_name = p_column) THEN
    SET @chat_ddl = p_ddl;
    PREPARE chat_stmt FROM @chat_ddl;
    EXECUTE chat_stmt;
    DEALLOCATE PREPARE chat_stmt;
  END IF;
END$$
DELIMITER ;

CALL `chat_add_column`('py_gift_log', 'request_id', 'ALTER TABLE `py_gift_log` ADD COLUMN `request_id` varchar(80) NULL DEFAULT NULL AFTER `kind`');
CALL `chat_add_column`('py_chat_outbox', 'event_id', 'ALTER TABLE `py_chat_outbox` ADD COLUMN `event_id` varchar(120) NOT NULL DEFAULT '''' AFTER `id`');
CALL `chat_add_column`('py_chat_outbox', 'message_id', 'ALTER TABLE `py_chat_outbox` ADD COLUMN `message_id` bigint unsigned NOT NULL DEFAULT ''0'' AFTER `event_id`');
CALL `chat_add_column`('py_chat_outbox', 'event_type', 'ALTER TABLE `py_chat_outbox` ADD COLUMN `event_type` varchar(30) NOT NULL DEFAULT ''message'' AFTER `message_id`');
CALL `chat_add_column`('py_chat_outbox', 'conversation_key', 'ALTER TABLE `py_chat_outbox` ADD COLUMN `conversation_key` varchar(64) NULL DEFAULT NULL AFTER `event_type`');
CALL `chat_add_column`('py_chat_outbox', 'conversation_sequence', 'ALTER TABLE `py_chat_outbox` ADD COLUMN `conversation_sequence` bigint unsigned NULL DEFAULT NULL AFTER `conversation_key`');
CALL `chat_add_column`('py_chat_outbox', 'payload', 'ALTER TABLE `py_chat_outbox` ADD COLUMN `payload` longtext NULL AFTER `conversation_sequence`');
CALL `chat_add_column`('py_chat_outbox', 'status', 'ALTER TABLE `py_chat_outbox` ADD COLUMN `status` varchar(20) NOT NULL DEFAULT ''pending'' AFTER `payload`');
CALL `chat_add_column`('py_chat_outbox', 'attempts', 'ALTER TABLE `py_chat_outbox` ADD COLUMN `attempts` int unsigned NOT NULL DEFAULT ''0'' AFTER `status`');
CALL `chat_add_column`('py_chat_outbox', 'available_at', 'ALTER TABLE `py_chat_outbox` ADD COLUMN `available_at` bigint unsigned NOT NULL DEFAULT ''0'' AFTER `attempts`');
CALL `chat_add_column`('py_chat_outbox', 'last_error', 'ALTER TABLE `py_chat_outbox` ADD COLUMN `last_error` varchar(1000) NOT NULL DEFAULT '''' AFTER `available_at`');
CALL `chat_add_column`('py_chat_outbox', 'result_payload', 'ALTER TABLE `py_chat_outbox` ADD COLUMN `result_payload` longtext NULL AFTER `last_error`');
CALL `chat_add_column`('py_chat_outbox', 'processed_at', 'ALTER TABLE `py_chat_outbox` ADD COLUMN `processed_at` bigint unsigned NOT NULL DEFAULT ''0'' AFTER `result_payload`');
CALL `chat_add_column`('py_chat_outbox', 'createtime', 'ALTER TABLE `py_chat_outbox` ADD COLUMN `createtime` bigint unsigned NOT NULL DEFAULT ''0'' AFTER `processed_at`');
CALL `chat_add_column`('py_chat_outbox', 'updatetime', 'ALTER TABLE `py_chat_outbox` ADD COLUMN `updatetime` bigint unsigned NOT NULL DEFAULT ''0'' AFTER `createtime`');
CALL `chat_add_column`('py_chat_message', 'client_msg_id', 'ALTER TABLE `py_chat_message` ADD COLUMN `client_msg_id` varchar(80) NOT NULL DEFAULT '''' AFTER `conversation_key`');
CALL `chat_add_column`('py_chat_delivery_log', 'provider', 'ALTER TABLE `py_chat_delivery_log` ADD COLUMN `provider` varchar(20) NOT NULL DEFAULT '''' AFTER `to_id`');
CALL `chat_add_column`('py_chat_delivery_log', 'provider_epoch', 'ALTER TABLE `py_chat_delivery_log` ADD COLUMN `provider_epoch` bigint unsigned NOT NULL DEFAULT ''0'' AFTER `provider`');
CALL `chat_add_column`('py_im_provider_ack', 'identity_mode', 'ALTER TABLE `py_im_provider_ack` ADD COLUMN `identity_mode` varchar(20) NOT NULL DEFAULT ''account'' AFTER `channel`');
DROP PROCEDURE IF EXISTS `chat_add_column`;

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

DROP PROCEDURE IF EXISTS `chat_backfill_outbox_sequence`;
DELIMITER $$
CREATE PROCEDURE `chat_backfill_outbox_sequence`()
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
CALL `chat_backfill_outbox_sequence`();
DROP PROCEDURE IF EXISTS `chat_backfill_outbox_sequence`;

INSERT INTO `py_chat_outbox_sequence` (`conversation_key`,`last_sequence`,`createtime`,`updatetime`)
SELECT `conversation_key`, MAX(`conversation_sequence`), UNIX_TIMESTAMP(), UNIX_TIMESTAMP()
FROM `py_chat_outbox`
WHERE `conversation_key` IS NOT NULL AND `conversation_key` <> '' AND `conversation_sequence` IS NOT NULL
GROUP BY `conversation_key`
ON DUPLICATE KEY UPDATE
  `last_sequence` = GREATEST(`last_sequence`, VALUES(`last_sequence`)),
  `updatetime` = VALUES(`updatetime`);

DROP PROCEDURE IF EXISTS `chat_add_index`;
DELIMITER $$
CREATE PROCEDURE `chat_add_index`(IN p_table varchar(64), IN p_index varchar(64), IN p_ddl text)
BEGIN
  IF EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = p_table)
     AND NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = p_table AND index_name = p_index) THEN
    SET @chat_idx_ddl = p_ddl;
    PREPARE chat_idx_stmt FROM @chat_idx_ddl;
    EXECUTE chat_idx_stmt;
    DEALLOCATE PREPARE chat_idx_stmt;
  END IF;
END$$
DELIMITER ;
CALL `chat_add_index`('py_gift_log', 'uniq_gift_sender_request', 'ALTER TABLE `py_gift_log` ADD UNIQUE KEY `uniq_gift_sender_request` (`from_id`,`request_id`)');
CALL `chat_add_index`('py_chat_message', 'uniq_sender_client', 'ALTER TABLE `py_chat_message` ADD UNIQUE KEY `uniq_sender_client` (`from_id`,`client_msg_id`)');
CALL `chat_add_index`('py_chat_message', 'idx_chat_message_sync', 'ALTER TABLE `py_chat_message` ADD KEY `idx_chat_message_sync` (`conversation_key`,`updatetime`,`id`)');
CALL `chat_add_index`('py_chat_delivery_log', 'idx_delivery_log_cleanup', 'ALTER TABLE `py_chat_delivery_log` ADD KEY `idx_delivery_log_cleanup` (`createtime`,`id`)');
CALL `chat_add_index`('py_chat_delivery_log', 'idx_delivery_provider_epoch', 'ALTER TABLE `py_chat_delivery_log` ADD KEY `idx_delivery_provider_epoch` (`provider`,`provider_epoch`,`channel`,`event_type`,`status`,`createtime`)');
CALL `chat_add_index`('py_im_provider_ack', 'idx_provider_ack_cleanup', 'ALTER TABLE `py_im_provider_ack` ADD KEY `idx_provider_ack_cleanup` (`last_seen_at`,`id`)');
CALL `chat_add_index`('py_chat_message_ack', 'idx_chat_message_ack_cleanup', 'ALTER TABLE `py_chat_message_ack` ADD KEY `idx_chat_message_ack_cleanup` (`received_at`,`id`)');
CALL `chat_add_index`('py_chat_outbox', 'uniq_chat_outbox_event', 'ALTER TABLE `py_chat_outbox` ADD UNIQUE KEY `uniq_chat_outbox_event` (`event_id`)');
CALL `chat_add_index`('py_chat_outbox', 'idx_chat_outbox_pending', 'ALTER TABLE `py_chat_outbox` ADD KEY `idx_chat_outbox_pending` (`status`,`available_at`,`id`)');
CALL `chat_add_index`('py_chat_outbox', 'idx_chat_outbox_stale', 'ALTER TABLE `py_chat_outbox` ADD KEY `idx_chat_outbox_stale` (`status`,`updatetime`,`id`)');
CALL `chat_add_index`('py_chat_outbox', 'idx_chat_outbox_message', 'ALTER TABLE `py_chat_outbox` ADD KEY `idx_chat_outbox_message` (`message_id`,`event_type`)');
CALL `chat_add_index`('py_chat_outbox', 'uniq_chat_outbox_conversation_sequence', 'ALTER TABLE `py_chat_outbox` ADD UNIQUE KEY `uniq_chat_outbox_conversation_sequence` (`conversation_key`,`conversation_sequence`)');
DROP PROCEDURE IF EXISTS `chat_add_index`;

-- All result sets below must be empty (or zero for the final count) before release.
SELECT `from_id`, `client_msg_id`, COUNT(*) AS duplicate_count
FROM `py_chat_message`
GROUP BY `from_id`, `client_msg_id`
HAVING COUNT(*) > 1;

SELECT `conversation_key`, `conversation_sequence`, COUNT(*) AS duplicate_count
FROM `py_chat_outbox`
WHERE `conversation_key` IS NOT NULL AND `conversation_sequence` IS NOT NULL
GROUP BY `conversation_key`, `conversation_sequence`
HAVING COUNT(*) > 1;

SELECT COUNT(*) AS outbox_rows_missing_fifo_key
FROM `py_chat_outbox`
WHERE `conversation_key` IS NULL OR `conversation_key` = '' OR `conversation_sequence` IS NULL;
SET FOREIGN_KEY_CHECKS = 1;
