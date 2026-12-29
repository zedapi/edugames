const PLATE_SIZES = { wide: [1536, 864], tall: [864, 1536] };
const TUMBLEWEED_TONES = ['#8a5a2b', '#a8743a', '#6d4520', '#c08c4c'];

export function createBrush(stage) {
    const g = stage.ctx;
    const cuts = new Map();

    const makeBeam = () => {
        const c = stage.canvas(64, 128);
        const q = c.getContext('2d');
        const across = q.createLinearGradient(0, 0, 64, 0);
        across.addColorStop(0, 'rgba(255,255,255,0)');
        across.addColorStop(0.5, 'rgba(255,255,255,1)');
        across.addColorStop(1, 'rgba(255,255,255,0)');
        q.fillStyle = across;
        q.fillRect(0, 0, 64, 128);
        q.globalCompositeOperation = 'destination-in';
        const down = q.createLinearGradient(0, 0, 0, 128);
        down.addColorStop(0, 'rgba(0,0,0,.9)');
        down.addColorStop(0.55, 'rgba(0,0,0,.45)');
        down.addColorStop(1, 'rgba(0,0,0,0)');
        q.fillStyle = down;
        q.fillRect(0, 0, 64, 128);
        return c;
    };

    const makeBlob = (r, q, b) => {
        const c = stage.canvas(128, 128);
        const z = c.getContext('2d');
        const G = z.createRadialGradient(64, 64, 0, 64, 64, 64);
        G.addColorStop(0, `rgba(${r},${q},${b},1)`);
        G.addColorStop(0.35, `rgba(${r},${q},${b},.5)`);
        G.addColorStop(1, `rgba(${r},${q},${b},0)`);
        z.fillStyle = G;
        z.fillRect(0, 0, 128, 128);
        return c;
    };

    const makeTumbleweed = () => {
        const c = stage.canvas(140, 140);
        const z = c.getContext('2d');
        z.translate(70, 70);
        z.lineCap = 'round';
        for (let i = 0; i < 46; i++) {
            const a = i * 2.4;
            const r = 22 + ((i * 37) % 40);
            z.strokeStyle = TUMBLEWEED_TONES[i % 4];
            z.lineWidth = 2.2 + (i % 3) * 0.6;
            z.beginPath();
            z.ellipse(Math.cos(a) * 9, Math.sin(a) * 9, r, r * (0.45 + ((i * 13) % 50) / 100), a, 0, 4.6);
            z.stroke();
        }
        return c;
    };

    const beam = makeBeam();
    const warm = makeBlob(255, 196, 92);
    const mist = makeBlob(255, 255, 255);
    const shade = makeBlob(30, 60, 40);
    const tumbleweed = makeTumbleweed();

    const ok = (i) => Boolean(i && i.complete && i.naturalWidth);

    const map = () => {
        const [a, b] = stage.tall ? PLATE_SIZES.tall : PLATE_SIZES.wide;
        const k = Math.max(stage.width / a, stage.height / b);
        return [(stage.width - a * k) / 2, (stage.height - b * k) / 2, k];
    };

    const at = (x, y) => {
        const [a, b, k] = map();
        return [a + x * k, b + y * k, k];
    };

    const putImage = (i, x, y, H, rot = 0, sx = 1, sy = 1) => {
        if (!ok(i)) return;
        const L = (H * i.naturalWidth) / i.naturalHeight;
        g.save();
        g.translate(x, y);
        g.rotate(rot);
        g.scale(sx, sy);
        g.drawImage(i, -L / 2, -H / 2, L, H);
        g.restore();
    };

    const put = (name, x, y, H, rot, sx, sy) => putImage(stage.part(name), x, y, H, rot, sx, sy);

    const setp = (name, x, y, H, rot = 0, sx = 1, sy = 1) => {
        const [X, Y, k] = at(x, y);
        put(name, X, Y, H * k, rot, sx, sy);
    };

    const cross = (t, d, o, L) => -L + ((t / d + o) % 1) * (stage.width + 2 * L);

    const fly = (name, t, cx, cy, o, s) => {
        const x = stage.width * (cx + 0.045 * Math.sin(t * 0.31 + o) + 0.02 * Math.sin(t * 0.83 + o * 3));
        const y = stage.height * (cy + 0.07 * Math.sin(t * 0.43 + o * 2) + 0.02 * Math.sin(t * 1.7 + o));
        put(name, x, y, Math.max(26, stage.height * s), Math.sin(t * 0.5 + o) * 0.45, 0.28 + 0.72 * Math.abs(Math.sin(t * 6.5 + o)));
    };

    const beams = (t, a) => {
        const w = stage.width;
        for (let i = 0; i < 5; i++) {
            const x = w * (0.1 + i * 0.21) + Math.sin(t * 0.16 + i * 1.9) * w * 0.035;
            const b = w * (0.13 + 0.05 * (i % 3));
            g.save();
            g.globalAlpha = a * (1 + 0.8 * Math.sin(t * 0.42 + i * 2.3));
            g.transform(1, 0, -0.24, 1, x, 0);
            g.drawImage(beam, -b / 2, 0, b, stage.height * 0.88);
            g.restore();
        }
    };

    const cloud = (name, t, d, o, y, s, a = 1) => {
        const H = stage.height * s;
        const L = H * 2.6;
        g.globalAlpha = a;
        put(name, cross(t, d, o, L), stage.height * y, H);
        g.globalAlpha = 1;
    };

    const star = (x, y, r, a) => {
        g.globalAlpha = a;
        g.fillStyle = '#fff';
        g.beginPath();
        for (let i = 0; i < 8; i++) {
            const q = i % 2 ? r * 0.24 : r;
            const A = (i * Math.PI) / 4;
            g.lineTo(x + Math.cos(A) * q, y + Math.sin(A) * q);
        }
        g.fill();
        g.globalAlpha = 1;
    };

    const glow = (c, x, y, rx, ry, a) => {
        const [X, Y, k] = at(x, y);
        g.globalAlpha = Math.max(0, Math.min(1, a));
        g.drawImage(c, X - rx * k, Y - ry * k, rx * 2 * k, ry * 2 * k);
        g.globalAlpha = 1;
    };

    const sway = (x, y, W0, H0, amp, sp, o, t, feather) => {
        const i = stage.plate;
        if (!ok(i)) return;
        const id = `sway|${x}|${y}`;
        let c0 = cuts.get(id);
        if (!c0) {
            c0 = stage.canvas(W0, H0);
            cuts.set(id, c0);
            const q = c0.getContext('2d');
            q.drawImage(i, x, y, W0, H0, 0, 0, W0, H0);
            q.globalCompositeOperation = 'destination-in';
            const L = q.createLinearGradient(0, 0, W0, 0);
            if (feather === 'r') {
                L.addColorStop(0, '#000');
                L.addColorStop(0.86, '#000');
                L.addColorStop(1, 'transparent');
            } else {
                L.addColorStop(0, 'transparent');
                L.addColorStop(0.14, '#000');
                L.addColorStop(1, '#000');
            }
            q.fillStyle = L;
            q.fillRect(0, 0, W0, H0);
        }
        const [ox, oy, K] = map();
        if (ox + (x + W0) * K < 0 || ox + x * K > stage.width) return;
        for (let j = 0; j < H0; j += 4) {
            const q = 1 - j / H0;
            const d = (Math.sin(t * sp + o + q * 1.6) * 0.7 + Math.sin(t * sp * 0.6 + o * 2) * 0.3) * amp * q * q;
            g.drawImage(c0, 0, j, W0, 4, ox + (x + d) * K, oy + (y + j) * K, W0 * K, 4 * K + 0.6);
        }
    };

    const bend = (t, [x, y, W0, H0], amp, sp, o, mode, feather) => {
        const i = stage.plate;
        if (!ok(i)) return;
        const id = `bend|${x}|${y}`;
        let c0 = cuts.get(id);
        if (!c0) {
            c0 = stage.canvas(W0, H0);
            cuts.set(id, c0);
            const q = c0.getContext('2d');
            q.drawImage(i, x, y, W0, H0, 0, 0, W0, H0);
            q.globalCompositeOperation = 'destination-in';
            for (const e of feather) {
                const L = e === 'l' ? q.createLinearGradient(0, 0, W0, 0)
                    : e === 'r' ? q.createLinearGradient(W0, 0, 0, 0)
                    : e === 't' ? q.createLinearGradient(0, 0, 0, H0)
                    : q.createLinearGradient(0, H0, 0, 0);
                L.addColorStop(0, 'transparent');
                L.addColorStop(e === 't' || e === 'b' ? 0.3 : 0.15, '#000');
                L.addColorStop(1, '#000');
                q.fillStyle = L;
                q.fillRect(0, 0, W0, H0);
            }
        }
        const [ox, oy, K] = map();
        if (ox + (x + W0) * K < 0 || ox + x * K > stage.width) return;
        for (let j = 0; j < H0; j += 4) {
            const v = j / H0;
            const q = mode === 'up' ? (1 - v) ** 2 : mode === 'hang' ? v ** 1.4 : Math.sin(v * Math.PI);
            const d = (Math.sin(t * sp + o + v * 1.5) * 0.7 + Math.sin(t * sp * 0.6 + o * 2) * 0.3) * amp * q;
            g.drawImage(c0, 0, j, W0, 4, ox + (x + d) * K, oy + (y + j) * K, W0 * K, 4 * K + 0.6);
        }
    };

    const ripple = (t, y0, y1, amp) => {
        const i = stage.plate;
        if (!ok(i)) return;
        const [ox, oy, K] = map();
        const W0 = i.naturalWidth;
        for (let y = y0; y < y1; y += 4) {
            const a = Math.min(1, (y - y0) / 40);
            const d = (Math.sin(t * 1.3 + y * 0.16) + 0.6 * Math.sin(t * 0.8 + y * 0.07)) * amp * a;
            g.drawImage(i, 0, y, W0, 4, ox + d * K - 6, oy + y * K, W0 * K + 12, 4 * K + 0.6);
        }
    };

    const surface = (t, rows) => {
        const i = stage.plate;
        if (!ok(i)) return;
        const [ox, oy, k] = map();
        const W0 = (stage.tall ? PLATE_SIZES.tall : PLATE_SIZES.wide)[0];
        for (let y = 0; y < rows; y += 4) {
            const a = 1 - y / rows;
            const d = Math.sin(t * 0.9 + y * 0.11) * 7 * a + Math.sin(t * 0.55 + y * 0.05) * 5 * a;
            g.drawImage(i, 0, y, W0, 4, ox + d * k - 6, oy + y * k, W0 * k + 12, 4 * k + 0.6);
        }
    };

    const swim = (name, t, u, [k, y, s, d, o, dir]) => {
        const i = stage.part(name);
        if (!ok(i)) return;
        const w = stage.width;
        const H = u * s;
        const L = (H * i.naturalWidth) / i.naturalHeight;
        const p = (t / d + o) % 1;
        const x = dir > 0 ? -L + p * (w + 2 * L) : w + L - p * (w + 2 * L);
        const yy = stage.height * y + Math.sin(t * 0.7 + k * 2) * H * 0.18;
        g.save();
        g.translate(x, yy);
        g.scale(dir, 1);
        const N = 22;
        const sw = i.naturalWidth / N;
        const dw = L / N;
        for (let j = 0; j < N; j++) {
            const q = 1 - j / N;
            g.drawImage(i, j * sw, 0, sw, i.naturalHeight, j * dw - L / 2, -H / 2 + Math.sin(t * 5.2 + k - j * 0.28) * H * 0.05 * q * q, dw + 0.6, H);
        }
        g.restore();
    };

    const strand = (name, t, X, base, H, o) => {
        const i = stage.part(name);
        if (!ok(i)) return;
        const L = (H * i.naturalWidth) / i.naturalHeight;
        const N = Math.ceil(H / 5);
        const sh = i.naturalHeight / N;
        const dh = H / N;
        for (let j = 0; j < N; j++) {
            const q = 1 - j / N;
            const d = (Math.sin(t * 0.85 + o + q * 2.4) * 0.075 + Math.sin(t * 0.5 + o * 2 + q) * 0.03) * H * q * q;
            g.drawImage(i, 0, j * sh, i.naturalWidth, sh, X - L / 2 + d, base - H + j * dh, L, dh + 0.7);
        }
    };

    const flap = (a, b, t, sp, o, duty) => {
        const p = (t * sp + o) % 6;
        return p < duty ? (Math.floor(p * 2) % 2 ? a : b) : b;
    };

    const swallows = (t, y0, H) => {
        const w = stage.width;
        const h = stage.height;
        for (const [o, d, q] of [[0, 11, 0], [0.045, 11.6, 1.7], [0.55, 13, 3.1]]) {
            const L = w * 0.1;
            const x = cross(t, d, o, L);
            const y = h * (y0 + 0.07 * Math.sin((x / w) * 7 + q) + 0.03 * Math.sin(t * 1.1 + q));
            const r = Math.cos((x / w) * 7 + q) * 0.28;
            put(flap('sw1', 'sw2', t, 2.6, q, 4), x, y, H, r);
        }
    };

    const eagle = (t, cx, cy, rx, ry, H, sp) => {
        const A = t * sp;
        const x = cx + Math.cos(A) * rx;
        const y = cy + Math.sin(A) * ry;
        const dir = -Math.sin(A);
        const [X, Y, k] = at(x, y);
        const s = 0.82 + 0.18 * Math.sin(A);
        const e = Math.max(0.35, Math.abs(dir)) * (dir < 0 ? -1 : 1);
        put((t * 1.1) % 7 < 1.6 && Math.floor(t * 4.4) % 2 ? 'ea2' : 'ea1', X, Y, H * k * s, Math.sin(A) * 0.12, e, 1);
    };

    const fan = (x, y, H, o) => {
        const i = stage.part('pfan');
        if (!ok(i) || o < 0.02) return;
        const [X, Y, k] = at(x, y);
        const W0 = i.naturalWidth;
        const H0 = i.naturalHeight;
        const s = (H * k) / H0;
        const N = 26;
        const R = W0;
        g.save();
        g.translate(X, Y);
        g.scale(s * (0.55 + 0.45 * Math.min(1, o)), s * (0.55 + 0.45 * Math.min(1, o)));
        if (Math.abs(o - 1) < 0.004) {
            g.drawImage(i, -W0 / 2, -H0);
        } else {
            for (let j = 0; j < N; j++) {
                const n = j % 2 ? N / 2 + (j + 1) / 2 - 1 : N / 2 - 1 - j / 2;
                const a = ((n + 0.5) / N) * Math.PI - Math.PI / 2;
                const e = Math.PI / N / 2 + 0.02;
                g.save();
                g.rotate(a * (o - 1));
                g.beginPath();
                g.moveTo(0, 6);
                g.lineTo(Math.sin(a - e) * R, -Math.cos(a - e) * R + (n === 0 ? 14 : 0));
                g.lineTo(Math.sin(a + e) * R, -Math.cos(a + e) * R + (n === N - 1 ? 14 : 0));
                g.closePath();
                g.clip();
                g.drawImage(i, -W0 / 2, -H0);
                g.restore();
            }
        }
        g.restore();
    };

    const ease = (p) => {
        p = Math.max(0, Math.min(1, p));
        return 1 + 2.1 * (p - 1) ** 3 + 1.1 * (p - 1) ** 2;
    };

    return {
        ctx: g,
        get width() { return stage.width; },
        get height() { return stage.height; },
        get tall() { return stage.tall; },
        warm,
        mist,
        shade,
        tumbleweed,
        part: (name) => stage.part(name),
        ok,
        map,
        at,
        put,
        putImage,
        setp,
        cross,
        fly,
        beams,
        cloud,
        star,
        glow,
        sway,
        bend,
        ripple,
        surface,
        swim,
        strand,
        flap,
        swallows,
        eagle,
        fan,
        ease,
        clearCuts: () => cuts.clear(),
    };
}
