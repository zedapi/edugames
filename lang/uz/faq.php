<?php

return [
    'eyebrow' => 'Savol-javob',
    'title' => "Ko'p so'raladigan savollar",
    'subtitle' => "Platformadan foydalanish, hisob, materiallar va to'lovlar bo'yicha eng ko'p beriladigan savollar va ularning javoblari.",
    'contact_title' => 'Javobni topa olmadingizmi?',
    'contact_text' => "Qo'llab-quvvatlash xizmatiga yozing: javobni murojaatning o'zida olasiz.",
    'contact_action' => 'Murojaat yuborish',
    'sections' => [
        'platform' => [
            'title' => 'Platforma haqida',
        ],
        'games' => [
            'title' => "O'yinlar va to'plamlar",
        ],
        'account' => [
            'title' => 'Hisob va kirish',
            'items' => [
                'password' => [
                    'question' => "Parolni qanday o'zgartiraman?",
                    'answer' => "Profil sahifasining «Xavfsizlik» bo'limida «Parolni yangilash» tugmasini bosing va joriy parol bilan yangi parolni kiriting. Yangi parol kamida 8 belgidan iborat bo'lishi, ichida harf ham, raqam ham bo'lishi va eski paroldan farq qilishi kerak. Parol saqlangandan keyin boshqa qurilmalardagi sessiyalar yopiladi. Google orqali kirgan va parol o'rnatmagan hisobdan joriy parol so'ralmaydi, tasdiqlash Google orqali bo'ladi. Sessiya uzoq ochiq qolgan bo'lsa, oyna ochilishidan oldin shaxs yana bir marta tasdiqlanadi.",
                ],
                'password_forgot' => [
                    'question' => "Parolni unutib qo'ysam nima qilaman?",
                    'answer' => "Kirish sahifasidagi «Parolni unutdingizmi?» havolasidan foydalanasiz: emailingizga tasdiqlash kodi yuboriladi va shu kod bilan yangi parol o'rnatasiz. Kod 15 daqiqa amal qiladi.",
                ],
                'email' => [
                    'question' => "Emailni o'zgartirish mumkinmi?",
                    'answer' => "Ha. Profil sahifasida ma'lumotlarni tahrirlash oynasini ochib, email bo'limiga yangi manzilni kiritasiz; tasdiqlash kodi yangi manzilga yuboriladi va 15 daqiqa amal qiladi. Manzilni 14 kunda bir marta o'zgartirish mumkin: muddat joriy manzil oxirgi marta tasdiqlangan kundan hisoblanadi, yangi hisobda bu ro'yxatdan o'tgan kun bo'ladi. Qolgan kunlar profil sahifasida ko'rsatiladi.",
                ],
                'language' => [
                    'question' => 'Sayt tilini qanday almashtiraman?',
                    'answer' => "Yuqoridagi panelda til menyusi bor. Tizimga kirgan bo'lsangiz, tanlangan til hisobingizda saqlanadi. Sayt o'zbek, rus, ingliz, nemis va ispan tillarida ishlaydi.",
                ],
                'sessions' => [
                    'question' => "Hisobimga qaysi qurilmalardan kirilganini ko'rsam bo'ladimi?",
                    'answer' => "Profil sahifasining «Sessiyalar» bo'limida kirilgan qurilmalar ro'yxati turadi; bitta qurilmani yoki barcha boshqa qurilmalarni chiqarib yuborish mumkin. «Tarix» bo'limida oxirgi kirishlar va muvaffaqiyatsiz urinishlar ko'rinadi.",
                ],
                'delete' => [
                    'question' => "Hisobni o'chirish qanday amalga oshiriladi?",
                    'answer' => "Profil sahifasining «Xavfsizlik» bo'limida hisobni o'chirish amali bor. Email bilan ro'yxatdan o'tgan hisob joriy parol bilan, Google orqali ochilgan hisob Google orqali tasdiqlanadi. Profil va siz ommaga chiqarmagan kontent o'chiriladi, hisobga qaytib kirib bo'lmaydi; ilgari ommaviy qilib chiqargan to'plamlaringiz esa saytda qoladi (foydalanish shartlarining 4-bo'limi). Xodim huquqiga ega hisob o'zini o'chira olmaydi.",
                ],
            ],
        ],
        'content' => [
            'title' => 'Materiallar, kutubxona va video',
            'title_without_videos' => 'Materiallar va kutubxona',
            'items' => [
                'materials' => [
                    'question' => 'Qanday materiallar tayyorlash mumkin?',
                    'answer' => "Materiallar bo'limida krossvord, matematik krossvord, ish varaqasi va mavzu bo'yicha topshiriq tayyorlanadi hamda chop etish uchun yuklab olinadi. Har bir tayyorlash tarifdagi shu material limitidan hisoblanadi.",
                ],
                'saved' => [
                    'question' => 'Tayyorlagan materiallarim qayerda saqlanadi?',
                    'answer' => "Saqlangan materiallar bo'limida turadi: ularni qayta ochish, nomini o'zgartirish, chop etish uchun eksport qilish, havola bilan ulashish yoki o'chirish mumkin.",
                ],
                'library' => [
                    'question' => 'Kutubxonadan qanday foydalaniladi?',
                    'answer' => "Kutubxonadagi kitoblar brauzerning o'zida o'qiladi, alohida dastur kerak emas. Qaysi kitoblar ochiq ekani tarifga bog'liq.",
                ],
                'videos' => [
                    'question' => 'Video darslarni kim joylaydi?',
                    'answer' => "Video darslar «Video darslar» bo'limida ko'riladi. Dars joylash huquqi faqat administrator ruxsat bergan hisoblarda bo'ladi.",
                ],
            ],
        ],
        'billing' => [
            'title' => "Tariflar va to'lovlar",
            'items' => [
                'payment_methods' => [
                    'question' => "To'lovni qanday amalga oshiraman?",
                    'answer' => "Tarifni «Tariflar» sahifasidan tanlaysiz va to'lovni to'lov sahifasida yakunlaysiz. Mavjud to'lov usullari (Click, Paynet, Uzcard, Humo va boshqalar) to'lov sahifasining o'zida ko'rsatiladi.",
                ],
                'receipt' => [
                    'question' => "To'lov cheki kerak bo'lsa nima qilaman?",
                    'answer' => "«To'lovlar» sahifasida har bir to'lov yozuvi saqlanadi va shu yerdan chekni yuklab olish mumkin.",
                ],
                'period' => [
                    'question' => 'Tarifim qachon tugaydi, limitlarim qancha qoldi?',
                    'answer' => "Joriy tarif, qolgan muddat va tarif limitlari boshqaruv panelida ko'rsatiladi.",
                ],
                'refund' => [
                    'question' => "To'lovni qaytarib olish mumkinmi?",
                    'answer' => "Pulni qaytarish shartlari «Pulni qaytarish siyosati» sahifasida yozilgan. Qaytarish so'rovini qo'llab-quvvatlash xizmatiga murojaat qilib yuborasiz.",
                ],
                'team' => [
                    'question' => "Maktab yoki o'quv markazi uchun bir nechta o'qituvchiga litsenziya bormi?",
                    'answer' => "Ha, «Tariflar» sahifasining jamoa bo'limida bir nechta o'rinli litsenziya olinadi, katta tashkilotlar uchun alohida so'rov qoldiriladi. Litsenziya tashkilot panelida boshqariladi: a'zolar, foydalanish va hisob-kitob shu yerda ko'rinadi.",
                ],
            ],
        ],
        'support' => [
            'title' => 'Yordam',
            'items' => [
                'contact' => [
                    'question' => "Qo'llab-quvvatlash xizmatiga qanday murojaat qilaman?",
                    'answer' => "Tizimga kirgan bo'lsangiz «Support» bo'limidan yangi murojaat ochasiz. Kirmagan holda aloqa sahifasidagi shakl orqali yozishingiz mumkin.",
                ],
                'reply' => [
                    'question' => "Javobni qayerdan ko'raman?",
                    'answer' => "Javob murojaatning o'zida yoziladi va saytdagi bildirishnomalarda ko'rinadi.",
                ],
            ],
        ],
    ],
];
