const STAR_COUNT = 16;
const GRAVITY = 420;
const LIFE_SECONDS = 0.75;
const STAR_COLOR = '#ffc21a';

export function createStars() {
    let canvas = null;
    let context = null;
    let stars = [];
    let frame = 0;
    let last = 0;

    const wipe = () => context?.clearRect(0, 0, canvas.width, canvas.height);

    const draw = (star) => {
        context.save();
        context.globalAlpha = Math.min(1, (LIFE_SECONDS - star.age) * 3);
        context.translate(star.x, star.y);
        context.rotate(star.turn);
        context.fillStyle = STAR_COLOR;
        context.beginPath();

        for (let point = 0; point < 10; point += 1) {
            const radius = point % 2 ? star.size * 0.45 : star.size;
            const angle = (point * Math.PI) / 5 - Math.PI / 2;

            context.lineTo(Math.cos(angle) * radius, Math.sin(angle) * radius);
        }

        context.fill();
        context.restore();
    };

    const step = (now) => {
        const passed = Math.min(0.05, (now - last) / 1000 || 0.016);

        last = now;
        wipe();
        stars = stars.filter((star) => (star.age += passed) < LIFE_SECONDS);

        for (const star of stars) {
            star.speedY += GRAVITY * passed;
            star.x += star.speedX * passed;
            star.y += star.speedY * passed;
            star.turn += star.spin * passed;
            draw(star);
        }

        frame = stars.length ? window.requestAnimationFrame(step) : 0;
    };

    const prepare = () => {
        if (canvas === null) {
            canvas = document.createElement('canvas');
            canvas.className = 'tf-stars';
            canvas.setAttribute('aria-hidden', 'true');
            document.body.append(canvas);
            context = canvas.getContext?.('2d') ?? null;
        }

        if (context !== null && (canvas.width !== window.innerWidth || canvas.height !== window.innerHeight)) {
            canvas.width = window.innerWidth;
            canvas.height = window.innerHeight;
        }

        return context !== null;
    };

    return {
        burst(source) {
            if (!prepare()) return;

            const rect = source.getBoundingClientRect();
            const x = rect.left + rect.width / 2;
            const y = rect.top + rect.height / 2;

            for (let index = 0; index < STAR_COUNT; index += 1) {
                const angle = (index / STAR_COUNT) * Math.PI * 2 + Math.random() * 0.3;
                const speed = 190 + Math.random() * 170;

                stars.push({
                    x: x + Math.cos(angle) * rect.width * 0.45,
                    y: y + Math.sin(angle) * rect.width * 0.45,
                    speedX: Math.cos(angle) * speed,
                    speedY: Math.sin(angle) * speed - 60,
                    turn: Math.random() * 6,
                    spin: Math.random() * 6 - 3,
                    size: 6 + Math.random() * 6,
                    age: 0,
                });
            }

            if (!frame) {
                last = window.performance.now();
                frame = window.requestAnimationFrame(step);
            }
        },

        clear() {
            stars = [];

            if (frame) window.cancelAnimationFrame(frame);

            frame = 0;
            wipe();
        },
    };
}
