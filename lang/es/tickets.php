<?php

return [
    'hub_title' => 'Boletos',
    'hub_description' => 'Crea conjuntos de boletos: añade preguntas y respuestas a cada boleto y luego juega en clase.',

    'create_title' => 'Nuevo conjunto de boletos',
    'edit_title' => 'Editar :title',

    'play_title' => ':title — boletos',
    'play_button' => 'Jugar',

    'meta_tickets' => ':count boletos',
    'meta_questions' => ':count preguntas',

    'placeholders' => [
        'title' => 'p. ej. Historia — boletos del examen final',
        'description' => 'Una breve descripción del conjunto (opcional).',
    ],

    'builder' => [
        'board_title' => 'Boletos',
        'board_subtitle' => 'Añade una pregunta y una respuesta a cada boleto. Un boleto puede tener hasta :max preguntas.',
        'summary' => ':tickets boletos · :questions preguntas',
        'add_ticket' => 'Añadir boleto',
        'ticket_number' => 'Boleto n.º :number',
        'remove_ticket' => 'Eliminar boleto',
        'question_image' => 'Imagen de la pregunta',
        'add_image' => 'Añadir imagen',
        'replace_image' => 'Reemplazar imagen',
        'add_question' => 'Añadir pregunta',
        'question_number' => 'Pregunta :number',
        'remove_question' => 'Eliminar pregunta',
        'question_field' => 'Pregunta',
        'answer_field' => 'Respuesta',
        'question_placeholder' => 'Escribe tu pregunta...',
        'answer_placeholder' => 'Escribe la respuesta correcta...',
        'max_questions_hint' => 'Hasta :max preguntas por boleto',
        'empty_hint' => 'Aún no hay boletos. Añade un boleto para empezar.',
        'create_submit' => 'Guardar conjunto',
        'update_submit' => 'Guardar cambios',
        'ready_hint' => 'Listo para guardar.',
        'incomplete_hint' => 'Cada boleto necesita al menos una pregunta y una respuesta completas.',
    ],

    'board_title' => 'Contenido de los boletos',
    'board_subtitle' => 'Los boletos de este conjunto y sus preguntas.',
    'board_empty' => 'Este conjunto aún no tiene preguntas.',
    'show_ticket' => 'Boleto n.º :number',

    'play' => [
        'total' => 'Total',
        'opened' => 'Abiertos',
        'ticket_label' => 'Boleto',
        'question_number' => 'Pregunta :number',
        'answer_label' => 'Respuesta',
        'reveal' => 'Mostrar respuesta',
        'hide' => 'Ocultar respuesta',
        'empty' => 'Este conjunto aún no tiene boletos.',
        'reset' => 'Restablecer marcas',
        'reset_title' => 'Marcas de boletos',
        'reset_confirm' => '¿Restablecer las marcas de todos los boletos abiertos?',
        'back' => 'Atrás',
        'home' => 'Inicio',
        'settings' => 'Ajustes de vista',
        'close' => 'Cerrar',
        'open_ticket' => 'Abrir boleto',
        'questions_count' => ':count preguntas',
        'finished_title' => 'Todos los boletos abiertos',
        'finished_text' => 'Al jugar otra vez, todos los boletos vuelven al tablero.',
    ],

    'validation' => [
        'questions_required' => 'Añade al menos una pregunta a al menos un boleto.',
        'min_tickets' => 'Debe haber al menos :min boletos.',
        'max_tickets' => 'No debe haber más de :max boletos.',
        'max_questions' => 'El boleto :ticket tiene más de :max preguntas.',
        'ticket_incomplete' => 'Cada boleto necesita al menos una pregunta con su respuesta.',
        'question_required' => 'Introduzca la pregunta de esta respuesta.',
        'question_max' => 'La pregunta no puede superar :max caracteres.',
        'answer_required' => 'Introduzca la respuesta a esta pregunta.',
        'answer_max' => 'La respuesta no puede superar :max caracteres.',
    ],
];
