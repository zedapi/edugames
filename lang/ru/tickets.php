<?php

return [
    'hub_title' => 'Билеты',
    'hub_description' => 'Создавайте наборы билетов: добавляйте в каждый билет вопросы и ответы, а затем играйте в классе.',

    'create_title' => 'Новый набор билетов',
    'edit_title' => ':title — редактирование',

    'play_title' => ':title — билеты',
    'play_button' => 'Играть',

    'meta_tickets' => ':count билетов',
    'meta_questions' => ':count вопросов',

    'placeholders' => [
        'title' => 'Например: История — экзаменационные билеты',
        'description' => 'Краткое описание набора (необязательно).',
    ],

    'builder' => [
        'board_title' => 'Билеты',
        'board_subtitle' => 'Добавьте в каждый билет вопрос и ответ. В одном билете может быть не более :max вопросов.',
        'summary' => 'Билетов: :tickets · Вопросов: :questions',
        'add_ticket' => 'Добавить билет',
        'ticket_number' => 'Билет №:number',
        'remove_ticket' => 'Удалить билет',
        'question_image' => 'Изображение вопроса',
        'add_image' => 'Добавить изображение',
        'replace_image' => 'Заменить изображение',
        'add_question' => 'Добавить вопрос',
        'question_number' => 'Вопрос :number',
        'remove_question' => 'Удалить вопрос',
        'question_field' => 'Вопрос',
        'answer_field' => 'Ответ',
        'question_placeholder' => 'Введите вопрос...',
        'answer_placeholder' => 'Введите правильный ответ...',
        'max_questions_hint' => 'Максимум :max вопросов на билет',
        'empty_hint' => 'Билетов пока нет. Добавьте билет, чтобы начать.',
        'create_submit' => 'Сохранить набор',
        'update_submit' => 'Сохранить изменения',
        'ready_hint' => 'Готово к сохранению.',
        'incomplete_hint' => 'В каждом билете должен быть хотя бы один заполненный вопрос и ответ.',
    ],

    'board_title' => 'Состав билетов',
    'board_subtitle' => 'Билеты набора и их вопросы.',
    'board_empty' => 'В этом наборе пока нет вопросов.',
    'show_ticket' => 'Билет №:number',

    'play' => [
        'total' => 'Всего',
        'opened' => 'Открыто',
        'ticket_label' => 'Билет',
        'question_number' => 'Вопрос :number',
        'answer_label' => 'Ответ',
        'reveal' => 'Показать ответ',
        'hide' => 'Скрыть ответ',
        'empty' => 'В этом наборе пока нет билетов.',
        'reset' => 'Сбросить отметки',
        'reset_title' => 'Отметки билетов',
        'reset_confirm' => 'Сбросить отметки всех открытых билетов?',
        'back' => 'Назад',
        'home' => 'Главная',
        'settings' => 'Настройки вида',
        'close' => 'Закрыть',
        'open_ticket' => 'Открыть билет',
        'questions_count' => ':count вопросов',
        'finished_title' => 'Все билеты открыты',
        'finished_text' => 'Если сыграть ещё раз, все билеты вернутся на поле.',
    ],

    'validation' => [
        'questions_required' => 'Добавьте хотя бы один вопрос хотя бы в один билет.',
        'min_tickets' => 'Должно быть не менее :min билетов.',
        'max_tickets' => 'Билетов не должно быть больше :max.',
        'max_questions' => 'В билете :ticket превышено число вопросов (:max).',
        'ticket_incomplete' => 'В билете должен быть хотя бы один вопрос с ответом.',
        'question_required' => 'Введите текст вопроса, к которому написан ответ.',
        'question_max' => 'Текст вопроса не должен превышать :max символов.',
        'answer_required' => 'Введите ответ на вопрос.',
        'answer_max' => 'Ответ не должен превышать :max символов.',
    ],
];
