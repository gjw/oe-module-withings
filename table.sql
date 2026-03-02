CREATE TABLE IF NOT EXISTS `mod_withings_sync`(
  `id` int NOT NULL AUTO_INCREMENT,
  `patient_pid` bigint NOT NULL,
  `withings_userid` varchar(50) DEFAULT NULL,
  `access_token` text,
  `refresh_token` text,
  `token_expires` datetime DEFAULT NULL,
  `last_sync` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_patient_pid` (`patient_pid`)
);
