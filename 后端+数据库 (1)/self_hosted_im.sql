CREATE TABLE IF NOT EXISTS `py_chat_message` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `conversation_key` varchar(64) NOT NULL DEFAULT '',
  `client_msg_id` varchar(80) NOT NULL DEFAULT '',
  `from_id` bigint unsigned NOT NULL DEFAULT '0',
  `to_id` bigint unsigned NOT NULL DEFAULT '0',
  `message_type` varchar(30) NOT NULL DEFAULT 'text',
  `payload` longtext,
  `content` varchar(1000) NOT NULL DEFAULT '',
  `status` varchar(20) NOT NULL DEFAULT 'normal',
  `is_read` tinyint unsigned NOT NULL DEFAULT '0',
  `readtime` bigint unsigned NOT NULL DEFAULT '0',
  `provider` varchar(20) NOT NULL DEFAULT 'goeasy',
  `provider_message_id` varchar(120) NOT NULL DEFAULT '',
  `extra` longtext,
  `createtime` bigint unsigned NOT NULL DEFAULT '0',
  `updatetime` bigint unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_sender_client` (`from_id`, `client_msg_id`),
  KEY `idx_conversation_id` (`conversation_key`, `id`),
  KEY `idx_conversation_time` (`conversation_key`, `createtime`, `id`),
  KEY `idx_chat_message_sync` (`conversation_key`, `updatetime`, `id`),
  KEY `idx_to_read` (`to_id`, `is_read`, `status`),
  KEY `idx_from_to` (`from_id`, `to_id`),
  KEY `idx_provider_message` (`provider`, `provider_message_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `py_chat_conversation` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint unsigned NOT NULL DEFAULT '0',
  `peer_id` bigint unsigned NOT NULL DEFAULT '0',
  `last_message_id` bigint unsigned NOT NULL DEFAULT '0',
  `last_message_type` varchar(30) NOT NULL DEFAULT '',
  `last_message_payload` longtext,
  `last_message_content` varchar(1000) NOT NULL DEFAULT '',
  `last_message_time` bigint unsigned NOT NULL DEFAULT '0',
  `unread_count` int unsigned NOT NULL DEFAULT '0',
  `status` varchar(20) NOT NULL DEFAULT 'normal',
  `createtime` bigint unsigned NOT NULL DEFAULT '0',
  `updatetime` bigint unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_user_peer` (`user_id`, `peer_id`),
  KEY `idx_user_time` (`user_id`, `last_message_time`),
  KEY `idx_peer` (`peer_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `py_user_push_device` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint unsigned NOT NULL DEFAULT '0',
  `client_id` varchar(128) NOT NULL DEFAULT '',
  `platform` varchar(20) NOT NULL DEFAULT 'android',
  `device_model` varchar(120) NOT NULL DEFAULT '',
  `os_name` varchar(50) NOT NULL DEFAULT '',
  `os_version` varchar(80) NOT NULL DEFAULT '',
  `app_version` varchar(50) NOT NULL DEFAULT '',
  `status` varchar(20) NOT NULL DEFAULT 'normal',
  `createtime` int unsigned NOT NULL DEFAULT '0',
  `updatetime` int unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_client_id` (`client_id`),
  KEY `idx_user_status` (`user_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `py_chat_delivery_log` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `message_id` bigint unsigned NOT NULL DEFAULT '0',
  `from_id` bigint unsigned NOT NULL DEFAULT '0',
  `to_id` bigint unsigned NOT NULL DEFAULT '0',
  `provider` varchar(20) NOT NULL DEFAULT '',
  `provider_epoch` bigint unsigned NOT NULL DEFAULT '0',
  `channel` varchar(30) NOT NULL DEFAULT '',
  `event_type` varchar(30) NOT NULL DEFAULT 'message',
  `status` varchar(20) NOT NULL DEFAULT 'pending',
  `error_code` varchar(80) NOT NULL DEFAULT '',
  `error_message` varchar(1000) NOT NULL DEFAULT '',
  `request_payload` longtext,
  `response_payload` longtext,
  `createtime` bigint unsigned NOT NULL DEFAULT '0',
  `updatetime` bigint unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  KEY `idx_message_channel` (`message_id`, `channel`),
  KEY `idx_delivery_provider_epoch` (`provider`, `provider_epoch`, `channel`, `event_type`, `status`, `createtime`),
  KEY `idx_to_status` (`to_id`, `status`),
  KEY `idx_time` (`createtime`),
  KEY `idx_delivery_log_cleanup` (`createtime`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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

INSERT INTO `py_config` (`name`, `group`, `title`, `tip`, `type`, `visible`, `value`, `content`, `rule`, `extend`, `setting`)
SELECT 'im_realtime_provider_state', 'user', 'IM通道切换状态', '系统内部状态，请勿手工修改。', 'string', '', 'active', '', '', '', ''
WHERE NOT EXISTS (SELECT 1 FROM `py_config` WHERE `name` = 'im_realtime_provider_state');
INSERT INTO `py_config` (`name`, `group`, `title`, `tip`, `type`, `visible`, `value`, `content`, `rule`, `extend`, `setting`)
SELECT 'im_realtime_provider_switch_started_at', 'user', 'IM通道切换开始时间', '系统内部状态，请勿手工修改。', 'number', '', '0', '', 'digits', '', ''
WHERE NOT EXISTS (SELECT 1 FROM `py_config` WHERE `name` = 'im_realtime_provider_switch_started_at');
INSERT INTO `py_config` (`name`, `group`, `title`, `tip`, `type`, `visible`, `value`, `content`, `rule`, `extend`, `setting`)
SELECT 'im_realtime_provider_pending', 'user', 'IM待切换通道', '系统内部状态，请勿手工修改。', 'string', '', '', '', '', '', ''
WHERE NOT EXISTS (SELECT 1 FROM `py_config` WHERE `name` = 'im_realtime_provider_pending');
INSERT INTO `py_config` (`name`, `group`, `title`, `tip`, `type`, `visible`, `value`, `content`, `rule`, `extend`, `setting`)
SELECT 'im_realtime_provider_previous', 'user', 'IM前一通道', '系统内部状态，请勿手工修改。', 'string', '', 'goeasy', '', '', '', ''
WHERE NOT EXISTS (SELECT 1 FROM `py_config` WHERE `name` = 'im_realtime_provider_previous');
INSERT INTO `py_config` (`name`, `group`, `title`, `tip`, `type`, `visible`, `value`, `content`, `rule`, `extend`, `setting`)
SELECT 'im_realtime_provider_probe_status', 'user', 'IM通道探测状态', '系统内部状态，请勿手工修改。', 'string', '', 'unknown', '', '', '', ''
WHERE NOT EXISTS (SELECT 1 FROM `py_config` WHERE `name` = 'im_realtime_provider_probe_status');
INSERT INTO `py_config` (`name`, `group`, `title`, `tip`, `type`, `visible`, `value`, `content`, `rule`, `extend`, `setting`)
SELECT 'im_realtime_provider_probe_at', 'user', 'IM通道探测时间', '系统内部状态，请勿手工修改。', 'number', '', '0', '', 'digits', '', ''
WHERE NOT EXISTS (SELECT 1 FROM `py_config` WHERE `name` = 'im_realtime_provider_probe_at');
INSERT INTO `py_config` (`name`, `group`, `title`, `tip`, `type`, `visible`, `value`, `content`, `rule`, `extend`, `setting`)
SELECT 'im_realtime_provider_probe_latency_ms', 'user', 'IM通道探测耗时', '系统内部状态，请勿手工修改。', 'number', '', '0', '', 'digits', '', ''
WHERE NOT EXISTS (SELECT 1 FROM `py_config` WHERE `name` = 'im_realtime_provider_probe_latency_ms');
INSERT INTO `py_config` (`name`, `group`, `title`, `tip`, `type`, `visible`, `value`, `content`, `rule`, `extend`, `setting`)
SELECT 'im_realtime_provider_probe_error', 'user', 'IM通道探测错误', '系统内部状态，请勿手工修改。', 'string', '', '', '', '', '', ''
WHERE NOT EXISTS (SELECT 1 FROM `py_config` WHERE `name` = 'im_realtime_provider_probe_error');
INSERT INTO `py_config` (`name`, `group`, `title`, `tip`, `type`, `visible`, `value`, `content`, `rule`, `extend`, `setting`)
SELECT 'im_realtime_provider_epoch', 'user', 'IM通道配置版本', '系统内部版本，请勿手工修改。', 'number', '', '1', '', 'digits', '', ''
WHERE NOT EXISTS (SELECT 1 FROM `py_config` WHERE `name` = 'im_realtime_provider_epoch');
INSERT INTO `py_config` (`name`, `group`, `title`, `tip`, `type`, `visible`, `value`, `content`, `rule`, `extend`, `setting`)
SELECT 'im_realtime_provider_changed_at', 'user', 'IM通道修改时间', '系统内部状态，请勿手工修改。', 'number', '', '0', '', 'digits', '', ''
WHERE NOT EXISTS (SELECT 1 FROM `py_config` WHERE `name` = 'im_realtime_provider_changed_at');
INSERT INTO `py_config` (`name`, `group`, `title`, `tip`, `type`, `visible`, `value`, `content`, `rule`, `extend`, `setting`)
SELECT 'im_realtime_provider_last_error', 'user', 'IM通道最近错误', '系统内部状态，请勿手工修改。', 'string', '', '', '', '', '', ''
WHERE NOT EXISTS (SELECT 1 FROM `py_config` WHERE `name` = 'im_realtime_provider_last_error');

INSERT INTO `py_config` (`name`, `group`, `title`, `tip`, `type`, `visible`, `value`, `content`, `rule`, `extend`, `setting`)
SELECT 'im_realtime_provider', 'user', 'IM实时通道', '只切换实时投递通道，不影响聊天消息入库。self=自建WebSocket，hybrid=双通道灰度，goeasy=GoEasy。', 'radio', '', 'goeasy', '{"self":"自建WebSocket","hybrid":"双通道灰度","goeasy":"GoEasy"}', '', '', ''
WHERE EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'py_config')
  AND NOT EXISTS (SELECT 1 FROM `py_config` WHERE `name` = 'im_realtime_provider');

INSERT INTO `py_config` (`name`, `group`, `title`, `tip`, `type`, `visible`, `value`, `content`, `rule`, `extend`, `setting`)
SELECT 'goeasy_rest_host', 'user', 'GoEasy REST Host', 'GoEasy服务端REST地址，新加坡默认 rest-singapore.goeasy.io。', 'string', '', 'rest-singapore.goeasy.io', '', '', '', ''
WHERE EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'py_config')
  AND NOT EXISTS (SELECT 1 FROM `py_config` WHERE `name` = 'goeasy_rest_host');

INSERT INTO `py_config` (`name`, `group`, `title`, `tip`, `type`, `visible`, `value`, `content`, `rule`, `extend`, `setting`)
SELECT 'goeasy_rest_appkey', 'user', 'GoEasy REST AppKey', '用于后端服务端投递GoEasy消息。为空时GoEasy投递会失败，但不会影响消息落库。', 'password', '', '', '', '', '', ''
WHERE EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'py_config')
  AND NOT EXISTS (SELECT 1 FROM `py_config` WHERE `name` = 'goeasy_rest_appkey');

INSERT INTO `py_config` (`name`, `group`, `title`, `tip`, `type`, `visible`, `value`, `content`, `rule`, `extend`, `setting`)
SELECT 'goeasy_client_host', 'user', 'GoEasy客户端Host', '与GoEasy应用所属区域保持一致。', 'string', '', 'singapore.goeasy.io', '', '', '', ''
WHERE NOT EXISTS (SELECT 1 FROM `py_config` WHERE `name` = 'goeasy_client_host');

INSERT INTO `py_config` (`name`, `group`, `title`, `tip`, `type`, `visible`, `value`, `content`, `rule`, `extend`, `setting`)
SELECT 'goeasy_client_appkey', 'user', 'GoEasy客户端AppKey', '仅填写Common Key。', 'password', '', '', '', '', '', ''
WHERE NOT EXISTS (SELECT 1 FROM `py_config` WHERE `name` = 'goeasy_client_appkey');

INSERT INTO `py_config` (`name`, `group`, `title`, `tip`, `type`, `visible`, `value`, `content`, `rule`, `extend`, `setting`)
SELECT 'goeasy_user_secret', 'user', 'GoEasy用户身份密钥', '至少32位随机字符，配置后不要随意更换。', 'password', '', '', '', '', '', ''
WHERE NOT EXISTS (SELECT 1 FROM `py_config` WHERE `name` = 'goeasy_user_secret');

INSERT INTO `py_config` (`name`, `group`, `title`, `tip`, `type`, `visible`, `value`, `content`, `rule`, `extend`, `setting`)
SELECT 'goeasy_otp_secret', 'user', 'GoEasy Professional Secret Key', '控制台Professional keys中的16字符Secret key，仅服务端生成OTP。', 'password', '', '', '', '', '', ''
WHERE NOT EXISTS (SELECT 1 FROM `py_config` WHERE `name` = 'goeasy_otp_secret');

INSERT INTO `py_config` (`name`, `group`, `title`, `tip`, `type`, `visible`, `value`, `content`, `rule`, `extend`, `setting`)
SELECT 'goeasy_identity_mode', 'user', 'GoEasy接收身份模式', '正式主通道使用设备级身份；切换前必须发布并覆盖Android 106。', 'radio', '', 'device', '{"account":"旧版账号身份(仅迁移)","device":"设备级身份(正式推荐)"}', '', '', ''
WHERE NOT EXISTS (SELECT 1 FROM `py_config` WHERE `name` = 'goeasy_identity_mode');

INSERT INTO `py_config` (`name`, `group`, `title`, `tip`, `type`, `visible`, `value`, `content`, `rule`, `extend`, `setting`)
SELECT 'goeasy_identity_verified_at', 'user', 'GoEasy身份验收时间', '系统内部状态，请勿手工修改。', 'string', '', '0', '', '', '', ''
WHERE NOT EXISTS (SELECT 1 FROM `py_config` WHERE `name` = 'goeasy_identity_verified_at');

INSERT INTO `py_config` (`name`, `group`, `title`, `tip`, `type`, `visible`, `value`, `content`, `rule`, `extend`, `setting`)
SELECT 'goeasy_identity_verified_epoch', 'user', 'GoEasy身份验收Epoch', '系统内部状态，请勿手工修改。', 'string', '', '0', '', '', '', ''
WHERE NOT EXISTS (SELECT 1 FROM `py_config` WHERE `name` = 'goeasy_identity_verified_epoch');

INSERT INTO `py_config` (`name`, `group`, `title`, `tip`, `type`, `visible`, `value`, `content`, `rule`, `extend`, `setting`)
SELECT 'goeasy_identity_verified_fingerprint', 'user', 'GoEasy身份验收配置指纹', '系统内部状态，请勿手工修改。', 'string', '', '', '', '', '', ''
WHERE NOT EXISTS (SELECT 1 FROM `py_config` WHERE `name` = 'goeasy_identity_verified_fingerprint');

INSERT INTO `py_config` (`name`, `group`, `title`, `tip`, `type`, `visible`, `value`, `content`, `rule`, `extend`, `setting`)
SELECT 'goeasy_identity_verification_evidence', 'user', 'GoEasy身份验收证据', '系统内部状态，请勿手工修改。', 'string', '', '', '', '', '', ''
WHERE NOT EXISTS (SELECT 1 FROM `py_config` WHERE `name` = 'goeasy_identity_verification_evidence');

INSERT INTO `py_config` (`name`, `group`, `title`, `tip`, `type`, `visible`, `value`, `content`, `rule`, `extend`, `setting`) VALUES
('goeasy_promotion_completed_at', 'user', 'GoEasy晋级完成时间', '系统内部状态，请勿手工修改。', 'string', '', '0', '', '', '', ''),
('goeasy_promotion_source_epoch', 'user', 'GoEasy晋级来源Epoch', '系统内部状态，请勿手工修改。', 'string', '', '0', '', '', '', ''),
('goeasy_promotion_target_epoch', 'user', 'GoEasy晋级目标Epoch', '系统内部状态，请勿手工修改。', 'string', '', '0', '', '', '', ''),
('goeasy_promotion_fingerprint', 'user', 'GoEasy晋级配置指纹', '系统内部状态，请勿手工修改。', 'string', '', '', '', '', '', '')
ON DUPLICATE KEY UPDATE `name` = VALUES(`name`);

INSERT INTO `py_config` (`name`, `group`, `title`, `tip`, `type`, `visible`, `value`, `content`, `rule`, `extend`, `setting`)
SELECT 'media_allowed_hosts', 'user', '聊天媒体允许域名', '多个域名用英文逗号分隔，不要填写协议。', 'string', '', '', '', '', '', ''
WHERE NOT EXISTS (SELECT 1 FROM `py_config` WHERE `name` = 'media_allowed_hosts');

INSERT INTO `py_config` (`name`, `group`, `title`, `tip`, `type`, `visible`, `value`, `content`, `rule`, `extend`, `setting`)
SELECT 'chat_send_rate_limit', 'user', '每秒聊天发送上限', '单用户每秒最大消息条数。', 'number', '', '10', '', 'digits', '', ''
WHERE NOT EXISTS (SELECT 1 FROM `py_config` WHERE `name` = 'chat_send_rate_limit');

INSERT INTO `py_config` (`name`, `group`, `title`, `tip`, `type`, `visible`, `value`, `content`, `rule`, `extend`, `setting`)
SELECT 'chat_recall_seconds', 'user', '消息撤回时限/秒', '默认120秒。', 'number', '', '120', '', 'digits', '', ''
WHERE NOT EXISTS (SELECT 1 FROM `py_config` WHERE `name` = 'chat_recall_seconds');

INSERT INTO `py_config` (`name`, `group`, `title`, `tip`, `type`, `visible`, `value`, `content`, `rule`, `extend`, `setting`)
SELECT 'chat_forbidden_words', 'user', '聊天禁词', '多个词用英文逗号分隔。', 'text', '', '', '', '', '', ''
WHERE NOT EXISTS (SELECT 1 FROM `py_config` WHERE `name` = 'chat_forbidden_words');

INSERT INTO `py_config` (`name`, `group`, `title`, `tip`, `type`, `visible`, `value`, `content`, `rule`, `extend`, `setting`)
SELECT 'upload_storage_provider', 'user', '上传存储通道', '控制 common/upload 新上传文件的存储位置。oss=阿里云OSS，local=服务器本地/uploads；只影响新上传，不迁移历史附件。', 'radio', '', 'oss', '{"oss":"阿里云OSS","local":"本地存储"}', '', '', ''
WHERE EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'py_config')
  AND NOT EXISTS (SELECT 1 FROM `py_config` WHERE `name` = 'upload_storage_provider');

INSERT INTO `py_config` (`name`, `group`, `title`, `tip`, `type`, `visible`, `value`, `content`, `rule`, `extend`, `setting`)
SELECT 'upload_rate_limit', 'user', '每分钟上传次数', '单用户每分钟最大上传请求数。', 'number', '', '20', '', 'digits', '', ''
WHERE NOT EXISTS (SELECT 1 FROM `py_config` WHERE `name` = 'upload_rate_limit');

INSERT INTO `py_config` (`name`, `group`, `title`, `tip`, `type`, `visible`, `value`, `content`, `rule`, `extend`, `setting`)
SELECT 'upload_daily_quota_mb', 'user', '每日上传配额/MB', '单用户每日上传总量上限。', 'number', '', '1024', '', 'digits', '', ''
WHERE NOT EXISTS (SELECT 1 FROM `py_config` WHERE `name` = 'upload_daily_quota_mb');
