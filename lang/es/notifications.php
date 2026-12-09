<?php

return [
    'title' => 'Notificaciones',
    'common' => [
        'thanks_service' => 'Gracias por utilizar EduGames.uz.',
        'thanks_choice' => 'Gracias por elegir EduGames.uz.',
        'thanks_support' => 'Gracias por apoyarnos.',
    ],
    'page_title' => 'Notificaciones',
    'page_subtitle' => 'Aquí aparecen sus últimas alertas y novedades.',
    'view_all' => 'Ver todo',
    'mark_all_read' => 'Marcar todo como leído',
    'all_marked_read' => 'Todas las notificaciones se marcaron como leídas.',
    'delete' => 'Eliminar',
    'deleted' => 'Notificación eliminada.',
    'delete_confirm_title' => '¿Eliminar notificación?',
    'delete_confirm_text' => 'Esta notificación se eliminará permanentemente.',
    'delete_confirm_yes' => 'Eliminar',
    'delete_confirm_no' => 'Cancelar',
    'summary' => ':total notificaciones, :unread sin leer',
    'summary_no_unread' => ':total notificaciones',
    'empty_title' => 'Aún no hay nada',
    'empty_text' => 'Los mensajes nuevos aparecerán aquí.',
    'empty_message' => 'No hay contenido del mensaje.',
    'back_to_notifications' => 'Volver a notificaciones',
    'read' => 'Leído',
    'unread' => 'No leído',
    'open_link' => 'Abrir enlace',
    'browser_push' => [
        'title' => 'Push del navegador',
        'description' => 'Reciba avisos importantes incluso cuando esta pestaña esté cerrada.',
        'enable' => 'Activar',
        'disable' => 'Desactivar',
        'enabled' => 'El push del navegador está activado en este dispositivo.',
        'disabled' => 'El push del navegador está desactivado en este dispositivo.',
        'unsupported' => 'Este navegador no admite notificaciones push.',
        'blocked' => 'El permiso de notificaciones está bloqueado. Actívelo en la configuración del navegador.',
        'syncing' => 'Comprobando estado...',
        'prompt' => 'Actívelo para recibir avisos instantáneos en el navegador.',
        'subscribed' => 'Push del navegador activado.',
        'unsubscribed' => 'Push del navegador desactivado.',
        'enable_failed' => 'No se pudo activar el push del navegador.',
        'disable_failed' => 'No se pudo desactivar el push del navegador.',
    ],
    'untitled' => 'Notificación sin título',
    'permission_request' => 'solicita permiso para cambiar',
    'project' => 'Proyecto',
    'minutes_ago' => 'hace :count min',
    'types' => [
        'info' => 'Info',
        'success' => 'Éxito',
        'warning' => 'Aviso',
        'error' => 'Error',
    ],
    'billing' => [
        'payment_success_title' => 'Pago completado correctamente',
        'payment_success_started_title' => 'El plan :tarifname ya está activo',
        'payment_success_extended_title' => 'Tu suscripción :tarifname fue extendida',
        'premium_eyebrow' => 'Tu plan',
        'premium_valid_until' => 'Hasta el :date',
        'premium_cta' => 'Descubre tus funciones',
        'payment_receipt_cta' => 'Historial de pagos',
        'renew_cta' => 'Renovar plan',
        'payment_success_message' => 'Enhorabuena: el plan <b>:plan</b> ya está activo en tu cuenta. Tu pago de :amount :currency fue confirmado.',
        'payment_success_started_message' => 'Enhorabuena, <b>:name</b>: el plan <b>":tarifname"</b> ya está activo en tu cuenta.
Todas las funciones de <b>:tarifname</b> están disponibles desde este momento.
<b>Válido hasta:</b> :expire_date
<b>Importe pagado:</b> :amount :currency
<a href=":support_url">Si no realizaste este pago, contáctanos de inmediato</a>
<b>ID de pago:</b> <code>:payment_id</code>
<b>Método de pago:</b> :provider · :platform
<b>:thanks</b>',
        'payment_success_extended_message' => 'Enhorabuena, <b>:name</b>: tu suscripción <b>":tarifname"</b> fue extendida, sin interrupción.
Todas las funciones de <b>:tarifname</b> siguen disponibles.
<b>Nueva fecha:</b> :expire_date
<b>Fecha anterior:</b> :previous_expire_date
<b>Importe pagado:</b> :amount :currency
<a href=":support_url">Si no realizaste este pago, contáctanos de inmediato</a>
<b>ID de pago:</b> <code>:payment_id</code>
<b>Método de pago:</b> :provider · :platform
<b>:thanks</b>',
        'payment_failed_title' => 'Pago no completado',
        'subscription_renewal_held_title' => 'Pago no confirmado',
        'subscription_renewal_held_message' => 'No pudimos confirmar la renovación con su tarjeta, por lo que el acceso está en pausa. Puede volver a pagar ahora. Si el cargo anterior se completa, se añadirá a su plan como un periodo adicional; no se pierde nada.',
        'payment_success_queued_title' => ':tarifname se renueva el :start_date',
        'payment_success_queued_message' => 'La renovación de <b>":tarifname"</b> está pagada. Empieza el :start_date y dura hasta el :expire_date; hasta entonces sigue vigente su plan actual. Importe pagado: :amount :currency. ID de pago: <code>:payment_id</code>.',
        'payment_failed_message' => 'No pudimos completar el pago de :amount :currency para el plan :plan. ID de pago: :payment_id. Inténtelo de nuevo o contacte con soporte.',
        'subscription_granted_title' => 'Se le asignó el plan «:plan»',
        'subscription_granted_message' => 'Enhorabuena, <b>:name</b>: el plan <b>":plan"</b> está activo en su cuenta.
Todo lo que incluye el plan está disponible desde este momento.
<b>Vigente hasta:</b> :date
<b>Método de activación:</b> asignado por :actor
<a href=":support_url">Si no esperaba esta activación, contáctenos de inmediato</a>
<b>:thanks</b>',
        'subscription_granted_payment_message' => 'Enhorabuena, <b>:name</b>: el plan <b>":plan"</b> está activo en su cuenta.
Todo lo que incluye el plan está disponible desde este momento.
<b>Vigente hasta:</b> :date
<b>Importe:</b> :amount :currency
<b>N.º de pago:</b> <code>:payment_id</code>
<b>Activado por:</b> :actor
<a href=":support_url">Si no realizó este pago, contáctenos de inmediato</a>
<b>:thanks</b>',
        'subscription_revoked_title' => 'El administrador revocó una suscripción',
        'subscription_granted_queued_message' => 'Enhorabuena, <b>:name</b>: el plan <b>":plan"</b> empieza el :start y dura hasta el :date. Hasta entonces sigue vigente su plan actual. Asignado por :actor. <a href=":support_url">Si no lo esperaba, contáctenos de inmediato</a>
<b>:thanks</b>',
        'subscription_granted_payment_queued_message' => 'Enhorabuena, <b>:name</b>: el plan <b>":plan"</b> empieza el :start y dura hasta el :date. Hasta entonces sigue vigente su plan actual. Importe: :amount :currency. ID de pago: <code>:payment_id</code>. Asignado por :actor. <a href=":support_url">Si usted no hizo este pago, contáctenos de inmediato</a>
<b>:thanks</b>',
        'subscription_revoked_message' => ':actor revocó la suscripción :plan de su cuenta. El historial de pagos se conservó. Contacte con soporte si tiene preguntas.',
        'subscription_auto_renew_stopped_title' => 'Renovación automática desactivada',
        'subscription_auto_renew_stopped_message' => ':actor cambió tu cuenta al plan :plan. La renovación automática se desactivó porque el precio que aceptaste ya no se aplica: paga el siguiente periodo para volver a activarla.',
        'subscription_expiring_freeze_message' => 'Tu plan :plan finaliza el :date. Tiempo restante: :days día(s). Después, :sets de tus conjuntos seguirán abiertos para leer y jugar, pero no se podrán editar. Renueva con antelación para seguir editándolos.',
        'subscription_ends_today_freeze_message' => 'Tu plan :plan finaliza hoy, :date. Después, :sets de tus conjuntos seguirán abiertos para leer y jugar, pero no se podrán editar. Renueva ahora para seguir editándolos.',
        'subscription_lapsed_title' => 'Tu plan ha finalizado',
        'subscription_lapsed_message' => 'Tu plan :plan finalizó el :date. Tus conjuntos siguen aquí y se pueden jugar: renueva para volver a editarlos.',
        'subscription_lapsed_freeze_message' => 'Tu plan :plan finalizó el :date y :sets de tus conjuntos son ahora de solo lectura. No se ha eliminado nada y se pueden seguir jugando: renueva para volver a editarlos.',
        'subscription_plan_change_title' => 'Su plan cambia pronto',
        'subscription_plan_change_message' => 'Su plan :current termina el :date; después continúa :next hasta el :end.',
        'subscription_plan_change_charge_message' => 'Su plan :current termina el :date; alrededor de esa fecha se cargará el pago de :next en su tarjeta guardada.',
        'subscription_plan_change_today_message' => 'Su plan :current termina hoy; después continúa :next hasta el :end.',
        'subscription_plan_change_today_charge_message' => 'Su plan :current termina hoy; el cargo de :next en su tarjeta guardada aún está pendiente.',
        'subscription_plan_change_today_charge_title' => 'Su cambio de plan está pendiente',
        'subscription_plan_change_today_title' => 'Su plan cambia hoy',
        'subscription_expiring_title' => 'Su suscripción termina pronto',
        'subscription_expiring_message' => 'El plan :plan termina el :date. Tiempo restante: :days día(s). Renueve con antelación para mantener el acceso.',
        'subscription_ends_today_title' => 'Su suscripción termina hoy',
        'subscription_ends_today_message' => 'El plan :plan termina hoy, el :date. Renuévelo ahora para mantener el acceso sin interrupciones.',
        'free_expiring_title' => 'Su periodo gratuito termina pronto',
        'free_expiring_message' => 'Su periodo gratuito termina el :date. Tiempo restante: :days día(s). Elija un plan para seguir creando y editando sus juegos y materiales.',
        'free_ends_today_title' => 'Su periodo gratuito termina hoy',
        'free_ends_today_message' => 'Su periodo gratuito termina hoy, el :date. Elija un plan para seguir creando y editando; todo lo que ya creó seguirá disponible.',
        'subscription_ended_title' => 'Su suscripción ha finalizado',
        'subscription_ended_message' => 'Su suscripción :plan ha finalizado y las funciones de pago ya no están disponibles. Puede restablecer el acceso en cualquier momento eligiendo un plan.',
        'renewal_failed_title' => 'La renovación automática falló',
        'renewal_failed_without_period_title' => 'La renovación automática falló',
        'renewal_failed_message' => 'El cargo automático de :plan mediante :provider no se completó. La tarjeta se reintentará automáticamente y su acceso continúa hasta :expire_date. Contacte con soporte si necesita sustituir la tarjeta.',
        'renewal_failed_without_period_message' => 'El cargo automático de :plan mediante :provider no se completó. La tarjeta se reintentará automáticamente. Contacte con soporte si necesita sustituir la tarjeta.',
    ],
    'account' => [
        'new_device_title' => 'Inicio de sesión desde un dispositivo nuevo',
        'new_device_message' => "Se inició sesión en su cuenta desde un navegador que no habíamos visto antes.\n<b>Navegador:</b> :device\n<b>Ubicación:</b> :location\n<b>Hora:</b> :time\nSi no fue usted, cambie su contraseña y cierre esa sesión activa en su perfil.",
        'known_device_title' => 'Inicio de sesión desde una ubicación nueva',
        'known_device_message' => "Se inició sesión en su cuenta desde un navegador conocido, pero en una red que no habíamos visto antes.\n<b>Navegador:</b> :device\n<b>Ubicación:</b> :location\n<b>Hora:</b> :time\nSi no fue usted, cambie su contraseña y cierre esa sesión activa en su perfil.",
        'verified_title' => 'Cuenta verificada',
        'verified_message' => 'Un administrador verificó su cuenta. Las funciones que requieren verificación ya están disponibles.',
        'unverified_title' => 'Estado de verificación actualizado',
        'unverified_message' => 'Un administrador retiró la verificación de su cuenta. Si necesita ayuda, contacte con soporte.',
        'banned_title' => 'Acceso a la cuenta restringido',
        'banned_message' => 'Un administrador restringió temporalmente el acceso a su cuenta. Si cree que se trata de un error, contacte con soporte.',
        'unbanned_title' => 'Acceso a la cuenta restablecido',
        'unbanned_message' => 'Un administrador restableció el acceso a su cuenta. Ya puede iniciar sesión de nuevo.',
        'role_changed_title' => 'Rol de la cuenta actualizado',
        'role_changed_message' => 'Un administrador cambió el rol de su cuenta a :role.',
        'password_changed_title' => 'Contraseña de la cuenta cambiada',
        'password_changed_message' => ':actor cambió la contraseña de su cuenta desde el panel de administración. Las sesiones existentes fueron revocadas.',
        'email_preferences_title' => 'Preferencias de correo modificadas',
        'email_preferences_message' => 'Un administrador cambió qué categorías de correo recibe su cuenta. Puede revisarlas y cambiarlas usted mismo en su perfil.',
        'password_reset_requested_title' => 'Se solicitó restablecer la contraseña',
        'password_reset_requested_message' => ':actor solicitó un restablecimiento de contraseña desde el panel de administración. Las instrucciones se enviaron a su correo electrónico.',
        'email_changed_title' => 'Dirección de correo de la cuenta cambiada',
        'email_changed_message' => 'La dirección de correo de su cuenta se cambió a :email. Si no fue usted, contacte con el soporte de inmediato.',
        'placeholder_email_title' => 'Añada su email',
        'placeholder_email_message' => 'Su cuenta se trasladó desde el sitio anterior sin email. Añada su email real en el perfil para poder restablecer la contraseña y recibir avisos importantes.',
    ],
    'senders' => [
        'system' => 'Sistema',
        'admin' => 'Administrador',
        'operator' => 'Operador',
        'user' => 'Usuario',
    ],
    'relative' => [
        'second' => '{1} :count segundo|[2,*] :count segundos',
        'minute' => '{1} :count minuto|[2,*] :count minutos',
        'hour' => '{1} :count hora|[2,*] :count horas',
        'day' => '{1} :count día|[2,*] :count días',
        'month' => '{1} :count mes|[2,*] :count meses',
        'year' => '{1} :count año|[2,*] :count años',
        'ago' => 'hace',
        'from_now' => 'desde ahora',
    ],
    'email_categories' => [
        'transactional' => 'Cuenta y seguridad',
        'transactional_help' => 'Avisos de inicio de sesión, recibos y cambios de cuenta.',
        'updates' => 'Novedades del producto',
        'updates_help' => 'Noticias sobre funciones, versiones y cambios del servicio.',
        'promotions' => 'Ofertas y promociones',
        'promotions_help' => 'Descuentos, campañas y ofertas de temporada.',
        'social' => 'Comunidad',
        'social_help' => 'Actividad de docentes y grupos que sigue.',
    ],
    'email' => [
        'greeting' => 'Hola, :name',
        'open' => 'Abrir',
        'unsubscribe' => 'Cancelar suscripción',
        'category_note_opt_out' => 'Este es un mensaje de :category para su cuenta. Puede desactivarlos cuando quiera.',
        'sender_note' => 'Enviado por :app.',
        'unsubscribe_confirm_title' => '¿Cancelar la suscripción a :category?',
        'unsubscribe_confirm_description' => 'Dejará de recibir estos mensajes: :category',
        'unsubscribe_action' => 'Cancelar suscripción',
        'unsubscribed_title' => 'Suscripción cancelada',
        'unsubscribed_description' => 'Ya no le enviaremos mensajes de :category.',
        'resubscribe_action' => 'Volver a suscribirse',
        'back_home' => 'Inicio',
        'unsubscribed_status' => 'Su elección se ha guardado.',
        'resubscribed_status' => 'Su elección se ha guardado.',
        'acting_on_address' => 'Esto se aplica a :email',
        'all_preferences' => 'Todas las preferencias',
        'link_expired_title' => 'Este enlace ya no funciona',
        'link_expired_description' => 'Los enlaces para cancelar la suscripción caducan y solo se abren desde el mensaje en el que llegaron. Abra sus preferencias para cambiar lo que recibe.',
        'transactional_note' => 'Los mensajes de cuenta y seguridad siempre se envían y no se pueden desactivar.',
    ],
];
