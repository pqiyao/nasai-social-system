SET GLOBAL event_scheduler = ON;

DROP EVENT IF EXISTS `ev_cleanup_chat_delivery_log`;

CREATE EVENT `ev_cleanup_chat_delivery_log`
ON SCHEDULE EVERY 1 DAY
STARTS CURRENT_TIMESTAMP + INTERVAL 1 HOUR
DO
  DELETE FROM `py_chat_delivery_log`
  WHERE `createtime` < UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL 30 DAY));
