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
