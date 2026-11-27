-- phpMyAdmin এ import করুন (SSH/artisan ছাড়া হোস্টিং-এর জন্য)। বারবার চালালেও সমস্যা নেই।
CREATE TABLE IF NOT EXISTS `match_live_states` (
  `id` bigint UNSIGNED NOT NULL AUTO_INCREMENT,
  `match_id` bigint UNSIGNED NOT NULL,
  `batting_side` varchar(10) NOT NULL DEFAULT 'rcb',
  `first_batting_side` varchar(10) DEFAULT NULL,
  `innings_no` tinyint UNSIGNED NOT NULL DEFAULT 1,
  `striker_id` bigint UNSIGNED DEFAULT NULL,
  `non_striker_id` bigint UNSIGNED DEFAULT NULL,
  `bowler_id` bigint UNSIGNED DEFAULT NULL,
  `max_overs` smallint UNSIGNED NOT NULL DEFAULT 15,
  `target` int UNSIGNED DEFAULT NULL,
  `note` varchar(255) DEFAULT NULL,
  `last_token` varchar(64) DEFAULT NULL,
  `version` bigint UNSIGNED NOT NULL DEFAULT 0,
  `snapshot` longtext,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `match_live_states_match_id_unique` (`match_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `match_live_balls` (
  `id` bigint UNSIGNED NOT NULL AUTO_INCREMENT,
  `match_id` bigint UNSIGNED NOT NULL,
  `side` varchar(10) NOT NULL DEFAULT 'rcb',
  `seq` int UNSIGNED NOT NULL,
  `striker_id` bigint UNSIGNED DEFAULT NULL,
  `non_striker_id` bigint UNSIGNED DEFAULT NULL,
  `bowler_id` bigint UNSIGNED DEFAULT NULL,
  `runs_bat` tinyint UNSIGNED NOT NULL DEFAULT 0,
  `extra_type` varchar(5) DEFAULT NULL,
  `extra_runs` tinyint UNSIGNED NOT NULL DEFAULT 0,
  `is_wicket` tinyint(1) NOT NULL DEFAULT 0,
  `wicket_type` varchar(20) DEFAULT NULL,
  `out_id` bigint UNSIGNED DEFAULT NULL,
  `fielder_id` bigint UNSIGNED DEFAULT NULL,
  `comment` varchar(255) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `match_live_balls_match_id_side_seq_index` (`match_id`,`side`,`seq`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_11_26_000001_create_live_scoring_tables', 1 FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE `migration` = '2026_11_26_000001_create_live_scoring_tables');
