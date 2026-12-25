<?php

return [
    'hub_title' => 'Tickets',
    'hub_description' => 'Build ticket sets: add questions and answers to each ticket, then play them in class.',

    'create_title' => 'New ticket set',
    'edit_title' => 'Edit :title',

    'play_title' => ':title — tickets',
    'play_button' => 'Play',

    'meta_tickets' => ':count tickets',
    'meta_questions' => ':count questions',

    'placeholders' => [
        'title' => 'e.g. History — final exam tickets',
        'description' => 'A short description of the set (optional).',
    ],

    'builder' => [
        'board_title' => 'Tickets',
        'board_subtitle' => 'Add a question and answer to each ticket. A ticket can hold up to :max questions.',
        'summary' => ':tickets tickets · :questions questions',
        'add_ticket' => 'Add ticket',
        'ticket_number' => 'Ticket #:number',
        'remove_ticket' => 'Remove ticket',
        'question_image' => 'Question image',
        'add_image' => 'Add image',
        'replace_image' => 'Replace image',
        'add_question' => 'Add question',
        'question_number' => 'Question :number',
        'remove_question' => 'Remove question',
        'question_field' => 'Question',
        'answer_field' => 'Answer',
        'question_placeholder' => 'Type your question...',
        'answer_placeholder' => 'Type the correct answer...',
        'max_questions_hint' => 'Up to :max questions per ticket',
        'empty_hint' => 'No tickets yet. Add a ticket to get started.',
        'create_submit' => 'Save set',
        'update_submit' => 'Save changes',
        'ready_hint' => 'Ready to save.',
        'incomplete_hint' => 'Each ticket needs at least one complete question and answer.',
    ],

    'board_title' => 'Ticket contents',
    'board_subtitle' => 'The tickets in this set and their questions.',
    'board_empty' => 'This set has no questions yet.',
    'show_ticket' => 'Ticket #:number',

    'play' => [
        'total' => 'Total',
        'opened' => 'Opened',
        'ticket_label' => 'Ticket',
        'question_number' => 'Question :number',
        'answer_label' => 'Answer',
        'reveal' => 'Show answer',
        'hide' => 'Hide answer',
        'empty' => 'This set has no tickets yet.',
        'reset' => 'Reset marks',
        'reset_title' => 'Ticket marks',
        'reset_confirm' => 'Reset the marks for all opened tickets?',
        'back' => 'Back',
        'home' => 'Home',
        'settings' => 'View settings',
        'close' => 'Close',
        'open_ticket' => 'Open ticket',
        'questions_count' => ':count questions',
        'finished_title' => 'All tickets opened',
        'finished_text' => 'Play again and every ticket comes back to the board.',
    ],

    'validation' => [
        'questions_required' => 'Add at least one question to at least one ticket.',
        'min_tickets' => 'There must be at least :min tickets.',
        'max_tickets' => 'There must be no more than :max tickets.',
        'max_questions' => 'Ticket :ticket has more than :max questions.',
        'ticket_incomplete' => 'Each ticket needs at least one question with its answer.',
        'question_required' => 'Enter the question for this answer.',
        'question_max' => 'The question may not be longer than :max characters.',
        'answer_required' => 'Enter the answer to this question.',
        'answer_max' => 'The answer may not be longer than :max characters.',
    ],
];
