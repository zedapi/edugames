import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';

export default defineConfig({
    build: {
        modulePreload: false,
        rollupOptions: {
            output: {
                codeSplitting: {
                    groups: [
                        {
                            name: 'vendor-runtime',
                            test: /vite[\\/](preload-helper|modulepreload-polyfill)/,
                            priority: 100,
                        },
                        {
                            name(id) {
                                const normalizedId = id.replace(/\\/g, '/');

                                if (
                                    normalizedId.includes('/vendor/filament/') ||
                                    normalizedId.includes('/vendor/livewire/')
                                ) {
                                    return 'vendor-admin';
                                }

                                if (!normalizedId.includes('node_modules')) {
                                    return undefined;
                                }

                                const matchesAny = (packages) => packages.some((pkg) => normalizedId.includes(pkg));

                                if (matchesAny([
                                    '/node_modules/quill/',
                                    '/node_modules/parchment/',
                                    '/node_modules/quill-delta/',
                                    '/node_modules/eventemitter3/',
                                    '/node_modules/lodash-es/',
                                ])) {
                                    return 'vendor-editor';
                                }

                                if (matchesAny([
                                    '/node_modules/@fortawesome/',
                                ])) {
                                    return 'vendor-icons';
                                }

                                if (matchesAny([
                                    '/node_modules/alpinejs/',
                                    '/node_modules/@alpinejs/',
                                ])) {
                                    return 'vendor-alpine';
                                }

                                if (
                                    matchesAny([
                                        '/node_modules/socket.io-client/',
                                        '/node_modules/socket.io-parser/',
                                        '/node_modules/engine.io-client/',
                                        '/node_modules/engine.io-parser/',
                                        '/node_modules/laravel-echo/',
                                        '/node_modules/pusher-js/',
                                        '/node_modules/@socket.io/component-emitter/',
                                        '/node_modules/debug/',
                                        '/node_modules/tweetnacl/',
                                    ])
                                ) {
                                    return 'vendor-realtime';
                                }

                                if (matchesAny([
                                    '/node_modules/qrcode/',
                                    '/node_modules/jsqr/',
                                    '/node_modules/dijkstrajs/',
                                    '/node_modules/pngjs/',
                                ])) {
                                    return 'vendor-qr';
                                }

                                if (matchesAny([
                                    '/node_modules/gsap/',
                                ])) {
                                    return 'vendor-motion';
                                }

                                if (
                                    matchesAny([
                                        '/node_modules/chart.js/',
                                        '/node_modules/chartjs-adapter-luxon/',
                                        '/node_modules/luxon/',
                                    ])
                                ) {
                                    return 'vendor-charts';
                                }

                                if (matchesAny([
                                    '/node_modules/trix/',
                                ])) {
                                    return 'vendor-trix';
                                }

                                if (
                                    matchesAny([
                                        '/node_modules/sortablejs/',
                                        '/node_modules/@popperjs/',
                                        '/node_modules/@floating-ui/',
                                    ])
                                ) {
                                    return 'vendor-ui';
                                }

                                if (matchesAny([
                                    '/node_modules/core-js/',
                                    '/node_modules/@babel/runtime/',
                                    '/node_modules/regenerator-runtime/',
                                ])) {
                                    return 'vendor-export-runtime';
                                }

                                if (matchesAny([
                                    '/node_modules/jspdf/',
                                    '/node_modules/fflate/',
                                    '/node_modules/fast-png/',
                                ])) {
                                    return 'vendor-pdf';
                                }

                                if (matchesAny([
                                    '/node_modules/html2canvas/',
                                    '/node_modules/canvg/',
                                    '/node_modules/css-line-break/',
                                    '/node_modules/text-segmentation/',
                                    '/node_modules/utrie/',
                                    '/node_modules/raf/',
                                    '/node_modules/rgbcolor/',
                                    '/node_modules/stackblur-canvas/',
                                    '/node_modules/svg-pathdata/',
                                ])) {
                                    return 'vendor-canvas';
                                }

                                if (matchesAny([
                                    '/node_modules/dompurify/',
                                ])) {
                                    return 'vendor-sanitize';
                                }

                                if (matchesAny([
                                    '/node_modules/axios/',
                                ])) {
                                    return 'vendor-http';
                                }

                                return 'vendor';
                            },
                        },
                    ],
                },
            },
        },
    },
    plugins: [
        laravel({
            input: [
                'resources/css/app.css',
                'resources/css/baraban.css',
                'resources/css/materials.css',
                'resources/css/library.css',
                'resources/css/maths.css',
                'resources/css/lessons.css',
                'resources/css/lessons-page.css',
                'resources/css/library-reader.css',
                'resources/css/components/home-hero.css',
                'resources/css/filament/admin/theme.css',
                'resources/js/app.js',
                'resources/js/home-hero.js',
                'resources/js/home-cards.js',
                'resources/js/home-cards-play.js',
                'resources/js/baraban.js',
                'resources/js/materials/runtime.js',
                'resources/js/components/game-player-lobby.js',
                'resources/js/lessons/present.js',
                'resources/js/library-reader.js',
                'resources/js/library-save.js',
                'resources/js/pages/blog-post-form.js',
                'resources/js/pages/video-form.js',
                'resources/js/pages/profile-page.js',
                'resources/js/pages/live-broadcast.js',
                'resources/js/pages/referral-invite.js',
                'resources/js/pages/team-checkout.js',
                'resources/js/jeopardy.js',
                'resources/js/jeopardy-builder.js',
                'resources/js/jeopardy-preview.js',
                'resources/js/tickets.js',
                'resources/js/match-pairs-builder.js',
                'resources/js/match-pairs.js',
                'resources/js/grouping-builder.js',
                'resources/js/grouping-game.js',
                'resources/js/speed-reading.js',
                'resources/js/speed-reading-form.js',
                'resources/js/tug-of-war.js',
                'resources/js/true-false.js',
                'resources/js/odd-one-out.js',
                'resources/js/game-projection-note.js',
                'resources/js/games-formula.js',
                'resources/game-online/entry.js',
                'resources/game-online/entry-lobby.js',
                'resources/game-online/entry-room.js',
                'resources/game-online/css/setup.css',
                'resources/online-quiz/entry.js',
                'resources/free-games/colors/entry.js',
                'resources/free-games/flags/entry.js',
                'resources/free-games/memory/entry.js',
                'resources/free-games/mental-arithmetic/entry.js',
                'resources/chess/hub.js',
                'resources/chess/bot.js',
                'resources/chess/game.js',
                'resources/chess/learn.js',
                'resources/chess/lesson.js',
                'resources/chess/arenas.js',
                'resources/chess/arena.js',
                'resources/chess/ratings.js',
                'resources/chess/history.js',
            ],
            refresh: true,
        }),
        tailwindcss(),
    ],
});
