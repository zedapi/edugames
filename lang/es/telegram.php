<?php

return [
    'bot' => [
        'linked' => 'Su cuenta de Telegram ya está conectada a EduGames.uz.',
        'already_linked' => 'Este perfil de EduGames.uz ya está conectado a otro chat de Telegram. Desconéctelo desde el perfil antes de volver a conectarlo.',
        'invalid_or_expired' => 'Esta solicitud de conexión no es válida o ha caducado. Abra su perfil en edugames.uz e inicie la conexión de nuevo.',
        'private_chat_required' => 'Conecte las notificaciones de Telegram desde un chat privado con el bot.',
        'takeover_refused' => 'Este chat de Telegram ya está conectado a otro perfil de EduGames.uz.',
        'too_many_attempts' => 'Demasiados intentos incorrectos. Espere unos minutos y vuelva a conectar el chat desde su perfil en edugames.uz.',
        'unlinked' => 'Las notificaciones de Telegram se desconectaron para este chat.',
        'welcome' => 'Le doy la bienvenida. En este chat recibirá las notificaciones de su cuenta de EduGames.uz: pagos, suscripción y avisos de inicio de sesión.',
        'help' => 'En este chat recibirá las notificaciones de su cuenta de EduGames.uz.',
        'status_linked' => 'Este chat está conectado a :account.',
        'status_unlinked' => 'Este chat no está conectado. Abra su perfil en edugames.uz, vaya a las notificaciones de Telegram y pulse «Conectar».',
        'status_account_fallback' => 'su perfil de EduGames.uz',
        'not_a_code' => 'Solo entiendo comandos. Envíe /help para ver qué puede hacer este bot.',
        'stop_confirm' => 'Envíe /stop otra vez en los próximos :minutes minutos para desconectar las notificaciones de este chat.',
    ],

    'profile' => [
        'description' => 'Notificaciones de EduGames.uz en Telegram: pagos, suscripción y avisos de inicio de sesión. Conecte el bot desde su perfil en edugames.uz.',
        'short_description' => 'Notificaciones de la cuenta de EduGames.uz en Telegram.',
    ],

    'commands' => [
        'start' => 'Iniciar el bot',
        'help' => 'Qué puede hacer este bot',
        'status' => 'Mostrar el estado de la conexión',
        'stop' => 'Desconectar las notificaciones',
    ],
];
