SET NAMES utf8mb4;

INSERT INTO `py_config` (`name`, `group`, `title`, `tip`, `type`, `visible`, `value`, `content`, `rule`, `extend`, `setting`)
SELECT
    'register_photo_min_count',
    'user',
    CONVERT(0xe6b3a8e5868ce69c80e5b091e785a7e78987e695b0 USING utf8mb4),
    CONVERT(0xe6b3a8e5868ce5ae8ce59684e8b584e69699e697b6e887b3e5b091e99c80e8a681e4b88ae4bca0e587a0e5bca0e785a7e78987 USING utf8mb4),
    'number',
    '',
    '3',
    '',
    'digits',
    '',
    '{"table":"","conditions":"","key":"","value":""}'
WHERE NOT EXISTS (
    SELECT 1 FROM `py_config` WHERE `name` = 'register_photo_min_count'
);

UPDATE `py_config`
SET
    `group` = 'user',
    `title` = CONVERT(0xe6b3a8e5868ce69c80e5b091e785a7e78987e695b0 USING utf8mb4),
    `tip` = CONVERT(0xe6b3a8e5868ce5ae8ce59684e8b584e69699e697b6e887b3e5b091e99c80e8a681e4b88ae4bca0e587a0e5bca0e785a7e78987 USING utf8mb4),
    `type` = 'number',
    `rule` = 'digits',
    `value` = IF(`value` IS NULL OR `value` = '', '3', `value`),
    `setting` = '{"table":"","conditions":"","key":"","value":""}'
WHERE `name` = 'register_photo_min_count';
