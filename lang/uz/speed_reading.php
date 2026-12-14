<?php

return [
    'hub_title' => 'Tezlik o\'qish',
    'hub_description' => 'O\'quvchi matnni ovoz chiqarib o\'qiydi, o\'qituvchi so\'zlarni belgilaydi, natija esa daqiqasiga to\'g\'ri o\'qilgan so\'zlar soni bo\'ladi.',
    'create_title' => 'Yangi matn',
    'edit_title' => 'Matnni tahrirlash',
    'history_title' => 'Mening o\'qishlarim',
    'create_subtitle' => "Matnni o'zingiz yozing yoki AI ga yozdiring, so'ng saqlang.",
    'edit_subtitle' => "Matn, sinf yorlig'i va ko'rinishini o'zgartirishingiz mumkin.",

    'delete_confirm_title' => 'Matn o\'chirilsinmi?',
    'delete_confirm_body' => 'Matn ro\'yxatdan olib tashlanadi. Saqlangan o\'qish natijalari qoladi.',

    'actions' => [
        'new_passage' => 'Yangi matn',
        'open' => 'Ochish',
        'edit' => 'Tahrirlash',
        'delete' => 'O\'chirish',
        'history' => 'Mening o\'qishlarim',
        'history_short' => "O'qishlarim",
        'back_to_list' => 'Matnlar ro\'yxatiga',
        'save' => 'Saqlash',
        'cancel' => 'Bekor qilish',
        'generate' => 'AI bilan yozdirish',
        'search' => 'Qidirish',
    ],

    'fields' => [
        'title' => 'Sarlavha',
        'language' => 'Matn tili',
        'grade' => 'Sinf',
        'body' => 'Matn',
        'visibility' => 'Ko\'rinishi',
        'cover_image' => 'Muqova rasmi',
        'remove_cover_image' => 'Muqova rasmini olib tashlash',
        'topic' => 'Mavzu',
        'word_count' => 'Taxminiy so\'zlar soni',
    ],

    'placeholders' => [
        'title' => "Masalan: «Kuz bog'ida»",
        'body' => 'Matnni shu yerga yozing yoki joylashtiring…',
        'grade' => '3-sinf',
        'topic' => "Masalan: tabiat, do'stlik, kosmos",
    ],

    'hints' => [
        'body' => 'Bola ovoz chiqarib o\'qiydigan matnni yozing. Abzatslarni bo\'sh qator bilan ajrating.',
        'grade' => 'Saralash uchun yorliq, masalan: «3-sinf».',
        'cover_image' => 'Bitta rasm, ro\'yxatdagi kartada ko\'rsatiladi.',
        'visibility' => 'Shaxsiy matnni faqat siz ko\'rasiz, ommaviy matn hammaga ochiq bo\'ladi.',
    ],

    'visibility' => [
        'private' => 'Shaxsiy',
        'public' => 'Ommaviy',
    ],

    'filters' => [
        'tabs_label' => 'Matnlar ro\'yxati',
        'mine' => 'Mening matnlarim',
        'all_languages' => 'Barcha tillar',
        'all_grades' => 'Barcha sinflar',
        'search_placeholder' => 'Sarlavha bo\'yicha qidirish',
        'clear' => 'Filtrlarni tozalash',
    ],

    'board' => [
        'start' => 'Boshlash',
        'finish' => 'Tugatish',
        'restart' => 'Qaytadan boshlash',
        'mark_error' => 'Xato',
        'state_correct' => "to'g'ri",
        'state_error' => 'xato',
        'mode_hint' => 'O\'qilgan so\'zni bosing — faqat ajratib turgan so\'z belgilanadi.',
        'marked' => 'Belgilangan',
        'errors' => 'Xatolar',
        'exit_confirm_title' => 'O\'qishdan chiqilsinmi?',
        'exit_confirm_body' => 'Bu o\'qishdagi belgilar saqlanmaydi.',
        'exit_confirm_action' => 'Chiqish',
        'prepare_title' => 'O\'qishga tayyorgarlik',
        'prepare_description' => 'Vaqtni tanlang, so\'ng 3-2-1 sanoqdan keyin o\'qish boshlanadi.',
        'duration' => 'Vaqt',
        'duration_option' => ':count daq',
        'reader' => 'Kim o\'qiydi?',
        'reader_placeholder' => 'O\'quvchining ismi',
        'reader_hint' => 'Majburiy emas — natija shu ism bilan saqlanadi.',
        'countdown_go' => 'Boshlandi',
        'remaining' => 'Qolgan vaqt',
        'state_current' => 'navbatdagi',
        'font_smaller' => 'Matnni kichraytirish',
        'font_larger' => 'Matnni kattalashtirish',
        'fullscreen_enter' => 'To\'liq ekran',
        'fullscreen_exit' => 'To\'liq ekrandan chiqish',
        'guest_notice' => 'Natijani saqlash uchun hisobingizga kiring.',
    ],

    'result' => [
        'reader' => 'O\'quvchi',
        'title' => 'Natija',
        'wcpm' => 'Daqiqasiga to\'g\'ri so\'z',
        'accuracy' => 'Aniqlik',
        'words_read' => 'O\'qilgan so\'zlar',
        'correct' => 'To\'g\'ri',
        'errors' => 'Xatolar',
        'elapsed' => 'Sarflangan vaqt',
        'seconds' => 'soniya',
    ],

    'generate' => [
        'description' => 'Mavzu va taxminiy hajmni kiriting — AI matn yozib beradi.',
        'title' => 'AI bilan matn yozdirish',
        'waiting' => 'Matn yozilmoqda…',
        'done' => 'Matn tayyor. Saqlashdan oldin tekshirib chiqing.',
    ],

    'history' => [
        'reader' => 'O\'quvchi',
        'empty_title' => 'Hali o\'qish saqlanmagan',
        'subtitle' => "Har bir o'qishning sanasi, tezligi va aniqligi.",
        'empty' => 'Matnni ovoz chiqarib o\'qib tugatganingizda, tezlik va aniqlik shu yerda saqlanadi.',
        'date' => 'Sana',
        'passage' => 'Matn',
        'wcpm' => 'Daqiqasiga so\'z',
        'accuracy' => 'Aniqlik',
        'deleted_passage' => 'O\'chirilgan matn',
    ],

    'list' => [
        'empty_mine_title' => 'Siz hali matn yozmagansiz',
        'empty_mine' => 'Yangi matn yarating — u shu yerda turadi.',
        'empty_title' => 'Hozircha matn yo\'q',
        'empty_filtered_title' => 'Filtrga mos matn topilmadi',
        'empty_filtered' => 'Filtrlarni tozalab, butun ro\'yxatni ko\'ring.',
        'empty' => 'Ommaviy matnlar shu yerda ko\'rinadi. O\'zingiz yozgan matnlar ham shu ro\'yxatga tushadi.',
        'own_badge' => 'Sizniki',
        'word_count' => ':count ta so\'z',
    ],

    'messages' => [
        'started' => 'O\'qish boshlandi.',
        'saved' => 'Natija saqlandi.',
        'passage_saved' => 'Matn saqlandi.',
        'passage_deleted' => 'Matn o\'chirildi.',
    ],

    'errors' => [
        'sign_in_to_save' => 'Natijani saqlash uchun hisobingizga kiring.',
        'no_words_marked' => 'Birorta so\'z belgilanmadi, shuning uchun hisoblanadigan natija yo\'q.',
        'body_too_short' => 'Matn juda qisqa: kamida o\'nta so\'z yozing.',
        'body_too_long' => 'Matn juda uzun: ko\'pi bilan :max ta so\'z.',
        'run_too_long' => "O'qish juda uzoq davom etdi, natija saqlanmadi. Qaytadan boshlang.",
        'topic_required' => 'Matn mavzusini yozing.',
        'save_failed' => 'Natijani saqlab bo\'lmadi. Qaytadan urinib ko\'ring.',
    ],
];
