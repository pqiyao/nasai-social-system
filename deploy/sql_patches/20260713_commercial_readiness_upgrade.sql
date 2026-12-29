-- Commercial readiness upgrade for the existing py_ database.
-- Back up the database first. Run self_hosted_im.sql before this file if chat tables do not exist.
-- If your table prefix is not py_, replace it before execution.

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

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
-- Resolve duplicates manually before retrying; never delete paid orders automatically.
CALL `commercial_add_index`('py_recharge_order', 'uniq_recharge_order_sn', 'ALTER TABLE `py_recharge_order` ADD UNIQUE KEY `uniq_recharge_order_sn` (`order_sn`)');
CALL `commercial_add_index`('py_recharge_order', 'idx_recharge_paypal_token', 'ALTER TABLE `py_recharge_order` ADD KEY `idx_recharge_paypal_token` (`paypal_token`)');
CALL `commercial_add_index`('py_recharge_order', 'idx_recharge_out_sn', 'ALTER TABLE `py_recharge_order` ADD KEY `idx_recharge_out_sn` (`out_sn`)');
CALL `commercial_add_index`('py_vip_order', 'idx_vip_paypal_token', 'ALTER TABLE `py_vip_order` ADD KEY `idx_vip_paypal_token` (`paypal_token`)');
CALL `commercial_add_index`('py_vip_order', 'idx_vip_out_sn', 'ALTER TABLE `py_vip_order` ADD KEY `idx_vip_out_sn` (`out_sn`)');
CALL `commercial_add_index`('py_visit', 'idx_visit_pair', 'ALTER TABLE `py_visit` ADD KEY `idx_visit_pair` (`from_id`,`to_id`)');
CALL `commercial_add_index`('py_unlock_chat', 'uniq_unlock_chat_pair', 'ALTER TABLE `py_unlock_chat` ADD UNIQUE KEY `uniq_unlock_chat_pair` (`from_id`,`to_id`)');
CALL `commercial_add_index`('py_unlock_weixin', 'uniq_unlock_weixin_pair', 'ALTER TABLE `py_unlock_weixin` ADD UNIQUE KEY `uniq_unlock_weixin_pair` (`from_id`,`to_id`)');
DROP PROCEDURE IF EXISTS `commercial_add_index`;

INSERT IGNORE INTO `py_config` (`name`,`group`,`title`,`tip`,`type`,`visible`,`value`,`content`,`rule`,`extend`,`setting`) VALUES
('im_realtime_provider','user','IM实时通道','goeasy=商用主通道，self=自建备用，hybrid=短期灰度双通道','radio','','goeasy','{"self":"自建WebSocket","hybrid":"双通道灰度","goeasy":"GoEasy"}','','',''),
('goeasy_client_host','user','GoEasy客户端Host','与GoEasy应用所属区域保持一致','string','','singapore.goeasy.io','','','',''),
('goeasy_client_appkey','user','GoEasy客户端AppKey','仅填写Common Key','password','','','','','',''),
('goeasy_rest_host','user','GoEasy REST Host','与GoEasy应用所属区域保持一致','string','','rest-singapore.goeasy.io','','','',''),
('goeasy_rest_appkey','user','GoEasy REST AppKey','仅后端使用，不得下发客户端','password','','','','','',''),
('goeasy_user_secret','user','GoEasy用户身份密钥','至少32位随机字符，配置后不要随意更换','password','','','','','',''),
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

SELECT `status`, COUNT(*) AS total FROM `py_payment_event_log` GROUP BY `status`;
SELECT `status`, COUNT(*) AS total FROM `py_payment_outbox` GROUP BY `status`;
