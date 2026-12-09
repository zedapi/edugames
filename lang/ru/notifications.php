<?php

return [
    'title' => 'Уведомления',
    'common' => [
        'thanks_service' => 'Спасибо, что пользуетесь EduGames.uz.',
        'thanks_choice' => 'Спасибо, что выбрали EduGames.uz.',
        'thanks_support' => 'Спасибо за вашу поддержку.',
    ],
    'page_title' => 'Уведомления',
    'page_subtitle' => 'Здесь появляются ваши последние оповещения и обновления.',
    'view_all' => 'Показать все',
    'mark_all_read' => 'Отметить все как прочитанные',
    'all_marked_read' => 'Все уведомления отмечены как прочитанные.',
    'delete' => 'Удалить',
    'deleted' => 'Уведомление удалено.',
    'delete_confirm_title' => 'Удалить уведомление?',
    'delete_confirm_text' => 'Это уведомление будет удалено без возможности восстановления.',
    'delete_confirm_yes' => 'Удалить',
    'delete_confirm_no' => 'Отмена',
    'summary' => ':total уведомлений, непрочитанных: :unread',
    'summary_no_unread' => ':total уведомлений',
    'empty_title' => 'Пока пусто',
    'empty_text' => 'Новые сообщения появятся здесь.',
    'empty_message' => 'Текст уведомления недоступен.',
    'back_to_notifications' => 'Назад к уведомлениям',
    'read' => 'Прочитано',
    'unread' => 'Не прочитано',
    'open_link' => 'Открыть ссылку',
    'browser_push' => [
        'title' => 'Push браузера',
        'description' => 'Получайте важные уведомления, даже когда эта вкладка закрыта.',
        'enable' => 'Включить',
        'disable' => 'Выключить',
        'enabled' => 'Push браузера включен на этом устройстве.',
        'disabled' => 'Push браузера сейчас выключен на этом устройстве.',
        'unsupported' => 'Этот браузер не поддерживает push-уведомления.',
        'blocked' => 'Разрешение на уведомления заблокировано. Включите его в настройках браузера.',
        'syncing' => 'Проверяем статус...',
        'prompt' => 'Включите, чтобы получать мгновенные уведомления в браузере.',
        'subscribed' => 'Push браузера включен.',
        'unsubscribed' => 'Push браузера выключен.',
        'enable_failed' => 'Не удалось включить push браузера.',
        'disable_failed' => 'Не удалось выключить push браузера.',
    ],
    'untitled' => 'Уведомление без названия',
    'permission_request' => 'запрашивает разрешение на изменение',
    'project' => 'Проект',
    'minutes_ago' => ':count мин. назад',
    'types' => [
        'info' => 'Инфо',
        'success' => 'Успешно',
        'warning' => 'Предупреждение',
        'error' => 'Ошибка',
    ],
    'billing' => [
        'payment_success_title' => 'Платеж успешно выполнен',
        'payment_success_started_title' => 'Тариф :tarifname активирован',
        'payment_success_extended_title' => 'Подписка :tarifname продлена',
        'premium_eyebrow' => 'Ваш тариф',
        'premium_valid_until' => 'До :date',
        'premium_cta' => 'Посмотреть возможности',
        'payment_receipt_cta' => 'История платежей',
        'renew_cta' => 'Продлить тариф',
        'payment_success_message' => 'Поздравляем — тариф <b>:plan</b> активирован в вашем аккаунте. Платеж :amount :currency подтвержден.',
        'payment_success_started_message' => 'Поздравляем, <b>:name</b> — тариф <b>":tarifname"</b> активирован в вашем аккаунте.
Все возможности тарифа <b>:tarifname</b> открыты для вас с этой минуты.
<b>Действует до:</b> :expire_date
<b>Сумма платежа:</b> :amount :currency
<a href=":support_url">Если этот платеж совершали не вы, срочно свяжитесь с нами</a>
<b>ID платежа:</b> <code>:payment_id</code>
<b>Способ оплаты:</b> :provider · :platform
<b>:thanks</b>',
        'payment_success_extended_message' => 'Поздравляем, <b>:name</b> — подписка <b>":tarifname"</b> продлена, перерыва не будет.
Все возможности тарифа <b>:tarifname</b> остаются открытыми.
<b>Новый срок:</b> :expire_date
<b>Прежний срок:</b> :previous_expire_date
<b>Сумма платежа:</b> :amount :currency
<a href=":support_url">Если этот платеж совершали не вы, срочно свяжитесь с нами</a>
<b>ID платежа:</b> <code>:payment_id</code>
<b>Способ оплаты:</b> :provider · :platform
<b>:thanks</b>',
        'payment_failed_title' => 'Платеж не завершен',
        'subscription_renewal_held_title' => 'Платёж не подтверждён',
        'subscription_renewal_held_message' => 'Мы не смогли подтвердить продление по карте, поэтому доступ приостановлен. Вы можете оплатить снова прямо сейчас. Если прежнее списание всё же пройдёт, оно добавится к тарифу как дополнительный период — ничего не потеряется.',
        'payment_success_queued_title' => ':tarifname продлевается с :start_date',
        'payment_success_queued_message' => 'Продление <b>":tarifname"</b> оплачено. Оно начнётся :start_date и будет действовать до :expire_date; до этого действует ваш текущий тариф. Оплачено: :amount :currency. ID платежа: <code>:payment_id</code>.',
        'payment_failed_message' => 'Не удалось завершить платеж :amount :currency за тариф :plan. ID платежа: :payment_id. Попробуйте еще раз или обратитесь в поддержку.',
        'subscription_granted_title' => 'Вам назначен тариф «:plan»',
        'subscription_granted_message' => 'Поздравляем, <b>:name</b> — тариф <b>":plan"</b> активирован на вашем аккаунте.
Все возможности тарифа открыты с этого момента.
<b>Действует до:</b> :date
<b>Способ активации:</b> назначен пользователем :actor
<a href=":support_url">Если вы не ожидали эту активацию, свяжитесь с нами сразу</a>
<b>:thanks</b>',
        'subscription_granted_payment_message' => 'Поздравляем, <b>:name</b> — тариф <b>":plan"</b> активирован на вашем аккаунте.
Все возможности тарифа открыты с этого момента.
<b>Действует до:</b> :date
<b>Сумма оплаты:</b> :amount :currency
<b>Номер платежа:</b> <code>:payment_id</code>
<b>Активировал:</b> :actor
<a href=":support_url">Если вы не совершали этот платёж, свяжитесь с нами сразу</a>
<b>:thanks</b>',
        'subscription_revoked_title' => 'Администратор отменил подписку',
        'subscription_granted_queued_message' => 'Поздравляем, <b>:name</b> — тариф <b>":plan"</b> начнётся :start и будет действовать до :date. До этого действует ваш текущий тариф. Назначил: :actor. <a href=":support_url">Если вы этого не ожидали, сразу свяжитесь с нами</a>
<b>:thanks</b>',
        'subscription_granted_payment_queued_message' => 'Поздравляем, <b>:name</b> — тариф <b>":plan"</b> начнётся :start и будет действовать до :date. До этого действует ваш текущий тариф. Сумма: :amount :currency. ID платежа: <code>:payment_id</code>. Назначил: :actor. <a href=":support_url">Если вы не совершали этот платёж, сразу свяжитесь с нами</a>
<b>:thanks</b>',
        'subscription_revoked_message' => ':actor отменил подписку :plan в вашем аккаунте. История платежей сохранена. Если у вас есть вопросы, обратитесь в поддержку.',
        'subscription_auto_renew_stopped_title' => 'Автопродление отключено',
        'subscription_auto_renew_stopped_message' => ':actor перевёл ваш аккаунт на тариф :plan. Автопродление отключено, так как согласованная вами цена больше не действует — оплатите следующий период, чтобы включить его снова.',
        'subscription_expiring_freeze_message' => 'Тариф :plan заканчивается :date. Осталось дней: :days. После этого :sets ваших наборов останутся доступны для просмотра и игры, но их нельзя будет редактировать. Продлите тариф заранее, чтобы продолжить редактирование.',
        'subscription_ends_today_freeze_message' => 'Тариф :plan заканчивается сегодня, :date. После этого :sets ваших наборов останутся доступны для просмотра и игры, но их нельзя будет редактировать. Продлите тариф сейчас, чтобы продолжить редактирование.',
        'subscription_lapsed_title' => 'Срок вашего тарифа истёк',
        'subscription_lapsed_message' => 'Тариф :plan закончился :date. Ваши наборы на месте, в них можно играть — продлите тариф, чтобы снова их редактировать.',
        'subscription_lapsed_freeze_message' => 'Тариф :plan закончился :date, и :sets ваших наборов перешли в режим только для просмотра. Ничего не удалено, в них по-прежнему можно играть — продлите тариф, чтобы снова их редактировать.',
        'subscription_plan_change_title' => 'Ваш тариф скоро сменится',
        'subscription_plan_change_message' => 'Ваш тариф :current заканчивается :date; затем до :end действует :next.',
        'subscription_plan_change_charge_message' => 'Ваш тариф :current заканчивается :date; примерно в этот день с сохранённой карты будет списана оплата за :next.',
        'subscription_plan_change_today_message' => 'Ваш тариф :current заканчивается сегодня; затем до :end действует :next.',
        'subscription_plan_change_today_charge_message' => 'Ваш тариф :current заканчивается сегодня; списание за :next с сохранённой карты ещё не подтверждено.',
        'subscription_plan_change_today_charge_title' => 'Смена тарифа ещё не завершена',
        'subscription_plan_change_today_title' => 'Ваш тариф меняется сегодня',
        'subscription_expiring_title' => 'Срок подписки скоро закончится',
        'subscription_expiring_message' => 'Тариф :plan заканчивается :date. Осталось: :days дн. Продлите заранее, чтобы сохранить доступ.',
        'subscription_ends_today_title' => 'Подписка заканчивается сегодня',
        'subscription_ends_today_message' => 'Тариф :plan заканчивается сегодня, :date. Продлите его сейчас, чтобы не потерять доступ.',
        'free_expiring_title' => 'Бесплатный период скоро закончится',
        'free_expiring_message' => 'Бесплатный период заканчивается :date. Осталось: :days дн. Выберите тариф, чтобы продолжить создавать и редактировать игры и материалы.',
        'free_ends_today_title' => 'Бесплатный период заканчивается сегодня',
        'free_ends_today_message' => 'Бесплатный период заканчивается сегодня, :date. Выберите тариф, чтобы продолжить создавать и редактировать; всё созданное ранее останется доступным.',
        'subscription_ended_title' => 'Подписка завершена',
        'subscription_ended_message' => 'Ваша подписка по тарифу :plan завершена, платные возможности больше недоступны. Вы можете в любой момент выбрать тариф и восстановить доступ.',
        'renewal_failed_title' => 'Автоматическое продление не удалось',
        'renewal_failed_without_period_title' => 'Автоматическое продление не удалось',
        'renewal_failed_message' => 'Автоматическое списание за тариф :plan через :provider не прошло. Карта будет автоматически проверена повторно, а доступ сохранится до :expire_date. Если карту нужно заменить, обратитесь в поддержку.',
        'renewal_failed_without_period_message' => 'Автоматическое списание за тариф :plan через :provider не прошло. Карта будет автоматически проверена повторно. Если карту нужно заменить, обратитесь в поддержку.',
    ],
    'account' => [
        'new_device_title' => 'Вход с нового устройства',
        'new_device_message' => "В ваш аккаунт вошли из браузера, который мы раньше не видели.\n<b>Браузер:</b> :device\n<b>Местоположение:</b> :location\n<b>Время:</b> :time\nЕсли это были не вы, смените пароль и завершите этот активный сеанс в профиле.",
        'known_device_title' => 'Вход из нового места',
        'known_device_message' => "В ваш аккаунт вошли со знакомого браузера, но через сеть, которую мы раньше не видели.\n<b>Браузер:</b> :device\n<b>Местоположение:</b> :location\n<b>Время:</b> :time\nЕсли это были не вы, смените пароль и завершите этот активный сеанс в профиле.",
        'verified_title' => 'Аккаунт подтвержден',
        'verified_message' => 'Администратор подтвердил ваш аккаунт. Возможности, требующие подтверждения, теперь доступны.',
        'unverified_title' => 'Статус подтверждения обновлен',
        'unverified_message' => 'Администратор снял подтверждение с вашего аккаунта. Если нужна помощь, обратитесь в поддержку.',
        'banned_title' => 'Доступ к аккаунту ограничен',
        'banned_message' => 'Администратор временно ограничил доступ к вашему аккаунту. Если вы считаете это ошибкой, обратитесь в поддержку.',
        'unbanned_title' => 'Доступ к аккаунту восстановлен',
        'unbanned_message' => 'Администратор снял ограничение с вашего аккаунта. Теперь вы можете войти снова.',
        'role_changed_title' => 'Роль аккаунта обновлена',
        'role_changed_message' => 'Администратор изменил роль вашего аккаунта на :role.',
        'password_changed_title' => 'Пароль аккаунта изменен',
        'password_changed_message' => ':actor изменил пароль вашего аккаунта через админ-панель. Активные сессии были отозваны.',
        'email_preferences_title' => 'Настройки писем изменены',
        'email_preferences_message' => 'Администратор изменил, какие категории писем получает ваш аккаунт. Вы можете просмотреть и изменить их сами в профиле.',
        'password_reset_requested_title' => 'Запрошен сброс пароля',
        'password_reset_requested_message' => ':actor запустил сброс пароля из админ-панели. Инструкции для сброса отправлены на ваш email.',
        'email_changed_title' => 'Email аккаунта изменен',
        'email_changed_message' => 'Email вашего аккаунта изменен на :email. Если это были не вы, немедленно обратитесь в поддержку.',
        'placeholder_email_title' => 'Укажите ваш email',
        'placeholder_email_message' => 'Ваш аккаунт перенесён со старого сайта без email. Укажите в профиле настоящий email, чтобы можно было восстановить пароль и получать важные уведомления.',
    ],
    'senders' => [
        'system' => 'Система',
        'admin' => 'Администратор',
        'operator' => 'Оператор',
        'user' => 'Пользователь',
    ],
    'relative' => [
        'second' => ':count секунда|:count секунды|:count секунд',
        'minute' => ':count минута|:count минуты|:count минут',
        'hour' => ':count час|:count часа|:count часов',
        'day' => ':count день|:count дня|:count дней',
        'month' => ':count месяц|:count месяца|:count месяцев',
        'year' => ':count год|:count года|:count лет',
        'ago' => 'назад',
        'from_now' => 'спустя',
    ],
    'email_categories' => [
        'transactional' => 'Аккаунт и безопасность',
        'transactional_help' => 'Оповещения о входе, чеки и изменения аккаунта.',
        'updates' => 'Обновления продукта',
        'updates_help' => 'Новости о возможностях, релизах и изменениях сервиса.',
        'promotions' => 'Предложения и акции',
        'promotions_help' => 'Скидки, кампании и сезонные предложения.',
        'social' => 'Сообщество',
        'social_help' => 'Активность учителей и групп, за которыми вы следите.',
    ],
    'email' => [
        'greeting' => 'Здравствуйте, :name',
        'open' => 'Открыть',
        'unsubscribe' => 'Отписаться',
        'category_note_opt_out' => 'Это письмо категории «:category» для вашего аккаунта. Вы можете отключить их в любой момент.',
        'sender_note' => 'Отправитель: :app.',
        'unsubscribe_confirm_title' => 'Отписаться от «:category»?',
        'unsubscribe_confirm_description' => 'Вы перестанете получать такие письма: :category',
        'unsubscribe_action' => 'Отписаться',
        'unsubscribed_title' => 'Вы отписаны',
        'unsubscribed_description' => 'Мы больше не будем присылать письма «:category».',
        'resubscribe_action' => 'Подписаться снова',
        'back_home' => 'На главную',
        'unsubscribed_status' => 'Ваш выбор сохранён.',
        'resubscribed_status' => 'Ваш выбор сохранён.',
        'acting_on_address' => 'Относится к адресу :email',
        'all_preferences' => 'Все настройки',
        'link_expired_title' => 'Ссылка больше не действует',
        'link_expired_description' => 'Срок действия ссылок для отписки истекает, и открыть их можно только из того письма, в котором они пришли. Откройте настройки, чтобы изменить, что вы получаете.',
        'transactional_note' => 'Письма об аккаунте и безопасности приходят всегда, их нельзя отключить.',
    ],
];
