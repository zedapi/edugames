const so = (n) => `${String(n).replace(/\B(?=(\d{3})+(?!\d))/g, '\u00a0')} so'm`;
const gcd = (a, b) => (b === 0 ? a : gcd(b, a % b));
const part = (a, b) => `${a / gcd(a, b)}/${b / gcd(a, b)}`;
const time = (h, m, add = 0) => {
    const total = (h % 12) * 60 + m + add;
    return `${Math.floor(total / 60) % 12 || 12}:${String(total % 60).padStart(2, '0')}`;
};
const PRICE = { bag: 120000, ball: 45000, book: 38000, pencil: 3000, notebook: 8000, apple: 18000, banana: 24000 };

const plus = (thing, a, b, q, wrong) => ({ scene: ['plus', thing, a, b], q, a: a + b, wrong });
const less = (thing, all, gone, q, wrong) => ({ scene: ['less', thing, all, gone], q, a: all - gone, wrong });
const rows = (one, a, two, b, q, wrong) => ({ scene: ['rows', one, a, two, b], q, a: Math.abs(a - b), wrong });
const grid = (thing, lines, each, q, wrong) => ({ scene: ['grid', thing, lines, each], q, a: lines * each, wrong });
const ten = (thing, n, q, wrong) => ({ scene: ['ten', thing, n], q, a: 10 - n, wrong });

const change = (thing, paid, q, wrong) => ({ scene: ['change', thing, PRICE[thing], paid], q, a: so(paid - PRICE[thing]), wrong: wrong.map(so) });
const both = (one, two, q, wrong) => ({ scene: ['prices', one, PRICE[one], two, PRICE[two], '+'], q, a: so(PRICE[one] + PRICE[two]), wrong: wrong.map(so) });
const gap = (one, two, q, wrong) => ({ scene: ['prices', one, PRICE[one], two, PRICE[two], ''], q, a: so(Math.abs(PRICE[one] - PRICE[two])), wrong: wrong.map(so) });
const many = (thing, n, q, wrong) => ({ scene: ['many', thing, n, PRICE[thing], 'one'], q, a: so(n * PRICE[thing]), wrong: wrong.map(so) });
const each = (thing, n, q, wrong) => ({ scene: ['many', thing, n, PRICE[thing] * n, 'all'], q, a: so(PRICE[thing]), wrong: wrong.map(so) });

const scale = (left, right, a, q, wrong) => ({ scene: ['scale', left, right], q, a, wrong });
const weigh = (thing, n, label, a, q, wrong, extra = '') => ({ scene: ['weigh', thing, n, label, extra], q, a: `${a} g`, wrong: wrong.map((w) => `${w} g`) });

const bus = (tags, a, q, wrong) => ({ scene: ['bus', tags], q, a, wrong });
const clock = (h, m, q, wrong, add = 0) => ({ scene: ['clock', h, m], q, a: time(h, m, add), wrong });

const left = (n, eaten, q, wrong) => ({ scene: ['pizza', n, n - eaten], q, a: part(n - eaten, n), wrong });
const eaten = (n, gone, q, wrong) => ({ scene: ['pizza', n, n - gone], q, a: part(gone, n), wrong });
const join = (n, a, b, q, wrong) => ({ scene: ['pizzas', n, a, n, b, '+'], q, a: part(a + b, n), wrong });

export const SETS = [
    {
        source: 'math-uz-picture-counting',
        slug: 'count',
        title: "Rasmli matematika: Sanab hisoblaymiz — Oson",
        description: "Rasmga qarab sanang, qo'shing, ayiring va taqqoslang: 20 ichida 20 ta rasmli savol, 1–2-sinflar uchun.",
        grades: [1, 2],
        level: 'easy',
        questions: [
            plus('apple', 4, 3, "Hammasi bo'lib nechta olma bor?", [6, 8, 9]),
            plus('banana', 5, 2, 'Bananlarni sanang. Jami nechta?', [6, 8, 5]),
            plus('ball', 3, 6, "Chapda va o'ngda jami nechta koptok bor?", [8, 10, 6]),
            plus('pencil', 5, 4, 'Ikki guruhda jami nechta qalam bor?', [8, 10, 7]),
            plus('notebook', 6, 2, "Daftarlarni qo'shib sanang. Nechta bo'ldi?", [7, 9, 6]),
            plus('book', 4, 4, "Jami nechta kitob bor?", [6, 7, 9]),
            less('apple', 9, 4, '4 ta olma yeyildi. Nechta olma qoldi?', [4, 6, 9]),
            less('banana', 8, 3, '3 ta banan yeyildi. Nechta banan qoldi?', [3, 4, 6]),
            less('ball', 10, 4, "4 ta koptok o'yinga olindi. Nechta koptok qoldi?", [4, 5, 7]),
            less('pencil', 10, 7, '7 ta qalam bolalarga berildi. Nechta qalam qoldi?', [2, 4, 7]),
            less('notebook', 7, 2, '2 ta daftar sotildi. Nechta daftar qoldi?', [4, 6, 2]),
            rows('ball', 7, 'pencil', 4, "Koptoklar qalamlardan nechta ko'p?", [2, 4, 11]),
            rows('apple', 8, 'banana', 3, "Olmalar bananlardan nechta ko'p?", [4, 6, 11]),
            rows('book', 2, 'notebook', 6, 'Kitoblar daftarlardan nechta kam?', [2, 3, 8]),
            rows('banana', 5, 'apple', 7, "Bananlar olmalarga teng bo'lishi uchun yana nechta banan kerak?", [1, 3, 12]),
            grid('apple', 3, 4, "Har qatorda 4 ta olma bor. 3 qatorda nechta olma bo'ladi?", [7, 11, 16]),
            grid('ball', 2, 5, 'Har qatorda 5 ta koptok bor. Ikki qatorda jami nechta?', [7, 8, 12]),
            grid('pencil', 3, 5, "Qalamlar 5 tadan 3 qator qilib terildi. Jami nechta qalam?", [8, 12, 20]),
            ten('apple', 6, "10 ta bo'lishi uchun yana nechta olma kerak?", [3, 5, 6]),
            ten('ball', 7, "Qutiga 10 ta koptok sig'adi. Nechta joy bo'sh?", [2, 4, 7]),
        ],
    },
    {
        source: 'math-uz-picture-shop',
        slug: 'shop',
        title: "Rasmli matematika: Do'konda hisob-kitob — Oson",
        description: "Narxlarga qarab qaytimni, umumiy summani va narxlar farqini toping: 20 ta rasmli savol, 3–4-sinflar uchun.",
        grades: [3, 4],
        level: 'easy',
        questions: [
            change('bag', 200000, "Sumka 120 000 so'm. Xaridor 200 000 so'm berdi. Qaytimi qancha?", [70000, 90000, 100000]),
            change('ball', 50000, "Koptok 45 000 so'm. Sotuvchiga 50 000 so'm berildi. Qaytim necha so'm?", [15000, 10000, 4000]),
            change('book', 50000, "Kitob 38 000 so'm. Aziz 50 000 so'm to'ladi. Unga qancha qaytim beriladi?", [22000, 18000, 2000]),
            change('pencil', 10000, "Qalam 3 000 so'm. Malika 10 000 so'm berdi. Qaytimi qancha?", [6000, 8000, 13000]),
            change('notebook', 20000, "Daftar 8 000 so'm. 20 000 so'm berilsa, qancha qaytim beriladi?", [18000, 10000, 28000]),
            change('apple', 100000, "1 kg olma 18 000 so'm. Buvim 100 000 so'm berdilar. Qaytim qancha?", [92000, 88000, 72000]),
            both('notebook', 'pencil', "Daftar 8 000 so'm, qalam 3 000 so'm. Ikkalasi birga qancha turadi?", [5000, 10000, 12000]),
            both('ball', 'book', "Koptok 45 000 so'm, kitob 38 000 so'm. Ikkalasiga jami qancha to'lanadi?", [73000, 7000, 93000]),
            both('bag', 'book', "Sumka 120 000 so'm, kitob 38 000 so'm. Jami necha so'm?", [148000, 168000, 82000]),
            both('apple', 'banana', "1 kg olma 18 000 so'm, 1 kg banan 24 000 so'm. Ikkalasi necha so'm?", [32000, 44000, 6000]),
            both('bag', 'ball', "Dilshod sumka va koptok oldi: 120 000 va 45 000 so'm. Jami qancha to'ladi?", [155000, 175000, 75000]),
            many('notebook', 3, "Bitta daftar 8 000 so'm. 3 ta daftar necha so'm bo'ladi?", [11000, 21000, 32000]),
            many('pencil', 5, "Bitta qalam 3 000 so'm. 5 ta qalam uchun qancha to'lanadi?", [8000, 12000, 18000]),
            many('ball', 2, "Bitta koptok 45 000 so'm. 2 ta koptok necha so'm?", [80000, 47000, 95000]),
            many('book', 2, "Bitta kitob 38 000 so'm. 2 ta kitob necha so'm?", [66000, 40000, 86000]),
            gap('bag', 'book', "Narxlarga qarang. Sumka kitobdan necha so'm qimmat?", [92000, 72000, 158000]),
            gap('notebook', 'ball', "Narxlarga qarang. Daftar koptokdan necha so'm arzon?", [47000, 53000, 27000]),
            gap('banana', 'apple', "1 kg banan 1 kg olmadan necha so'm qimmat?", [4000, 16000, 42000]),
            each('notebook', 4, "4 ta daftar uchun 32 000 so'm to'landi. Bitta daftar necha so'm?", [6000, 28000, 9000]),
            each('pencil', 6, "6 ta qalam uchun 18 000 so'm to'landi. Bitta qalam necha so'm?", [2000, 4000, 12000]),
        ],
    },
    {
        source: 'math-uz-picture-scale',
        slug: 'scale',
        title: "Rasmli matematika: Tarozi va noma'lum son — Oson",
        description: "Tarozining ikki tomoni teng. Noma'lum sonni yoki og'irlikni toping: 20 ta rasmli savol, 2–4-sinflar uchun.",
        grades: [2, 3, 4],
        level: 'easy',
        questions: [
            scale('? + 3', '10', 10 - 3, "Noma'lum songa 3 qo'shilsa, 10 chiqadi. U qaysi son?", [6, 8, 13]),
            scale('? + 9', '15', 15 - 9, "Noma'lum songa 9 qo'shilsa, 15 chiqadi. U qaysi son?", [5, 7, 24]),
            scale('6 + ?', '14', 14 - 6, "6 ga qaysi sonni qo'shsak, 14 bo'ladi?", [7, 9, 20]),
            scale('? + 11', '20', 20 - 11, "Tarozi teng turibdi. 11 ga qaysi son qo'shilsa, 20 bo'ladi?", [8, 10, 31]),
            scale('25 + ?', '40', 40 - 25, "25 ga qaysi sonni qo'shsak, 40 bo'ladi?", [25, 5, 65]),
            scale('? + 18', '50', 50 - 18, "Noma'lum songa 18 qo'shilsa, 50 chiqadi. U qaysi son?", [42, 38, 68]),
            scale('? + ?', '16', 16 / 2, "Ikkita bir xil sonning yig'indisi 16 ga teng. Shu son nechaga teng?", [7, 6, 14]),
            scale('? + ? + ?', '15', 15 / 3, "Uchta bir xil sonning yig'indisi 15 ga teng. Shu son nechaga teng?", [3, 4, 12]),
            scale('3 × ?', '24', 24 / 3, "3 ni qaysi songa ko'paytirsak, 24 chiqadi?", [6, 7, 21]),
            scale('5 + 4', '? + 2', 5 + 4 - 2, "Tarozi teng: 5 + 4 = ? + 2. So'roq belgisi o'rnida qaysi son turadi?", [9, 6, 11]),
            scale('8 + 6', '? + 10', 8 + 6 - 10, "Tarozi teng: 8 + 6 = ? + 10. So'roq belgisi o'rnida qaysi son turadi?", [14, 5, 3]),
            scale('? + 5', '9 + 7', 9 + 7 - 5, "Tarozi teng: ? + 5 = 9 + 7. So'roq belgisi o'rnida qaysi son turadi?", [16, 12, 21]),
            scale('20 − 6', '8 + ?', 20 - 6 - 8, "Tarozi teng: 20 − 6 = 8 + ?. So'roq belgisi o'rnida qaysi son turadi?", [14, 7, 12]),
            scale('? − 4', '9', 9 + 4, "Noma'lum sondan 4 ayirilsa, 9 qoladi. U qaysi son?", [5, 12, 14]),
            scale('17 − ?', '8', 17 - 8, "17 dan qaysi sonni ayirsak, 8 qoladi?", [8, 10, 25]),
            scale('? − 15', '20', 20 + 15, "Noma'lum sondan 15 ayirilsa, 20 qoladi. U qaysi son?", [5, 25, 45]),
            weigh('apple', 2, '300 g', 300 / 2, "2 ta bir xil olma 300 g keldi. Bitta olma necha gramm?", [100, 200, 600]),
            weigh('banana', 3, '360 g', 360 / 3, "3 ta bir xil banan 360 g keldi. Bitta banan necha gramm?", [90, 180, 130]),
            weigh('ball', 1, '500 g', 500 - 200, "Koptok va 200 g tosh birga 500 g keldi. Koptokning o'zi necha gramm?", [200, 400, 700], '200 g'),
            weigh('book', 4, '2 kg', 2000 / 4, "4 ta bir xil kitob 2 kg keldi. Bitta kitob necha gramm?", [200, 400, 800]),
        ],
    },
    {
        source: 'math-uz-picture-bus-clock',
        slug: 'trip',
        title: "Rasmli matematika: Avtobus va soat — Oson",
        description: "Avtobusdagi yo'lovchilarni hisoblang va soat necha bo'lganini toping: 20 ta rasmli savol, 2–4-sinflar uchun.",
        grades: [2, 3, 4],
        level: 'easy',
        questions: [
            bus(['12', '−5', '+8'], 12 - 5 + 8, "Avtobusda 12 kishi bor edi. Bekatda 5 kishi tushdi, 8 kishi mindi. Endi necha kishi?", [13, 17, 25]),
            bus(['20', '−7', '+4'], 20 - 7 + 4, "Avtobusda 20 kishi bor edi. Bekatda 7 kishi tushdi, 4 kishi mindi. Endi necha kishi?", [13, 16, 23]),
            bus(['9', '+7'], 9 + 7, "Avtobusda 9 kishi ketayotgan edi. Yana 7 kishi mindi. Jami necha kishi bo'ldi?", [15, 17, 14]),
            bus(['18', '−9'], 18 - 9, "Avtobusda 18 kishi bor edi. Bozor bekatida 9 kishi tushdi. Necha kishi qoldi?", [8, 10, 11]),
            bus(['+14', '+6'], 14 + 6, "Bo'sh avtobusga avval 14 kishi, keyin 6 kishi mindi. Avtobusda necha kishi bor?", [18, 21, 8]),
            bus(['15', '−8', '+8'], 15 - 8 + 8, "Avtobusda 15 kishi bor edi. 8 kishi tushdi, yana 8 kishi mindi. Endi necha kishi?", [7, 23, 16]),
            bus(['30', '−22'], 30 - 22, "Avtobusda 30 ta o'rindiq bor, 22 tasi band. Nechta o'rindiq bo'sh?", [12, 18, 7]),
            bus(['25', '−10', '−5'], 25 - 10 - 5, "Avtobusda 25 kishi bor edi. Avval 10 kishi, keyin 5 kishi tushdi. Necha kishi qoldi?", [15, 20, 5]),
            { scene: ['buses', 3, '20'], q: "Bitta avtobusga 20 nafar o'quvchi sig'adi. 3 ta avtobusga necha o'quvchi sig'adi?", a: 3 * 20, wrong: [23, 40, 50] },
            bus(['?', '−6', '=11'], 11 + 6, "6 kishi tushgach, avtobusda 11 kishi qoldi. Avval necha kishi bor edi?", [5, 16, 18]),
            clock(8, 15, "Kalta mil 8 dan o'tdi, uzun mil 3 da. Soat necha bo'ldi?", ['3:40', '8:03', '9:15']),
            clock(3, 0, "Kalta mil 3 da, uzun mil 12 da. Soat necha bo'ldi?", ['12:15', '12:03', '4:00']),
            clock(7, 30, "Otabek har kuni shu vaqtda uyg'onadi. Soat necha?", ['6:30', '8:30', '6:35']),
            clock(4, 45, "Mashg'ulot shu vaqtda tugadi. Soat necha bo'ldi?", ['5:45', '9:20', '4:09']),
            clock(10, 20, "Soatga qarang. Hozir soat necha?", ['4:50', '10:04', '11:20']),
            clock(1, 50, "Tushlik shu vaqtda tugadi. Soat necha bo'ldi?", ['2:50', '10:10', '1:10']),
            clock(8, 30, "Dars shu vaqtda boshlandi va 45 daqiqa davom etdi. Dars qachon tugadi?", ['8:45', '9:00', '9:30'], 45),
            clock(5, 0, "Multfilm shu vaqtda boshlandi va 30 daqiqa davom etdi. U qachon tugadi?", ['5:03', '6:00', '4:30'], 30),
            clock(6, 40, "Shu vaqtdan 20 daqiqa o'tsa, soat necha bo'ladi?", ['6:20', '7:20', '8:00'], 20),
            clock(9, 10, "Hozir soat shuni ko'rsatyapti. 1 soatdan keyin necha bo'ladi?", ['9:11', '8:10', '9:20'], 60),
        ],
    },
    {
        source: 'math-uz-picture-pizza',
        slug: 'pizza',
        title: "Rasmli matematika: Pitsa va kasrlar — O'rta",
        description: "Pitsa bo'laklariga qarab kasrlarni toping, qo'shing va taqqoslang: 20 ta rasmli savol, 4–6-sinflar uchun.",
        grades: [4, 5, 6],
        level: 'medium',
        questions: [
            left(8, 2, "Pitsa 8 ta teng bo'lakka kesildi, 2 tasi yeyildi. Qancha qismi qoldi?", ['1/4', '1/2', '2/3']),
            eaten(4, 1, "Pitsa 4 ta teng bo'lakka kesildi, 1 tasi yeyildi. Qancha qismi yeyildi?", ['1/3', '3/4', '1/2']),
            left(6, 4, "Pitsa 6 ta teng bo'lakka kesildi, 4 tasi yeyildi. Qancha qismi qoldi?", ['2/3', '1/2', '1/6']),
            left(8, 3, "Pitsa 8 ta teng bo'lakka kesildi, 3 tasi yeyildi. Qancha qismi qoldi?", ['3/8', '3/5', '5/3']),
            left(6, 3, "Pitsaning 6 ta teng bo'lagidan 3 tasi qoldi. Bu qancha qismi?", ['1/3', '2/3', '3/4']),
            left(3, 1, "Pitsa 3 ta teng bo'lakka kesildi, 1 tasi yeyildi. Qancha qismi qoldi?", ['1/3', '1/2', '3/4']),
            left(10, 4, "Pitsa 10 ta teng bo'lakka kesildi, 4 tasi yeyildi. Qancha qismi qoldi?", ['2/5', '1/4', '4/5']),
            eaten(5, 2, "Pitsa 5 ta teng bo'lakka kesildi, 2 tasi yeyildi. Qancha qismi yeyildi?", ['3/5', '2/3', '1/5']),
            { scene: ['pizza', 8, 4], q: "Pitsa 8 ta teng bo'lakka kesildi. Yarim pitsa nechta bo'lak bo'ladi?", a: 8 / 2, wrong: [2, 3, 6] },
            left(8, 2, "Rasmda pitsaning 6/8 qismi qoldi. Qaysi kasr shunga teng?", ['2/3', '3/5', '4/3']),
            left(6, 4, "Rasmda pitsaning 2/6 qismi qoldi. Qaysi kasr shunga teng?", ['1/4', '1/2', '2/3']),
            left(10, 6, "Rasmda pitsaning 4/10 qismi qoldi. Qaysi kasr shunga teng?", ['1/4', '4/5', '3/5']),
            join(4, 1, 2, "Pitsaning 1/4 va 2/4 qismi birga qancha bo'ladi?", ['3/8', '1/2', '1/4']),
            join(6, 2, 3, "Pitsaning 2/6 va 3/6 qismi birga qancha bo'ladi?", ['5/12', '1/6', '2/3']),
            join(8, 3, 1, "Pitsaning 3/8 va 1/8 qismi birga qancha bo'ladi?", ['1/4', '3/4', '5/8']),
            { scene: ['pizza', 8, 7], q: "Pitsaning 7/8 qismi bor edi, 2/8 qismi yeyildi. Qancha qismi qoldi?", a: part(5, 8), wrong: ['9/8', '1/2', '3/8'] },
            { scene: ['pizzas', 4, 3, 8, 5, ''], q: "Ikkita bir xil pitsadan qaysi biri ko'proq qoldi?", a: 'Chapdagisi', wrong: ["O'ngdagisi", 'Ikkalasi teng', "Ikkalasi ham to'liq"] },
            { scene: ['pizza', 1, 1], q: "Bitta pitsaning qaysi qismi eng katta?", a: '1/2', wrong: ['1/3', '1/4', '1/8'] },
            { scene: ['pizza', 8, 8], q: "Pitsa 8 ta teng bo'lakka kesilgan. Uning 3/4 qismi nechta bo'lak?", a: 8 * 3 / 4, wrong: [3, 4, 5] },
            { scene: ['pizza', 8, 4], q: "Yarim pitsani 4 bola teng bo'lishdi. Har biriga butun pitsaning qancha qismi tegdi?", a: part(1, 8), wrong: ['1/4', '1/2', '1/6'] },
        ],
    },
];
