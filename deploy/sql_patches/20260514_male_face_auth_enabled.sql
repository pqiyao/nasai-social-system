SET NAMES utf8mb4;

INSERT INTO `py_config` (`name`, `group`, `title`, `tip`, `type`, `visible`, `value`, `content`, `rule`, `extend`, `setting`)
SELECT 'female_face_auth_enabled', 'user',
       CONVERT(0xe5a5b3e680a7e79c9fe4babae8a786e9a291e8aea4e8af81 USING utf8mb4),
       CONVERT(0xe5bc80e590afe5908ee5a5b3e680a7e5ae8ce59684e8b584e69699e697b6e5bf85e9a1bbe5bd95e588b6332d35e7a792e6ada3e884b8e8a786e9a291e5b9b6e7ad89e5be85e5908ee58fb0e5aea1e6a0b8efbc9be585b3e997ade5908ee5a5b3e794a8e688b7e8b7b3e8bf87e8a786e9a291e8aea4e8af81e5b9b6e79bb4e68ea5e694bee8a18ce38082 USING utf8mb4),
       'switch', '', '1', '', '', '', ''
WHERE NOT EXISTS (SELECT 1 FROM `py_config` WHERE `name` = 'female_face_auth_enabled');

INSERT INTO `py_config` (`name`, `group`, `title`, `tip`, `type`, `visible`, `value`, `content`, `rule`, `extend`, `setting`)
SELECT 'male_face_auth_enabled', 'user',
       CONVERT(0xe794b7e680a7e79c9fe4babae8a786e9a291e8aea4e8af81 USING utf8mb4),
       CONVERT(0xe5bc80e590afe5908ee794b7e680a7e5ae8ce59684e8b584e69699e697b6e5bf85e9a1bbe5bd95e588b6332d35e7a792e6ada3e884b8e8a786e9a291e5b9b6e7ad89e5be85e5908ee58fb0e5aea1e6a0b8efbc9be585b3e997ade5908ee794b7e794a8e688b7e8b7b3e8bf87e8a786e9a291e8aea4e8af81e5b9b6e79bb4e68ea5e694bee8a18ce38082 USING utf8mb4),
       'switch', '', '0', '', '', '', ''
WHERE NOT EXISTS (SELECT 1 FROM `py_config` WHERE `name` = 'male_face_auth_enabled');

UPDATE `py_config`
SET `group` = 'user',
    `title` = CONVERT(0xe5a5b3e680a7e79c9fe4babae8a786e9a291e8aea4e8af81 USING utf8mb4),
    `tip` = CONVERT(0xe5bc80e590afe5908ee5a5b3e680a7e5ae8ce59684e8b584e69699e697b6e5bf85e9a1bbe5bd95e588b6332d35e7a792e6ada3e884b8e8a786e9a291e5b9b6e7ad89e5be85e5908ee58fb0e5aea1e6a0b8efbc9be585b3e997ade5908ee5a5b3e794a8e688b7e8b7b3e8bf87e8a786e9a291e8aea4e8af81e5b9b6e79bb4e68ea5e694bee8a18ce38082 USING utf8mb4),
    `type` = 'switch'
WHERE `name` = 'female_face_auth_enabled';

UPDATE `py_config`
SET `group` = 'user',
    `title` = CONVERT(0xe794b7e680a7e79c9fe4babae8a786e9a291e8aea4e8af81 USING utf8mb4),
    `tip` = CONVERT(0xe5bc80e590afe5908ee794b7e680a7e5ae8ce59684e8b584e69699e697b6e5bf85e9a1bbe5bd95e588b6332d35e7a792e6ada3e884b8e8a786e9a291e5b9b6e7ad89e5be85e5908ee58fb0e5aea1e6a0b8efbc9be585b3e997ade5908ee794b7e794a8e688b7e8b7b3e8bf87e8a786e9a291e8aea4e8af81e5b9b6e79bb4e68ea5e694bee8a18ce38082 USING utf8mb4),
    `type` = 'switch'
WHERE `name` = 'male_face_auth_enabled';
