CREATE TABLE `subjects` (
  `id` int(10) UNSIGNED NOT NULL,
  `user_id` int(10) UNSIGNED NOT NULL,
  `name` varchar(120) NOT NULL,
  `slug` varchar(120) NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
);

INSERT INTO `subjects` (`id`, `user_id`, `name`, `slug`, `created_at`, `updated_at`) VALUES
(9, 5, 'Matematika', 'matematika', '2025-12-16 08:07:39', '2025-12-16 22:59:05'),
(10, 999, 'Yo\'q foydalanuvchi', 'yog-foydalanuvchi', '2025-12-16 09:07:39', '2025-12-16 22:59:05'),
(11, 5, 'Savolsiz fan', 'savolsiz-fan', '2025-12-16 10:07:39', '2025-12-16 22:59:05'),
(12, 6, 'Noto\'g\'ri savollar', 'notogri-savollar', '2025-12-16 11:07:39', '2025-12-16 22:59:05');

CREATE TABLE `questions` (
  `id` int(10) UNSIGNED NOT NULL,
  `subject_id` int(10) UNSIGNED NOT NULL,
  `question_text` text NOT NULL,
  `option1` text NOT NULL,
  `option2` text NOT NULL,
  `option3` text NOT NULL,
  `option4` text NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
);

INSERT INTO `questions` (`id`, `subject_id`, `question_text`, `option1`, `option2`, `option3`, `option4`, `created_at`, `updated_at`) VALUES
(13, 9, '20+20', '40', '30', '15', '56', '2025-12-16 08:08:18', '2025-12-16 08:08:18'),
(14, 9, '25+26', '51', '52', '54', '53', '2025-12-16 08:08:39', '2025-12-16 08:08:39'),
(15, 10, 'Owner yo\'q savol', 'A', 'B', 'C', 'D', '2025-12-16 08:09:18', '2025-12-16 08:09:18'),
(16, 12, 'Bir xil variantlar', 'X', 'X', 'X', 'X', '2025-12-16 08:10:18', '2025-12-16 08:10:18'),
(17, 77, 'Yetim savol', 'A', 'B', 'C', 'D', '2025-12-16 08:11:18', '2025-12-16 08:11:18');
