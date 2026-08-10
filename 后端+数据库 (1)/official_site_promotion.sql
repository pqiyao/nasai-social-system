-- Official website promotion and download analytics.
-- Apply after haiwaishejiao.sql. The script is idempotent for menu records.

CREATE TABLE IF NOT EXISTS `py_promo_event` (
  `id` bigint UNSIGNED NOT NULL AUTO_INCREMENT,
  `event_type` varchar(32) NOT NULL COMMENT 'page_view/android_download_click/android_download_request/h5_open_click',
  `position` varchar(64) NOT NULL DEFAULT 'unknown' COMMENT 'CTA position',
  `visitor_id` varchar(64) NOT NULL COMMENT 'Anonymous browser identifier',
  `channel` varchar(64) NOT NULL DEFAULT 'official',
  `campaign` varchar(64) NOT NULL DEFAULT 'homepage',
  `medium` varchar(32) NOT NULL DEFAULT 'direct',
  `page_url` varchar(500) NOT NULL DEFAULT '',
  `referrer` varchar(500) NOT NULL DEFAULT '',
  `user_agent` varchar(255) NOT NULL DEFAULT '',
  `ip_hash` char(64) NOT NULL DEFAULT '' COMMENT 'One-way IP hash; raw IP is not stored',
  `language` varchar(32) NOT NULL DEFAULT '',
  `screen` varchar(32) NOT NULL DEFAULT '',
  `app_version` varchar(32) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_promo_event_type_time` (`event_type`, `created_at`),
  KEY `idx_promo_channel_time` (`channel`, `created_at`),
  KEY `idx_promo_position_time` (`position`, `created_at`),
  KEY `idx_promo_visitor_time` (`visitor_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Official website promotion events';

-- Managed by FastAdmin > 系统设置 > 客服设置. The website only reads this public image path.
INSERT INTO `py_config`
  (`name`, `group`, `title`, `tip`, `type`, `visible`, `value`, `content`, `rule`, `extend`, `setting`)
SELECT
  'website_customer_qrcode', 'customer_service', '官网客服二维码',
  '官网底部展示的客服二维码，支持 JPG、PNG、WebP 图片。',
  'image', '', '', '', '', '', ''
WHERE NOT EXISTS (
  SELECT 1 FROM `py_config` WHERE `name` = 'website_customer_qrcode'
);

INSERT INTO `py_auth_rule`
(`type`, `pid`, `name`, `title`, `icon`, `url`, `condition`, `remark`, `ismenu`, `menutype`, `extend`, `py`, `pinyin`, `createtime`, `updatetime`, `weigh`, `status`)
SELECT 'file', 0, 'promotion', '官网推广', 'fa fa-line-chart', '', '', '官网访问、下载与渠道统计', 1, NULL, '', 'gwtg', 'guanwangtuiguang', UNIX_TIMESTAMP(), UNIX_TIMESTAMP(), 140, 'normal'
WHERE NOT EXISTS (SELECT 1 FROM `py_auth_rule` WHERE `name` = 'promotion');

INSERT INTO `py_auth_rule`
(`type`, `pid`, `name`, `title`, `icon`, `url`, `condition`, `remark`, `ismenu`, `menutype`, `extend`, `py`, `pinyin`, `createtime`, `updatetime`, `weigh`, `status`)
SELECT 'file', parent.`id`, 'promotion/index', '查看推广统计', 'fa fa-circle-o', '', '', '', 0, NULL, '', '', '', UNIX_TIMESTAMP(), UNIX_TIMESTAMP(), 139, 'normal'
FROM `py_auth_rule` AS parent
WHERE parent.`name` = 'promotion'
  AND NOT EXISTS (SELECT 1 FROM `py_auth_rule` WHERE `name` = 'promotion/index');
