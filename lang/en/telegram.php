<?php

return [
    'bot' => [
        'linked' => 'Your Telegram account is now connected to EduGames.uz.',
        'already_linked' => 'This EduGames.uz profile is already connected to another Telegram chat. Disconnect it from your profile before connecting again.',
        'invalid_or_expired' => 'This connection request is invalid or has expired. Open your profile on edugames.uz and start the connection again.',
        'private_chat_required' => 'Please connect Telegram notifications from a private chat with the bot.',
        'takeover_refused' => 'This Telegram chat is already connected to another EduGames.uz profile.',
        'too_many_attempts' => 'Too many incorrect attempts. Wait a few minutes, then connect again from your profile on edugames.uz.',
        'unlinked' => 'Telegram notifications have been disconnected for this chat.',
        'welcome' => 'Welcome! In this chat you receive EduGames.uz account notifications: payments, subscription and sign-in alerts.',
        'help' => 'In this chat you receive EduGames.uz account notifications.',
        'status_linked' => 'This chat is connected to :account.',
        'status_unlinked' => 'This chat is not connected. Open your profile on edugames.uz, go to Telegram notifications and press Connect.',
        'status_account_fallback' => 'your EduGames.uz profile',
        'not_a_code' => 'I understand commands only. Send /help to see what this bot can do.',
        'stop_confirm' => 'Send /stop once more within :minutes minutes to disconnect notifications for this chat.',
    ],

    'profile' => [
        'description' => 'EduGames.uz notifications in Telegram: payments, subscription and sign-in alerts. Connect the bot from your profile on edugames.uz.',
        'short_description' => 'EduGames.uz account notifications in Telegram.',
    ],

    'commands' => [
        'start' => 'Start the bot',
        'help' => 'What this bot can do',
        'status' => 'Connection status',
        'stop' => 'Disconnect notifications',
    ],
];
