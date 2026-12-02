<?php

return [
    'hero' => [
        'badge' => 'Juegos y materiales',
        'multilingual_badge' => ':count idiomas de interfaz',
        'eyebrow' => 'Una plataforma educativa interactiva para cada clase',
        'title' => 'Plataforma de juegos educativos y materiales de clase para docentes',
        'description' => 'Crea, guarda y comparte juegos interactivos, materiales IA y recursos listos para el aula en un solo lugar.',
        'primary_cta' => 'Explorar juegos',
        'secondary_cta' => 'Ver planes',
        'material_cta' => 'Crear material',
        'games_cta' => 'Explorar juegos',
        'register_cta' => 'Regístrate gratis',
        'dashboard_cta' => 'Abrir panel',
        'reassurance' => 'Todas las funciones principales funcionan igual en móvil, tableta y escritorio.',
        'metrics' => [
            'formats' => 'formatos de juego',
            'ai_tools' => 'herramientas IA',
            'languages' => 'idiomas de interfaz',
        ],
        'preview' => [
            'tabs' => [
                'games' => 'Juegos',
                'materials' => 'Materiales IA',
            ],
            'games' => [
                'title' => 'Vista previa del producto real',
                'subtitle' => 'Mira de inmediato cómo se ven los juegos y materiales dentro de la plataforma.',
                'cards' => [
                    'baraban' => [
                        'title' => 'Baraban',
                        'meta' => 'Juego rápido para clase con 12 preguntas y selección aleatoria.',
                        'badge' => 'Clase',
                    ],
                    'tug' => [
                        'title' => 'Tira y afloja',
                        'meta' => 'Formato en tiempo real para dos equipos y competencia en clase.',
                        'badge' => 'En línea',
                    ],
                    'quiz' => [
                        'title' => 'Cuestionario en línea',
                        'meta' => 'Cuestionario en vivo con acceso por PIN, QR y control de tiempo.',
                        'badge' => 'En vivo',
                    ],
                    'crossword' => [
                        'title' => 'Crucigrama IA',
                        'meta' => 'Genera automáticamente un crucigrama y un resultado listo para imprimir.',
                        'badge' => 'IA',
                    ],
                ],
            ],
            'materials' => [
                'title' => 'Flujo de creación de materiales',
                'subtitle' => 'La vista previa muestra un flujo real: eliges un tema y recibes un resultado listo.',
                'fields' => [
                    'subject' => 'Asignatura',
                    'topic' => 'Tema',
                    'type' => 'Tipo de resultado',
                ],
                'values' => [
                    'subject' => 'Biología',
                    'topic' => 'Estructura celular y organelos principales',
                    'type' => 'Crucigrama IA + hoja de trabajo',
                ],
                'steps' => [
                    'subject' => 'Selecciona el área de la asignatura',
                    'topic' => 'Introduce el tema y los conceptos clave',
                    'type' => 'Define el tipo de material necesario',
                    'generate' => 'Genera el resultado con un clic',
                ],
                'result_title' => 'Resultados listos',
                'result_badge' => 'PDF listo',
                'result_note' => 'Los resultados se pueden guardar, descargar y reutilizar en clases posteriores.',
            ],
        ],
    ],
    'games' => [
        'section_title' => 'Juegos interactivos',
        'section_subtitle' => 'Inicia distintos formatos interactivos a partir de un solo conjunto de preguntas.',
        'section_cta' => 'Todos los juegos',
    ],
    'online' => [
        'eyebrow' => 'Tiempo real · En línea',
        'title' => 'Compite en vivo con tu clase',
        'subtitle' => 'Divide a los alumnos en dos equipos, conectalos con un código QR o de sala y deja que respondan preguntas para ganar.',
        'features' => [
            'join' => ['title' => 'Acceso rápido con código QR', 'text' => 'Los alumnos entran a la sala de juego desde el móvil en segundos.'],
            'teams' => ['title' => 'Modo de dos equipos en tiempo real', 'text' => 'Los equipos azul y rojo compiten respondiendo preguntas.'],
            'duration' => ['title' => 'Duración flexible del juego', 'text' => 'Elige una sesión de 1, 3 o 5 minutos según tu clase.'],
        ],
        'subjects_more' => 'Otras asignaturas',
        'score' => [
            'blue' => 'Equipo azul',
            'red' => 'Equipo rojo',
        ],
        'illustration_alt' => 'Ilustración de juego en vivo con acceso QR, equipos azul y rojo, selección de tiempo e iconos de asignaturas',
        'preview_alt' => 'Dos equipos compitiendo en un juego de Tira y afloja',
        'cta' => 'Iniciar el juego en vivo',
    ],
    'subjects' => [
        'eyebrow' => 'Asignaturas',
        'title' => 'Elige una asignatura',
        'subtitle' => 'Cada asignatura tiene preguntas y juegos interactivos.',
        'cta' => 'Ver todas las asignaturas',
        'items' => [
            'math' => ['name' => 'Matemáticas', 'text' => 'Cálculo y pensamiento lógico'],
            'english' => ['name' => 'Inglés', 'text' => 'Vocabulario y gramática'],
            'russian' => ['name' => 'Ruso', 'text' => 'Ortografía y vocabulario'],
            'native' => ['name' => 'Lengua materna', 'text' => 'Normas del idioma y estilo'],
            'biology' => ['name' => 'Biología', 'text' => 'Temas sobre la naturaleza viva'],
            'chemistry' => ['name' => 'Química', 'text' => 'Elementos y fórmulas'],
            'physics' => ['name' => 'Física', 'text' => 'Leyes y fórmulas'],
            'history' => ['name' => 'Historia', 'text' => 'Acontecimientos y fechas'],
            'geography' => ['name' => 'Geografía', 'text' => 'Mapas y países'],
            'informatics' => ['name' => 'Informática', 'text' => 'Fundamentos de programación'],
            'literature' => ['name' => 'Literatura', 'text' => 'Obras y autores'],
            'turkish' => ['name' => 'Turco', 'text' => 'Vocabulario y gramática'],
        ],
    ],
    'materials' => [
        'section_title' => 'Materiales IA',
        'section_subtitle' => 'Crea rápidamente materiales para la clase y obtén resultados listos para imprimir.',
        'section_cta' => 'Ir a materiales',
        'tool_action' => 'Crear material',
        'crossword_title' => 'Crucigrama',
        'crossword_text' => 'Crea automáticamente un crucigrama a partir de palabras o de un tema de clase.',
        'crossword_action' => 'Crear crucigrama',
        'worksheet_title' => 'Hoja de trabajo',
        'worksheet_text' => 'Prepara actividades de completar y ejercicios escritos con un clic.',
        'worksheet_action' => 'Crear hoja de trabajo',
        'topic_title' => 'Tarea por tema',
        'topic_text' => 'Construye un bloque estructurado de preguntas y tareas para cualquier tema.',
        'topic_action' => 'Crear tarea por tema',
    ],
    'products' => [
        'eyebrow' => 'Todas las herramientas clave en una sola plataforma',
        'title' => 'Elige la sección que necesitas',
        'subtitle' => 'Todas las herramientas principales en un solo lugar: juegos, materiales, cuestionarios y más.',
        'cards' => [
            'games' => ['title' => 'Juegos educativos', 'text' => 'Elige formatos de juego listos para usar en clase y lánzalos de inmediato.', 'action' => 'Explorar juegos'],
            'materials' => ['title' => 'Preparación de clases — rápida y sencilla', 'text' => 'Genera automáticamente crucigramas, hojas de trabajo y tareas temáticas.', 'action' => 'Crear material'],
            'quiz' => ['title' => 'Cuestionario en línea', 'text' => 'Dirige un cuestionario en tiempo real con acceso por PIN o QR.', 'action' => 'Abrir cuestionario'],
            'videos' => ['title' => 'Videolecciones', 'text' => 'Consulta lecciones en video y materiales explicativos.', 'action' => 'Ver lecciones'],
            'blog' => ['title' => 'Recursos de aprendizaje', 'text' => 'Lee artículos, guías y recomendaciones prácticas para la enseñanza.', 'action' => 'Abrir blog'],
            'pricing' => ['title' => 'Planes', 'text' => 'Compara límites y elige el plan que mejor se adapte a tu trabajo.', 'action' => 'Comparar planes'],
        ],
    ],
    'testimonials' => [
        'title' => 'Lo que dicen los usuarios',
        'subtitle' => 'Opiniones reales de docentes de nuestra comunidad de Telegram.',
        'source' => 'Telegram',
        'reactions' => ':count reacciones',
        'items' => [
            'nazokat' => [
                'quote' => 'Muchísimas gracias a quienes crearon este sitio. Hoy lo usé en mi clase y resultó muy entretenido: lo hicimos en la pizarra digital.',
                'name' => 'Nazokatxon Abdullayeva',
                'role' => 'Docente',
            ],
            'aliya' => [
                'quote' => 'Acabo de usarlo en clase con mis alumnos. Fue tan entretenido que no quedó ni un solo alumno sin participar.',
                'name' => 'Aliya Chintayeva',
                'role' => 'Docente',
            ],
            'ozodaxon' => [
                'quote' => 'Lo usé en biología y resultó muy interesante. Gracias y que Dios os lo pague.',
                'name' => 'Ozodaxon Abduqodirova',
                'role' => 'Profesora de biología',
            ],
            'saida' => [
                'quote' => 'Lo descubrí hoy y es excelente. Gracias a los administradores y a todos los que lo crearon.',
                'name' => 'Saida Abdazimova',
                'role' => 'Docente',
            ],
            'mamura' => [
                'quote' => 'Ha resultado ser un método que de verdad engancha a los alumnos con la clase. Lo he usado en mis clases: gracias.',
                'name' => 'Ma’mura Ro‘ziyeva',
                'role' => 'Docente',
            ],
            'history' => [
                'quote' => 'Lo usé en la clase de historia y fue excelente. Gracias y que Dios os lo pague.',
                'name' => 'Profesor de historia',
                'role' => 'Comunidad de Telegram',
            ],
            'parent' => [
                'quote' => 'La aplicación es excelente. Nos lo pasamos muy bien jugando con los niños. Mil gracias a quienes lo idearon.',
                'name' => 'Miembro de la comunidad',
                'role' => 'Comunidad de Telegram',
            ],
        ],
    ],
    'how' => [
        'eyebrow' => 'Flujo de trabajo',
        'title' => 'Cómo funciona EduGames',
        'subtitle' => 'Crea la actividad, conecta a tus alumnos y dirige la clase desde un solo lugar.',
        'steps' => [
            'choose' => ['title' => 'Elige el tipo de actividad', 'text' => 'Selecciona un cuestionario, un juego educativo o un formato de tarea interactiva.'],
            'create' => ['title' => 'Crea el contenido', 'text' => 'Escribe tus preguntas o deja que la IA prepare rápidamente el material de la clase.'],
            'share' => ['title' => 'Comparte y sigue los resultados', 'text' => 'Conecta a los alumnos con PIN, enlace o código QR y sigue sus respuestas en tiempo real.'],
        ],
    ],
    'proof' => [
        'eyebrow' => 'Casos de uso',
        'title' => 'Cómo usarlo en tu clase',
        'subtitle' => 'La plataforma cubre las tareas diarias del docente en un solo lugar.',
        'items' => [
            'reinforce' => ['title' => 'Reforzar un tema', 'text' => 'Repasa lo que ya viste con juegos y preguntas atractivas.'],
            'assess' => ['title' => 'Evaluación rápida', 'text' => 'Comprueba durante la clase que tan bien entendieron el tema tus alumnos.'],
            'connect' => ['title' => 'Conectar al alumnado', 'text' => 'Conecta al alumnado a la actividad en segundos mediante PIN, enlace o código QR.'],
        ],
    ],
    'resources' => [
        'eyebrow' => 'Recursos',
        'title' => 'Sigue aprendiendo y planificando',
        'subtitle' => 'Usa videolecciones, artículos prácticos y preguntas frecuentes para aprovechar mejor la plataforma.',
        'cards' => [
            'videos' => ['title' => 'Videolecciones', 'text' => 'Abre el catálogo de videolecciones de la plataforma.', 'action' => 'Ver videos'],
            'blog' => ['title' => 'Blog', 'text' => 'Lee artículos educativos y novedades del producto.', 'action' => 'Leer artículos'],
            'faq' => ['title' => 'Preguntas frecuentes', 'text' => 'Consulta respuestas claras a las preguntas principales antes de empezar.', 'action' => 'Ver respuestas'],
        ],
    ],
    'faq' => [
        'all_link' => 'Ver todas las preguntas',
        'eyebrow' => 'Preguntas importantes',
        'title' => 'Preguntas frecuentes',
        'subtitle' => 'Respuestas claras y formales a las preguntas más importantes antes de comenzar.',
        'items' => [
            'audience' => [
                'question' => '¿Para quién está pensado EduGames.uz?',
                'answer' => 'EduGames.uz está pensado para escuelas, centros educativos, tutores y docentes. Preparan sus clases con la plataforma y realizan las actividades con su propio grupo; para participar en un juego dirigido por un docente no hace falta ninguna cuenta.',
            ],
            'difference' => [
                'question' => '¿Cuál es la diferencia principal entre juegos y materiales IA?',
                'answer' => 'Los juegos son actividades interactivas que se pueden iniciar de inmediato en clase o en línea. Los materiales IA sirven para crear recursos imprimibles y reutilizables como crucigramas, hojas de trabajo y tareas temáticas.',
            ],
            'start' => [
                'question' => '¿Puedo probar la plataforma antes de elegir un plan de pago?',
                'answer' => 'Sí. El usuario puede conocer primero la plataforma mediante juegos públicos y límites gratuitos disponibles. La composición detallada de cada plan aparece en la página de planes.',
            ],
            'pricing' => [
                'question' => '¿Dónde comparo los límites y funciones de los planes?',
                'answer' => 'En la página de planes se muestran de forma oficial y ordenada la duración, los límites del producto y los métodos de pago admitidos para cada plan.',
            ],
            'devices' => [
                'question' => '¿La plataforma funciona en teléfonos y tabletas?',
                'answer' => 'Sí. La navegación principal, el catálogo de juegos, los materiales y el espacio del usuario están adaptados para dispositivos móviles, tabletas y pantallas amplias.',
            ],
        ],
    ],
    'cta_strip' => [
        'title' => 'Desbloquea más posibilidades',
        'text' => 'Elige el plan que mejor se adapte a tu clase.',
        'btn' => 'Ver planes',
    ],
    'final_cta' => [
        'title' => 'Dale más energía a tu clase desde hoy',
        'text' => 'Haz tus clases más interesantes con juegos educativos y materiales interactivos. Regístrate gratis o empieza explorando el catálogo de juegos.',
    ],
    'footer' => [
        'mission' => 'Juegos educativos y materiales de clase en una sola plataforma.',
        'contact_label' => 'Contacto:',
        'columns' => [
            'platform' => [
                'title' => 'Plataforma',
                'links' => [
                    'about' => 'Sobre el proyecto',
                    'free_games' => 'Juegos gratis',
                    'materials' => 'Materiales',
                    'pricing' => 'Planes',
                ],
            ],
            'support' => [
                'title' => 'Ayuda',
                'links' => [
                    'contact' => 'Contacto',
                    'blog' => 'Blog',
                    'videos' => 'Videolecciones',
                    'helpdesk' => 'Soporte',
                    'faq' => 'Preguntas y respuestas',
                ],
            ],
            'legal' => [
                'title' => 'Información legal',
            ],
        ],
        'social' => [
            'telegram' => 'Telegram',
            'youtube' => 'YouTube',
            'instagram' => 'Instagram',
            'facebook' => 'Facebook',
            'x' => 'X',
        ],
        'legal' => [
            'offer' => 'Oferta pública',
            'refund' => 'Política de reembolso',
            'privacy' => 'Política de privacidad',
            'terms' => 'Términos de uso',
            'cookies' => 'Política de cookies',
        ],
        'country' => 'Desarrollado en Uzbekistán',
        'copyright' => 'EduGames.uz. Todos los derechos reservados.',
    ],
];
