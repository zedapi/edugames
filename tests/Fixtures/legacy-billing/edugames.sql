CREATE TABLE `payments` (
  `id` int(10) UNSIGNED NOT NULL,
  `user_id` int(10) UNSIGNED NOT NULL,
  `created_by` int(10) UNSIGNED DEFAULT NULL,
  `updated_by` int(10) UNSIGNED DEFAULT NULL,
  `plan_id` int(11) DEFAULT NULL,
  `amount` int(10) UNSIGNED NOT NULL,
  `method` enum('cash','click','payme','card','transfer','other','admin','paynet','global_pay') NOT NULL DEFAULT 'card',
  `status` enum('pending','paid','failed','refunded','canceled','free') NOT NULL DEFAULT 'paid',
  `note` varchar(255) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `provider` varchar(32) DEFAULT NULL,
  `external_transaction_id` varchar(64) DEFAULT NULL
);

INSERT INTO `payments` (`id`, `user_id`, `created_by`, `updated_by`, `plan_id`, `amount`, `method`, `status`, `note`, `created_at`, `updated_at`, `provider`, `external_transaction_id`) VALUES
(1, 1, NULL, NULL, 2, 29000, 'click', 'paid', 'Click purchase', '2026-02-01 10:00:00', '2026-02-01 10:05:00', NULL, NULL),
(2, 2, NULL, NULL, NULL, 0, 'admin', 'free', 'Free grant', '2026-02-02 10:00:00', '2026-02-02 10:05:00', NULL, NULL),
(3, 1, NULL, NULL, 4, 199000, 'admin', 'paid', 'Manual admin record', '2026-02-03 10:00:00', '2026-02-03 10:05:00', NULL, NULL),
(4, 2, NULL, NULL, 2, 29000, 'paynet', 'pending', 'Awaiting paynet', '2026-02-04 10:00:00', '2026-02-04 10:05:00', NULL, NULL),
(5, 1, NULL, NULL, 3, 69000, 'global_pay', 'paid', 'Global pay purchase', '2026-02-05 10:00:00', '2026-02-05 10:05:00', NULL, NULL);

CREATE TABLE `payment_intents` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `token` varchar(64) NOT NULL,
  `user_id` int(10) UNSIGNED NOT NULL,
  `plan_id` int(10) UNSIGNED NOT NULL,
  `promo_id` bigint(20) UNSIGNED DEFAULT NULL,
  `promo_code` varchar(16) DEFAULT NULL,
  `amount_original` decimal(18,2) NOT NULL DEFAULT 0.00,
  `discount_percent` tinyint(3) UNSIGNED NOT NULL DEFAULT 0,
  `discount_amount` decimal(18,2) NOT NULL DEFAULT 0.00,
  `amount_final` decimal(18,2) NOT NULL DEFAULT 0.00,
  `status` enum('pending','confirmed','expired','cancelled') NOT NULL DEFAULT 'pending',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `expires_at` datetime DEFAULT NULL,
  `confirmed_at` datetime DEFAULT NULL,
  `payment_id` bigint(20) UNSIGNED DEFAULT NULL
);

INSERT INTO `payment_intents` (`id`, `token`, `user_id`, `plan_id`, `promo_id`, `promo_code`, `amount_original`, `discount_percent`, `discount_amount`, `amount_final`, `status`, `created_at`, `expires_at`, `confirmed_at`, `payment_id`) VALUES
(10, 'tok-confirmed', 1, 3, 1, 'RAMADAN2026', 69000.00, 10, 6900.00, 62100.00, 'confirmed', '2026-02-05 10:00:00', '2026-02-05 10:10:00', '2026-02-05 10:06:00', NULL),
(11, 'tok-pending', 2, 2, NULL, NULL, 29000.00, 0, 0.00, 29000.00, 'pending', '2026-02-06 10:00:00', '2026-02-06 10:10:00', NULL, NULL),
(12, 'tok-orphan', 999, 3, NULL, NULL, 50000.00, 0, 0.00, 50000.00, 'pending', '2026-02-07 10:00:00', '2026-02-07 10:10:00', NULL, NULL);

CREATE TABLE `click_shop_transactions` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `click_trans_id` bigint(20) DEFAULT NULL,
  `click_paydoc_id` bigint(20) NOT NULL,
  `attempt_trans_id` bigint(20) DEFAULT NULL,
  `service_id` int(11) NOT NULL,
  `merchant_trans_id` varchar(128) NOT NULL,
  `merchant_prepare_id` bigint(20) UNSIGNED DEFAULT NULL,
  `merchant_confirm_id` bigint(20) UNSIGNED DEFAULT NULL,
  `amount` decimal(18,2) NOT NULL DEFAULT 0.00,
  `sign_time` datetime DEFAULT NULL,
  `state` enum('prepared','confirmed','cancelled','failed') NOT NULL DEFAULT 'prepared',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
);

INSERT INTO `click_shop_transactions` (`id`, `click_trans_id`, `click_paydoc_id`, `attempt_trans_id`, `service_id`, `merchant_trans_id`, `merchant_prepare_id`, `merchant_confirm_id`, `amount`, `sign_time`, `state`, `created_at`, `updated_at`) VALUES
(20, 3511227612, 4786201276, NULL, 94837, 'user-1', 1, 1, 29000.00, '2026-02-01 10:04:15', 'confirmed', '2026-02-01 10:04:15', '2026-02-01 10:05:15');

CREATE TABLE `paynet_transactions` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `service_id` int(11) NOT NULL,
  `paynet_transaction_id` bigint(20) NOT NULL,
  `provider_payment_id` bigint(20) UNSIGNED DEFAULT NULL,
  `user_id` int(10) UNSIGNED NOT NULL,
  `amount` int(11) NOT NULL,
  `tariff` varchar(32) DEFAULT NULL,
  `state` enum('performed','canceled') NOT NULL DEFAULT 'performed',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
);

INSERT INTO `paynet_transactions` (`id`, `service_id`, `paynet_transaction_id`, `provider_payment_id`, `user_id`, `amount`, `tariff`, `state`, `created_at`, `updated_at`) VALUES
(30, 94837, 28821029469, 999, 2, 29000, 'plus', 'performed', '2026-02-04 10:40:00', '2026-02-04 10:40:00');

CREATE TABLE `global_pay_transactions` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `user_id` int(10) UNSIGNED NOT NULL,
  `plan_id` int(10) UNSIGNED NOT NULL,
  `payment_intent_id` bigint(20) UNSIGNED DEFAULT NULL,
  `payment_record_id` bigint(20) UNSIGNED DEFAULT NULL,
  `payment_id` bigint(20) UNSIGNED NOT NULL,
  `payment_uuid` varchar(80) DEFAULT NULL,
  `payment_url` varchar(512) DEFAULT NULL,
  `amount` decimal(18,2) NOT NULL DEFAULT 0.00,
  `currency` varchar(8) NOT NULL DEFAULT 'UZS',
  `provider_status` varchar(40) NOT NULL DEFAULT 'pending',
  `local_status` enum('pending','paid','failed','cancelled','expired') NOT NULL DEFAULT 'pending',
  `status_checked_at` datetime DEFAULT NULL,
  `paid_at` datetime DEFAULT NULL,
  `webhook_payload` longtext DEFAULT NULL,
  `status_payload` longtext DEFAULT NULL,
  `note` varchar(255) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
);

INSERT INTO `global_pay_transactions` (`id`, `user_id`, `plan_id`, `payment_intent_id`, `payment_record_id`, `payment_id`, `payment_uuid`, `payment_url`, `amount`, `currency`, `provider_status`, `local_status`, `status_checked_at`, `paid_at`, `webhook_payload`, `status_payload`, `note`, `created_at`, `updated_at`) VALUES
(40, 1, 3, NULL, NULL, 5834, 'ec778646-470b-4e9b-bbd4-67c74a8a8576', 'https://checkout.uz/pay/ec778646-470b-4e9b-bbd4-67c74a8a8576', 69000.00, 'UZS', 'paid', 'paid', '2026-02-05 10:06:30', '2026-02-05 10:06:00', '{\"event\":\"payment_confirmed\"}', '{\"status\":\"paid\"}', 'Global Pay to\'lovi yaratildi.', '2026-02-05 10:00:30', '2026-02-05 10:06:30');

CREATE TABLE `withdrawals` (
  `id` int(11) NOT NULL,
  `amount` decimal(10,2) NOT NULL,
  `description` text DEFAULT NULL,
  `created_at` datetime NOT NULL
);

INSERT INTO `withdrawals` (`id`, `amount`, `description`, `created_at`) VALUES
(50, 50000.00, 'Card 8600123412341234 payout', '2026-02-07 10:00:00');
