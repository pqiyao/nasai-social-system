-- APP version release and localized update notice tables.
-- Back up the target database before applying this patch.

CREATE TABLE IF NOT EXISTS `py_app_release` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `app_id` varchar(64) NOT NULL DEFAULT '' COMMENT 'DCloud AppID',
  `package_name` varchar(128) NOT NULL DEFAULT '' COMMENT 'Android package name or iOS bundle id',
  `platform` enum('android','ios') NOT NULL DEFAULT 'android' COMMENT 'Client platform',
  `channel` varchar(32) NOT NULL DEFAULT 'official' COMMENT 'Distribution channel',
  `version_name` varchar(32) NOT NULL DEFAULT '' COMMENT 'Display version',
  `version_code` int unsigned NOT NULL DEFAULT 0 COMMENT 'Comparable integer build number',
  `min_supported_version_code` int unsigned NOT NULL DEFAULT 0 COMMENT 'Clients below this build must update',
  `update_mode` enum('optional','force') NOT NULL DEFAULT 'optional' COMMENT 'Update policy',
  `allow_ignore` tinyint unsigned NOT NULL DEFAULT 1 COMMENT 'Allow ignoring this optional release',
  `remind_after_hours` int unsigned NOT NULL DEFAULT 24 COMMENT 'Snooze duration in hours',
  `download_strategy` enum('store','browser') NOT NULL DEFAULT 'store' COMMENT 'Open an app store or HTTPS APK page',
  `download_url` varchar(500) NOT NULL DEFAULT '' COMMENT 'HTTPS update URL',
  `package_size` bigint unsigned NOT NULL DEFAULT 0 COMMENT 'Package size in bytes',
  `file_sha256` char(64) NOT NULL DEFAULT '' COMMENT 'APK SHA-256 for browser distribution',
  `policy_revision` int unsigned NOT NULL DEFAULT 1 COMMENT 'Invalidates old ignore decisions when policy changes',
  `status` enum('draft','published','disabled') NOT NULL DEFAULT 'draft' COMMENT 'Release status',
  `publish_at` bigint unsigned DEFAULT NULL COMMENT 'Unix timestamp when this release becomes visible',
  `createtime` bigint unsigned DEFAULT NULL,
  `updatetime` bigint unsigned DEFAULT NULL,
  `weigh` int NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_app_release_build` (`app_id`,`package_name`,`platform`,`channel`,`version_code`),
  KEY `idx_app_release_lookup` (`status`,`platform`,`channel`,`version_code`,`publish_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='APP version releases';

CREATE TABLE IF NOT EXISTS `py_app_release_locale` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `release_id` int unsigned NOT NULL,
  `locale` varchar(16) NOT NULL DEFAULT 'zh-cn',
  `title` varchar(80) NOT NULL DEFAULT '',
  `release_notes` text NOT NULL COMMENT 'One release-note item per line',
  `createtime` bigint unsigned DEFAULT NULL,
  `updatetime` bigint unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_app_release_locale` (`release_id`,`locale`),
  KEY `idx_app_release_locale_release` (`release_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Localized APP update notices';

-- Reuse the existing FastAdmin version menu path so current bookmarks and code keep working.
UPDATE `py_auth_rule`
SET `title` = 'APP版本发布', `ismenu` = 1, `status` = 'normal', `updatetime` = UNIX_TIMESTAMP()
WHERE `name` = 'version';

INSERT INTO `py_auth_rule`
  (`type`,`pid`,`name`,`title`,`icon`,`url`,`condition`,`remark`,`ismenu`,`menutype`,`extend`,`py`,`pinyin`,`createtime`,`updatetime`,`weigh`,`status`)
SELECT
  'file', parent.`id`, 'version/index', '查看版本', 'fa fa-list', '', '', '', 0, NULL, '', 'ckbb', 'chakanbanben', UNIX_TIMESTAMP(), UNIX_TIMESTAMP(), 3, 'normal'
FROM `py_auth_rule` AS parent
WHERE parent.`name` = 'version'
  AND NOT EXISTS (SELECT 1 FROM `py_auth_rule` WHERE `name` = 'version/index')
LIMIT 1;

INSERT INTO `py_auth_rule`
  (`type`,`pid`,`name`,`title`,`icon`,`url`,`condition`,`remark`,`ismenu`,`menutype`,`extend`,`py`,`pinyin`,`createtime`,`updatetime`,`weigh`,`status`)
SELECT
  'file', parent.`id`, 'version/add', '新增版本', 'fa fa-plus', '', '', '', 0, NULL, '', 'xzbb', 'xinzengbanben', UNIX_TIMESTAMP(), UNIX_TIMESTAMP(), 2, 'normal'
FROM `py_auth_rule` AS parent
WHERE parent.`name` = 'version'
  AND NOT EXISTS (SELECT 1 FROM `py_auth_rule` WHERE `name` = 'version/add')
LIMIT 1;

INSERT INTO `py_auth_rule`
  (`type`,`pid`,`name`,`title`,`icon`,`url`,`condition`,`remark`,`ismenu`,`menutype`,`extend`,`py`,`pinyin`,`createtime`,`updatetime`,`weigh`,`status`)
SELECT
  'file', parent.`id`, 'version/edit', '编辑版本', 'fa fa-pencil', '', '', '', 0, NULL, '', 'bjbb', 'bianjibanben', UNIX_TIMESTAMP(), UNIX_TIMESTAMP(), 1, 'normal'
FROM `py_auth_rule` AS parent
WHERE parent.`name` = 'version'
  AND NOT EXISTS (SELECT 1 FROM `py_auth_rule` WHERE `name` = 'version/edit')
LIMIT 1;
