<?php

return [
    'back_home' => 'Volver al inicio',
    'contact_email' => 'support@edugames.uz',
    'updated_label' => 'Última actualización',
    'updated_format' => 'D [de] MMMM [de] Y',
    'version_label' => 'Versión',
    'contact_title' => 'Contacto',
    'contact_text' => 'Para consultas legales, suscripciones, reembolsos o revisión de cuenta, use la dirección de soporte verificada que aparece abajo.',
    'default_description' => 'Revise las reglas de la plataforma, las condiciones de tratamiento de datos y los términos de pago que corresponden a esta página.',
    'need_help_title' => '¿Necesita ayuda?',
    'need_help_text' => 'Si escribe a soporte por una cuenta o un pago, incluya el correo electrónico relacionado, la fecha del pago y una descripción breve de la situación.',
    'consent' => [
        'title' => 'Documentos legales',
        'description' => 'Su cuenta no tiene registrada la aceptación de los documentos vigentes, así que confírmelos una vez antes de continuar.',
        'required' => 'Acepte los documentos legales vigentes para continuar.',
        'checkbox' => 'Acepto la :offer y los :terms, y consiento el tratamiento de mis datos personales descrito en la :privacy.',
        'submit' => 'Aceptar',
        'unavailable' => 'Los documentos no se pueden aceptar ahora mismo. Inténtelo de nuevo en breve.',
        'changed_intro' => 'Los siguientes documentos deben aceptarse en su versión actual:',
        'exit_intro' => 'Si prefiere no aceptar:',
        'exit_logout' => 'Cerrar sesión',
        'exit_delete' => 'Eliminar cuenta',
    ],
    'changes' => [
        'privacy_2026_12_17' => 'La política de privacidad ahora describe el ajedrez: la página pública de clasificaciones, cómo se almacena una denuncia contra otro jugador y que una conexión de ajedrez ya abierta puede seguir abierta hasta 300 segundos tras un cierre de sesión, un bloqueo o la eliminación de la cuenta.',
        'offer_2026_12_05' => 'La oferta ahora indica que una oferta personal concedida por la plataforma se mantiene en las renovaciones: una suscripción abierta con ella se cobra el mismo importe reducido en cada periodo posterior. Un código de descuento introducido por el usuario sigue aplicándose solo al primer pago.',
        'offer_2026_09_18' => 'La oferta ahora describe la renovación automática con una tarjeta local (Uzcard o Humo): guardar la tarjeta es opcional, el importe sigue siendo el importe con el que se abrió la suscripción y un código de descuento se aplica solo al primer pago.',
        'privacy_2026_09_19' => 'La política de privacidad ahora enumera qué se conserva al guardar una tarjeta local: el token cifrado, los cuatro últimos dígitos del número de tarjeta, el tipo de tarjeta y su fecha de caducidad, y un número de teléfono enmascarado. El número de tarjeta y el código CVV no se almacenan.',
        'privacy_2026_09_18' => 'La política de privacidad ya no describe una retirada del consentimiento por separado ni un estado de cuenta pausada. La aceptación de los documentos forma parte del registro y el titular que ya no esté de acuerdo elimina la cuenta.',
    ],
    'archive' => [
        'title' => 'Versiones anteriores',
        'description' => 'Todas las versiones publicadas de :document, con la fecha de su entrada en vigor. El texto vigente permanece en la página del documento.',
        'title_for' => 'Versiones anteriores de :document',
        'version_title' => ':document, versión :version',
        'link' => 'Versiones anteriores',
        'current_document' => 'Documento actual',
        'effective_label' => 'Fecha de entrada en vigor',
        'current_badge' => 'Vigente ahora',
        'open' => 'Leer esta versión',
        'no_summary' => 'Para esta versión no se publicó un resumen de cambios.',
        'empty_title' => 'Todavía no hay versiones archivadas',
        'empty_text' => 'Este documento aún no tiene versiones archivadas, por lo que solo está disponible el texto vigente.',
        'only_current' => 'Por ahora solo está archivada la versión vigente, por lo que todavía no hay ninguna versión anterior que leer.',
        'past_notice' => 'Esta es una versión archivada, en vigor desde el :date. No es el texto vigente.',
        'current_notice' => 'Este es el texto archivado de la versión vigente hoy, en vigor desde el :date.',
        'missing_locale_title' => 'Esta versión no está disponible en su idioma',
        'missing_locale_text' => 'Esta versión no se publicó en el idioma en el que está leyendo el sitio. Abra el documento actual o cambie el idioma de la interfaz.',
        'changes' => [
            'title' => 'Qué ha cambiado',
            'description' => 'Los últimos cambios en los documentos de la plataforma, empezando por los más recientes.',
            'empty_title' => 'Todavía no se han publicado cambios',
            'empty_text' => 'Cuando se vuelva a publicar un documento, aquí aparecerá qué ha cambiado, con su fecha.',
        ],
    ],
    'pages' => [
        'offer' => [
            'title' => 'Oferta pública',
            'icon' => 'article',
            'description' => 'Define las condiciones principales de uso de EduGames.uz, el alcance del servicio y cómo se activan las funciones de pago.',
            'sections' => [
                [
                    'title' => '1. Alcance de la oferta',
                    'body' => 'Esta oferta pública define las condiciones generales para usar EduGames.uz. Al registrarse, comprar un plan o seguir usando la plataforma, el usuario acepta estas condiciones.',
                ],
                [
                    'title' => '2. Servicios de la plataforma',
                    'body' => 'EduGames.uz ofrece juegos educativos, tests interactivos, materiales, blog, lecciones en video, herramientas de perfil y servicios de apoyo relacionados. Algunas funciones son públicas y otras requieren una cuenta o un plan de pago activo. EduGames.uz es el único vendedor de la plataforma: lo que se vende aquí es el acceso a un plan de EduGames.uz, y lo vende EduGames.uz en su propio nombre; salvo el proveedor de pago que actúa como vendedor de la operación en determinados métodos de pago (sección 6), nadie más vende en la plataforma. La plataforma no es un marketplace. Los usuarios no pueden ofrecer, vender ni revender nada a través de ella, ni entre ellos ni a quienes la visitan, y la plataforma nunca cobra un pago en nombre de un usuario ni de un vendedor ajeno. Un conjunto de juego, un conjunto de preguntas o cualquier otro material creado por un usuario es una herramienta para sus propias clases y no un producto que la plataforma ponga a la venta; por él no se le paga nada.',
                ],
                [
                    'title' => '3. Cuenta y acceso',
                    'body' => 'El usuario es responsable de la exactitud de los datos enviados durante el registro y de la seguridad de su cuenta. Si se detectan abusos, fraude o incumplimientos de las reglas, el acceso puede limitarse o cancelarse.',
                ],
                [
                    'title' => '4. Planes de pago, activación y renovación automática',
                    'body' => 'El precio del plan, su duración y las funciones incluidas se muestran en las páginas de pricing y checkout. El número de conjuntos de juegos nuevos está limitado por mes según el plan: :plus_game_sets al mes en Plus, :premium_game_sets al mes en Premium y :team_game_sets al mes en Team; el cupo se renueva cada mes contado desde el día en que empezó el periodo pagado y eliminar un conjunto no lo devuelve. En VIP los conjuntos de juegos son ilimitados para un uso docente normal; para evitar abusos, se pueden crear como máximo :fair_use_sets conjuntos de juegos nuevos en cualquier periodo de :fair_use_days días, y los conjuntos eliminados también cuentan en este número. Si necesita más, puede solicitarlo a través del soporte. El precio al pagar con tarjeta internacional puede ser mayor que con los demás métodos de pago; la diferencia se muestra como una línea propia en la página de checkout antes de confirmar el pago. Después de la confirmación del pago por parte del proveedor, el plan elegido se activa en la cuenta según las reglas vigentes del plan. Un plan comprado con tarjeta internacional se formaliza como una suscripción: al terminar el periodo del plan, se cobra automáticamente el mismo importe a esa misma tarjeta. El importe y el periodo de renovación —uno, tres o doce meses— se muestran antes del pago y el usuario los confirma antes de iniciarlo. Si un cobro de renovación no se completa, el proveedor de pago lo reintenta durante un plazo determinado; si tampoco se completa en ese plazo, el plan termina. El importe de una suscripción vigente sigue siendo el que tenía al abrirse; un cambio posterior del precio del plan no lo modifica por sí mismo. Los precios se muestran en sums uzbekos y esa es la cifra que aparece en la página de pago. En un pago con tarjeta internacional, el vendedor de la transacción procesa el pago en su propia moneda de liquidación y a su propio tipo de cambio, por lo que el importe en sums que se carga a la tarjeta puede diferir ligeramente de la cifra mostrada y variar de una renovación a otra; lo que permanece fijo para una suscripción vigente es el importe en la moneda de liquidación del vendedor. El banco emisor de la tarjeta puede aplicar además su propia conversión. La suscripción se cancela desde la página de pagos de su cuenta. Tras la cancelación no se realiza ningún cobro más y el plan sigue funcionando hasta el final del periodo ya pagado. Al pagar con una tarjeta local (Uzcard o Humo) la tarjeta se guarda en Click y ese pago activa la renovación automática: se cobra la tarjeta guardada para el periodo siguiente un día antes de que termine el actual. Si se desactiva la renovación automática, el plan termina al acabar el periodo y no se realiza ningún otro cobro. El importe sigue siendo el importe con el que se abrió la suscripción: un cambio posterior del precio del plan no le afecta. Un código de descuento introducido por el usuario se aplica solo al primer pago y las renovaciones se cobran al precio completo. Se exceptúa una oferta personal concedida por la propia plataforma: una suscripción abierta con esa oferta conserva su importe reducido en cada renovación, y ese importe sigue siendo el importe con el que se abrió la suscripción. Si un cobro falla, se reintenta hasta tres veces; si ninguno prospera, el plan termina. La renovación automática puede desactivarse en cualquier momento en la página de pagos de la cuenta, y la tarjeta guardada puede eliminarse allí por completo.',
                ],
                [
                    'title' => '5. Fin del plan y acceso a tus materiales',
                    'body' => 'Cuando termina el periodo de un plan de pago se aplica lo siguiente:',
                    'items' => [
                        'Los materiales creados por la persona usuaria no se eliminan automáticamente. Siguen disponibles para consultarlos y jugarlos dentro de las funciones de la plataforma.',
                        'A la cuenta se le aplica el límite del plan gratuito. El límite gratuito se concede una sola vez por cuenta y no se renueva periódicamente.',
                        'La edición de los materiales que superen el límite gratuito queda restringida hasta que se restablezca un plan de pago activo. El resto sigue abierto: consultar, jugar, cambiar un material entre público y privado y eliminarlo.',
                        'La persona usuaria conserva el derecho a eliminar sus materiales en cualquier momento. Eliminar un material no restituye el límite gratuito ya utilizado ni concede uno nuevo.',
                        'Al activar de nuevo un plan de pago, la edición se restablece según las condiciones de ese plan.',
                    ],
                ],
                [
                    'title' => '6. Vendedor de la operación y documentos de pago',
                    'body' => 'Quién es el vendedor depende del método de pago. Con los métodos de pago locales, el vendedor es EduGames.uz. En un pago con tarjeta internacional, el proveedor de pago Lemon Squeezy actúa como vendedor: el pago pasa por él y el cargo aparece en el extracto de la tarjeta como «LEMSQZY* EDUGAMESUZ». El vendedor de ese pago es Link, LLC (antes Lemon Squeezy LLC), una empresa registrada en los Estados Unidos que opera bajo el nombre Lemon Squeezy; sus datos completos figuran en la factura que emite por ese pago. Ese pago tiene dos documentos —el recibo que EduGames.uz emite en la página de pagos de la cuenta y la factura que Lemon Squeezy emite en su propio nombre—. Ambos se descargan desde esa misma página de pagos; la factura del proveedor, cuando el proveedor la emite. Las preguntas sobre el cargo en sí —la línea del extracto de la tarjeta, la factura del proveedor o una disputa sobre el pago— las responde el proveedor de pago y se gestionan a través de la factura que este emite; las preguntas sobre el plan, la cuenta y el acceso las responde EduGames.uz en la dirección indicada en el apartado 8. Sea cual sea el método de pago, lo único que se paga es el acceso a un plan de EduGames.uz y el proveedor que está detrás es siempre EduGames.uz: salvo el proveedor de pago mencionado arriba, ninguna parte del importe cobrado se recauda para un usuario ni para otro vendedor. Salvo el reembolso previsto en la política de reembolsos, la plataforma no paga nada a los usuarios: ni honorarios, ni regalías, ni participación en ingresos, ni ninguna otra contraprestación, ni por el contenido ni por usar la plataforma.',
                ],
                [
                    'title' => '7. Disponibilidad del servicio',
                    'body' => 'La plataforma se mantiene de forma continua, pero pueden producirse interrupciones temporales por mantenimiento, caídas de proveedores, revisiones de seguridad u otras razones técnicas. EduGames.uz puede modificar, mejorar o retirar funciones cuando sea necesario.',
                ],
                [
                    'title' => '8. Contacto',
                    'body' => 'Las preguntas sobre esta oferta, el uso del servicio, la activación del plan o la cuenta pueden enviarse a :email.',
                ],
            ],
        ],
        'refund' => [
            'title' => 'Política de reembolso',
            'icon' => 'credit-card',
            'description' => 'Explica quién puede solicitar un reembolso, el plazo de solicitud, el objetivo de revisión y lo que ocurre después de la decisión.',
            'sections' => [
                [
                    'title' => '1. Pagos con derecho a reembolso',
                    'body' => 'Solo el titular de una cuenta autenticada puede solicitar un reembolso por un plan personal pagado, sea cual sea el método de pago utilizado. Las licencias de organizaciones no son reembolsables mediante este proceso de solicitud. En los pagos iniciados por el propio usuario, cada cuenta recibe un único reembolso durante toda la vida de la cuenta, en todos esos pagos y en todos los métodos de pago. Un cargo de renovación automática —un pago que el usuario no inició en ese momento y que realiza la propia suscripción— no cuenta para ese límite: pueden reembolsarse como máximo dos cargos de ese tipo en cualquier periodo de 12 meses consecutivos, y ese límite se cuenta por separado del reembolso único indicado arriba. En ambos casos se aplica el plazo de la sección 2. Reembolsar un cargo de renovación no cancela la suscripción: continúa y el siguiente cargo de renovación se realiza según lo previsto. Solo puede haber una solicitud abierta a la vez, y cada pago admite una única solicitud: una vez registrada una decisión sobre un pago, no puede volver a enviarse una solicitud para ese pago. Tampoco puede enviarse una solicitud para un pago cubierto íntegramente por un descuento ni para un pago cuya hora de confirmación nunca se registró. Si la parte no utilizada de un pago se ha descontado del precio de un plan superior, ese pago no puede reembolsarse por separado mientras siga vigente el pago del plan superior. El reembolso del pago del plan superior puede solicitarse conforme a esta política.',
                ],
                [
                    'title' => '2. Plazo de solicitud',
                    'body' => 'Envíe la solicitud a más tardar siete días naturales después de la hora de confirmación del pago, calculada según la zona horaria de Asia/Tashkent. El séptimo día natural está incluido y el plazo termina al final de ese día.',
                ],
                [
                    'title' => '3. Cómo enviar la solicitud',
                    'body' => 'Inicie sesión, abra la página de pagos de su cuenta y utilice el control de solicitud de reembolso del pago correspondiente, indicando el motivo. Al enviarla se abre automáticamente una conversación de soporte, y la revisión se realiza dentro de esa conversación. Una solicitud de reembolso no puede registrarse de ninguna otra forma.',
                ],
                [
                    'title' => '4. Objetivo de revisión',
                    'body' => 'El equipo de soporte procura registrar una decisión en tres días hábiles. Los sábados y domingos no son días hábiles, y si el plazo cae en un día festivo oficial, pasa al siguiente día hábil. Una solicitud rechazada se responde en la misma conversación de soporte con el motivo escrito de la decisión.',
                ],
                [
                    'title' => '5. Aprobación y liquidación',
                    'body' => 'Un reembolso aprobado devuelve el importe completo de ese pago; nunca es parcial ni prorrateado. Cómo vuelve el dinero depende del método de pago. En un pago con tarjeta internacional, el vendedor de la transacción lo devuelve a la misma tarjeta con la que se realizó el pago, por lo que no se piden datos bancarios; según el proveedor, un reembolso puede tardar hasta diez días en aparecer en el extracto de la tarjeta. Con los métodos de pago locales no hay devolución automática: tras la aprobación, el equipo de soporte pide en la misma conversación los datos bancarios necesarios para devolver el dinero, y el personal realiza la transferencia manualmente. El tiempo que tarda en abonarse esa transferencia depende del canal bancario, que EduGames.uz no controla.',
                ],
                [
                    'title' => '6. Aviso de seguridad',
                    'body' => 'Con los métodos de pago locales, el equipo de soporte puede pedir el número de tarjeta o de cuenta que debe recibir la transferencia, y solo dentro de la conversación oficial de soporte; para el reembolso de un pago con tarjeta internacional no hacen falta esos datos y el soporte no los pide. No envíe nunca una contraseña, un código SMS de un solo uso, el código CVV/CVC, el PIN de la tarjeta ni la fecha de caducidad junto con el código CVV/CVC; el personal nunca los pide.',
                ],
                [
                    'title' => '7. Contacto',
                    'body' => 'Las preguntas sobre esta política o sobre una solicitud ya enviada pueden enviarse a :email. La solicitud en sí solo se registra mediante el control descrito en la sección 3.',
                ],
            ],
        ],
        'privacy' => [
            'title' => 'Política de privacidad',
            'icon' => 'shield-check',
            'description' => 'Explica qué datos pueden recopilarse, por qué se procesan, cómo funciona la eliminación de la cuenta y cuándo puede haber una transferencia limitada a terceros.',
            'sections' => [
                [
                    'title' => '1. Principios generales',
                    'body' => 'EduGames.uz procesa datos de usuarios para operar la plataforma, mantener la seguridad, ofrecer funciones gratuitas y de pago, mejorar la calidad del servicio y gestionar cuentas. Esta página explica qué datos pueden almacenarse y cómo se utilizan.',
                ],
                [
                    'title' => '2. Datos que pueden recopilarse',
                    'items' => [
                        'Datos de perfil como nombre, nombre de usuario, correo electrónico, país, avatar y preferencias de la cuenta.',
                        'Datos de autenticación y seguridad como hash de contraseña, sesiones, historial de acceso, información del dispositivo, intentos de verificación y registros de protección.',
                        'Contenido creado por el usuario como juegos, tests, materiales, temas, mensajes de soporte, archivos adjuntos y otro contenido educativo creado dentro de la plataforma.',
                        'Datos operativos como dirección IP, detalles del navegador y del dispositivo, historial de notificaciones y registros de actividad necesarios para seguridad, moderación o resolución de problemas.',
                        'Datos de planes y pagos como plan seleccionado, referencias de pago, respuestas del proveedor, uso de promociones e historial del estado de la suscripción.',
                        'Datos de la solicitud de reembolso, como el motivo que usted escribe al enviarla, que se almacena cifrado, y, tras la aprobación del reembolso de un pago realizado con un método de pago local, los datos bancarios o de tarjeta que el equipo de soporte pide dentro de la conversación para que el personal realice la transferencia manualmente. Un pago con tarjeta internacional se devuelve a la misma tarjeta a través del proveedor de pago, por lo que no se recogen esos datos.',
                        'Datos de lectura de la biblioteca, como qué títulos abrió la cuenta (un registro por libro y día), la última página leída y los títulos marcados; los registros de apertura se eliminan :library_event_days días después.',
                        'Datos de visitantes sin sesión iniciada, vinculados a un identificador de larga duración guardado en el navegador y no a una cuenta. Incluyen, primero, los datos de juegos gratuitos, como el nombre de jugador escrito antes de una partida y la puntuación obtenida, que se usan solo para la clasificación de ese juego y se eliminan :guest_days días después de la partida. Segundo, las aperturas de vista previa en la biblioteca: qué títulos abrió ese navegador (un registro por libro y día), junto con la dirección y la firma del navegador desde las que se produjo la apertura, en forma de hash. Estos registros sirven para contar las aperturas y para aplicar el límite diario de títulos con los que un visitante puede familiarizarse, y se eliminan :library_event_days días después; la página en la que se quedó el visitante se guarda en el propio navegador y no en nuestros servidores.',
                        'Clasificaciones de ajedrez: el alias del jugador (su nombre de usuario), su puntuación de ajedrez, su liga y su número de partidas aparecen en la página de clasificaciones de ajedrez, que cualquiera puede abrir sin iniciar sesión y que los buscadores pueden indexar.',
                        'Denuncias de ajedrez: cuando un jugador denuncia a otro, la denuncia almacena la partida, los identificadores de ambas cuentas, el motivo elegido de una lista fija y la hora de envío; un administrador la lee. Una denuncia se elimina cuando se elimina cualquiera de las dos cuentas.',
                    ],
                ],
                [
                    'title' => '3. Por qué se usan los datos',
                    'items' => [
                        'Para registrar cuentas, autenticar usuarios y proteger el acceso a la plataforma.',
                        'Para ofrecer juegos educativos, materiales, lecciones en video, blog y otras funciones visibles para el usuario.',
                        'Para gestionar suscripciones, verificar pagos, detectar abusos y atender solicitudes relacionadas con la facturación o los reembolsos.',
                        'Para analizar problemas técnicos, revisar actividad sospechosa y mejorar la estabilidad de la plataforma.',
                        'Para sugerir valores regionales por defecto a partir de los datos de conexión, manteniendo los cambios del perfil bajo control del usuario.',
                        'Para enviar mensajes de cuenta, seguridad y pagos a la dirección registrada en la cuenta, así como novedades del producto sobre funciones y versiones, ofertas y promociones y mensajes de la comunidad, cada uno de los cuales el titular puede desactivar en cualquier momento.',
                    ],
                ],
                [
                    'title' => '4. Cookies, sesiones y analítica',
                    'body' => 'La plataforma utiliza cookies obligatorias y tecnologías de sesión para el estado de acceso, la seguridad de la cuenta, el rate limiting y el funcionamiento básico. También pueden utilizarse herramientas de analítica o medición para entender el tráfico y las tendencias de uso. Desactivar las cookies obligatorias puede afectar a la autenticación, al checkout y a otros flujos clave.',
                ],
                [
                    'title' => '5. Eliminación de la cuenta',
                    'body' => 'El usuario puede iniciar la eliminación de la cuenta desde la configuración. En cuentas con correo y contraseña se requiere la contraseña actual, y en cuentas vinculadas con Google se requiere la confirmación correspondiente de Google.',
                    'items' => [
                        'Después de la eliminación, el perfil, el contenido creado por el usuario, el historial de soporte y los archivos adjuntos pueden eliminarse de la plataforma.',
                        'Las conversaciones de soporte, los mensajes que contienen y los registros de solicitudes de reembolso son una excepción: se conservan como prueba de facturación y de posibles disputas, no se eliminan al eliminar la cuenta y ningún proceso automático los depura; los archivos adjuntos a esos mensajes sí se eliminan junto con la cuenta.',
                        'Los registros relacionados de activity, login, notifications, referral y billing también pueden limpiarse dentro de las posibilidades de cada sistema.',
                        'La eliminación se considera irreversible a nivel de la aplicación. Al finalizar, el usuario cierra sesión y ya no puede acceder a la cuenta eliminada.',
                        'Algunos registros conservados por proveedores de pago, servicios de infraestructura o proveedores de analítica pueden mantenerse según sus propias obligaciones de retención.',
                        'El registro de que los documentos legales fueron aceptados se conserva tras la eliminación como prueba de esa aceptación; la dirección IP y el identificador de navegador guardados con él se borran. En cuentas activas esos identificadores se borran automáticamente :days días después de la aceptación.',
                        'En esta plataforma no existe una retirada del consentimiento por separado ni un estado de cuenta pausada. La aceptación de los documentos forma parte del registro, por lo que una cuenta conserva esa aceptación o se elimina: el titular que ya no esté de acuerdo elimina la cuenta desde el perfil, tal como se indica arriba.',
                        'Tras un cierre de sesión, un bloqueo o la eliminación de la cuenta, una conexión de ajedrez que ya está abierta puede seguir abierta hasta 300 segundos antes de terminar.',
                    ],
                ],
                [
                    'title' => '6. Almacenamiento y transferencia limitada',
                    'body' => 'EduGames.uz aplica medidas técnicas y organizativas para reducir el acceso no autorizado. Cuando sea necesario para operar el servicio, los datos pueden compartirse de forma limitada con proveedores de hosting, correo electrónico, pagos, analítica y otra infraestructura, solo en la medida necesaria para prestar la plataforma.',
                    'items' => [
                        'EduGames.uz no almacena el número de tarjeta ni el código CVV. En un pago con tarjeta internacional los datos de la tarjeta no llegan en ningún momento a EduGames.uz: el número de tarjeta y la dirección de correo se introducen en la propia página del proveedor de pago, y entre ambas partes solo se transmiten una referencia a la compra y el identificador de cliente que devuelve el proveedor.',
                        'Cuando se guarda una tarjeta local para la renovación automática, el número de tarjeta se introduce en una página de EduGames.uz y se transmite al sistema de pago, pero no se almacena; lo que se almacena es el token cifrado que devuelve el sistema de pago, los cuatro últimos dígitos del número de tarjeta, el tipo de tarjeta y su fecha de caducidad, y un número de teléfono enmascarado. Una tarjeta guardada puede eliminarse en cualquier momento en la página de pagos.',
                        'El correo se envía desde un servidor de correo operado por EduGames.uz. Si ese servidor no puede entregar un mensaje, puede utilizarse en su lugar un proveedor externo de envío de correo, al que se transmiten la dirección del destinatario y el contenido del mensaje.',
                        'Cuando una cuenta ocupa una plaza de una licencia de organización, los administradores de esa organización ven el nombre de la cuenta, la dirección de correo y el uso por función de las plazas que pagan.',
                        'Si el titular de una cuenta conecta las notificaciones de Telegram, el título, el texto y el enlace de cada notificación enviada a Telegram se transmiten a Telegram Messenger, que los entrega en la cuenta de Telegram vinculada; esto solo se aplica a las cuentas que han vinculado Telegram.',
                        'Cuando un docente genera crucigramas o tareas de un tema con inteligencia artificial, las palabras introducidas, el texto del tema y los nombres de la asignatura y del grado indicados se envían al servicio OpenAI (EE. UU.) para crear la tarea; no introduzca datos personales en estos textos.',
                    ],
                ],
                [
                    'title' => '7. Correos del servicio',
                    'body' => 'La dirección de correo registrada en la cuenta se utiliza para enviar mensajes sobre el servicio. Esos mensajes se dividen en cuatro tipos y el titular decide cuáles recibe.',
                    'items' => [
                        'Los mensajes de cuenta y seguridad, como avisos de acceso, verificaciones, recibos y cambios en la cuenta, forman parte del servicio, se entregan siempre y no pueden desactivarse mientras la cuenta exista.',
                        'Las novedades sobre funciones y versiones, las ofertas y promociones y los mensajes de la comunidad se envían a la dirección de la cuenta sin una solicitud aparte. Los tres tipos son independientes: desactivar uno no afecta a los otros dos.',
                        'Una vez que el titular ha desactivado uno de esos tres tipos, solo vuelve a activarse a petición suya. El operador puede registrar esa petición cuando dispone de una prueba de ella; el origen y esa prueba se guardan en el registro descrito más abajo, y el operador nunca puede anular una negativa expresada por el titular.',
                        'Las novedades, las ofertas y los mensajes de la comunidad pueden detenerse de dos maneras: con el enlace de baja que incluye cada uno de esos mensajes, que funciona sin iniciar sesión, y en los ajustes de correo del perfil, dentro de Seguridad. Los mensajes de cuenta y seguridad no incluyen ese enlace.',
                        'Cada elección se guarda dos veces: como ajuste actual de la cuenta y como entrada en un registro que no se sobrescribe. La entrada recoge la categoría, la elección, su origen, la nota de prueba y el administrador que la registró, el idioma de la interfaz, un hash unidireccional de la dirección IP y la hora. El ajuste actual se conserva mientras la cuenta exista y se elimina con ella. La entrada del registro no se elimina: permanece como prueba de en qué se basó el envío a esa dirección y, al eliminarse la cuenta, se borran de ella el idioma de la interfaz y el hash de la IP.',
                        'Una dirección que un proveedor de correo rechaza de forma definitiva, o que se marca como no deseada, se añade a una lista de bloqueo y no se le envían más novedades del producto, ofertas ni mensajes de la comunidad. Los mensajes de cuenta, seguridad y facturación —avisos de inicio de sesión, restablecimientos de contraseña, recibos y otras notificaciones del servicio— se siguen entregando como se describe más arriba. Esa lista guarda un hash unidireccional de la dirección y no la dirección en sí; el hash se conserva :suppression_days días desde el día en que se registró y permanece incluso después de eliminar la cuenta; mientras la cuenta exista, la entrada está vinculada a ella para excluirla de los envíos masivos, y ese vínculo se elimina junto con la cuenta.',
                        'Cuando un pago se realiza con tarjeta internacional, el proveedor de pago puede enviar al usuario mensajes en su propio nombre —un recibo de pago o un aviso de que un cargo a la tarjeta no se completó—. Esos mensajes no se envían en nombre de EduGames.uz ni pertenecen a los tipos indicados arriba: no pueden gestionarse desde los ajustes del perfil de EduGames.uz ni con el enlace de baja.',
                    ],
                ],
                [
                    'title' => '8. Contacto',
                    'body' => 'Las preguntas sobre privacidad, tratamiento de datos o revisión de datos de la cuenta pueden enviarse a :email.',
                ],
            ],
        ],
        'terms' => [
            'title' => 'Términos de uso',
            'icon' => 'lock',
            'description' => 'Define las reglas de uso de la cuenta, el comportamiento permitido, la propiedad del contenido, el acceso de pago y los límites de responsabilidad de la plataforma.',
            'sections' => [
                [
                    'title' => '1. Aceptación de los términos',
                    'body' => 'Al usar EduGames.uz, el usuario acepta estos términos. Si no los acepta, debe dejar de utilizar la plataforma.',
                ],
                [
                    'title' => '2. Responsabilidad sobre la cuenta',
                    'body' => 'El usuario debe mantener en secreto sus credenciales y es responsable de las acciones realizadas a través de su cuenta. Si se detectan abusos, suplantación o incumplimientos repetidos, el acceso puede restringirse.',
                ],
                [
                    'title' => '3. Uso permitido',
                    'body' => 'La plataforma no puede utilizarse para actividades ilegales, fraude, abuso de credenciales, automatización maliciosa, spam ni uso indebido de funciones educativas o de facturación. No se permite intentar eludir restricciones técnicas, de seguridad o de planes.',
                ],
                [
                    'title' => '4. Contenido y propiedad intelectual',
                    'body' => 'La marca de la plataforma, los recursos de interfaz y el contenido protegido del servicio siguen siendo propiedad de EduGames.uz o de sus licenciantes. El usuario es responsable del contenido que sube o crea y debe tener derecho a utilizarlo.',
                    'items' => [
                        'La persona usuaria conserva los derechos sobre el contenido que crea o sube a la plataforma.',
                        'La persona usuaria concede a la plataforma una licencia no exclusiva, sin regalías y sin limitación territorial, en la medida necesaria para prestar el servicio: almacenar, procesar técnicamente y mostrar ese contenido y permitir que otras personas usuarias trabajen con él dentro de las funciones de la plataforma. La licencia se limita a esos fines.',
                        'La licencia anterior se concede únicamente para prestar el servicio: no es un contrato de venta, de distribución ni de agencia. EduGames.uz no pone a la venta el contenido de las personas usuarias, no lo licencia a nadie fuera de las funciones de la plataforma descritas arriba y no paga por él honorarios, regalías, participación en ingresos ni ninguna otra contraprestación. Asimismo, las personas usuarias no pueden vender a través de la plataforma contenido, una cuenta ni el acceso a esta, ni a otras personas usuarias ni a quienes la visitan.',
                        'Cuando se elimina una cuenta, los datos que identifican a su titular se retiran del contenido. El contenido ya publicado puede conservarse con fines técnicos y de servicio.',
                    ],
                ],
                [
                    'title' => '5. Servicios de pago',
                    'body' => 'Los siguientes principios se aplican a las suscripciones y otras funciones de pago:',
                    'items' => [
                        'El precio, la duración y el contenido se muestran en la información actual del plan.',
                        'Las funciones del plan se activan una vez confirmado el pago. Con un pago único, el plan termina cuando finaliza el periodo comprado; con una suscripción, el fin del periodo genera un cobro automático y el plan continúa; si ese cobro no se completa, el proveedor de pago lo reintenta durante un periodo determinado y el plan solo termina si tampoco se completa dentro de ese periodo.',
                        'Las decisiones de reembolso dependen de la política de reembolso, de las limitaciones del proveedor y de los hechos concretos de cada caso.',
                        'Cuando termina el periodo de un plan, los materiales no se eliminan: siguen disponibles para consultarlos y jugarlos, mientras que la edición de los que superan el límite gratuito queda restringida hasta restablecer un plan activo. El límite gratuito se concede una sola vez por cuenta y eliminar un material no restituye el límite ya utilizado.',
                    ],
                ],
                [
                    'title' => '6. Cambios e interrupciones del servicio',
                    'body' => 'EduGames.uz puede modificar funciones, precios, interfaces y flujos técnicos cuando sea necesario. También pueden producirse ralentizaciones o interrupciones temporales por mantenimiento, fallos de proveedores o medidas de seguridad.',
                ],
                [
                    'title' => '7. Limitación de responsabilidad',
                    'body' => 'EduGames.uz busca ofrecer un servicio confiable, pero no garantiza disponibilidad ininterrumpida en todas las circunstancias. En la medida máxima permitida por la normativa aplicable, la responsabilidad por daños indirectos, efectos de downtime o fallos de proveedores externos queda limitada.',
                ],
                [
                    'title' => '8. Correos del servicio',
                    'body' => 'El titular de la cuenta recibe correos del servicio en la dirección registrada. Los mensajes de cuenta, seguridad y pagos forman parte del servicio y se entregan siempre. Las novedades del producto, las ofertas y promociones y los mensajes de la comunidad se envían a la dirección de la cuenta sin una solicitud aparte. Esos tres tipos pueden detenerse en cualquier momento con el enlace de baja del mensaje o en los ajustes de correo del perfil, sin que ello afecte a los mensajes de cuenta, seguridad y pagos. La política de privacidad describe qué se registra al hacer esa elección. Cuando un pago se realiza con tarjeta internacional, el proveedor de pago puede enviar al usuario mensajes en su propio nombre —un recibo de pago o un aviso de que un cargo a la tarjeta no se completó—. Esos mensajes no se envían en nombre de EduGames.uz ni pertenecen a los tipos indicados arriba: no pueden gestionarse desde los ajustes del perfil de EduGames.uz ni con el enlace de baja.',
                ],
                [
                    'title' => '9. Contacto',
                    'body' => 'Las preguntas sobre los términos de uso pueden enviarse a :email.',
                ],
            ],
        ],
        'cookies' => [
            'title' => 'Política de cookies',
            'icon' => 'authentication',
            'description' => 'Explica qué cookies son necesarias para la plataforma, cómo pueden usarse las herramientas analíticas y qué cambia si se desactivan.',
            'sections' => [
                [
                    'title' => '1. Cookies obligatorias',
                    'body' => 'EduGames.uz utiliza cookies obligatorias y almacenamiento de sesión para el estado de acceso, protección contra fraude, integridad de CSRF/sesión, continuidad de idioma o región y otras funciones esenciales de la plataforma. Se establece una cookie separada de larga duración para los visitantes sin sesión iniciada: contiene un identificador aleatorio que mantiene la puntuación de ese visitante en la clasificación de un juego gratuito entre partidas y que además identifica qué títulos de la biblioteca abre el navegador, para poder contar esas aperturas y aplicar el límite diario de vista previa. No lleva datos de perfil; las filas de clasificación asociadas se eliminan :guest_days días después de la partida, y los registros de apertura de la biblioteca, :library_event_days días después de la apertura.',
                ],
                [
                    'title' => '2. Rendimiento y analítica',
                    'body' => 'Pueden utilizarse tecnologías de analítica o medición para entender mejor el tráfico, el uso de funciones y la calidad del servicio. Estos datos ayudan a detectar problemas y a mejorar gradualmente la plataforma. Si llega a través de un enlace de marketing, una cookie registra durante :attribution_days días de qué campaña se trataba, para poder atribuir su registro a esa campaña; no se usa para crear un perfil sobre usted ni se comparte con quien gestiona la campaña.',
                ],
                [
                    'title' => '3. Control desde el navegador',
                    'body' => 'El usuario puede gestionar las cookies desde la configuración del navegador. Sin embargo, desactivar las cookies obligatorias puede afectar a la autenticación, a los flujos de pago y a otras partes clave de la plataforma.',
                ],
            ],
        ],
    ],
];
