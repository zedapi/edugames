<?php

return [
    'hub_title' => 'Biletlar',
    'hub_description' => 'Bilet to\'plamlari yarating: har bir biletga savol va javoblar joylashtiring, keyin sinfda o\'ynang.',

    'create_title' => 'Yangi bilet to\'plami',
    'edit_title' => ':title — tahrirlash',

    'play_title' => ':title — biletlar',
    'play_button' => 'O\'ynash',

    'meta_tickets' => ':count ta bilet',
    'meta_questions' => ':count ta savol',

    'placeholders' => [
        'title' => 'Masalan: Tarix — yakuniy nazorat biletlari',
        'description' => 'To\'plam haqida qisqacha ma\'lumot (ixtiyoriy).',
    ],

    'builder' => [
        'board_title' => 'Biletlar',
        'board_subtitle' => 'Har bir biletga savol va javob qo\'shing. Bir biletda eng ko\'pi bilan :max ta savol bo\'lishi mumkin.',
        'summary' => ':tickets ta bilet · :questions ta savol',
        'add_ticket' => 'Bilet qo\'shish',
        'ticket_number' => 'Bilet #:number',
        'remove_ticket' => 'Biletni o\'chirish',
        'question_image' => 'Savol rasmi',
        'add_image' => 'Rasm qo\'shish',
        'replace_image' => 'Rasmni almashtirish',
        'add_question' => 'Savol qo\'shish',
        'question_number' => ':number-savol',
        'remove_question' => 'Savolni o\'chirish',
        'question_field' => 'Savol',
        'answer_field' => 'Javob',
        'question_placeholder' => 'Savolingizni kiriting...',
        'answer_placeholder' => 'To\'g\'ri javobni kiriting...',
        'max_questions_hint' => 'Bir biletga maksimum :max ta savol',
        'empty_hint' => 'Hali bilet yo\'q. Boshlash uchun bilet qo\'shing.',
        'create_submit' => 'To\'plamni saqlash',
        'update_submit' => 'O\'zgarishlarni saqlash',
        'ready_hint' => 'Saqlashga tayyor.',
        'incomplete_hint' => 'Har bir biletda kamida bitta to\'liq savol va javob bo\'lishi kerak.',
    ],

    'board_title' => 'Biletlar tarkibi',
    'board_subtitle' => 'To\'plamdagi biletlar va ularning savollari.',
    'board_empty' => 'Bu to\'plamda hali savol yo\'q.',
    'show_ticket' => 'Bilet #:number',

    'play' => [
        'total' => 'Jami',
        'opened' => 'Ochilgan',
        'ticket_label' => 'Bilet',
        'question_number' => ':number-savol',
        'answer_label' => 'Javob',
        'reveal' => 'Javobni ko\'rsatish',
        'hide' => 'Javobni yashirish',
        'empty' => 'Bu to\'plamda hali bilet yo\'q.',
        'reset' => 'Belgilarni tozalash',
        'reset_title' => 'Bilet belgilari',
        'reset_confirm' => 'Barcha ochilgan biletlar belgisini tozalaysizmi?',
        'back' => 'Orqaga',
        'home' => 'Bosh sahifa',
        'settings' => 'Ko\'rinish sozlamalari',
        'close' => 'Yopish',
        'open_ticket' => 'Biletni ochish',
        'questions_count' => ':count ta savol',
        'finished_title' => 'Barcha biletlar ochildi',
        'finished_text' => 'Qayta o\'ynasangiz, hamma bilet doskaga qaytadi.',
    ],

    'validation' => [
        'questions_required' => 'Kamida bitta biletga bitta savol qo\'shing.',
        'min_tickets' => 'Kamida :min ta bilet bo\'lishi kerak.',
        'max_tickets' => 'Biletlar soni :max tadan oshmasligi kerak.',
        'max_questions' => ':ticket-biletda savollar soni :max tadan oshib ketdi.',
        'ticket_incomplete' => "Biletda kamida bitta savol va uning javobi bo'lsin.",
        'question_required' => 'Javobi yozilgan savolning matnini kiriting.',
        'question_max' => 'Savol matni :max belgidan oshmasin.',
        'answer_required' => 'Savolning javobini kiriting.',
        'answer_max' => 'Javob :max belgidan oshmasin.',
    ],
];
