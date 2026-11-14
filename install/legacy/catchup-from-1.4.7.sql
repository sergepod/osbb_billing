-- Таблицы и колонки, появившиеся в Ubilling между версиями 1.4.7 и 1.5.1.
-- Штатные обновления из content/updates/sql начинаются с 1.5.2 и их не содержат.
-- Применять после штатных обновлений: mysql --force <база> < install/legacy/catchup-from-1.4.7.sql

CREATE TABLE IF NOT EXISTS `gr_spec` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `stratid` int(11) NOT NULL,
  `agentid` int(11) NOT NULL,
  `type` varchar(32) NOT NULL,
  `value` int(11) DEFAULT NULL,
  `customdata` text DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;
CREATE TABLE IF NOT EXISTS `ddt_chargeopts` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `tariff` varchar(40) NOT NULL,
  `untilday` int(11) DEFAULT NULL,
  `chargefee` tinyint(4) NOT NULL,
  `absolute` int(11) DEFAULT NULL,
  `creditdays` int(11) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;
CREATE TABLE IF NOT EXISTS `gr_strat` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(64) NOT NULL,
  `useassigns` tinyint(4) NOT NULL DEFAULT 0,
  `primaryagentid` int(11) DEFAULT NULL,
  `maxamount` int(11) DEFAULT NULL,
  `tariff` varchar(64) DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;
CREATE TABLE IF NOT EXISTS `ddt_charges` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `login` varchar(32) NOT NULL,
  `chargedate` date NOT NULL,
  `tariff` varchar(40) NOT NULL,
  `summ` double NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;
ALTER TABLE `wh_out` ADD `netw` tinyint(4) DEFAULT 0;
ALTER TABLE `contrahens_extinfo` ADD `payment_fee_info` varchar(100) DEFAULT NULL;
