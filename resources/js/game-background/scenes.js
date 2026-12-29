const zone = (i) => (i % 2 ? 0.74 + ((i * 53) % 25) / 100 : 0.01 + ((i * 53) % 25) / 100);

const WEEDS = [
    ['weed1', 0.018, 0.60, 0.93, 0],
    ['weed2', 0.085, 0.40, 0.95, 1.3],
    ['weed4', 0.168, 0.17, 0.93, 2.1],
    ['weed2', -0.022, 0.56, 0.93, 0.7],
    ['weed3', -0.088, 0.36, 0.95, 2.6],
    ['weed4', -0.17, 0.15, 0.92, 3.4],
];

const FISH = [
    [0, 0.30, 0.105, 52, 0, 1],
    [1, 0.80, 0.085, 44, 0.35, -1],
    [2, 0.20, 0.08, 60, 0.62, -1],
    [3, 0.74, 0.07, 48, 0.8, 1],
    [4, 0.87, 0.06, 38, 0.15, 1],
];

const BUBBLES = Array.from({ length: 16 }, (_, i) => ({
    x: (i % 2 ? 0.05 : 0.88) + ((i * 37) % 10) / 110,
    s: 5 + ((i * 7) % 11),
    p: 9 + ((i * 5) % 8),
    o: i * 1.7,
}));

const KHIVA_WINDOWS = {
    tall: [
        [[197, 1381, 3, 13], [209, 1381, 4, 13]],
        [[260, 1352, 4, 9]],
        [[317, 1380, 5, 11], [329, 1379, 6, 12]],
    ],
    wide: [
        [[225, 682, 2, 11], [236, 683, 4, 11], [247, 684, 3, 11]],
        [[278, 729, 4, 15], [297, 729, 5, 15], [315, 731, 3, 14]],
        [[409, 694, 6, 11], [425, 691, 7, 14]],
        [[515, 729, 8, 13], [534, 729, 7, 13]],
        [[657, 728, 6, 5], [675, 728, 5, 6]],
        [[844, 722, 5, 10], [857, 722, 5, 10]],
        [[944, 708, 5, 8], [955, 707, 5, 9]],
    ],
};
const KHIVA_ORDER = [2, 5, 0, 3, 6, 1, 4];

const CANYON_RIVER = {
    tall: [[603, 1189], [563, 1227], [502, 1268], [422, 1298], [402, 1338], [482, 1378]],
    wide: [[1067, 648], [1007, 662], [956, 683], [887, 710], [819, 734], [751, 761]],
};

export const SCENES = {
    meadow: {
        still: 24,
        parts: ['cloud1', 'cloud2', 'fly1', 'fly2'],
        draw(brush, t) {
            const T = brush.tall;
            brush.cloud('cloud1', t, 150, 0.12, 0.13, T ? 0.075 : 0.15);
            brush.cloud('cloud2', t, 105, 0.55, 0.25, T ? 0.045 : 0.075, 0.95);
            brush.cloud('cloud1', t, 190, 0.72, 0.09, T ? 0.055 : 0.10, 0.9);
            if (T) {
                brush.sway(0, 900, 262, 420, 9, 0.8, 0, t, 'r');
                brush.sway(0, 1290, 330, 246, 9, 1.15, 1, t, 'r');
                brush.sway(534, 1290, 330, 246, 9, 1.05, 2.4, t, 'l');
            } else {
                brush.sway(0, 190, 262, 470, 9, 0.8, 0, t, 'r');
                brush.sway(0, 690, 330, 174, 9, 1.15, 1, t, 'r');
                brush.sway(1206, 690, 330, 174, 9, 1.05, 2.4, t, 'l');
            }
            brush.fly('fly1', t, 0.16, T ? 0.80 : 0.70, 0, T ? 0.036 : 0.055);
            brush.fly('fly2', t, 0.86, T ? 0.86 : 0.62, 2.2, T ? 0.033 : 0.05);
            brush.fly('fly1', t, 0.78, T ? 0.90 : 0.80, 4.1, T ? 0.028 : 0.042);
        },
    },

    tulips: {
        still: 12,
        parts: ['cloud1', 'cloud2', 'stork', 'fly1', 'fly2'],
        draw(brush, t) {
            const { tall: T, height: h } = brush;
            brush.cloud('cloud1', t, 170, 0.35, 0.16, T ? 0.07 : 0.12, 0.9);
            brush.cloud('cloud2', t, 120, 0.8, 0.27, T ? 0.04 : 0.06, 0.85);
            const p = (t / 34 + 0.18) % 1;
            const x = brush.cross(t, 34, 0.18, h * 0.2);
            brush.put('stork', x, h * (0.30 - 0.06 * Math.sin(p * 3.1)) + Math.sin(t * 1.5) * h * 0.008, h * (T ? 0.075 : 0.13), Math.sin(t * 0.8) * 0.06, 1, 0.94 + 0.06 * Math.sin(t * 2.6));
            if (T) {
                brush.sway(0, 900, 118, 440, 8, 0.7, 0, t, 'r');
                brush.sway(760, 930, 104, 410, 8, 0.75, 1.8, t, 'l');
                brush.sway(0, 1290, 330, 246, 11, 1.1, 0.6, t, 'r');
                brush.sway(560, 1280, 304, 256, 11, 1.0, 2.2, t, 'l');
            } else {
                brush.sway(0, 24, 132, 620, 8, 0.7, 0, t, 'r');
                brush.sway(1400, 60, 136, 600, 8, 0.75, 1.8, t, 'l');
                brush.sway(0, 590, 330, 274, 11, 1.1, 0.6, t, 'r');
                brush.sway(1190, 590, 346, 274, 11, 1.0, 2.2, t, 'l');
            }
            brush.fly('fly1', t, 0.17, T ? 0.82 : 0.66, 1, T ? 0.034 : 0.052);
            brush.fly('fly2', t, 0.83, T ? 0.87 : 0.70, 3.3, T ? 0.03 : 0.046);
        },
    },

    space: {
        still: 27.5,
        parts: ['rocket'],
        draw(brush, t) {
            const { ctx: g, tall: T, width: w, height: h } = brush;
            for (let i = 0; i < 34; i++) {
                const x = w * (((i * 61) % 97) / 97);
                const y = h * (0.03 + ((i * 37) % 71) / 100);
                const a = 0.5 + 0.5 * Math.sin(t * (0.9 + (i % 5) * 0.35) + i * 2);
                brush.star(x, y, (i % 6 ? 2.2 : 6) * (0.7 + 0.3 * a) * Math.max(1, h / 640), 0.15 + 0.8 * a * a);
            }
            const c = t % 9;
            if (c < 1.1) {
                const q = c / 1.1;
                const n0 = Math.floor(t / 9);
                const x = w * (0.25 + ((n0 * 37) % 50) / 100) + q * w * 0.26;
                const y = h * (0.05 + ((n0 * 13) % 12) / 100) + q * h * 0.17;
                const G = g.createLinearGradient(x, y, x - w * 0.11, y - h * 0.075);
                G.addColorStop(0, `rgba(255,255,255,${0.95 * (1 - q)})`);
                G.addColorStop(1, 'rgba(255,255,255,0)');
                g.strokeStyle = G;
                g.lineWidth = 3;
                g.lineCap = 'round';
                g.beginPath();
                g.moveTo(x, y);
                g.lineTo(x - w * 0.11, y - h * 0.075);
                g.stroke();
            }
            const i = brush.part('rocket');
            if (brush.ok(i)) {
                const H = h * (T ? 0.15 : 0.29);
                const L = (H * i.naturalWidth) / i.naturalHeight;
                const x = w * (T ? 0.2 : 0.225) + Math.sin(t * 0.5) * w * 0.008;
                const y = h * (T ? 0.66 : 0.46) + Math.sin(t * 0.8) * h * 0.022;
                const cut = i.naturalHeight * 0.755;
                const fh = i.naturalHeight - cut;
                g.save();
                g.translate(x, y);
                g.rotate(0.32 + Math.sin(t * 0.6) * 0.03);
                const fl = 1 + 0.16 * Math.sin(t * 17) + 0.1 * Math.sin(t * 29);
                const R = g.createRadialGradient(0, H * 0.36, 0, 0, H * 0.36, H * 0.26);
                R.addColorStop(0, 'rgba(255,170,60,.55)');
                R.addColorStop(1, 'rgba(255,170,60,0)');
                g.fillStyle = R;
                g.fillRect(-H * 0.3, H * 0.08, H * 0.6, H * 0.6);
                g.drawImage(i, 0, cut, i.naturalWidth, fh, -L / 2, -H / 2 + H * 0.755, L, H * 0.245 * fl);
                g.drawImage(i, 0, 0, i.naturalWidth, cut + 1, -L / 2, -H / 2, L, H * 0.756);
                g.restore();
            }
        },
    },

    samarkand: {
        still: 24,
        parts: ['balloon', 'dove1', 'dove2'],
        draw(brush, t) {
            const { tall: T, height: h } = brush;
            const bl = h * (T ? 0.1 : 0.17);
            brush.put('balloon', brush.cross(t, 130, 0.3, bl), h * (0.27 + 0.012 * Math.sin(t * 0.4)), bl, Math.sin(t * 0.5) * 0.035);
            for (const [o, y, s, q] of [[0, 0.36, 0.085, 0], [0.035, 0.31, 0.07, 1.4], [0.05, 0.40, 0.065, 2.6], [0.085, 0.35, 0.06, 0.8]]) {
                const x = brush.cross(t, 26, o + 0.62, h * 0.1);
                brush.put(Math.sin(t * 8.5 + q) > 0 ? 'dove1' : 'dove2', x, h * y + Math.sin(t * 1.2 + q * 3) * h * 0.012, h * s * (T ? 0.6 : 1));
            }
        },
    },

    forest: {
        still: 24,
        parts: ['leaf', 'fly2'],
        draw(brush, t) {
            const { ctx: g, tall: T, width: w, height: h } = brush;
            brush.beams(t, 0.22);
            if (T) {
                brush.sway(0, 1030, 250, 260, 8, 0.9, 0, t, 'r');
                brush.sway(600, 1040, 264, 300, 8, 0.95, 2, t, 'l');
            } else {
                brush.sway(0, 540, 300, 300, 8, 0.9, 0, t, 'r');
                brush.sway(1236, 560, 300, 280, 8, 0.95, 2, t, 'l');
            }
            for (let i = 0; i < 26; i++) {
                const x = w * (((i * 61) % 97) / 97) + Math.sin(t * 0.35 + i) * w * 0.02;
                const y = h * (0.95 - ((t / (18 + (i % 7) * 2) + i * 0.137) % 1) * 0.85);
                const r = (2 + (i % 3)) * Math.max(1, h / 640);
                const a = 0.35 + 0.6 * Math.abs(Math.sin(t * 0.9 + i * 1.7));
                const G = g.createRadialGradient(x, y, 0, x, y, r * 3);
                G.addColorStop(0, `rgba(255,250,190,${a})`);
                G.addColorStop(0.35, `rgba(255,240,140,${a * 0.55})`);
                G.addColorStop(1, 'rgba(255,240,140,0)');
                g.fillStyle = G;
                g.fillRect(x - r * 3, y - r * 3, r * 6, r * 6);
            }
            for (let i = 0; i < 6; i++) {
                const p = (t / (13 + i * 2) + i * 0.29) % 1;
                const x = w * zone(i) + Math.sin(p * 9 + i) * w * 0.025;
                g.globalAlpha = Math.min(1, p * 8, (1 - p) * 8);
                brush.put('leaf', x, h * (p * 1.02), h * (T ? 0.028 : 0.042), p * 7 + i, 0.35 + 0.65 * Math.abs(Math.cos(p * 8 + i)));
                g.globalAlpha = 1;
            }
            brush.fly('fly2', t, T ? 0.8 : 0.83, T ? 0.80 : 0.72, 2.2, T ? 0.035 : 0.05);
        },
    },

    ocean: {
        still: 24,
        parts: ['fish1', 'fish2', 'fish3', 'fish4', 'fish5', 'weed1', 'weed2', 'weed3', 'weed4'],
        draw(brush, t) {
            const { ctx: g, tall: T, width: w, height: h } = brush;
            const u = Math.min(h, w * 0.9);
            brush.surface(t, T ? 190 : 112);
            brush.beams(t, 0.3);
            const swim = (index) => brush.swim(`fish${FISH[index][0] + 1}`, t, u, FISH[index]);
            swim(0);
            swim(2);
            for (const [name, x, s, b, o] of WEEDS) {
                const H = h * s * (T ? 0.5 : 1);
                const X = x < 0 ? w + x * w : x * w;
                brush.strand(name, t, X, h * (T ? 0.95 : b), H, o);
            }
            swim(1);
            swim(3);
            swim(4);
            for (const b of BUBBLES) {
                const p = ((t + b.o) / b.p) % 1;
                const x = b.x * w + Math.sin(t * 1.3 + b.o) * 7;
                const y = h * (0.9 - p * 0.86);
                const r = b.s * (0.6 + p * 0.5);
                const a = Math.min(1, p * 6, (1 - p) * 5) * 0.85;
                g.globalAlpha = a;
                g.lineWidth = 1.6;
                g.strokeStyle = '#eaffff';
                g.fillStyle = 'rgba(255,255,255,.16)';
                g.beginPath();
                g.arc(x, y, r, 0, 7);
                g.fill();
                g.stroke();
                g.fillStyle = '#fff';
                g.beginPath();
                g.arc(x - r * 0.35, y - r * 0.38, r * 0.2, 0, 7);
                g.fill();
            }
            g.globalAlpha = 1;
        },
    },

    courtyard: {
        still: 24,
        parts: ['leaf', 'sw1', 'sw2', 'fly1'],
        draw(brush, t) {
            const { ctx: g, tall: T, height: h } = brush;
            brush.bend(t, T ? [98, 0, 430, 404] : [104, 0, 480, 348], 11, 0.95, 0, 'hang', 'lr');
            brush.bend(t, T ? [570, 0, 294, 470] : [1172, 0, 364, 250], T ? 10 : 8, 0.85, 1.9, T ? 'hang' : 'mid', 'l');
            for (const [x, y, n] of T ? [[357, 1128, 6], [343, 1184, 3], [408, 1180, 3]] : [[321, 588, 6], [309, 634, 3], [367, 632, 3]]) {
                for (let i = 0; i < n; i++) {
                    const p = (t / (3.4 + (i % 2) * 0.6) + i / n) % 1;
                    const r = 7 + p * 21;
                    brush.glow(brush.mist, x + Math.sin(t * 1.3 + i * 2 + p * 4) * (4 + p * 13), y - p * 92, r, r * 1.25, Math.min(1, p * 5) * (1 - p) * 0.95);
                }
            }
            for (let i = 0; i < 4; i++) {
                const p = (t / (12 + i * 2.3) + i * 0.27) % 1;
                const [X, Y] = T ? [170 + i * 70, 330] : [210 + i * 85, 280];
                g.globalAlpha = Math.min(1, p * 10, (1 - p) * 8);
                brush.setp('leaf', X + Math.sin(p * 9 + i) * 34, Y + p * (T ? 1080 : 500), 25, p * 7 + i, 0.35 + 0.65 * Math.abs(Math.cos(p * 8 + i)));
                g.globalAlpha = 1;
            }
            brush.swallows(t, T ? 0.27 : 0.2, h * (T ? 0.05 : 0.082));
            const [X, Y, k] = T ? brush.at(700, 1130) : brush.at(1440, 560);
            brush.put('fly1', X + Math.sin(t * 0.7) * 44 * k, Y + Math.sin(t * 1.1) * 34 * k, 40 * k, Math.sin(t * 0.5) * 0.5, 0.28 + 0.72 * Math.abs(Math.sin(t * 6.5)));
        },
    },

    khiva: {
        still: 74,
        parts: ['dove1', 'dove2'],
        draw(brush, t) {
            const { ctx: g, tall: T, width: w, height: h } = brush;
            for (let i = 0; i < 30; i++) {
                const x = w * ((T ? 0.02 : 0.15) + (T ? 0.96 : 0.84) * (((i * 61) % 97) / 97));
                const y = h * (0.02 + (((i * 37) % 71) / 71) * (T ? 0.3 : 0.36));
                const a = 0.5 + 0.5 * Math.sin(t * (0.9 + (i % 5) * 0.35) + i * 2);
                brush.star(x, y, (i % 6 ? 2.1 : 5.5) * (0.7 + 0.3 * a) * Math.max(1, h / 640), 0.12 + 0.75 * a * a);
            }
            const c = t % 44;
            KHIVA_WINDOWS[T ? 'tall' : 'wide'].forEach((group, i) => {
                const b = 2 + KHIVA_ORDER[i] * 2.3;
                const on = Math.max(0, Math.min(1, (c - b) / 0.7, (41 + i * 0.3 - c) / 0.8));
                const [ox, oy, k] = brush.map();
                for (const [x, y, W0, H0] of group) {
                    if (on < 1) {
                        g.globalAlpha = 1 - on;
                        g.fillStyle = '#7c4a35';
                        g.fillRect(ox + (x - 3) * k, oy + (y - 3) * k, (W0 + 6) * k, (H0 + 6) * k);
                        g.globalAlpha = 1;
                    }
                    if (on) brush.glow(brush.warm, x + W0 / 2, y + H0 / 2, 24, 24, on * (0.5 + 0.1 * Math.sin(t * 5 + x)));
                }
            });
            const [x, y] = T ? [815, 1352] : [1450, 656];
            const f = 0.62 + 0.16 * Math.sin(t * 7) + 0.1 * Math.sin(t * 12.7);
            brush.glow(brush.warm, x, y, T ? 62 : 92, T ? 72 : 104, f);
            brush.glow(brush.warm, x - 10, y + (T ? 72 : 130), T ? 90 : 170, T ? 20 : 34, f * 0.55);
            for (const [o, y0, s, q] of [[0, 0.36, 0.08, 0], [0.035, 0.31, 0.066, 1.4], [0.05, 0.40, 0.062, 2.6], [0.085, 0.35, 0.056, 0.8]]) {
                const dx = brush.cross(t, 27, o + 0.62, h * 0.1);
                brush.put(Math.sin(t * 8.5 + q) > 0 ? 'dove1' : 'dove2', dx, h * (y0 - (T ? 0 : 0.08)) + Math.sin(t * 1.2 + q * 3) * h * 0.012, h * s * (T ? 0.62 : 1));
            }
        },
    },

    peacock: {
        still: 27,
        parts: ['pfan', 'pbody', 'fly2'],
        draw(brush, t) {
            const { ctx: g, tall: T, width: w, height: h } = brush;
            brush.ripple(t, T ? 1352 : 748, T ? 1536 : 864, 2.4);
            brush.bend(t, T ? [70, 0, 400, 292] : [112, 0, 350, 218], 10, 0.9, 0, 'hang', 'lr');
            const [x, y, H] = T ? [436, 1322, 270] : [1296, 752, 206];
            const c = t % 17;
            const o = c < 4 ? 0
                : c < 5.8 ? brush.ease((c - 4) / 1.8)
                : c < 13 ? 1 + 0.022 * Math.sin((c - 5.8) * 5.2) * Math.min(1, (c - 5.8) * 2)
                : Math.max(0, 1 - (c - 13) / 1.2);
            brush.glow(brush.shade, x, y, H * 0.5, 12, 0.5);
            brush.fan(x, y - H * 0.16, H, o);
            const br = 1 + 0.008 * Math.sin(t * 2);
            brush.setp('pbody', x, y - H * 0.43 * br, H * 0.86 * br, Math.sin(t * 0.9) * 0.012);
            for (let i = 0; i < 9; i++) {
                const p = (t / (14 + (i % 4) * 2) + i * 0.23) % 1;
                const X = w * (((i * 61) % 97) / 97) + Math.sin(p * 8 + i) * w * 0.03 + p * w * 0.08;
                const Y = h * (p * 1.05 - 0.03);
                const k = Math.max(0.7, h / 800);
                g.save();
                g.globalAlpha = Math.min(1, p * 9, (1 - p) * 8) * 0.9;
                g.translate(X, Y);
                g.rotate(p * 9 + i);
                g.scale(1, 0.4 + 0.6 * Math.abs(Math.cos(p * 10 + i)));
                g.fillStyle = i % 2 ? '#f58fb5' : '#fbb9d0';
                g.beginPath();
                g.ellipse(0, 0, 8 * k, 4.6 * k, 0, 0, 7);
                g.fill();
                g.restore();
            }
            const [X, Y, k] = T ? brush.at(180, 1290) : brush.at(230, 640);
            brush.put('fly2', X + Math.sin(t * 0.6) * 60 * k, Y + Math.sin(t * 1.2) * 40 * k, 40 * k, Math.sin(t * 0.5) * 0.5, 0.28 + 0.72 * Math.abs(Math.sin(t * 6.5)));
        },
    },

    steppe: {
        still: 49.5,
        parts: ['cloud1', 'cloud2', 'ea1', 'ea2', 'ho1', 'ho2', 'yurt', 'poppy', 'fly1'],
        tallParts: ['cloud1', 'cloud2', 'ea1', 'ea2', 'ho1', 'ho2', 'fly1'],
        draw(brush, t) {
            const { ctx: g, tall: T } = brush;
            brush.cloud('cloud1', t, 150, 0.12, 0.15, T ? 0.075 : 0.14);
            brush.cloud('cloud2', t, 112, 0.6, 0.27, T ? 0.045 : 0.07, 0.95);
            brush.cloud('cloud1', t, 190, 0.74, 0.09, T ? 0.055 : 0.1, 0.9);
            for (let i = 0; i < 3; i++) {
                const p = (t / 70 + i / 3) % 1;
                brush.glow(brush.shade, T ? -260 + p * 1400 : -300 + p * 2100, T ? 1215 : 590 + i * 16, T ? 190 : 250, T ? 22 : 28, 0.3);
            }
            if (T) brush.eagle(t, 440, 560, 270, 70, 92, 0.3);
            else brush.eagle(t, 770, 190, 560, 74, 104, 0.24);
            const HS = T ? 66 : 78;
            const base = T ? 1338 : 736;
            const W0 = T ? 864 : 1536;
            for (const [o, dy, s, q] of [[0, 0, 1, 0], [0.075, -13, 0.9, 1.1], [0.13, 7, 1.04, 2], [0.2, -8, 0.92, 3.1], [0.255, 3, 0.98, 4]]) {
                const p = ((t / (T ? 17 : 23) + 0.3) % 1) * 1.9;
                const x = -HS * 1.5 + (p - o * (T ? 1.7 : 1)) * (W0 + HS * 3);
                if (x < -HS * 1.5 || x > W0 + HS * 1.5) continue;
                const f = (t * 3.1 + q) % 1;
                const bob = Math.sin(f * 6.283) * HS * 0.07;
                for (let i = 0; i < 3; i++) {
                    brush.glow(brush.mist, x - HS * (1 + i * 0.42), base + dy - 4 - i * 3, HS * (0.22 + i * 0.09), HS * (0.13 + i * 0.05), 0.4 - i * 0.1);
                }
                brush.setp(f < 0.5 ? 'ho1' : 'ho2', x, base + dy - HS * s * 0.5 - bob, HS * s, Math.cos(f * 6.283) * 0.05);
            }
            brush.bend(t, T ? [0, 1290, 864, 246] : [0, 700, 1536, 164], 9, 1.1, 0, 'up', 't');
            if (!T) {
                brush.glow(brush.shade, 150, 778, 150, 14, 0.6);
                brush.setp('yurt', 150, 672, 222);
                for (const [x, y, H, o] of [[22, 812, 128, 0], [276, 806, 104, 1.6], [62, 836, 96, 3]]) {
                    const i = brush.part('poppy');
                    const [X, Y, k] = brush.at(x, y);
                    if (brush.ok(i)) {
                        g.save();
                        g.translate(X, Y);
                        g.transform(1, 0, (Math.sin(t * 1.2 + o) * 0.7 + Math.sin(t * 0.7 + o) * 0.3) * 0.09, 1, 0, 0);
                        const L = (H * k * i.naturalWidth) / i.naturalHeight;
                        g.drawImage(i, -L / 2, -H * k, L, H * k);
                        g.restore();
                    }
                }
            }
            const [X, Y, k] = T ? brush.at(720, 1370) : brush.at(1330, 730);
            brush.put('fly1', X + Math.sin(t * 0.6) * 70 * k, Y + Math.sin(t * 1.2) * 30 * k, 38 * k, Math.sin(t * 0.5) * 0.5, 0.28 + 0.72 * Math.abs(Math.sin(t * 6.5)));
        },
    },

    canyon: {
        still: 24,
        parts: ['cloud1', 'cloud2', 'ea1', 'ea2', 'fly1', 'fly2'],
        draw(brush, t) {
            const { ctx: g, tall: T } = brush;
            brush.cloud('cloud1', t, 160, 0.18, 0.14, T ? 0.07 : 0.13, 0.92);
            brush.cloud('cloud2', t, 118, 0.66, 0.26, T ? 0.042 : 0.065, 0.85);
            const RV = CANYON_RIVER[T ? 'tall' : 'wide'];
            for (let i = 0; i < 34; i++) {
                const p = (((i * 0.381) + t * 0.011) % 1) * (RV.length - 1);
                const a = Math.floor(p);
                const f = p - a;
                const A = RV[a];
                const B = RV[a + 1];
                const s = (T ? 5 : 6) + a * (T ? 3 : 3.4);
                const X0 = A[0] + (B[0] - A[0]) * f + (((i * 29) % 19) / 19 - 0.5) * s * 3.4;
                const Y0 = A[1] + (B[1] - A[1]) * f;
                const q = Math.max(0, Math.sin(t * 2.1 + i * 2.7));
                const [X, Y, k] = brush.at(X0, Y0);
                g.globalAlpha = q * q * 0.95;
                g.fillStyle = '#fff';
                g.beginPath();
                g.ellipse(X, Y, s * k, Math.max(1, 1.5 * k), 0, 0, 7);
                g.fill();
                g.globalAlpha = 1;
            }
            if (T) brush.eagle(t, 430, 520, 250, 80, 96, 0.3);
            else brush.eagle(t, 770, 210, 470, 80, 112, 0.25);
            const p = ((t + 9) / 21) % 1.35;
            const W0 = T ? 864 : 1536;
            const R = T ? 33 : 36;
            if (p < 1) {
                const x = -R * 2 + p * (W0 + R * 4);
                const q = Math.abs(Math.sin(p * (T ? 24 : 36)));
                const base = T ? 1492 : 812;
                const [X, Y, k] = brush.at(x, base - R - q * 26);
                brush.glow(brush.shade, x, base - 1, R * 0.9, 7, 0.55 - 0.3 * q);
                g.save();
                g.translate(X, Y);
                g.rotate(p * (T ? 22 : 36));
                g.drawImage(brush.tumbleweed, -R * k, -R * k, R * 2 * k, R * 2 * k);
                g.restore();
            }
            for (const [name, x, y, o] of T ? [['fly2', 690, 1290, 0], ['fly1', 120, 1350, 2]] : [['fly2', 1345, 650, 0], ['fly1', 150, 690, 2]]) {
                const [X, Y, k] = brush.at(x, y);
                brush.put(name, X + Math.sin(t * 0.7 + o) * 52 * k, Y + Math.sin(t * 1.3 + o) * 30 * k, 38 * k, Math.sin(t * 0.5 + o) * 0.5, 0.28 + 0.72 * Math.abs(Math.sin(t * 6.5 + o)));
            }
        },
    },

    tea: {
        still: 24,
        parts: ['lamp'],
        draw(brush, t) {
            const { ctx: g, tall: T } = brush;
            const W0 = T ? 864 : 1536;
            for (let i = 0; i < 9; i++) {
                const d = 30 + ((i * 7) % 19);
                const p = (t / d + i * 0.137) % 1;
                const s = (T ? 46 : 52) + ((i * 31) % 5) * (T ? 11 : 13);
                const x = W0 * (0.12 + 0.8 * (((i * 41) % 89) / 89)) + Math.sin(t * 0.3 + i) * 20;
                const y = (T ? 1080 : 590) - p * (T ? 1200 : 720);
                const a = Math.min(1, p * 7);
                const q = 0.72 + 0.28 * p;
                brush.glow(brush.warm, x, y + s * 0.1, s * 1.25, s * 1.25, a * (0.55 + 0.1 * Math.sin(t * 4 + i)));
                g.globalAlpha = a;
                brush.setp('lamp', x, y, s * q, Math.sin(t * 0.7 + i) * 0.07);
                g.globalAlpha = 1;
            }
            for (let i = 0; i < 7; i++) {
                const p = (t / (80 + i * 9) + i * 0.31) % 1;
                const x = -340 + p * (W0 + 680);
                brush.glow(brush.mist, x, (T ? 1105 : 585) + ((i * 37) % (T ? 120 : 95)), T ? 230 : 330, T ? 26 : 32, Math.min(1, p * 6, (1 - p) * 6) * 0.42);
            }
            brush.bend(t, T ? [0, 0, 372, 740] : [0, 0, 336, 520], 9, 0.8, 0, 'up', 'r');
            for (const [x, y, r, o] of T ? [[715, 1061, 17, 0], [767, 1057, 17, 1], [824, 1053, 17, 2]] : [[1216, 643, 23, 0], [1284, 640, 23, 1], [1364, 634, 24, 2]]) {
                brush.bend(t, [Math.round(x - r * 1.5), Math.round(y - r * 1.3), Math.round(r * 3), Math.round(r * 3.4)], 5, 1.5, o, 'hang', 'lr');
                brush.glow(brush.warm, x, y, r * 2.7, r * 2.7, 0.42 + 0.13 * Math.sin(t * 2.3 + o) + 0.05 * Math.sin(t * 9 + o * 3));
            }
            for (let i = 0; i < 16; i++) {
                const x = W0 * (((i * 61) % 97) / 97) + Math.sin(t * 0.4 + i) * 34;
                const y = (T ? 1290 : 705) + ((i * 43) % (T ? 170 : 110)) + Math.sin(t * 0.7 + i * 2) * 16;
                const a = Math.max(0, Math.sin(t * 1.1 + i * 1.9));
                brush.glow(brush.warm, x, y, 11, 11, a);
                if (a > 0.3) {
                    const [X, Y, k] = brush.at(x, y);
                    g.globalAlpha = a;
                    g.fillStyle = '#fffbd0';
                    g.beginPath();
                    g.arc(X, Y, 2.1 * Math.max(0.8, k), 0, 7);
                    g.fill();
                    g.globalAlpha = 1;
                }
            }
        },
    },
};
