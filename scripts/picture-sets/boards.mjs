const groups = (n) => String(n).replace(/\B(?=(\d{3})+(?!\d))/g, '\u00a0');
const so = (n) => `${groups(n)} so'm`;
const sum = (list) => list.reduce((total, n) => total + n, 0);
const gcd = (a, b) => (b === 0 ? a : gcd(b, a % b));
const part = (a, b) => `${a / gcd(a, b)}/${b / gcd(a, b)}`;
const PRICE = { bag: 135000, ball: 63000, book: 34000, pencil: 2000, notebook: 6000, apple: 16000, banana: 23000, pizza: 72000 };
const cost = (names) => sum(names.map((name) => PRICE[name]));
const priced = (names) => names.map((name) => [name, PRICE[name]]);

const change = (names, notes, q) => ({ scene: ['purse', priced(names), notes], q, a: so(sum(notes) - cost(names)) });
const enough = (names, notes, q) => {
    const rest = sum(notes) - cost(names);
    return { scene: ['purse', priced(names), notes], q, a: rest < 0 ? `Yo'q, ${so(-rest)} yetmaydi` : `Ha, ${so(rest)} ortadi` };
};
const total = (one, two, q) => ({ scene: ['prices', one, PRICE[one], two, PRICE[two], '+'], q, a: so(cost([one, two])) });
const gap = (one, two, q) => ({ scene: ['prices', one, PRICE[one], two, PRICE[two], ''], q, a: so(Math.abs(PRICE[one] - PRICE[two])) });

const pad = (n) => String(n).padStart(2, '0');
const at = (h, m, add = 0) => {
    const minutes = h * 60 + m + add;
    return [Math.floor(minutes / 60), minutes % 60];
};
const dial = ([h, m]) => `${h % 12 || 12}:${pad(m)}`;
const span = (minutes) => [Math.floor(minutes / 60) && `${Math.floor(minutes / 60)} soat`, minutes % 60 && `${minutes % 60} daqiqa`].filter(Boolean).join(' ');
const clock = (h, m, add, q) => ({ scene: ['clock', h, m], q, a: dial(at(h, m, add)) });
const digital = (h, m, add, q) => ({ scene: ['digital', [[h, m]]], q, a: at(h, m, add).map(pad).join(':') });
const passed = (kind, from, to, q) => ({ scene: [kind, [from, to]], q, a: span(to[0] * 60 + to[1] - from[0] * 60 - from[1]) });

const angle = (whole, known, q) => ({ scene: ['angle', whole, known], q, a: `${whole - known}°` });
const cells = (rows, q, answer) => ({ scene: ['cells', rows], q, a: answer(rows) });
const outline = (rows) => {
    const filled = (y, x) => rows[y]?.[x] === '#';
    return sum(rows.flatMap((row, y) => [...row].map((c, x) => (c === '#' ? [[y - 1, x], [y + 1, x], [y, x - 1], [y, x + 1]].filter(([b, a]) => !filled(b, a)).length : 0))));
};
const covered = (rows) => sum([...rows.join('')].map((c) => ({ '#': 1, '/': 0.5, '\\': 0.5 }[c] ?? 0)));

const bars = (kind, one, two, sign, q) => {
    const [[a, b], [c, d]] = [one, two];
    return { scene: [kind, [one, two], sign], q, a: part(a * d + (sign === '−' ? -1 : 1) * c * b, b * d) };
};
const larger = (kind, one, two, pick, q) => {
    const [least, most] = [one, two].sort((x, y) => x[0] / x[1] - y[0] / y[1]);
    return { scene: [kind, [one, two], ''], q, a: (pick === 'most' ? most : least).join('/') };
};
const struck = (n, painted, gone, q) => ({ scene: ['strip', n, painted, gone], q, a: part(painted - gone, n) });

const balance = (left, right, a, q) => ({ scene: ['balance', left, right], q, a });
const weigh = (thing, n, label, a, q, extra = '') => ({ scene: ['weigh', thing, n, label, extra], q, a: `${a} g` });
const stones = (list, whole, a, q) => ({ scene: ['stones', list, whole], q, a: `${a} g` });
const need = (thing, n, each, stone, whole, target, q) => ({ scene: ['need', thing, n, each, stone, whole], q, a: `${(target - (stone ? n * each : 0)) / (stone || each)} ta` });

const chart = (bar, line, label, a, q) => ({ scene: ['chart', bar, line, label], q, a });
const numbers = (list, a, q) => ({ scene: ['numbers', list], q, a });
const values = (bar) => bar.map(([, value]) => value);

const SHOP_BARS = [['ball', 8], ['book', 4], ['pencil', 10], ['bag', 5]];
const STOCK_BARS = [['notebook', 25], ['pencil', 40], ['book', 15], ['ball', 30]];
const BEST_BARS = [['book', 35], ['ball', 20], ['notebook', 45], ['bag', 10]];
const ALL_BARS = [['ball', 15], ['pencil', 30], ['notebook', 25], ['book', 20]];
const READ_BARS = [['Anvar', 6], ['Lola', 10], ['Zuhra', 8]];
const APPLE_BARS = [['Ali', 25], ['Malika', 40], ['Umid', 30]];
const DAY_BARS = [['Du', 15], ['Se', 30], ['Ch', 25], ['Pa', 45]];
const SCORE_BARS = [['Anvar', 40], ['Lola', 30], ['Zuhra', 35]];
const CYCLE = ['doira', 'kvadrat', 'uchburchak'];

const L_SIDES = { width: 12, height: 7, top: 5, right: 3 };
const HOLE = { width: 10, height: 6, cut: [4, 3] };
const CELL_SEVEN = ['##...', '.###.', '.##..'];
const CELL_BOX = ['#####', '#####'];
const CELL_HALVES = ['/###\\', '#####', '\\###/'];
const CELL_NOTCH = ['##.##', '##.##', '#####'];

export const BOARDS = [
    {
        source: 'math-uz-picture-board-shop',
        slug: 'board-shop',
        title: "Rasmli matematika: Do'kon va pul — Oson",
        description: "Narxlarga qarab qaytim, jami narx va farqni toping, pul yetish-yetmasligini aniqlang: 20 savolli doska, 3–4-sinflar uchun.",
        grades: [3, 4],
        level: 'easy',
        cover: 'covers/math-board-shop.webp',
        categories: {
            Qaytim: [
                change(['notebook'], [10000], 'Kamola bitta daftar oldi va rasmdagi pulni berdi. Qaytimi qancha?'),
                change(['book'], [50000], 'Sardor kitob oldi va sotuvchiga rasmdagi pulni berdi. Unga qancha qaytim beriladi?'),
                change(['ball'], [50000, 20000], "Nilufar koptok uchun ikkita qog'oz pul berdi. Qaytim necha so'm bo'ladi?"),
                change(['bag', 'book'], [200000], 'Jasur sumka va kitob oldi, rasmdagi pulni berdi. Qaytimi qancha?'),
            ],
            'Jami narx': [
                total('notebook', 'pencil', 'Daftar va qalam birga qancha turadi?'),
                total('apple', 'banana', "1 kg olma va 1 kg banan uchun jami qancha to'lanadi?"),
                total('ball', 'book', "Koptok va kitobni olish uchun jami necha so'm kerak?"),
                { scene: ['purse', priced(['bag', 'book', 'notebook']), []], q: "Madina sumka, kitob va daftar oldi. U jami qancha to'ladi?", a: so(cost(['bag', 'book', 'notebook'])) },
            ],
            'Narxlar farqi': [
                gap('banana', 'book', "1 kg banan kitobdan necha so'm arzon?"),
                gap('pizza', 'ball', "Pitsa koptokdan necha so'm qimmat?"),
                gap('bag', 'pizza', "Sumka pitsadan necha so'm qimmat?"),
                { scene: ['purse', priced(['bag', 'ball', 'book']), []], q: "Sumka narxi koptok va kitobning jami narxidan necha so'm ko'p?", a: so(PRICE.bag - cost(['ball', 'book'])) },
            ],
            'Bir nechta buyum': [
                { scene: ['many', 'pencil', 5, PRICE.pencil, 'one'], q: "Rasmdagi qalamlarning hammasi necha so'm turadi?", a: so(5 * PRICE.pencil) },
                { scene: ['many', 'notebook', 4, PRICE.notebook, 'one'], q: "Akmal rasmdagi daftarlarning hammasini oldi. U qancha to'ladi?", a: so(4 * PRICE.notebook) },
                { scene: ['many', 'pizza', 3, 3 * PRICE.pizza, 'all'], q: 'Pitsalar bir xil, rasmda ularning jami narxi yozilgan. Bitta pitsa qancha turadi?', a: so(PRICE.pizza) },
                { scene: ['bundles', [['notebook', 3, PRICE.notebook], ['pencil', 4, PRICE.pencil]]], q: "Laylo rasmdagi daftar va qalamlarning hammasini oldi. U jami qancha to'ladi?", a: so(3 * PRICE.notebook + 4 * PRICE.pencil) },
            ],
            'Pul yetadimi': [
                enough(['notebook'], [5000], 'Umid daftar olmoqchi. Puli yetadimi? Qancha ortadi yoki yetmaydi?'),
                enough(['book'], [20000, 10000, 5000], 'Zuhra kitob olmoqchi. Rasmdagi pul yetadimi? Qancha ortadi yoki yetmaydi?'),
                enough(['apple', 'banana'], [20000, 10000, 5000], '1 kg olma va 1 kg bananga pul yetadimi? Qancha ortadi yoki yetmaydi?'),
                enough(['pizza', 'ball'], [100000, 50000], 'Pitsa va koptok olish uchun pul yetadimi? Qancha ortadi yoki yetmaydi?'),
            ],
        },
    },
    {
        source: 'math-uz-picture-board-time',
        slug: 'board-time',
        title: 'Rasmli matematika: Soat va vaqt — Oson',
        description: "Soatga qarab vaqtni ayting, oldingi va keyingi vaqtni hamda oradan o'tgan vaqtni toping: 20 savolli doska, 2–4-sinflar uchun.",
        grades: [2, 3, 4],
        level: 'easy',
        cover: 'covers/math-board-time.webp',
        categories: {
            'Soat nechchi': [
                clock(6, 0, 0, "Soat nechchini ko'rsatyapti?"),
                clock(10, 30, 0, "Rasmdagi vaqtni ayting: soat nechchi bo'ldi?"),
                clock(3, 40, 0, 'Kalta va uzun milga qarab, vaqtni soat va daqiqada ayting.'),
                { scene: ['digital', [[17, 35]]], q: "Elektron soat tushdan keyingi vaqtni ko'rsatyapti. Milli soatda bu nechchi bo'ladi?", a: dial([17, 35]) },
            ],
            'Birozdan keyin': [
                clock(9, 0, 120, 'Bolalar shu vaqtda sayrga chiqib, 2 soatdan keyin qaytishdi. Ular soat nechchida qaytishdi?'),
                clock(4, 30, 20, "To'garak boshlanishiga 20 daqiqa qoldi. U soat nechchida boshlanadi?"),
                clock(7, 45, 30, "Aziza shu vaqtda yo'lga chiqib, 30 daqiqada maktabga yetdi. U soat nechchida yetib keldi?"),
                digital(10, 50, 85, 'Film shu vaqtda boshlanib, 1 soat 25 daqiqa davom etdi. U soat nechchida tugadi?'),
            ],
            'Avval nechchi edi': [
                clock(5, 0, -60, 'Rasmdagi vaqtdan bir soat oldin soat nechchi edi?'),
                clock(7, 0, -30, "Rustam shu vaqtdan yarim soat oldin uyg'ondi. U soat nechchida uyg'ongan?"),
                clock(13, 10, -25, 'Tushlik 25 daqiqa davom etib, hozir tugadi. U soat nechchida boshlangan?'),
                digital(15, 20, -105, "Poyezd 1 soat 45 daqiqa yurib, shu vaqtda yetib keldi. U soat nechchida jo'nagan?"),
            ],
            "Qancha vaqt o'tdi": [
                passed('clocks', [3, 0], [6, 0], "Mehmonlar chapdagi vaqtda keldi, o'ngdagi vaqtda ketdi. Ular necha soat o'tirdi?"),
                passed('clocks', [9, 0], [9, 40], "Dars chapdagi vaqtda boshlanib, o'ngdagi vaqtda tugadi. U necha daqiqa davom etdi?"),
                passed('clocks', [11, 35], [12, 20], "Oyim palovni chapdagi vaqtdan o'ngdagi vaqtgacha pishirdilar. Bunga necha daqiqa ketdi?"),
                passed('digital', [14, 50], [16, 25], "Avtobus chapdagi vaqtda jo'nab, o'ngdagi vaqtda yetib keldi. U qancha vaqt yurdi?"),
            ],
            'Vaqt birliklari': [
                { q: 'Bir soatda necha daqiqa bor?', a: '60 daqiqa' },
                { scene: ['sector', 4], q: "Uzun mil bo'yalgan qismni bosib o'tdi. Necha daqiqa o'tdi?", a: `${4 * 5} daqiqa` },
                { q: "2 soat 10 daqiqa jami necha daqiqa bo'ladi?", a: `${2 * 60 + 10} daqiqa` },
                { q: "200 daqiqa necha soat va necha daqiqa bo'ladi?", a: span(200) },
            ],
        },
    },
    {
        source: 'math-uz-picture-board-shapes',
        slug: 'board-shapes',
        title: "Rasmli matematika: Shakllar, perimetr va yuza — O'rta",
        description: "Shakllarni taning, perimetr, yuza va burchaklarni rasmga qarab hisoblang: 20 savolli doska, 4–6-sinflar uchun.",
        grades: [4, 5, 6],
        level: 'medium',
        cover: 'covers/math-board-shapes.webp',
        categories: {
            'Shaklni toping': [
                { scene: ['regular', 6], q: "Rasmdagi ko'pburchakning nomi nima?", a: 'Oltiburchak' },
                { scene: ['triangle', [5, 5, 8]], q: "Tomonlarining uzunligiga ko'ra bu qanday uchburchak?", a: 'Teng yonli uchburchak' },
                { scene: ['rhombus'], q: "Chiziqchalar tomonlarning tengligini bildiradi. Bu qanday to'rtburchak?", a: 'Romb' },
                { scene: ['trapezium'], q: "Bu to'rtburchakning faqat yuqori va pastki tomonlari parallel. U qanday ataladi?", a: 'Trapetsiya' },
            ],
            Perimetr: [
                { scene: ['rect', 8, 5, '8 sm', '5 sm', ''], q: "To'g'ri to'rtburchakning perimetri necha santimetr?", a: `${2 * (8 + 5)} sm` },
                { scene: ['triangle', [7, 9, 12]], q: 'Uchburchak uchala tomonining uzunligi berilgan. Perimetri qancha?', a: `${sum([7, 9, 12])} sm` },
                { scene: ['rect', 1, 1, '?', '', 'P = 36 sm'], q: 'Kvadratning perimetri ichiga yozilgan. Uning bir tomoni necha santimetr?', a: `${36 / 4} sm` },
                { scene: ['corner', L_SIDES], q: "Shaklning hamma burchaklari to'g'ri. Uning perimetri necha santimetr?", a: `${2 * (L_SIDES.width + L_SIDES.height)} sm` },
            ],
            Yuza: [
                { scene: ['rect', 6, 4, '6 sm', '4 sm', ''], q: "To'g'ri to'rtburchakning yuzasini toping.", a: `${6 * 4} sm²` },
                { scene: ['rect', 1, 1, '9 sm', '', ''], q: 'Kvadratning bir tomoni berilgan. Uning yuzasi qancha?', a: `${9 * 9} sm²` },
                { scene: ['rect', 8, 7, '?', '7 sm', 'S = 56 sm²'], q: "To'g'ri to'rtburchakning yuzasi ichiga yozilgan. Noma'lum tomoni qancha?", a: `${56 / 7} sm` },
                { scene: ['hole', HOLE], q: "Katta to'rtburchakdan kichigi qirqib olindi. Bo'yalgan qismning yuzasi qancha?", a: `${HOLE.width * HOLE.height - HOLE.cut[0] * HOLE.cut[1]} sm²` },
            ],
            Burchaklar: [
                { scene: ['angle', 90, 0], q: 'Rasmdagi belgilangan burchak necha gradus?', a: '90°' },
                angle(90, 35, "To'g'ri burchak ikki qismga bo'lindi. Noma'lum qismi necha gradus?"),
                angle(180, 118, "Yoyiq burchak ikki qismga bo'lindi. Noma'lum qismi necha gradus?"),
                { scene: ['corners', 65, 48], q: 'Uchburchakning ikki burchagi berilgan. Uchinchi burchagi necha gradus?', a: `${180 - 65 - 48}°` },
            ],
            'Katakli shakl': [
                cells(CELL_SEVEN, "Bitta katakning yuzasi 1 sm². Bo'yalgan shaklning yuzasi qancha?", (rows) => `${covered(rows)} sm²`),
                cells(CELL_BOX, "Bitta katakning tomoni 1 sm. Bo'yalgan to'rtburchakning perimetri qancha?", (rows) => `${outline(rows)} sm`),
                cells(CELL_HALVES, "Bitta katak 1 sm². Yarim kataklarni ham qo'shib, bo'yalgan yuzani toping.", (rows) => `${covered(rows)} sm²`),
                cells(CELL_NOTCH, "Bitta katakning tomoni 1 sm. O'yiq joyi bor shaklning perimetri qancha?", (rows) => `${outline(rows)} sm`),
            ],
        },
    },
    {
        source: 'math-uz-picture-board-fractions',
        slug: 'board-fractions',
        title: "Rasmli matematika: Kasrlar — O'rta",
        description: "Rasmga qarab kasrlarni ayting, taqqoslang, qo'shing, ayiring va sonning qismini toping: 20 savolli doska, 4–6-sinflar uchun.",
        grades: [4, 5, 6],
        level: 'medium',
        cover: 'covers/math-board-fractions.webp',
        categories: {
            'Kasrni ayting': [
                { scene: ['strip', 5, 3, 0], q: "To'rtburchakning qancha qismi bo'yalgan? Kasr bilan ayting.", a: '3/5' },
                { scene: ['discs', [[5, 8]], ''], q: "Doiraning qancha qismi bo'yalmagan? Kasr bilan ayting.", a: part(8 - 5, 8) },
                { scene: ['mixed', 'apple', 3, 'banana', 4], q: 'Rasmdagi mevalarning qancha qismi olma? Kasr bilan ayting.', a: part(3, 3 + 4) },
                { scene: ['strip', 12, 9, 0], q: "Bo'yalgan qismni kasr bilan ayting va uni oxirigacha qisqartiring.", a: part(9, 12) },
            ],
            Taqqoslash: [
                larger('strips', [3, 7], [5, 7], 'most', "Qaysi to'rtburchakda ko'proq qism bo'yalgan? Shu kasrni ayting."),
                larger('strips', [2, 3], [2, 9], 'least', "Qaysi to'rtburchakda kamroq qism bo'yalgan? Shu kasrni ayting."),
                larger('discs', [3, 5], [7, 10], 'most', "Qaysi doirada ko'proq qism bo'yalgan? Shu kasrni ayting."),
                { scene: ['strips', [[1, 2], [1, 3], [2, 5]], ''], q: 'Rasmdagi uchta kasrni kichigidan kattasiga qarab tartib bilan ayting.', a: [[1, 2], [1, 3], [2, 5]].sort((x, y) => x[0] / x[1] - y[0] / y[1]).map((f) => f.join('/')).join(', ') },
            ],
            "Qo'shish": [
                bars('strips', [2, 9], [5, 9], '+', "Ikki to'rtburchakning bo'yalgan qismlarini qo'shing. Qaysi kasr chiqadi?"),
                bars('discs', [3, 10], [5, 10], '+', "Ikki doiraning bo'yalgan qismlarini qo'shing va yig'indini qisqartiring."),
                bars('strips', [1, 3], [1, 6], '+', "Maxrajlari har xil ikki kasrni qo'shing va yig'indini qisqartiring."),
                bars('strips', [2, 3], [1, 4], '+', "Rasmdagi ikki kasrni umumiy maxrajga keltirib qo'shing."),
            ],
            Ayirish: [
                struck(8, 7, 2, "Bo'yalgan qismdan X belgili bo'laklar ayirildi. Qaysi kasr qoldi?"),
                struck(9, 9, 4, "Butun lentadan X belgili bo'laklar qirqib olindi. Lentaning qancha qismi qoldi?"),
                bars('strips', [5, 6], [1, 2], '−', 'Yuqoridagi kasrdan pastdagi kasrni ayiring va ayirmani qisqartiring.'),
                bars('discs', [3, 4], [1, 6], '−', "Chapdagi kasrdan o'ngdagi kasrni ayiring. Qaysi kasr chiqadi?"),
            ],
            'Sonning qismi': [
                { scene: ['grid', 'apple', 3, 4], q: "Rasmdagi olmalarning 1/3 qismi nechta olma bo'ladi?", a: `${(3 * 4) / 3} ta` },
                { scene: ['grid', 'ball', 4, 5], q: "Rasmdagi koptoklarning 3/4 qismi nechta koptok bo'ladi?", a: `${(4 * 5 * 3) / 4} ta` },
                { scene: ['ribbon', 5, 3, '40 m', 'all'], q: "Butun lentaning uzunligi rasmda yozilgan. Bo'yalgan qismi necha metr?", a: `${(40 / 5) * 3} m` },
                { scene: ['ribbon', 8, 3, '18 m', 'part'], q: "Rasmda faqat bo'yalgan qismning uzunligi yozilgan. Butun lenta necha metr?", a: `${(18 / 3) * 8} m` },
            ],
        },
    },
    {
        source: 'math-uz-picture-board-scale',
        slug: 'board-scale',
        title: "Rasmli matematika: Tarozi va og'irlik — Oson",
        description: "Tarozini tenglang, noma'lum son va og'irlikni toping, gramm va kilogrammda hisoblang: 20 savolli doska, 2–4-sinflar uchun.",
        grades: [2, 3, 4],
        level: 'easy',
        cover: 'covers/math-board-scale.webp',
        categories: {
            'Tarozi teng': [
                balance('7 + 6', '?', 7 + 6, "O'ng tomonda qaysi son tursa, tarozi teng bo'ladi?"),
                balance('9 + 5', '? + 3', 9 + 5 - 3, "Ikki tomon teng. So'roq belgisi o'rnida qaysi son turibdi?"),
                balance('4 × 6', '30 − ?', 30 - 4 * 6, "Avval ko'paytirishni bajaring. Tarozi teng bo'lsa, noma'lum son nechchi?"),
                balance('45 ÷ 5', '? − 28', 45 / 5 + 28, "Avval bo'lishni bajaring. Tarozi teng bo'lsa, noma'lum son nechchi?"),
            ],
            "Noma'lum son": [
                balance('? + 14', '32', 32 - 14, "Tarozi teng turibdi. Chap tomondagi noma'lum sonni toping."),
                balance('? × 6', '42', 42 / 6, "Noma'lum sonni 6 ga ko'paytirsak, tarozi teng bo'ladi. U qaysi son?"),
                balance('? + ? + 6', '30', (30 - 6) / 2, "Ikkala so'roq o'rnida bir xil son bor. U qaysi son?"),
                balance('? × 3 − 5', '22', (22 + 5) / 3, "Noma'lum sonni 3 ga ko'paytirib, 5 ni ayirdik. U qaysi son?"),
            ],
            "Og'irlikni toping": [
                weigh('apple', 4, '800 g', 800 / 4, "Olmalarning og'irligi bir xil. Bitta olma necha gramm?"),
                weigh('book', 1, '600 g', 600 - 150, "Kitob va kichik tosh o'ng tomonga teng keldi. Kitobning o'zi necha gramm?", '150 g'),
                weigh('banana', 3, '450 g', 450 / 3, "Bananlarning og'irligi bir xil. Bitta banan necha gramm?"),
                weigh('ball', 2, '1 kg', (1000 - 300) / 2, 'Ikkita bir xil koptok va tosh birga 1 kg keldi. Bitta koptok necha gramm?', '300 g'),
            ],
            'Gramm va kilogramm': [
                { q: '1 kilogrammda necha gramm bor?', a: `${groups(1000)} g` },
                stones(['500 g', '200 g', '100 g'], '', 500 + 200 + 100, 'Tarozi toshlarining hammasi birga necha gramm?'),
                balance('1 kg', '? + 350 g', `${1000 - 350} g`, "Tarozi teng. So'roq belgisi o'rnida necha gramm bor?"),
                stones(['150 g', '150 g', '150 g', '?'], '1 kg', 1000 - 3 * 150, "Hamma toshlar birga 1 kg bo'lishi kerak. So'roqli tosh necha gramm?"),
            ],
            'Nechta kerak': [
                need('apple', 1, 200, 0, '1 kg', 1000, "1 kg bo'lishi uchun shunday olmadan nechta kerak?"),
                need('banana', 1, 150, 0, '600 g', 600, "Bananlar bir xil. 600 g bo'lishi uchun nechta banan kerak?"),
                { scene: ['need', 'book', 1, 400, 50, ''], q: "Kitobni tenglash uchun kichik toshdan nechta qo'yish kerak?", a: `${400 / 50} ta` },
                need('book', 2, 350, 100, '1 kg', 1000, "Ikkita kitobga yana nechta kichik tosh qo'shsak, jami 1 kg bo'ladi?"),
            ],
        },
    },
    {
        source: 'math-uz-picture-board-charts',
        slug: 'board-charts',
        title: "Rasmli matematika: Diagramma va naqshlar — O'rta",
        description: "Ustunli diagramma va jadvalni o'qing, sonli va rasmli naqshlarni davom ettiring: 20 savolli doska, 3–5-sinflar uchun.",
        grades: [3, 4, 5],
        level: 'medium',
        cover: 'covers/math-board-charts.webp',
        categories: {
            'Ustunli diagramma': [
                chart(SHOP_BARS, 1, 5, `${SHOP_BARS[0][1]} ta`, "Do'konda nechta koptok sotilgan?"),
                chart(STOCK_BARS, 5, 20, `${STOCK_BARS[0][1]} ta`, 'Diagrammaga qarang. Nechta daftar sotilgan?'),
                chart(BEST_BARS, 5, 20, `${Math.max(...values(BEST_BARS))} ta`, "Eng ko'p sotilgan buyumdan nechta sotilgan?"),
                chart(ALL_BARS, 5, 10, `${sum(values(ALL_BARS))} ta`, "Hamma ustunlarni qo'shing. Jami nechta buyum sotilgan?"),
            ],
            'Diagrammada farq': [
                chart(READ_BARS, 1, 5, `${READ_BARS[1][1] - READ_BARS[0][1]} ta`, "Ustunlar o'qilgan kitoblar sonini ko'rsatadi. Lola Anvardan nechta ko'p o'qidi?"),
                chart(APPLE_BARS, 5, 10, `${Math.max(...values(APPLE_BARS)) - Math.min(...values(APPLE_BARS))} ta`, "Ustunlar terilgan olmalar sonini ko'rsatadi. Eng ko'pi eng kamidan nechta ortiq?"),
                chart(DAY_BARS, 5, 20, `${DAY_BARS[3][1] - DAY_BARS[0][1]} ta`, "Payshanba kuni dushanbadagidan nechta ko'p kitob o'qildi?"),
                chart(SCORE_BARS, 5, 20, `${SCORE_BARS[1][1] + SCORE_BARS[2][1] - SCORE_BARS[0][1]} ball`, "Lola va Zuhra birga Anvardan necha ball ko'p to'pladi?"),
            ],
            Jadval: [
                { scene: ['table', [['Ism', 'Olma'], ['Ali', 6], ['Lola', 9], ['Umid', 7]]], q: 'Ali va Umid birga nechta olma terdi?', a: `${6 + 7} ta` },
                { scene: ['table', [['Sinf', "O'g'il", 'Qiz'], ['3-A', 14, 17], ['3-B', 15, 12]]], q: "3-A sinfda jami necha nafar o'quvchi bor?", a: `${14 + 17} nafar` },
                { scene: ['table', [['Meva', 'Soni'], ['Olma', 26], ['Banan', 19], ['Nok', '?'], ['Jami', 80]]], q: 'Jadvalda mevalarning jami soni berilgan. Nechta nok bor?', a: `${80 - 26 - 19} ta` },
                { scene: ['table', [['Buyum', 'Soni', 'Narxi'], ['Daftar', 4, groups(5000)], ['Qalam', 6, groups(2000)]]], q: "Jadvaldagi hamma daftar va qalam uchun jami necha so'm to'lanadi?", a: so(4 * 5000 + 6 * 2000) },
            ],
            'Sonli naqsh': [
                numbers([8, 16, 24, 32, '?'], 32 + (32 - 24), "Sonlar bir xil qadam bilan ortyapti. So'roq o'rnida qaysi son turadi?"),
                numbers([90, 78, '?', 54, 42], 78 - (90 - 78), 'Sonlar bir xil qadam bilan kamayyapti. Tushib qolgan sonni toping.'),
                numbers([3, 6, 12, 24, '?'], 24 * 2, 'Har bir son oldingisidan ikki marta katta. Keyingi son nechchi?'),
                numbers([2, 5, 10, 17, '?'], 17 + (17 - 10) + 2, "Qo'shiladigan son har safar 2 ga ortyapti. Keyingi son nechchi?"),
            ],
            'Rasmli naqsh': [
                { scene: ['cycle', CYCLE, 5], q: "Shakllar bir xil tartibda takrorlanadi. So'roq o'rnida qaysi shakl turadi?", a: CYCLE[5 % CYCLE.length].replace(/^./, (c) => c.toUpperCase()) },
                { scene: ['growth', 'dots', [3, 5, 7]], q: "Nuqtalar soni har safar bir xil songa ortadi. 4-rasmda nechta nuqta bo'ladi?", a: `${7 + 2} ta` },
                { scene: ['growth', 'squares', [1, 2, 3]], q: "Kvadrat har safar kattalashyapti. 4-rasmda nechta kichik katak bo'ladi?", a: `${4 * 4} ta` },
                { scene: ['growth', 'sticks', [1, 2, 3]], q: "Kvadratlar cho'plardan yonma-yon yasalgan. 6 ta kvadratga nechta cho'p kerak?", a: `${4 + 5 * 3} ta` },
            ],
        },
    },
];
