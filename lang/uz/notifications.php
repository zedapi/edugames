<?php

return [
    'title' => 'Bildirishnomalar',
    'common' => [
        'thanks_service' => 'EduGames.uz xizmatlaridan foydalanganingiz uchun rahmat.',
        'thanks_choice' => 'EduGames.uz ni tanlaganingiz uchun rahmat.',
        'thanks_support' => "Bizni qo'llab-quvvatlaganingiz uchun rahmat.",
    ],
    'page_title' => 'Bildirishnomalar',
    'page_subtitle' => "So'nggi ogohlantirishlar va yangilanishlar shu yerda ko'rinadi.",
    'view_all' => "Barchasini ko'rish",
    'mark_all_read' => "Barchasini o'qilgan deb belgilash",
    'all_marked_read' => "Barcha bildirishnomalar o'qilgan deb belgilandi.",
    'delete' => "O'chirish",
    'deleted' => "Bildirishnoma o'chirildi.",
    'delete_confirm_title' => "Bildirishnoma o'chirilsinmi?",
    'delete_confirm_text' => "Bu bildirishnoma butunlay o'chiriladi.",
    'delete_confirm_yes' => "O'chirish",
    'delete_confirm_no' => 'Bekor qilish',
    'summary' => ':total ta bildirishnoma, :unread tasi yangi',
    'summary_no_unread' => ':total ta bildirishnoma',
    'empty_title' => "Hozircha bo'sh",
    'empty_text' => 'Yangi xabarlar shu yerda chiqadi.',
    'empty_message' => 'Xabar matni mavjud emas.',
    'back_to_notifications' => 'Bildirishnomalarga qaytish',
    'read' => "O'qilgan",
    'unread' => "O'qilmagan",
    'open_link' => "Havolaga o'tish",
    'browser_push' => [
        'title' => 'Muhim xabarlarni o\'tkazib yubormang',
        'description' => 'Tarif muddati, to\'lov va akkaunt xavfsizligi haqidagi muhim xabarlarni sayt yopiq bo\'lsa ham oling. Ruxsat faqat siz tanlagan qurilmada ishlaydi.',
        'enable' => 'Bildirishnomalarni yoqish',
        'disable' => 'Bu qurilmada o\'chirish',
        'enabled' => 'Tayyor — muhim xabarlar shu qurilmaga yuboriladi.',
        'disabled' => 'Ruxsat berilgan, lekin bu qurilma hali xabarlar ro\'yxatiga ulanmagan. Qayta yoqib ko\'ring.',
        'unsupported' => 'Bu brauzer push bildirishnomalarini qo\'llab-quvvatlamaydi. Chrome yoki boshqa zamonaviy brauzerda urinib ko\'ring.',
        'blocked' => 'Brauzer bildirishnomalarni bloklagan. Sayt sozlamalaridan ruxsat bering, so\'ng shu yerga qayting.',
        'syncing' => 'Qurilma xabarlarga ulanmoqda...',
        'prompt' => 'Muhim xabarlardan xabardor bo\'lish uchun bildirishnomalarni yoqing.',
        'subscribed' => 'Tayyor — muhim xabarlar shu qurilmaga yuboriladi.',
        'unsubscribed' => 'Bu qurilmada bildirishnomalar o\'chirildi.',
        'enable_failed' => 'Bildirishnomalarni yoqib bo\'lmadi. Brauzer ruxsatini tekshirib, qayta urinib ko\'ring.',
        'disable_failed' => 'Bildirishnomalarni o\'chirib bo\'lmadi. Qayta urinib ko\'ring.',
    ],
    'untitled' => 'Nomsiz bildirishnoma',
    'permission_request' => "o'zgartirish uchun ruxsat so'radi",
    'project' => 'Loyiha',
    'minutes_ago' => ':count daqiqa oldin',
    'types' => [
        'info' => "Ma'lumot",
        'success' => 'Muvaffaqiyatli',
        'warning' => 'Ogohlantirish',
        'error' => 'Xato',
    ],
    'billing' => [
        'payment_success_title' => "To'lov muvaffaqiyatli amalga oshirildi",
        'payment_success_started_title' => ':tarifname tarifi faollashtirildi',
        'payment_success_extended_title' => ':tarifname obunasi uzaytirildi',
        'premium_eyebrow' => 'Tarifingiz',
        'premium_valid_until' => ':date gacha',
        'premium_cta' => "Imkoniyatlarni ko'rish",
        'payment_receipt_cta' => "To'lovlar tarixi",
        'renew_cta' => 'Tarifni uzaytirish',
        'payment_success_message' => "<b>To'lovingiz muvaffaqiyatli qabul qilindi.</b>
<b>:plan</b> tarifi hisobingizda faol. To'langan summa: <b>:amount :currency</b>.",
        'payment_success_started_message' => "<b>Tabriklaymiz, :name!</b>
<b>\":tarifname\"</b> tarifi hisobingizda faollashtirildi.
<b>Amal qilish muddati:</b> :expire_date
<b>To'lov summasi:</b> :amount :currency
<b>To'lov ID:</b> <code>:payment_id</code>
<b>To'lov usuli:</b> :provider · :platform
<a href=\":support_url\">Agar bu to'lovni siz amalga oshirmagan bo'lsangiz, yordam markaziga murojaat qiling</a>
<b>:thanks</b>",
        'payment_success_extended_message' => "<b>Tabriklaymiz, :name!</b>
<b>\":tarifname\"</b> obunangiz uzaytirildi. Xizmatlardan foydalanishda uzilish bo'lmaydi.
<b>Yangi muddat:</b> :expire_date
<b>Avvalgi muddat:</b> :previous_expire_date
<b>To'lov summasi:</b> :amount :currency
<b>To'lov ID:</b> <code>:payment_id</code>
<b>To'lov usuli:</b> :provider · :platform
<a href=\":support_url\">Agar bu to'lovni siz amalga oshirmagan bo'lsangiz, yordam markaziga murojaat qiling</a>
<b>:thanks</b>",
        'payment_withheld_title' => 'Bu to\'lov hech qanday tarifni yoqmadi',
        'payment_withheld_message' => 'To\'lovingiz (:amount :currency) qabul qilindi, lekin u hech qanday tarifni yoqmadi. Yordam markaziga murojaat qiling. To\'lov ID: <code>:payment_id</code>.',
        'payment_licence_deferred_title' => 'To\'lov qabul qilindi, maktab litsenziyasiga hali qo\'llanmadi',
        'payment_licence_deferred_message' => 'To\'lovingiz (:amount :currency) qabul qilindi, lekin u maktab litsenziyasiga hali qo\'llanmadi. Yordam markaziga murojaat qiling. To\'lov ID: <code>:payment_id</code>.',
        'payment_failed_title' => "To'lov yakunlanmadi",
        'subscription_renewal_held_title' => 'Avtomatik uzaytirish tasdiqlanmadi',
        'subscription_renewal_held_message' => "<b>Avtomatik uzaytirish tasdiqlanmadi.</b>
Saqlangan kartangizdan to'lov olinmadi, shu sababli tarifingizga kirish vaqtincha to'xtadi.
Tarifni qayta yoqish uchun hozir to'lovni amalga oshiring. Agar avvalgi to'lov keyinroq o'tsa, u tarifingizga qo'shimcha muddat sifatida qo'shiladi — hech narsa yo'qolmaydi.",
        'payment_success_queued_title' => ':tarifname :start_date kuni uzaytiriladi',
        'payment_success_queued_message' => "<b>\":tarifname\"</b> tarifini uzaytirish to'lovi qabul qilindi.
<b>Faollashish sanasi:</b> :start_date
<b>Yangi amal qilish muddati:</b> :expire_date
Ungacha joriy tarifingiz amalda qoladi.
<b>To'langan summa:</b> :amount :currency
<b>To'lov ID:</b> <code>:payment_id</code>",
        'payment_failed_message' => "<b>:plan</b> tarifi uchun <b>:amount :currency</b> to'lovni amalga oshirib bo'lmadi.
<b>To'lov ID:</b> <code>:payment_id</code>
To'lovni qayta amalga oshiring. Muammo davom etsa, yordam markaziga murojaat qiling.",
        'subscription_granted_title' => ':plan tarifi sizga biriktirildi',
        'subscription_granted_message' => "<b>Tabriklaymiz, :name!</b>
<b>\":plan\"</b> tarifi sizga biriktirildi.
<b>Amal qilish muddati:</b> :date
<b>Biriktirgan administrator:</b> :actor
<a href=\":support_url\">Agar bu amalni kutmagan bo'lsangiz, yordam markaziga murojaat qiling</a>
<b>:thanks</b>",
        'subscription_granted_payment_message' => "<b>Tabriklaymiz, :name!</b>
<b>\":plan\"</b> tarifi sizga biriktirildi.
<b>Amal qilish muddati:</b> :date
<b>To'lov summasi:</b> :amount :currency
<b>To'lov ID:</b> <code>:payment_id</code>
<b>Biriktirgan administrator:</b> :actor
<a href=\":support_url\">Agar bu to'lovni siz amalga oshirmagan bo'lsangiz, yordam markaziga murojaat qiling</a>
<b>:thanks</b>",
        'subscription_revoked_title' => 'Tarif bekor qilindi',
        'subscription_granted_queued_message' => '<b>Tabriklaymiz, :name!</b>
<b>":plan"</b> tarifi :start kuni faollashadi va :date gacha amal qiladi. Ungacha joriy tarifingiz amalda qoladi.
<b>Biriktirgan administrator:</b> :actor
<a href=":support_url">Agar bu amalni kutmagan bo\'lsangiz, yordam markaziga murojaat qiling</a>
<b>:thanks</b>',
        'subscription_granted_payment_queued_message' => '<b>Tabriklaymiz, :name!</b>
<b>":plan"</b> tarifi :start kuni faollashadi va :date gacha amal qiladi. Ungacha joriy tarifingiz amalda qoladi.
<b>To\'lov summasi:</b> :amount :currency
<b>To\'lov ID:</b> <code>:payment_id</code>
<b>Biriktirgan administrator:</b> :actor
<a href=":support_url">Agar bu to\'lovni siz amalga oshirmagan bo\'lsangiz, yordam markaziga murojaat qiling</a>
<b>:thanks</b>',
        'subscription_revoked_message' => "<b>:actor</b> hisobingizdagi <b>:plan</b> tarifini bekor qildi.
To'lovlar tarixi saqlanib qoldi. Tarifni qayta tanlash yoki savol berish uchun yordam markaziga murojaat qiling.",
        'subscription_auto_renew_stopped_title' => "Avtomatik uzaytirish o'chirildi",
        'subscription_auto_renew_stopped_message' => "<b>:actor</b> hisobingizni <b>:plan</b> tarifiga o'tkazdi.
Avtomatik uzaytirish o'chirildi, chunki bu tarif uchun avvalgi kelishilgan narx endi amal qilmaydi.
Keyingi davrda ham shu tarifdan foydalanish uchun uni To'lovlar bo'limidan qayta uzaytiring.",
        'subscription_expiring_freeze_message' => "<b>:plan</b> tarifingiz <b>:date</b> kuni tugaydi. Hali <b>:days kun</b> qoldi.
<b>:sets ta</b> to'plamingiz saqlanadi, ochiq qoladi va ularni o'ynash mumkin bo'ladi.
Tarifni uzaytirish esa keyingi darslarda ularni sinf yoki mavzuga moslash, xatolarni tuzatish, yangi savollar qo'shish va yangi to'plamlar yaratish imkonini uzluksiz saqlab qoladi.
Hozir uzaytirsangiz, tayyor materiallaringizdan foydalanishda tanaffus bo'lmaydi.",
        'subscription_ends_today_freeze_message' => "<b>:plan</b> tarifingiz bugun, <b>:date</b> kuni tugaydi.
<b>:sets ta</b> to'plamingiz o'chirilmaydi — ular saqlanadi va o'ynash uchun ochiq qoladi.
Tarifni hozir uzaytirish tayyor dars materiallarini kerakli paytda yangilash, moslashtirish va ulardan qayta foydalanish imkonini yopilmasdan qoldiradi.",
        'subscription_lapsed_title' => 'Tarifingiz muddati tugadi',
        'subscription_lapsed_message' => "<b>:plan</b> tarifingiz <b>:date</b> kuni tugadi.
To'plamlaringiz o'chirilmagan: ular ochiq va o'ynash mumkin.
Tarifni qayta yoqsangiz, materiallarni keyingi darslarga moslashtirish, xatolarni tuzatish va yangi to'plamlar yaratish imkoniyati darhol tiklanadi.",
        'subscription_lapsed_freeze_message' => "<b>:plan</b> tarifingiz <b>:date</b> kuni tugadi.
<b>:sets ta</b> to'plamingiz o'chirilmagan — ular o'ynash uchun ochiq.
Tarifni qayta yoqish orqali tayyor materiallaringizni sinf, mavzu yoki yangi darsga moslab yangilash va ulardan qayta foydalanishni davom ettirasiz.",
        'subscription_plan_change_title' => 'Tarifingiz tez orada almashadi',
        'subscription_plan_change_message' => "<b>:current</b> tarifingiz <b>:date</b> kuni tugaydi.
Shundan so'ng <b>:next</b> tarifi avtomatik ravishda :end gacha davom etadi.",
        'subscription_plan_change_charge_message' => "<b>:current</b> tarifingiz <b>:date</b> kuni tugaydi.
Shu kuni saqlangan kartangizdan <b>:next</b> tarifi uchun to'lov olinadi.",
        'subscription_plan_change_today_message' => "<b>:current</b> tarifingiz bugun tugaydi.
Shundan so'ng <b>:next</b> tarifi avtomatik ravishda :end gacha davom etadi.",
        'subscription_plan_change_today_charge_message' => "<b>:current</b> tarifingiz bugun tugaydi.
Saqlangan kartangizdan <b>:next</b> tarifi uchun to'lov olish jarayoni hali yakunlanmagan.",
        'subscription_plan_change_today_charge_title' => 'Tarif almashinuvi kutilmoqda',
        'subscription_plan_change_today_title' => 'Tarifingiz bugun almashadi',
        'subscription_expiring_title' => 'Tarif muddati tugashiga yaqin',
        'subscription_expiring_message' => "<b>:plan</b> tarifingiz <b>:date</b> kuni tugaydi. Hali <b>:days kun</b> qoldi.
Ishlaringiz saqlanadi va o'ynash mumkin bo'ladi.
Tarifni uzaytirish tayyor materiallarni keyingi darslarga moslash, xatolarni tuzatish, yangi savollar qo'shish va yangi to'plamlar yaratish imkonini davom ettiradi.
Xizmatlardan uzluksiz foydalanish uchun tarifni hoziroq uzaytiring.",
        'subscription_ends_today_title' => 'Tarifingiz bugun tugaydi',
        'subscription_ends_today_message' => "<b>:plan</b> tarifingiz bugun, <b>:date</b> kuni tugaydi.
Ishlaringiz saqlanadi, ammo materiallarni keyingi darslarga moslashtirish va yangilarini yaratish imkoniyati to'xtaydi.
Tayyor materiallaringizdan foydalanishda tanaffus bo'lmasligi uchun tarifni hoziroq uzaytiring.",
        'free_expiring_title' => 'Bepul muddat tugashiga yaqin',
        'free_expiring_message' => "<b>Bepul muddatingiz</b> <b>:date</b> kuni tugaydi. Hali <b>:days kun</b> qoldi.
O'yin va materiallarni yaratish hamda tahrirlashni davom ettirish uchun mos tarifni tanlang.",
        'free_ends_today_title' => 'Bepul muddat bugun tugaydi',
        'free_ends_today_message' => '<b>Bepul muddatingiz</b> bugun, <b>:date</b> kuni tugaydi.
Avval yaratganlaringiz saqlanib qoladi. Yangi material yaratish va tahrirlashni davom ettirish uchun tarif tanlang.',
        'subscription_ended_title' => 'Obuna yakunlandi',
        'subscription_ended_message' => "<b>:plan</b> tarifidagi obunangiz tugadi va pulli imkoniyatlar vaqtincha yopildi.
Ishlaringiz saqlanib qolgan — tayyor to'plamlaringiz ochiq va o'ynash mumkin.
Tarifni qayta yoqsangiz, ularni yangilash, keyingi darsga moslashtirish va yangi materiallar yaratishni davom ettirasiz.",
        'renewal_failed_title' => 'Avtomatik to\'lov amalga oshmadi',
        'renewal_failed_without_period_title' => 'Avtomatik to\'lov amalga oshmadi',
        'renewal_failed_message' => "<b>:plan</b> tarifi uchun <b>:provider</b> orqali avtomatik to'lov amalga oshmadi.
Kirish <b>:expire_date</b> gacha davom etadi; tizim saqlangan kartadan yana urinib ko'radi.
Kartani almashtirish kerak bo'lsa, yordam markaziga murojaat qiling.",
        'renewal_failed_without_period_message' => "<b>:plan</b> tarifi uchun <b>:provider</b> orqali avtomatik to'lov amalga oshmadi.
Tizim saqlangan kartadan yana urinib ko'radi. Kartani almashtirish kerak bo'lsa, yordam markaziga murojaat qiling.",
    ],
    'account' => [
        'new_device_title' => 'Yangi qurilmadan kirish',
        'new_device_message' => "Akkauntingizga yangi qurilmadan kirish aniqlandi.
<b>Brauzer:</b> :device
<b>Joylashuv:</b> :location
<b>Vaqt:</b> :time
<b>Agar bu siz bo'lmasangiz:</b> parolni darhol almashtiring va profilingizdagi faol seanslarni yoping.",
        'known_device_title' => 'Yangi joylashuvdan kirish',
        'known_device_message' => "Akkauntingizga tanish qurilmadan, ammo yangi tarmoq yoki joylashuvdan kirish aniqlandi.
<b>Brauzer:</b> :device
<b>Joylashuv:</b> :location
<b>Vaqt:</b> :time
<b>Agar bu siz bo'lmasangiz:</b> parolni darhol almashtiring va profilingizdagi faol seanslarni yoping.",
        'verified_title' => 'Hisob tasdiqlandi',
        'verified_message' => '<b>Administrator akkauntingizni tasdiqladi.</b> Tasdiq talab qilinadigan imkoniyatlardan endi foydalanishingiz mumkin.',
        'unverified_title' => 'Tasdiq holati yangilandi',
        'unverified_message' => "Administrator akkauntingizdagi tasdiq belgisini olib tashladi. Bu holat bo'yicha savollaringiz bo'lsa, yordam markaziga murojaat qiling.",
        'banned_title' => 'Hisobga kirish cheklangan',
        'banned_message' => "<b>Administrator hisobingizga kirishni vaqtincha chekladi.</b>
Ishlaringiz o'chirilmagan. Bu xato deb hisoblasangiz, yordam markaziga murojaat qiling.",
        'unbanned_title' => 'Hisobga kirish qayta tiklandi',
        'unbanned_message' => '<b>Hisobingizga kirish qayta tiklandi.</b> Endi tizimga qayta kirishingiz mumkin.',
        'role_changed_title' => 'Hisob roli yangilandi',
        'role_changed_message' => "Administrator akkauntingiz rolini <b>:role</b> ga o'zgartirdi.",
        'password_changed_title' => 'Akkaunt paroli o\'zgartirildi',
        'password_changed_message' => "<b>:actor</b> administrator paneli orqali akkauntingiz parolini o'zgartirdi.
Xavfsizlik uchun barcha eski sessiyalar bekor qilindi. Agar bu amalni siz bajarmagan bo'lsangiz, darhol yordam markaziga murojaat qiling.",
        'email_preferences_title' => 'Email sozlamalari o\'zgardi',
        'email_preferences_message' => "Administrator hisobingiz oladigan email turkumlarini o'zgartirdi.
Tanlovingizni profilingizdagi email sozlamalaridan ko'rib chiqing.",
        'password_reset_requested_title' => 'Parolni tiklash so\'rovi yuborildi',
        'password_reset_requested_message' => "<b>:actor</b> administrator paneli orqali parolni tiklash jarayonini boshladi.
Tiklash ko'rsatmalari emailingizga yuborildi. Bu amalni siz so'ramagan bo'lsangiz, yordam markaziga murojaat qiling.",
        'email_changed_title' => 'Hisob email manzili o\'zgartirildi',
        'email_changed_message' => "<b>Hisobingizning email manzili o'zgartirildi:</b> :email
Agar bu amalni siz bajarmagan bo'lsangiz, darhol yordam markaziga murojaat qiling.",
        'placeholder_email_title' => 'Email manzilingizni kiriting',
        'placeholder_email_message' => "Hisobingiz eski saytdan email manzilisiz ko'chirilgan.
Parolni tiklash va muhim xabarlarni olish uchun profilingizda haqiqiy email manzilingizni kiriting.",
    ],
    'senders' => [
        'system' => 'Tizim',
        'admin' => 'Administrator',
        'operator' => 'Operator',
        'user' => 'Foydalanuvchi',
    ],
    'relative' => [
        'second' => '{1} :count soniya|[2,*] :count soniya',
        'minute' => '{1} :count daqiqa|[2,*] :count daqiqa',
        'hour' => '{1} :count soat|[2,*] :count soat',
        'day' => '{1} :count kun|[2,*] :count kun',
        'month' => '{1} :count oy|[2,*] :count oy',
        'year' => '{1} :count yil|[2,*] :count yil',
        'ago' => 'oldin',
        'from_now' => 'keyin',
    ],
    'email_categories' => [
        'transactional' => 'Hisob va xavfsizlik',
        'transactional_help' => 'Kirish ogohlantirishlari, cheklar va hisob o\'zgarishlari.',
        'updates' => 'Mahsulot yangiliklari',
        'updates_help' => 'Imkoniyatlar, yangilanishlar va xizmat o\'zgarishlari haqida xabarlar.',
        'promotions' => 'Takliflar va aksiyalar',
        'promotions_help' => 'Chegirmalar, kampaniyalar va mavsumiy takliflar.',
        'social' => 'Hamjamiyat',
        'social_help' => 'Siz kuzatayotgan o\'qituvchilar va guruhlar faoliyati.',
    ],
    'email' => [
        'greeting' => 'Assalomu alaykum, :name',
        'open' => 'Ochish',
        'unsubscribe' => 'Obunani bekor qilish',
        'category_note_opt_out' => 'Bu xat hisobingiz uchun «:category» turkumidagi xabar. Uni istalgan vaqtda o\'chirib qo\'yishingiz mumkin.',
        'sender_note' => 'Yuboruvchi: :app.',
        'unsubscribe_confirm_title' => '«:category» obunasi bekor qilinsinmi?',
        'unsubscribe_confirm_description' => 'Bu xabarlar sizga yuborilmaydi: :category',
        'unsubscribe_action' => 'Obunani bekor qilish',
        'unsubscribed_title' => 'Obuna bekor qilindi',
        'unsubscribed_description' => 'Endi sizga «:category» xabarlari yuborilmaydi.',
        'resubscribe_action' => 'Qayta obuna bo\'lish',
        'back_home' => 'Bosh sahifa',
        'unsubscribed_status' => 'Tanlovingiz saqlandi.',
        'resubscribed_status' => 'Tanlovingiz saqlandi.',
        'acting_on_address' => 'Bu manzilga tegishli: :email',
        'all_preferences' => 'Barcha sozlamalar',
        'link_expired_title' => 'Bu havola endi ishlamaydi',
        'link_expired_description' => 'Obunani bekor qilish havolalarining muddati tugaydi va ular faqat kelgan xatidan ochiladi. Nima olishingizni o\'zgartirish uchun sozlamalarni oching.',
        'transactional_note' => 'Hisob va xavfsizlik xabarlari doim yuboriladi va ularni o\'chirib bo\'lmaydi.',
    ],
];
