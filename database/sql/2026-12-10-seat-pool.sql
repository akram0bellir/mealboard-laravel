-- Mealboard: the seat pool. After the booking deadline, someone who booked can "open" their seat and someone who
-- did not book can ask for one. At the closing hour (Settings -> Seat pool) the first seat is given to the first request.
-- Run once per database (and on mealboard_test).
CREATE TABLE IF NOT EXISTS `seat_pool` (
  `id` char(15) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `kind` varchar(8) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'offer | request',
  `user` char(15) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'user.id',
  `day` char(10) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'YYYY-MM-DD of the meal',
  `meal` varchar(10) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'breakfast | lunch | dinner',
  `status` varchar(10) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'waiting' COMMENT 'waiting | matched | unmatched | withdrawn | void',
  `partner` char(15) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'seat_pool.id of the other side of the match',
  `created` datetime(3) NOT NULL,
  `settled` datetime(3) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_seat_pool_queue` (`day`, `meal`, `status`, `kind`, `created`),
  KEY `ix_seat_pool_user` (`user`, `day`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
