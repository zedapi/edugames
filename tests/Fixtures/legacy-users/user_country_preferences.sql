CREATE TABLE `user_country_preferences` (
  `user_id` int(10) UNSIGNED NOT NULL,
  `country_code` char(2) NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp()
);

INSERT INTO `user_country_preferences` (`user_id`, `country_code`, `created_at`, `updated_at`) VALUES
(2, 'DE', '2026-07-02 08:00:00', '2026-07-02 08:00:00'),
(3, 'UZ', '2026-07-03 08:00:00', '2026-07-03 08:00:00'),
(4, 'ES', '2026-07-04 08:00:00', '2026-07-04 08:00:00'),
(5, 'RU', '2026-07-04 08:00:00', '2026-07-04 08:00:00'),
(6, 'AT', '2026-07-04 08:00:00', '2026-07-04 08:00:00'),
(7, 'MX', '2026-07-04 08:00:00', '2026-07-04 08:00:00'),
(999, 'UZ', '2026-07-05 08:00:00', '2026-07-05 08:00:00');
