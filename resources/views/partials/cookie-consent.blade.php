    <div
        id="cookieConsentBanner"
        class="edugames-cookie-consent"
        hidden
        role="region"
        lang="{{ str_replace('_', '-', app()->getLocale()) }}"
        aria-label="{{ __('cookie.consent.region_label') }}"
    >
        <div class="edugames-cookie-consent__card">
            <div class="edugames-cookie-consent__main">
                <span class="edugames-cookie-consent__icon">
                    <x-menu.icon name="cookie" aria-hidden="true" />
                </span>
                <div class="edugames-cookie-consent__copy">
                    <strong>{{ __('cookie.consent.title') }}</strong>
                    <p>{!! __('cookie.consent.description', [
                        'policy' => '<a class="edugames-cookie-consent__link" href="'
                            . e(route('legal.cookies', ['locale' => app()->getLocale()]))
                            . '">' . e(__('cookie.consent.policy_link')) . '</a>',
                    ]) !!}</p>
                </div>
            </div>
            <div class="edugames-cookie-consent__actions">
                <button type="button" data-cookie-consent="accept">
                    <x-menu.icon name="check" aria-hidden="true" />
                    <span>{{ __('cookie.consent.accept') }}</span>
                </button>
            </div>
        </div>
    </div>

    <style nonce="{{ $cspNonce }}">
        .edugames-cookie-consent {
            position: fixed;
            inset-inline: 12px;
            bottom: calc(12px + var(--app-bottom-nav-height, 0px) + env(safe-area-inset-bottom, 0px));
            z-index: 100110;
            font-family: inherit;
            pointer-events: none;
        }

        .edugames-cookie-consent.is-yielding {
            visibility: hidden;
        }

        .edugames-cookie-consent[data-place="over"] {
            z-index: 100121;
        }

        .edugames-cookie-consent[data-place="away"] {
            display: none;
        }

        .edugames-cookie-consent__card {
            pointer-events: auto;
            box-sizing: border-box;
            display: flex;
            gap: 20px;
            align-items: center;
            justify-content: space-between;
            max-width: 1040px;
            margin-inline: auto;
            padding: 14px 18px;
            border: 1px solid rgba(208, 213, 221, 0.9);
            border-radius: 14px;
            background: #ffffff;
            box-shadow: 0 18px 40px rgba(16, 24, 40, 0.18);
            animation: edugames-cookie-consent-in 240ms ease-out both;
        }

        .edugames-cookie-consent__main {
            display: flex;
            gap: 14px;
            align-items: center;
            min-width: 0;
        }

        .edugames-cookie-consent__icon {
            display: grid;
            place-items: center;
            flex: 0 0 auto;
            width: 44px;
            height: 44px;
            border-radius: 999px;
            background: rgba(70, 95, 255, 0.1);
            color: #465fff;
        }

        .edugames-cookie-consent__icon svg {
            width: 24px;
            height: 24px;
        }

        .edugames-cookie-consent__copy {
            min-width: 0;
        }

        .edugames-cookie-consent__copy strong {
            display: block;
            color: #101828;
            font-size: 15px;
            font-weight: 600;
            line-height: 1.35;
        }

        .edugames-cookie-consent__copy p {
            margin: 3px 0 0;
            color: #475467;
            font-size: 13px;
            line-height: 1.5;
        }

        .edugames-cookie-consent__actions {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            align-items: center;
            justify-content: flex-end;
            flex: 0 0 auto;
        }

        .edugames-cookie-consent__link {
            color: #465fff;
            font-weight: 600;
            text-decoration: none;
        }

        .edugames-cookie-consent__link:hover {
            text-decoration: underline;
        }

        .edugames-cookie-consent__actions button {
            display: inline-flex;
            gap: 7px;
            align-items: center;
            justify-content: center;
            min-height: 40px;
            border-radius: 10px;
            padding: 9px 16px;
            border: 1px solid #d0d5dd;
            background: #ffffff;
            color: #344054;
            cursor: pointer;
            font: inherit;
            font-size: 13px;
            font-weight: 600;
            white-space: nowrap;
            transition: background-color 150ms ease, border-color 150ms ease;
        }

        .edugames-cookie-consent__actions button svg {
            flex: 0 0 auto;
            width: 17px;
            height: 17px;
        }

        .edugames-cookie-consent__actions button:hover {
            background: #f9fafb;
        }

        .edugames-cookie-consent__actions button[data-cookie-consent="accept"] {
            border-color: #465fff;
            background: #465fff;
            color: #ffffff;
        }

        .edugames-cookie-consent__actions button[data-cookie-consent="accept"]:hover {
            border-color: #3641f5;
            background: #3641f5;
        }

        .edugames-cookie-consent__actions button:focus-visible,
        .edugames-cookie-consent__link:focus-visible {
            outline: 2px solid #465fff;
            outline-offset: 2px;
        }

        .dark .edugames-cookie-consent__card {
            border-color: rgba(255, 255, 255, 0.08);
            background: #101828;
            box-shadow: 0 18px 40px rgba(0, 0, 0, 0.5);
        }

        .dark .edugames-cookie-consent__icon {
            background: rgba(117, 146, 255, 0.16);
            color: #a3b7ff;
        }

        .dark .edugames-cookie-consent__copy strong {
            color: #f9fafb;
        }

        .dark .edugames-cookie-consent__copy p {
            color: #98a2b3;
        }

        .dark .edugames-cookie-consent__link {
            color: #7592ff;
        }

        .dark .edugames-cookie-consent__actions button {
            border-color: rgba(255, 255, 255, 0.14);
            background: transparent;
            color: #f2f4f7;
        }

        .dark .edugames-cookie-consent__actions button:hover {
            background: rgba(255, 255, 255, 0.06);
        }

        .dark .edugames-cookie-consent__actions button[data-cookie-consent="accept"] {
            border-color: #465fff;
            background: #465fff;
            color: #ffffff;
        }

        .dark .edugames-cookie-consent__actions button[data-cookie-consent="accept"]:hover {
            border-color: #5b73ff;
            background: #5b73ff;
        }

        .dark .edugames-cookie-consent__link:focus-visible,
        .dark .edugames-cookie-consent__actions button:focus-visible {
            outline-color: #7592ff;
        }

        @keyframes edugames-cookie-consent-in {
            from {
                opacity: 0;
                transform: translateY(12px);
            }
            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        @media (max-width: 767.98px) {
            .edugames-cookie-consent__card {
                align-items: stretch;
                flex-direction: column;
                gap: 14px;
                padding: 16px;
            }

            .edugames-cookie-consent__main {
                align-items: flex-start;
            }

            .edugames-cookie-consent__icon {
                width: 38px;
                height: 38px;
            }

            .edugames-cookie-consent__icon svg {
                width: 21px;
                height: 21px;
            }

            .edugames-cookie-consent__actions {
                display: grid;
                grid-template-columns: 1fr;
                justify-content: stretch;
            }

            .edugames-cookie-consent__actions button {
                white-space: normal;
                padding: 9px 12px;
            }
        }

        @media (max-width: 424.98px) {
            .edugames-cookie-consent {
                inset-inline: 8px;
            }

            .edugames-cookie-consent__card {
                gap: 10px;
                padding: 12px;
            }

            .edugames-cookie-consent__icon {
                display: none;
            }
        }

        @media (orientation: landscape) and (min-width: 480px) and (max-height: 500px) and (min-aspect-ratio: 7/5) {
            .edugames-cookie-consent {
                bottom: calc(6px + var(--app-bottom-nav-height, 0px) + env(safe-area-inset-bottom, 0px));
            }

            .edugames-cookie-consent__card {
                align-items: center;
                flex-direction: row;
                gap: 10px;
                padding: 5px 10px;
            }

            .edugames-cookie-consent__main {
                align-items: center;
                flex: 1 1 auto;
            }

            .edugames-cookie-consent__icon,
            .edugames-cookie-consent__copy strong {
                display: none;
            }

            .edugames-cookie-consent__copy p {
                margin: 0;
                font-size: 12px;
                line-height: 1.3;
            }

            .edugames-cookie-consent__actions {
                display: flex;
            }

            .edugames-cookie-consent__actions button {
                padding: 4px 12px;
                white-space: nowrap;
            }
        }

        @media (prefers-reduced-motion: reduce) {
            .edugames-cookie-consent__card {
                animation: none;
            }

            .edugames-cookie-consent__actions button {
                transition: none;
            }
        }
    </style>

    <script nonce="{{ $cspNonce }}">
        (function() {
            var consentVersion = @json(\App\Support\LegalDocuments::version('cookies'), \App\Support\Json::SCRIPT);
            var storageKey = 'edugames:cookie-consent';
            var cookieName = 'edugames_cookie_consent';
            var banner = document.getElementById('cookieConsentBanner');
            var analyticsLoaded = false;
            var reserveProperty = '--app-cookie-consent-reserve';
            var reserveGap = 12;
            var lastReserve = null;
            var focusReturn = null;

            var syncReserve = function() {
                if (!banner) {
                    return;
                }

                var reserve = banner.hidden || banner.dataset.place === 'away' ? 0 : banner.offsetHeight + reserveGap;

                if (reserve === lastReserve) {
                    return;
                }

                lastReserve = reserve;
                document.documentElement.style.setProperty(reserveProperty, reserve + 'px');
            };

            // Consent survived a storage-key rename: the previous key is read as
            // a fallback and migrated, so a returning visitor is not asked again
            // and analytics is not silently withheld. Drop `legacyStorageKey`
            // once no browser can still hold it.
            var legacyStorageKey = 'edugames.cookieConsent';

            var readConsent = function() {
                try {
                    var raw = localStorage.getItem(storageKey);

                    if (raw === null) {
                        var legacy = localStorage.getItem(legacyStorageKey);

                        if (legacy !== null) {
                            localStorage.setItem(storageKey, legacy);
                            localStorage.removeItem(legacyStorageKey);
                            raw = legacy;
                        }
                    }

                    var parsed = JSON.parse(raw || 'null');

                    // A decision stored under the banner's former hardcoded constant is dated later
                    // than the published cookie version, so equality alone would re-ask every visitor
                    // once. Only a newer published version invalidates a decision.
                    if (parsed && typeof parsed.version === 'string' && parsed.version >= consentVersion
                        && (parsed.analytics === true || parsed.analytics === false)) {
                        return parsed;
                    }
                } catch (error) {}

                return null;
            };

            var writeConsent = function(analytics) {
                var value = { version: consentVersion, analytics: Boolean(analytics), decidedAt: new Date().toISOString() };

                try {
                    localStorage.setItem(storageKey, JSON.stringify(value));
                } catch (error) {}

                document.cookie = cookieName + '=' + (analytics ? 'analytics' : 'necessary') + '; Max-Age=31536000; Path=/; SameSite=Lax';

                return value;
            };

            var appendScript = function(src, onload) {
                var script = document.createElement('script');
                script.async = true;
                script.src = src;
                if (typeof onload === 'function') {
                    script.onload = onload;
                }
                document.head.appendChild(script);
            };

            var bindYandexHistoryTracking = function(metrikaId) {
                var analyticsState = window.__EDUGAMES_ANALYTICS__ = window.__EDUGAMES_ANALYTICS__ || {};

                if (analyticsState.yandexHistoryTrackingBound || typeof window.ym !== 'function') {
                    return;
                }

                analyticsState.yandexHistoryTrackingBound = true;
                analyticsState.lastTrackedUrl = window.location.href;

                var trackVirtualPage = function(url) {
                    var nextUrl = String(url || window.location.href || '').trim();

                    if (nextUrl === '' || analyticsState.lastTrackedUrl === nextUrl) {
                        return;
                    }

                    var previousUrl = analyticsState.lastTrackedUrl || document.referrer || nextUrl;
                    analyticsState.lastTrackedUrl = nextUrl;

                    window.ym(metrikaId, 'hit', nextUrl, {
                        title: document.title,
                        referer: previousUrl
                    });
                };

                var queueVirtualPageTrack = function(url) {
                    window.setTimeout(function() {
                        trackVirtualPage(url);
                    }, 0);
                };

                ['pushState', 'replaceState'].forEach(function(method) {
                    var original = window.history[method];

                    if (typeof original !== 'function') {
                        return;
                    }

                    window.history[method] = function() {
                        var result = original.apply(this, arguments);
                        queueVirtualPageTrack(window.location.href);

                        return result;
                    };
                });

                window.addEventListener('popstate', function() {
                    queueVirtualPageTrack(window.location.href);
                }, { passive: true });
            };

            // `checkout_paid` is deliberately absent: a queued goal carries no transaction_id,
            // so a mirrored purchase could not be de-duplicated against the server-side send.
            var googleGoalNames = {
                register_complete: 'sign_up',
                game_start: 'game_start',
                game_finish: 'game_finish'
            };

            window.edugamesGoal = function(goal, params) {
                var config = window.__EDUGAMES_ANALYTICS_CONFIG__ || {};

                if (config.enabled !== true || typeof goal !== 'string' || goal === '') {
                    return;
                }

                if (config.yandexMetrikaId && typeof window.ym === 'function') {
                    window.ym(config.yandexMetrikaId, 'reachGoal', goal, params || undefined);
                }

                if (!Object.prototype.hasOwnProperty.call(googleGoalNames, goal)
                    || !config.googleMeasurementId || typeof window.gtag !== 'function') {
                    return;
                }

                // Game code calls this through `?.()`, which does not catch a throw.
                try {
                    window.gtag('event', googleGoalNames[goal], params || {});
                } catch (error) {}
            };

            var loadAnalytics = function() {
                var config = window.__EDUGAMES_ANALYTICS_CONFIG__ || {};

                if (analyticsLoaded || config.enabled !== true) {
                    return;
                }

                analyticsLoaded = true;

                if (config.googleMeasurementId) {
                    window.dataLayer = window.dataLayer || [];
                    window.gtag = window.gtag || function() {
                        window.dataLayer.push(arguments);
                    };

                    // Queued before the loader, not in its onload: gtag.js replays dataLayer when
                    // it arrives, and an event pushed ahead of `config` is out of order.
                    window.gtag('consent', 'default', {
                        ad_storage: 'denied',
                        ad_user_data: 'denied',
                        ad_personalization: 'denied'
                    });
                    window.gtag('js', new Date());
                    window.gtag('config', config.googleMeasurementId, {
                        allow_google_signals: false,
                        allow_ad_personalization_signals: false
                    });

                    appendScript('https://www.googletagmanager.com/gtag/js?id=' + encodeURIComponent(config.googleMeasurementId));
                }

                if (config.yandexMetrikaId) {
                    (function(m, e, t, r, i, k, a) {
                        m[i] = m[i] || function() {
                            (m[i].a = m[i].a || []).push(arguments);
                        };
                        m[i].l = 1 * new Date();
                        for (var j = 0; j < document.scripts.length; j++) {
                            if (document.scripts[j].src === r) {
                                return;
                            }
                        }
                        k = e.createElement(t), a = e.getElementsByTagName(t)[0], k.async = 1, k.src = r, a.parentNode.insertBefore(k, a);
                    })(window, document, 'script', 'https://mc.yandex.ru/metrika/tag.js?id=' + encodeURIComponent(config.yandexMetrikaId), 'ym');

                    window.ym(config.yandexMetrikaId, 'init', {
                        ssr: true,
                        webvisor: Boolean(config.yandex && config.yandex.webvisor),
                        clickmap: Boolean(!config.yandex || config.yandex.clickmap),
                        ecommerce: 'dataLayer',
                        referrer: document.referrer,
                        url: location.href,
                        accurateTrackBounce: true,
                        trackLinks: true
                    });

                    bindYandexHistoryTracking(config.yandexMetrikaId);
                }

                // Outside the Metrika block: a queued goal reaches whichever properties are
                // configured, so it is not lost on an environment that carries only one.
                (Array.isArray(config.goals) ? config.goals : []).forEach(function(goal) {
                    window.edugamesGoal(goal);
                });
            };

            var applyConsent = function(consent) {
                if (banner) {
                    banner.hidden = true;
                    syncReserve();
                }

                if (consent && consent.analytics === true) {
                    loadAnalytics();
                }
            };

            var focusAfterNotice = function() {
                var target = focusReturn || document.getElementById('main-content') || document.querySelector('main, [role="main"]');

                if (!target) {
                    return;
                }

                if (!target.hasAttribute('tabindex')) {
                    target.setAttribute('tabindex', '-1');
                }

                target.focus({ preventScroll: true });
            };

            document.addEventListener('click', function(event) {
                var button = event.target instanceof Element
                    ? event.target.closest('[data-cookie-consent]')
                    : null;

                if (!button) {
                    return;
                }

                var focusWasInNotice = Boolean(banner && banner.contains(document.activeElement));

                applyConsent(writeConsent(true));

                if (focusWasInNotice) {
                    focusAfterNotice();
                }
            });

            var yieldBelowViewportHeight = 560;
            var coarsePointer = typeof window.matchMedia === 'function' ? window.matchMedia('(pointer: coarse)') : null;
            var nonTextInputTypes = ['button', 'checkbox', 'color', 'file', 'hidden', 'image', 'radio', 'range', 'reset', 'submit'];

            var isYieldingField = function(node) {
                if (!(node instanceof HTMLElement) || !node.closest('[data-consent-yield]')) {
                    return false;
                }

                if (node instanceof HTMLTextAreaElement) {
                    return !node.readOnly;
                }

                if (node instanceof HTMLInputElement) {
                    return !node.readOnly && nonTextInputTypes.indexOf(node.type) === -1;
                }

                return node.isContentEditable;
            };

            var syncYield = function() {
                if (!banner) {
                    return;
                }

                var viewport = window.visualViewport;

                banner.classList.toggle('is-yielding', Boolean(coarsePointer && coarsePointer.matches && viewport
                    && viewport.height < yieldBelowViewportHeight && isYieldingField(document.activeElement)));
            };

            document.addEventListener('focusin', syncYield);
            document.addEventListener('focusout', syncYield);

            if (window.visualViewport) {
                window.visualViewport.addEventListener('resize', syncYield);
            }

            window.edugamesCookieConsent = {
                place: function(where, returnTo) {
                    if (!banner) {
                        return;
                    }

                    if (where) {
                        banner.dataset.place = where;
                    } else {
                        delete banner.dataset.place;
                    }

                    focusReturn = returnTo || null;
                    syncReserve();
                },
                reset: function() {
                    try {
                        localStorage.removeItem(storageKey);
                    } catch (error) {}
                    document.cookie = cookieName + '=; Max-Age=0; Path=/; SameSite=Lax';
                    if (banner) {
                        if (banner.dataset.place === 'away') {
                            delete banner.dataset.place;
                        }

                        banner.hidden = false;
                        syncReserve();
                    }
                },
            };

            if (banner && typeof ResizeObserver === 'function') {
                new ResizeObserver(syncReserve).observe(banner);
            }

            loadAnalytics();
            var consent = readConsent();

            if (consent) {
                applyConsent(consent);
            } else if (banner) {
                banner.hidden = false;
                syncReserve();
            }
        })();
    </script>
