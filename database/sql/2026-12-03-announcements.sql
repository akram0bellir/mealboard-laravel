-- Mealboard: announcements a super admin sends; everyone must click "I agree" before using the app.
-- Run once per database.
CREATE TABLE IF NOT EXISTS `announcements` (
  `id` char(15) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `title` varchar(120) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `message` text CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `active` tinyint(1) NOT NULL DEFAULT '1' COMMENT '0 = withdrawn, nobody is asked any more',
  `sent_by` char(15) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'user.id',
  `created` datetime(3) NOT NULL,
  `updated` datetime(3) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_announcements_active` (`active`, `created`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `announcement_acks` (
  `announcement_id` char(15) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `user_id` char(15) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `agreed_at` datetime(3) NOT NULL,
  PRIMARY KEY (`announcement_id`, `user_id`),
  KEY `ix_announcement_acks_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
