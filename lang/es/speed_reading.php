<?php

return [
    'hub_title' => 'Velocidad lectora',
    'hub_description' => 'Un alumno lee un texto en voz alta, el docente marca las palabras y el resultado son las palabras correctas por minuto.',
    'create_title' => 'Texto nuevo',
    'edit_title' => 'Editar el texto',
    'history_title' => 'Mis lecturas',
    'create_subtitle' => 'Escriba el texto usted mismo o deje que la IA lo redacte, y guárdelo.',
    'edit_subtitle' => 'Puede cambiar el texto, la etiqueta de curso y quién lo ve.',

    'delete_confirm_title' => '¿Eliminar el texto?',
    'delete_confirm_body' => 'El texto sale de la lista. Las lecturas ya guardadas se conservan.',

    'actions' => [
        'new_passage' => 'Texto nuevo',
        'open' => 'Abrir',
        'edit' => 'Editar',
        'delete' => 'Eliminar',
        'history' => 'Mis lecturas',
        'history_short' => 'Mis lecturas',
        'back_to_list' => 'Volver a los textos',
        'save' => 'Guardar',
        'cancel' => 'Cancelar',
        'generate' => 'Escribir con IA',
        'search' => 'Buscar',
    ],

    'fields' => [
        'title' => 'Título',
        'language' => 'Idioma del texto',
        'grade' => 'Curso',
        'body' => 'Texto',
        'visibility' => 'Visibilidad',
        'cover_image' => 'Imagen de portada',
        'remove_cover_image' => 'Quitar la portada',
        'topic' => 'Tema',
        'word_count' => 'Número aproximado de palabras',
    ],

    'placeholders' => [
        'title' => 'Por ejemplo: Un día en el parque de otoño',
        'body' => 'Escriba o pegue el texto aquí…',
        'grade' => '3.º curso',
        'topic' => 'Por ejemplo: naturaleza, amistad, espacio',
    ],

    'hints' => [
        'body' => 'Escriba el texto que el niño lee en voz alta. Separe los párrafos con una línea en blanco.',
        'grade' => 'Una etiqueta para filtrar, por ejemplo «3.º curso».',
        'cover_image' => 'Una imagen, mostrada en la tarjeta del texto.',
        'visibility' => 'Un texto privado solo lo ve usted; uno público está abierto a todos.',
    ],

    'visibility' => [
        'private' => 'Privado',
        'public' => 'Público',
    ],

    'filters' => [
        'tabs_label' => 'Lista de textos',
        'mine' => 'Mis textos',
        'all_languages' => 'Todos los idiomas',
        'all_grades' => 'Todos los cursos',
        'search_placeholder' => 'Buscar por título',
        'clear' => 'Borrar filtros',
    ],

    'board' => [
        'start' => 'Empezar',
        'finish' => 'Terminar',
        'restart' => 'Empezar de nuevo',
        'mark_error' => 'Error',
        'state_correct' => 'correcta',
        'state_error' => 'error',
        'mode_hint' => 'Toque la palabra leída: solo se marca la palabra resaltada.',
        'marked' => 'Marcadas',
        'errors' => 'Errores',
        'exit_confirm_title' => '¿Salir de la lectura?',
        'exit_confirm_body' => 'Las marcas de esta lectura no se guardan.',
        'exit_confirm_action' => 'Salir',
        'prepare_title' => 'Preparación de la lectura',
        'prepare_description' => 'Elija la duración; la lectura empieza tras una cuenta de 3-2-1.',
        'duration' => 'Duración',
        'duration_option' => ':count min',
        'reader' => '¿Quién lee?',
        'reader_placeholder' => 'Nombre del alumno',
        'reader_hint' => 'Opcional: el resultado se guarda con este nombre.',
        'countdown_go' => 'Ya',
        'remaining' => 'Tiempo restante',
        'state_current' => 'siguiente',
        'font_smaller' => 'Texto más pequeño',
        'font_larger' => 'Texto más grande',
        'fullscreen_enter' => 'Pantalla completa',
        'fullscreen_exit' => 'Salir de pantalla completa',
        'guest_notice' => 'Inicie sesión para guardar el resultado de la lectura.',
    ],

    'result' => [
        'reader' => 'Lector',
        'title' => 'Resultado',
        'wcpm' => 'Palabras correctas por minuto',
        'accuracy' => 'Precisión',
        'words_read' => 'Palabras leídas',
        'correct' => 'Correctas',
        'errors' => 'Errores',
        'elapsed' => 'Tiempo empleado',
        'seconds' => 'segundos',
    ],

    'generate' => [
        'description' => 'Indique un tema y una extensión aproximada: la IA redacta el texto.',
        'title' => 'Escribir un texto con IA',
        'waiting' => 'Se está escribiendo el texto…',
        'done' => 'El texto está listo. Revíselo antes de guardarlo.',
    ],

    'history' => [
        'reader' => 'Lector',
        'empty_title' => 'Todavía no hay lecturas guardadas',
        'subtitle' => 'La fecha, la velocidad y la precisión de cada lectura guardada.',
        'empty' => 'Termine de leer un texto en voz alta y aquí se guardarán la velocidad y la precisión.',
        'date' => 'Fecha',
        'passage' => 'Texto',
        'wcpm' => 'Palabras por minuto',
        'accuracy' => 'Precisión',
        'deleted_passage' => 'Texto eliminado',
    ],

    'list' => [
        'empty_mine_title' => 'Todavía no tiene textos',
        'empty_mine' => 'Cree un texto nuevo y aparecerá aquí.',
        'empty_title' => 'Todavía no hay textos',
        'empty_filtered_title' => 'Ningún texto coincide con los filtros',
        'empty_filtered' => 'Quita los filtros para ver la lista completa.',
        'empty' => 'Aquí aparecen los textos públicos. Los que usted escriba también entran en esta lista.',
        'own_badge' => 'Suyo',
        'word_count' => ':count palabras',
    ],

    'messages' => [
        'started' => 'La lectura ha comenzado.',
        'saved' => 'El resultado se ha guardado.',
        'passage_saved' => 'El texto se ha guardado.',
        'passage_deleted' => 'El texto se ha eliminado.',
    ],

    'errors' => [
        'sign_in_to_save' => 'Inicie sesión para guardar el resultado de una lectura.',
        'no_words_marked' => 'No se marcó ninguna palabra, así que no hay nada que calcular.',
        'body_too_short' => 'El texto es demasiado corto: escriba al menos diez palabras.',
        'body_too_long' => 'El texto es demasiado largo: como máximo :max palabras.',
        'run_too_long' => 'La lectura duró demasiado, así que no se guardó nada. Empiécela de nuevo.',
        'topic_required' => 'Indique el tema del texto.',
        'save_failed' => 'No se ha podido guardar el resultado. Inténtelo de nuevo.',
    ],
];
