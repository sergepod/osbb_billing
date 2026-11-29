-- Таблицы модуля «ОСББ» для Ubilling.
-- Применяется к базе Ubilling (по умолчанию stg) после штатных дампов.
-- Повторное применение безопасно.

SET NAMES utf8;

CREATE TABLE IF NOT EXISTS `osbb_categories` (
  `id` int NOT NULL AUTO_INCREMENT,
  `code` varchar(20) NOT NULL,
  `name` varchar(100) NOT NULL,
  `service_name` varchar(100) NOT NULL,
  `active` tinyint(1) NOT NULL DEFAULT '1',
  PRIMARY KEY (`id`),
  UNIQUE KEY `code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

INSERT IGNORE INTO `osbb_categories` (`code`, `name`, `service_name`, `active`) VALUES
  ('apt', 'Квартира', 'Квартплата', 1),
  ('commercial', 'Комерційне приміщення', 'Квартплата', 1),
  ('storage', 'Комора на поверсі', 'Оренда комори', 1),
  ('storage_tech', 'Комора на техповерсі', 'Оренда комори', 1);

-- обновление с первой версии: категория «Комора» разделена на две
UPDATE `osbb_categories` SET `name`='Комора на поверсі' WHERE `code`='storage' AND `name`='Комора';

CREATE TABLE IF NOT EXISTS `osbb_premises` (
  `id` int NOT NULL AUTO_INCREMENT,
  `login` varchar(50) NOT NULL,
  `account` varchar(20) DEFAULT NULL,
  `agentid` int NOT NULL,
  `category_id` int NOT NULL,
  `area` decimal(8,2) NOT NULL DEFAULT '0.00',
  `floor` smallint DEFAULT NULL,
  `parent_login` varchar(50) DEFAULT NULL,
  `date_from` date NOT NULL,
  `date_to` date DEFAULT NULL,
  `sms_off` tinyint(1) NOT NULL DEFAULT '0',
  `notify_email` tinyint(1) NOT NULL DEFAULT '1',
  `notify_telegram` tinyint(1) NOT NULL DEFAULT '1',
  `note` varchar(255) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  UNIQUE KEY `login` (`login`),
  UNIQUE KEY `agent_account` (`agentid`, `account`),
  KEY `agentid` (`agentid`),
  KEY `category_id` (`category_id`),
  KEY `parent_login` (`parent_login`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS `osbb_owners` (
  `id` int NOT NULL AUTO_INCREMENT,
  `premise_id` int NOT NULL,
  `name` varchar(255) NOT NULL,
  `share` varchar(20) NOT NULL DEFAULT '',
  `phone` varchar(50) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  KEY `premise_id` (`premise_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS `osbb_rates` (
  `id` int NOT NULL AUTO_INCREMENT,
  `agentid` int NOT NULL,
  `category_id` int NOT NULL,
  `floor_from` smallint DEFAULT NULL,
  `floor_to` smallint DEFAULT NULL,
  `unit` enum('m2','fixed') NOT NULL DEFAULT 'm2',
  `rate` decimal(10,4) NOT NULL,
  `date_from` date NOT NULL,
  PRIMARY KEY (`id`),
  KEY `lookup` (`agentid`, `category_id`, `date_from`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS `osbb_periods` (
  `id` int NOT NULL AUTO_INCREMENT,
  `agentid` int NOT NULL,
  `period` char(7) NOT NULL,
  `status` enum('open','charged','closed') NOT NULL DEFAULT 'open',
  `charged_at` datetime DEFAULT NULL,
  `admin` varchar(50) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  UNIQUE KEY `agent_period` (`agentid`, `period`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- regular_key заполняется только для обычных начислений (период|логин)
-- и не даёт начислить один месяц дважды.
CREATE TABLE IF NOT EXISTS `osbb_charges` (
  `id` int NOT NULL AUTO_INCREMENT,
  `period` char(7) NOT NULL,
  `agentid` int NOT NULL,
  `login` varchar(50) NOT NULL,
  `type` enum('regular','recalc','manual','opening') NOT NULL DEFAULT 'regular',
  `base` decimal(8,2) NOT NULL DEFAULT '0.00',
  `rate` decimal(10,4) NOT NULL DEFAULT '0.0000',
  `amount` decimal(12,2) NOT NULL,
  `note` varchar(255) NOT NULL DEFAULT '',
  `created` datetime NOT NULL,
  `admin` varchar(50) NOT NULL DEFAULT '',
  `regular_key` varchar(70) DEFAULT NULL,
  `applied` tinyint(1) NOT NULL DEFAULT '0',
  `cancelled` tinyint(1) NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `regular_key` (`regular_key`),
  KEY `login` (`login`),
  KEY `agent_period` (`agentid`, `period`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- обновление с первой версии: признак «начисление проведено по балансу»
SET @osbb_col := (SELECT COUNT(*) FROM information_schema.columns
  WHERE table_schema = DATABASE() AND table_name = 'osbb_charges' AND column_name = 'applied');
SET @osbb_sql := IF(@osbb_col = 0,
  'ALTER TABLE `osbb_charges` ADD COLUMN `applied` tinyint(1) NOT NULL DEFAULT 0',
  'SELECT 1');
PREPARE osbb_stmt FROM @osbb_sql;
EXECUTE osbb_stmt;
DEALLOCATE PREPARE osbb_stmt;

CREATE TABLE IF NOT EXISTS `osbb_delivery` (
  `id` int NOT NULL AUTO_INCREMENT,
  `kind` enum('receipt','debt') NOT NULL,
  `period` char(7) NOT NULL DEFAULT '',
  `login` varchar(50) NOT NULL,
  `amount` decimal(12,2) DEFAULT NULL,
  `channel` enum('email','telegram','sms') NOT NULL,
  `status` enum('sent','failed') NOT NULL,
  `sent_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `login` (`login`),
  KEY `kind_period` (`kind`, `period`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- номер лицевого счёта: задаётся вручную, уникален в пределах одного ОСББ
SET @osbb_col := (SELECT COUNT(*) FROM information_schema.columns
  WHERE table_schema = DATABASE() AND table_name = 'osbb_premises' AND column_name = 'account');
SET @osbb_sql := IF(@osbb_col = 0,
  'ALTER TABLE `osbb_premises` ADD COLUMN `account` varchar(20) DEFAULT NULL AFTER `login`, ADD UNIQUE KEY `agent_account` (`agentid`, `account`)',
  'SELECT 1');
PREPARE osbb_stmt FROM @osbb_sql;
EXECUTE osbb_stmt;
DEALLOCATE PREPARE osbb_stmt;

-- обновление с первой версии: счетам вида ls000001 номер берётся из логина
UPDATE `osbb_premises` SET `account` = SUBSTRING(`login`, 3)
  WHERE `account` IS NULL AND `login` REGEXP '^ls[0-9]+$';

-- журнал запросов платёжного модуля ПриватБанка
CREATE TABLE IF NOT EXISTS `osbb_paylog` (
  `id` int NOT NULL AUTO_INCREMENT,
  `date` datetime NOT NULL,
  `ip` varchar(45) NOT NULL DEFAULT '',
  `agentid` int NOT NULL DEFAULT '0',
  `action` varchar(20) NOT NULL DEFAULT '',
  `account` varchar(20) NOT NULL DEFAULT '',
  `amount` varchar(20) NOT NULL DEFAULT '',
  `result` varchar(50) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  KEY `date` (`date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- Идентификатор плательщика для OpenPayz. У помещений ОСББ это «ID ОСББ-номер счёта»,
-- у остальных абонентов — штатное значение CRC32 от логина.
-- Чтобы вернуть штатный вариант:
--   CREATE OR REPLACE VIEW `op_customers` AS SELECT `users`.`login` AS `realid`, CRC32(`users`.`login`) AS `virtualid`
--   FROM `users` LEFT JOIN `op_denied` ON `users`.`login` = `op_denied`.`login` WHERE `op_denied`.`login` IS NULL;
CREATE OR REPLACE VIEW `op_customers` AS
  SELECT `users`.`login` AS `realid`,
    IF(`osbb_premises`.`account` IS NULL OR `osbb_premises`.`account` = '',
       CRC32(`users`.`login`),
       CONCAT(`osbb_premises`.`agentid`, '-', `osbb_premises`.`account`)) AS `virtualid`
  FROM `users`
  LEFT JOIN `op_denied` ON `users`.`login` = `op_denied`.`login`
  LEFT JOIN `osbb_premises` ON `users`.`login` = `osbb_premises`.`login`
  WHERE `op_denied`.`login` IS NULL;

-- признак «отменено»: ставится отменённому начислению и его сторнирующей строке,
-- чтобы они не показывались в квитанции и в отчёте по начислениям
SET @osbb_col := (SELECT COUNT(*) FROM information_schema.columns
  WHERE table_schema = DATABASE() AND table_name = 'osbb_charges' AND column_name = 'cancelled');
SET @osbb_sql := IF(@osbb_col = 0,
  'ALTER TABLE `osbb_charges` ADD COLUMN `cancelled` tinyint(1) NOT NULL DEFAULT 0',
  'SELECT 1');
PREPARE osbb_stmt FROM @osbb_sql;
EXECUTE osbb_stmt;
DEALLOCATE PREPARE osbb_stmt;

-- обновление с предыдущей версии: пометить уже отменённые начисления
UPDATE `osbb_charges` SET `cancelled` = 1
  WHERE `cancelled` = 0 AND `type` = 'regular' AND `regular_key` IS NULL;
UPDATE `osbb_charges` SET `cancelled` = 1
  WHERE `cancelled` = 0 AND `type` = 'recalc' AND `note` REGEXP ' #[0-9]+$';

-- настройки оповещений ОСББ
CREATE TABLE IF NOT EXISTS `osbb_agent_settings` (
  `agentid` int NOT NULL,
  `debt_months` int NOT NULL DEFAULT '2',
  `sms_enabled` tinyint(1) NOT NULL DEFAULT '0',
  `sms_days` varchar(100) NOT NULL DEFAULT '10',
  `sms_template` text,
  `email_enabled` tinyint(1) NOT NULL DEFAULT '0',
  `telegram_enabled` tinyint(1) NOT NULL DEFAULT '0',
  `privat_token` varchar(128) NOT NULL DEFAULT '',
  PRIMARY KEY (`agentid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- согласие жильца получать квитанции по почте и в Telegram
SET @osbb_col := (SELECT COUNT(*) FROM information_schema.columns
  WHERE table_schema = DATABASE() AND table_name = 'osbb_premises' AND column_name = 'notify_email');
SET @osbb_sql := IF(@osbb_col = 0,
  'ALTER TABLE `osbb_premises` ADD COLUMN `notify_email` tinyint(1) NOT NULL DEFAULT 1, ADD COLUMN `notify_telegram` tinyint(1) NOT NULL DEFAULT 1',
  'SELECT 1');
PREPARE osbb_stmt FROM @osbb_sql;
EXECUTE osbb_stmt;
DEALLOCATE PREPARE osbb_stmt;

-- версия 1.2: сводка, объявления, заявки, документы, опросы, напоминания об оплате

-- журнал доставки: добавлены напоминания и объявления
ALTER TABLE `osbb_delivery` MODIFY `kind` enum('receipt','debt','remind','announce') NOT NULL;

CREATE TABLE IF NOT EXISTS `osbb_community_settings` (
  `agentid` int NOT NULL,
  `debtors_public` tinyint(1) NOT NULL DEFAULT '0',
  `remind_enabled` tinyint(1) NOT NULL DEFAULT '0',
  `remind_day` int NOT NULL DEFAULT '15',
  `contacts` text,
  PRIMARY KEY (`agentid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS `osbb_announcements` (
  `id` int NOT NULL AUTO_INCREMENT,
  `agentid` int NOT NULL,
  `title` varchar(200) NOT NULL,
  `body` text NOT NULL,
  `created_at` datetime NOT NULL,
  `admin` varchar(50) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  KEY `agentid` (`agentid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS `osbb_requests` (
  `id` int NOT NULL AUTO_INCREMENT,
  `agentid` int NOT NULL,
  `login` varchar(50) NOT NULL,
  `body` text NOT NULL,
  `status` enum('new','work','done') NOT NULL DEFAULT 'new',
  `reply` text,
  `created_at` datetime NOT NULL,
  `updated_at` datetime DEFAULT NULL,
  `admin` varchar(50) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  KEY `agent_status` (`agentid`, `status`),
  KEY `login` (`login`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS `osbb_documents` (
  `id` int NOT NULL AUTO_INCREMENT,
  `agentid` int NOT NULL,
  `title` varchar(200) NOT NULL,
  `filename` varchar(100) NOT NULL,
  `origname` varchar(200) NOT NULL DEFAULT '',
  `size` int NOT NULL DEFAULT '0',
  `created_at` datetime NOT NULL,
  `admin` varchar(50) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  KEY `agentid` (`agentid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS `osbb_polls` (
  `id` int NOT NULL AUTO_INCREMENT,
  `agentid` int NOT NULL,
  `title` varchar(200) NOT NULL,
  `body` text,
  `options` text NOT NULL,
  `status` enum('open','closed') NOT NULL DEFAULT 'open',
  `created_at` datetime NOT NULL,
  `closed_at` datetime DEFAULT NULL,
  `admin` varchar(50) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  KEY `agentid` (`agentid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS `osbb_poll_votes` (
  `id` int NOT NULL AUTO_INCREMENT,
  `poll_id` int NOT NULL,
  `login` varchar(50) NOT NULL,
  `option_idx` int NOT NULL,
  `voted_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `poll_login` (`poll_id`, `login`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- версия 1.3: автомобили жильцов и поиск по ним
CREATE TABLE IF NOT EXISTS `osbb_vehicles` (
  `id` int NOT NULL AUTO_INCREMENT,
  `login` varchar(50) NOT NULL,
  `make` varchar(60) NOT NULL DEFAULT '',
  `plate` varchar(20) NOT NULL,
  `plate_norm` varchar(20) NOT NULL,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `login_plate` (`login`, `plate_norm`),
  KEY `plate_norm` (`plate_norm`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- версия 1.4: телефон для связи с владельцем автомобиля (показывается соседям только с его согласия)
SET @osbb_col = (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'osbb_vehicles' AND column_name = 'phone');
SET @osbb_sql = IF(@osbb_col = 0, 'ALTER TABLE `osbb_vehicles` ADD COLUMN `phone` varchar(20) NOT NULL DEFAULT \'\' AFTER `plate_norm`', 'SELECT 1');
PREPARE osbb_stmt FROM @osbb_sql;
EXECUTE osbb_stmt;
DEALLOCATE PREPARE osbb_stmt;

-- версия 1.5: справочник нужных контактов
CREATE TABLE IF NOT EXISTS `osbb_contacts` (
  `id` int NOT NULL AUTO_INCREMENT,
  `agentid` int NOT NULL,
  `category` varchar(80) NOT NULL DEFAULT '',
  `name` varchar(150) NOT NULL,
  `phone` varchar(100) NOT NULL DEFAULT '',
  `note` varchar(250) NOT NULL DEFAULT '',
  `sort` int NOT NULL DEFAULT '100',
  PRIMARY KEY (`id`),
  KEY `agentid` (`agentid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- версия 1.6: банковские выписки и разнесение платежей
CREATE TABLE IF NOT EXISTS `osbb_bank_statements` (
  `id` int NOT NULL AUTO_INCREMENT,
  `agentid` int NOT NULL,
  `filename` varchar(200) NOT NULL DEFAULT '',
  `iban` varchar(40) NOT NULL DEFAULT '',
  `period` varchar(60) NOT NULL DEFAULT '',
  `uploaded_at` datetime NOT NULL,
  `admin` varchar(50) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  KEY `agentid` (`agentid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS `osbb_bank_rows` (
  `id` int NOT NULL AUTO_INCREMENT,
  `statement_id` int NOT NULL,
  `agentid` int NOT NULL,
  `rowkey` varchar(64) NOT NULL,
  `doc_no` varchar(40) NOT NULL DEFAULT '',
  `ref` varchar(60) NOT NULL DEFAULT '',
  `op_date` datetime NOT NULL,
  `amount` decimal(12,2) NOT NULL,
  `purpose` varchar(500) NOT NULL DEFAULT '',
  `payer_name` varchar(200) NOT NULL DEFAULT '',
  `payer_code` varchar(20) NOT NULL DEFAULT '',
  `payer_iban` varchar(40) NOT NULL DEFAULT '',
  `login` varchar(50) NOT NULL DEFAULT '',
  `matched` enum('account','token','apartment','payer','manual','none') NOT NULL DEFAULT 'none',
  `status` enum('new','posted','skipped') NOT NULL DEFAULT 'new',
  `posted_at` datetime DEFAULT NULL,
  `admin` varchar(50) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  UNIQUE KEY `agent_rowkey` (`agentid`, `rowkey`),
  KEY `statement_id` (`statement_id`),
  KEY `login` (`login`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS `osbb_bank_payers` (
  `agentid` int NOT NULL,
  `payer_key` varchar(64) NOT NULL,
  `login` varchar(50) NOT NULL DEFAULT '',
  PRIMARY KEY (`agentid`, `payer_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- версия 1.7: договоры с фиксированной ежемесячной суммой (провайдеры, размещение оборудования)
SET @osbb_col = (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'osbb_premises' AND column_name = 'fixed_fee');
SET @osbb_sql = IF(@osbb_col = 0, 'ALTER TABLE `osbb_premises` ADD COLUMN `fixed_fee` decimal(12,2) NOT NULL DEFAULT 0 AFTER `area`', 'SELECT 1');
PREPARE osbb_stmt FROM @osbb_sql;
EXECUTE osbb_stmt;
DEALLOCATE PREPARE osbb_stmt;

INSERT IGNORE INTO `osbb_categories` (`code`, `name`, `service_name`, `active`) VALUES
  ('contract', 'Договір (фіксована сума)', 'Плата за договором', 1);

-- версия 1.12: мессенджеры жильца (номер телефона есть в Viber, Telegram, WhatsApp)
SET @osbb_col = (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'osbb_premises' AND column_name = 'msg_viber');
SET @osbb_sql = IF(@osbb_col = 0, 'ALTER TABLE `osbb_premises` ADD COLUMN `msg_viber` tinyint(1) NOT NULL DEFAULT 0, ADD COLUMN `msg_telegram` tinyint(1) NOT NULL DEFAULT 0, ADD COLUMN `msg_whatsapp` tinyint(1) NOT NULL DEFAULT 0', 'SELECT 1');
PREPARE osbb_stmt FROM @osbb_sql;
EXECUTE osbb_stmt;
DEALLOCATE PREPARE osbb_stmt;
