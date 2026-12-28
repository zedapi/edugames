<?php

return [
    'eyebrow' => 'Preguntas y respuestas',
    'title' => 'Preguntas frecuentes',
    'subtitle' => 'Respuestas a las preguntas más frecuentes sobre el uso de la plataforma, la cuenta, los materiales y los pagos.',
    'contact_title' => '¿No encontró la respuesta?',
    'contact_text' => 'Escriba al soporte: la respuesta llega dentro de su propia solicitud.',
    'contact_action' => 'Escribir al soporte',
    'sections' => [
        'platform' => [
            'title' => 'Sobre la plataforma',
        ],
        'games' => [
            'title' => 'Juegos y sets de preguntas',
        ],
        'account' => [
            'title' => 'Cuenta y acceso',
            'items' => [
                'password' => [
                    'question' => '¿Cómo cambio mi contraseña?',
                    'answer' => 'En la página de perfil abra la pestaña de seguridad, pulse el botón de cambio de contraseña e introduzca la contraseña actual y la nueva. La nueva contraseña necesita al menos 8 caracteres con al menos una letra y un número, y debe ser distinta de la anterior. Al guardarla se cierran las sesiones de sus otros dispositivos. A una cuenta creada con Google que nunca estableció contraseña no se le pide la actual: la confirmación pasa por Google. Si el acceso es antiguo, se confirma su identidad una vez más antes de abrir la ventana.',
                ],
                'password_forgot' => [
                    'question' => '¿Qué hago si olvidé mi contraseña?',
                    'answer' => 'Use el enlace de contraseña olvidada en la página de acceso: se envía un código de confirmación al correo de la cuenta y con él establece una nueva contraseña. El código es válido 15 minutos.',
                ],
                'email' => [
                    'question' => '¿Puedo cambiar mi correo electrónico?',
                    'answer' => 'Sí. En la página de perfil abra la ventana de edición de datos e indique la nueva dirección en su bloque de correo; el código de confirmación llega a la nueva dirección y es válido 15 minutos. La dirección se puede cambiar una vez cada 14 días, contados desde el día en que la dirección actual se confirmó por última vez: en una cuenta nueva es el día del registro. Los días que quedan se muestran en la página de perfil.',
                ],
                'language' => [
                    'question' => '¿Cómo cambio el idioma del sitio?',
                    'answer' => 'El menú de idioma está en la barra superior. Cuando ha iniciado sesión, el idioma elegido se guarda en su cuenta. El sitio funciona en uzbeko, ruso, inglés, alemán y español.',
                ],
                'sessions' => [
                    'question' => '¿Puedo ver desde qué dispositivos se accedió a mi cuenta?',
                    'answer' => 'La pestaña de sesiones de la página de perfil muestra los dispositivos; puede cerrar la sesión de uno o de todos los demás. La pestaña de historial muestra los accesos recientes y los intentos fallidos.',
                ],
                'delete' => [
                    'question' => '¿Cómo se elimina una cuenta?',
                    'answer' => 'La pestaña de seguridad de la página de perfil tiene la eliminación de la cuenta. Una cuenta registrada con correo la confirma con su contraseña actual; una cuenta creada con Google la confirma con Google. El perfil y todo lo que no había publicado se eliminan y no se puede volver a entrar en la cuenta; los sets que ya había publicado permanecen en el sitio (sección 4 de las condiciones). Una cuenta con permisos de personal no puede eliminarse a sí misma.',
                ],
            ],
        ],
        'content' => [
            'title' => 'Materiales, biblioteca y vídeo',
            'title_without_videos' => 'Materiales y biblioteca',
            'items' => [
                'materials' => [
                    'question' => '¿Qué materiales puedo crear?',
                    'answer' => 'En la sección de materiales se crean crucigramas, crucigramas matemáticos, hojas de trabajo y tareas por tema, y se pueden descargar para imprimir. Cada creación consume el límite de su plan para ese material.',
                ],
                'saved' => [
                    'question' => '¿Dónde se guardan los materiales que creé?',
                    'answer' => 'En la sección de materiales guardados: se pueden volver a abrir, renombrar, exportar para imprimir, compartir con un enlace o eliminar.',
                ],
                'library' => [
                    'question' => '¿Cómo funciona la biblioteca?',
                    'answer' => 'Los libros de la biblioteca se leen en el propio navegador, sin instalar nada. Qué libros están disponibles depende del plan.',
                ],
                'videos' => [
                    'question' => '¿Quién publica las videolecciones?',
                    'answer' => 'Las videolecciones se ven en la sección de videolecciones. Solo pueden publicar las cuentas a las que un administrador dio ese derecho.',
                ],
            ],
        ],
        'billing' => [
            'title' => 'Planes y pagos',
            'items' => [
                'payment_methods' => [
                    'question' => '¿Cómo pago un plan?',
                    'answer' => 'El plan se elige en la página de precios y el pago se completa en la página de pago. Los métodos disponibles (Click, Paynet, Uzcard, Humo y otros) se muestran en la propia página de pago.',
                ],
                'receipt' => [
                    'question' => '¿Qué hago si necesito un recibo del pago?',
                    'answer' => 'La página de pagos conserva el registro de cada pago y desde allí se puede descargar el recibo.',
                ],
                'period' => [
                    'question' => '¿Cuándo termina mi plan y cuánto queda de mis límites?',
                    'answer' => 'El plan actual, el tiempo restante y los límites del plan se muestran en el panel de control.',
                ],
                'refund' => [
                    'question' => '¿Se puede devolver un pago?',
                    'answer' => 'Las condiciones están escritas en la página de la política de devoluciones. La devolución se solicita abriendo una consulta al soporte.',
                ],
                'team' => [
                    'question' => '¿Hay una licencia para varios docentes de una escuela o un centro?',
                    'answer' => 'Sí, la licencia para varias plazas se compra en la sección de equipo de la página de precios, y las organizaciones grandes dejan una consulta aparte. La licencia se gestiona en el panel de la organización, donde se ven los miembros, el uso y la facturación.',
                ],
            ],
        ],
        'support' => [
            'title' => 'Ayuda',
            'items' => [
                'contact' => [
                    'question' => '¿Cómo contacto con el soporte?',
                    'answer' => 'Con la sesión iniciada, la nueva solicitud se abre en la sección de soporte. Sin iniciar sesión puede escribir desde el formulario de la página de contacto.',
                ],
                'reply' => [
                    'question' => '¿Dónde veo la respuesta?',
                    'answer' => 'La respuesta se escribe en la propia solicitud y aparece en las notificaciones del sitio.',
                ],
            ],
        ],
    ],
];
