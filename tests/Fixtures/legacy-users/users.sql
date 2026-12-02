-- Minimal legacy users fixture with multiple INSERT blocks.

CREATE TABLE `users` (
  `id` int(10) UNSIGNED NOT NULL,
  `name` varchar(120) NOT NULL DEFAULT '',
  `username` varchar(60) NOT NULL,
  `email` varchar(255) DEFAULT NULL,
  `email_verified_at` datetime DEFAULT NULL,
  `last_login_at` datetime DEFAULT NULL,
  `last_login_ip` varchar(45) DEFAULT NULL,
  `password_changed_at` datetime DEFAULT NULL,
  `password_hash` varchar(255) NOT NULL,
  `auth_provider` varchar(32) NOT NULL DEFAULT 'password',
  `google_sub` varchar(191) DEFAULT NULL,
  `role` enum('admin','user','seller','operator') NOT NULL DEFAULT 'user',
  `plan_id` int(11) DEFAULT 1,
  `subscription_start` date DEFAULT NULL,
  `subscription_end` date DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp()
);

INSERT INTO `users` (`id`, `name`, `username`, `email`, `email_verified_at`, `last_login_at`, `last_login_ip`, `password_changed_at`, `password_hash`, `auth_provider`, `google_sub`, `role`, `plan_id`, `subscription_start`, `subscription_end`, `created_at`, `updated_at`) VALUES
(1, 'Admin Legacy', 'adminlegacy', NULL, NULL, '2026-07-01 08:00:00', '1.2.3.4', '2026-06-01 10:00:00', '$2y$10$hash1', 'password', NULL, 'admin', NULL, NULL, NULL, '2025-12-01 00:00:00', '2026-07-01 08:00:00'),
(2, 'Google With Sub', 'gwithsub', 'gwithsub@example.com', '2026-07-01 09:00:00', '2026-07-02 08:00:00', '2.3.4.5', NULL, '$2y$10$hash2', 'google', 'google-sub-2', 'user', 6, '2026-06-01', '2026-07-01', '2026-06-01 00:00:00', '2026-07-02 08:00:00');

INSERT INTO `users` (`id`, `name`, `username`, `email`, `email_verified_at`, `last_login_at`, `last_login_ip`, `password_changed_at`, `password_hash`, `auth_provider`, `google_sub`, `role`, `plan_id`, `subscription_start`, `subscription_end`, `created_at`, `updated_at`) VALUES
(3, 'Google Missing Sub', 'gmissingsub', 'gmissingsub@example.com', NULL, NULL, NULL, NULL, '$2y$10$hash3', 'google', NULL, 'user', 6, NULL, NULL, '2026-06-03 00:00:00', '2026-07-03 00:00:00'),
(4, 'No Email User', 'noemailuser', NULL, NULL, '2026-07-04 11:00:00', '4.5.6.7', '2026-06-05 12:00:00', '$2y$10$hash4', 'password', NULL, 'user', NULL, NULL, NULL, '2026-06-04 00:00:00', '2026-07-04 11:00:00');

INSERT INTO `users` (`id`, `name`, `username`, `email`, `email_verified_at`, `last_login_at`, `last_login_ip`, `password_changed_at`, `password_hash`, `auth_provider`, `google_sub`, `role`, `plan_id`, `subscription_start`, `subscription_end`, `created_at`, `updated_at`) VALUES
(5, 'Duplicate Email', 'duplicateemail', 'gwithsub@example.com', NULL, NULL, NULL, NULL, '$2y$10$hash5', 'password', NULL, 'user', 2, '2026-07-01', '2026-08-01', '2026-07-01 00:00:00', '2026-07-01 00:00:00'),
(6, 'Expired Premium', 'expiredpremium', 'expired@example.com', '2026-01-01 00:00:00', NULL, NULL, NULL, '$2y$10$hash6', 'password', NULL, 'user', 3, '2026-01-01', '2026-02-01', '2026-01-01 00:00:00', '2026-02-01 00:00:00'),
(7, 'Gift Without Dates', 'giftwithoutdates', 'gift@example.com', '2026-01-01 00:00:00', NULL, NULL, NULL, '$2y$10$hash7', 'password', NULL, 'user', 5, NULL, NULL, '2026-01-01 00:00:00', '2026-01-01 00:00:00');
