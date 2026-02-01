INSERT INTO `py_config` (`name`, `group`, `title`, `tip`, `type`, `visible`, `value`, `content`, `rule`, `extend`, `setting`)
SELECT 'upload_storage_provider', 'user', '上传存储通道', '控制 common/upload 新上传文件的存储位置。oss=阿里云OSS，local=服务器本地/uploads；只影响新上传，不迁移历史附件。', 'radio', '', 'oss', '{"oss":"阿里云OSS","local":"本地存储"}', '', '', ''
WHERE EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'py_config')
  AND NOT EXISTS (SELECT 1 FROM `py_config` WHERE `name` = 'upload_storage_provider');
