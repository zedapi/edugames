import assert from 'node:assert/strict';
import { readdirSync, readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { describe, it } from 'node:test';

const profileView = readFileSync(resolve('resources/views/pages/profile.blade.php'), 'utf8');
const paymentsView = readFileSync(resolve('resources/views/pages/billing/history.blade.php'), 'utf8');
const materialsTabs = readFileSync(resolve('resources/views/partials/materials-tabs.blade.php'), 'utf8');
const materialsPublicView = readFileSync(resolve('resources/views/pages/materials/public.blade.php'), 'utf8');
const materialsSavedView = readFileSync(resolve('resources/views/pages/materials/saved.blade.php'), 'utf8');
const paginationView = readFileSync(resolve('resources/views/vendor/pagination/edugames.blade.php'), 'utf8');
const pricingCardView = readFileSync(resolve('resources/views/pages/pricing/partials/pricing-card.blade.php'), 'utf8');
const onlineQuizReportsView = readFileSync(resolve('resources/views/pages/games/online-quiz-reports.blade.php'), 'utf8');
const supportView = readFileSync(resolve('resources/views/pages/support/index.blade.php'), 'utf8');
const notificationsView = readFileSync(resolve('resources/views/pages/notifications/index.blade.php'), 'utf8');
const hubControls = readFileSync(resolve('resources/views/pages/games/partials/hub-controls.blade.php'), 'utf8');
const sharedTabs = readFileSync(resolve('resources/views/components/ui/tabs.blade.php'), 'utf8');
const appScript = readFileSync(resolve('resources/js/app.js'), 'utf8');
const appCss = readFileSync(resolve('resources/css/app.css'), 'utf8');
const gameHubController = readFileSync(resolve('app/Http/Controllers/GameHubController.php'), 'utf8');
const materialController = readFileSync(resolve('app/Http/Controllers/MaterialController.php'), 'utf8');

describe('profile dashboard tabs', () => {
    it('gives login history its own top-level tab panel', () => {
        assert.match(profileView, /id="profile-tab-history"[\s\S]*?aria-controls="profile-panel-history"/);
        assert.match(profileView, /id="profile-panel-sessions"[\s\S]*?x-show="activeSection === 'sessions'"/);
        assert.match(profileView, /id="profile-panel-history"[\s\S]*?x-show="activeSection === 'history'"/);
        assert.doesNotMatch(profileView, /:key="entry\.id"/);
    });

    it('keeps login history database identifiers out of the API resource', () => {
        const resource = readFileSync(resolve('app/Http/Resources/UserLoginHistoryResource.php'), 'utf8');

        assert.doesNotMatch(resource, /'id'\s*=>/);
    });

    it('uses TailAdmin-style numbered pagination for login history', () => {
        assert.match(profileView, /loginHistoryPageItems\(\)/);
        assert.match(profileView, /<template x-for="item in loginHistoryPageItems\(\)"/);
        assert.match(profileView, /name="arrow-left"/);
        assert.match(profileView, /name="arrow-right"/);
        assert.doesNotMatch(profileView, /class="mt-4 flex items-center justify-end gap-2"/);
    });

    it('starts profile section descriptions below the header icon and compacts mobile history tabs', () => {
        const sessionsHeader = profileView.slice(
            profileView.indexOf('id="profile-panel-sessions"'),
            profileView.indexOf('x-show="sessionPanel === \'devices\'"'),
        );
        const historyHeader = profileView.slice(
            profileView.indexOf('id="profile-panel-history"'),
            profileView.indexOf('@click="setLoginHistoryStatus(\'all\')"'),
        );

        assert.match(sessionsHeader, /dashboard-page-heading[\s\S]*?dashboard-page-copy[\s\S]*?dashboard-page-subtitle/);
        assert.match(sessionsHeader, /<\/div>\s*<\/div>\s*<p class="dashboard-page-subtitle/);
        assert.doesNotMatch(sessionsHeader, /<\/h2>\s*<p class="dashboard-page-subtitle/);
        assert.match(historyHeader, /dashboard-page-heading[\s\S]*?dashboard-page-copy[\s\S]*?dashboard-page-subtitle/);
        assert.match(historyHeader, /<\/div>\s*<\/div>\s*<p class="dashboard-page-subtitle/);
        assert.doesNotMatch(historyHeader, /<\/h2>\s*<p class="dashboard-page-subtitle/);
        assert.match(profileView, /profile-login-history-filters/);
        assert.match(profileView, /grid-cols-3/);
        assert.match(profileView, /sm:not-sr-only/);
    });

    it('keeps the mobile profile details modal inside the viewport with visible country flags', () => {
        assert.match(profileView, /max-h-\[min\(calc\(100dvh_-_var\(--app-header-offset,0px\)_-_var\(--app-bottom-nav-height,0px\)_-_1rem\),42rem\)\]/);
        assert.match(profileView, /profile-details-modal-body/);
        assert.match(profileView, /profile-details-modal-actions/);
        assert.match(profileView, /data-profile-country-flag/);
        assert.match(profileView, /data-profile-country-option-flag/);
    });
});

describe('materials dashboard tabs', () => {
    it('uses client-side lazy panels instead of href tab navigation', () => {
        assert.match(materialsPublicView, /x-data="materialsTabbedPage\(/);
        assert.match(materialsSavedView, /x-data="materialsTabbedPage\(/);
        assert.match(materialsPublicView, /data-materials-panel-host/);
        assert.match(materialsSavedView, /data-materials-panel-host/);
        assert.match(materialsTabs, /<x-ui\.tabs/);
        assert.match(materialsTabs, /'key' => 'public'/);
        assert.match(materialsTabs, /'key' => 'mine'/);
        assert.match(sharedTabs, /x-on:click="\{\{ preg_replace_callback\(/);
        assert.doesNotMatch(materialsTabs, /href="\{\{ Localization::path\('\/materials\/public'\) \}\}"/);
        assert.doesNotMatch(materialsTabs, /href="\{\{ Localization::path\('\/materials\/saved'\) \}\}"/);
    });

    it('starts material section descriptions below the header row', () => {
        const headerOf = (view) => view.slice(
            view.indexOf('dashboard-page-heading'),
            view.indexOf("@include('partials.materials-tabs'"),
        );

        for (const header of [headerOf(materialsPublicView), headerOf(materialsSavedView)]) {
            assert.match(header, /dashboard-page-copy[\s\S]*?dashboard-page-subtitle/);
            assert.match(header, /<\/div>\s*<\/div>\s*<p class="dashboard-page-subtitle/);
            assert.doesNotMatch(header, /<\/h1>\s*<p class="dashboard-page-subtitle/);
        }

        const savedCss = readFileSync(resolve('resources/css/materials.css'), 'utf8');

        assert.match(savedCss, /\.materials-saved-shell \.dashboard-page-subtitle/);
        assert.doesNotMatch(savedCss, /\.materials-saved-copy p\b/);
    });

    it('serves material tab fragments and initializes fetched Alpine content', () => {
        assert.match(materialController, /if \(\$request->boolean\('panel'\)\)/);
        assert.match(materialController, /pages\.materials\.partials\.public-panel/);
        assert.match(materialController, /pages\.materials\.partials\.saved-panel/);
        assert.match(appScript, /window\.materialsTabbedPage/);
        assert.match(appScript, /X-Materials-Panel/);
        assert.match(appScript, /Alpine\.initTree\(this\.\$refs\.panel\)/);
    });
});

describe('payments dashboard tabs', () => {
    it('keeps history and automatic payments in separate client-side panels', () => {
        assert.match(paymentsView, /x-data="paymentHistoryPage\(/);
        assert.match(paymentsView, /<x-ui\.tabs[\s\S]*?state="activePaymentTab"[\s\S]*?id-prefix="payments-"[\s\S]*?panel-prefix="payments-panel-"/);
        assert.match(paymentsView, /id="payments-panel-history"[\s\S]*?x-show="activePaymentTab === 'history'"/);
        assert.match(paymentsView, /id="payments-panel-auto"[\s\S]*?x-show="activePaymentTab === 'auto'"/);
        // O-394: the owner asked for this card to fill the screen like the video lessons page,
        // which is what the empty band below the two payment rows was.
        assert.match(paymentsView, /dashboard-surface dashboard-surface--viewport/);
    });

    it('uses a wider refund request dialog variant', () => {
        const confirmModal = readFileSync(resolve('resources/views/components/ui/confirm-modal.blade.php'), 'utf8');

        assert.match(confirmModal, /maxWidthClass/);
        assert.match(paymentsView, /max-width-class="max-w-\[34rem\] sm:max-w-\[36rem\]"/);
    });

    it('keeps long payment identifiers out of the visible history table', () => {
        assert.doesNotMatch(paymentsView, /external_transaction_id/);
        assert.doesNotMatch(paymentsView, /__\('billing\.external_id'\)/);
        assert.doesNotMatch(paymentsView, /line-clamp-2 max-w-\[16rem\]/);
    });
});

describe('shared tab rail', () => {
    // O-393: one component owns every page rail, so a page never writes the segmented
    // markup again. The list below is the remaining inventory, not an exemption.
    const bespokeRails = [
        // Builder mode switches inside a form, not page navigation.
        'resources/views/pages/games/partials/content-set-form.blade.php',
        'resources/views/pages/games/partials/grouping-form.blade.php',
        // Icon-only below sm and its own roving-focus handlers; next migration.
        'resources/views/pages/profile.blade.php',
    ];

    const bladeViews = () => {
        const walk = (dir) => readdirSync(dir, { withFileTypes: true }).flatMap((entry) => {
            const path = `${dir}/${entry.name}`;

            return entry.isDirectory() ? walk(path) : (path.endsWith('.blade.php') ? [path] : []);
        });

        return walk('resources/views');
    };

    it('leaves no page writing its own segmented rail', () => {
        const found = bladeViews()
            .filter((path) => /rounded-(?:xl|lg) bg-gray-100 p-1/.test(readFileSync(resolve(path), 'utf8')))
            .sort();

        assert.deepEqual(found, [...bespokeRails].sort());
    });

    it('carries both rail semantics and the keyboard contract', () => {
        assert.match(sharedTabs, /role="\{\{ \$isTablist \? 'tablist' : 'group' \}\}"/);
        assert.match(sharedTabs, /aria-selected=/);
        assert.match(sharedTabs, /aria-pressed=/);
        assert.match(sharedTabs, /data-tab-key="\{\{ \$key \}\}"/);
        assert.match(appCss, /\.ui-tab\.is-active \{/);
    });

    it('seats the rail between the title and the page action', () => {
        assert.match(appCss, /\.dashboard-header-bar \{/);
        assert.match(appCss, /\.dashboard-header-bar > \.ui-tabs \{\s*\n\s*grid-column: 2;/);
        assert.match(appCss, /\.dashboard-header-bar > \.dashboard-page-actions \{\s*\n\s*grid-column: 3;/);

        for (const view of [paymentsView, supportView, hubControls, notificationsView]) {
            assert.match(view, /class="dashboard-header-bar"/);
            assert.match(view, /<x-ui\.tabs/);
        }
    });
});

describe('dashboard payment logos', () => {
    it('optically enlarges the whitespace-heavy Lemon Squeezy wordmark', () => {
        assert.match(pricingCardView, /lemon-squeezy-wordmark\.webp[\s\S]*?scale-\[3\.6\]/);
        assert.match(pricingCardView, /class="home-payment-logo overflow-hidden"/);
    });

    it('plates the whole row in dark instead of a few marks of it', () => {
        // UI-02: three white plates among six dark tiles read as a rendering fault, and the
        // marquee's edge fade crossing one of them read as a worse one. The treatment is the
        // row's, in CSS, so no per-mark modifier and no per-mark dark asset survives here.
        assert.doesNotMatch(pricingCardView, /home-payment-logo--plate/);
        assert.doesNotMatch(pricingCardView, /darkSrc/);
        assert.match(appCss, /\.dark \.home-payment-logo \{[^}]*background: #ffffff;/);
        assert.doesNotMatch(appCss, /home-payment-logo--plate/);
    });

    it('lets the base width caps reach a phone', () => {
        // UI-03: `max-w-full` is emitted after the arbitrary values and wins at equal specificity,
        // so carrying both left every base `max-w-[Npx]` dead below `sm`.
        assert.match(pricingCardView, /max-w-\[86px\] sm:h-7/);
        assert.doesNotMatch(pricingCardView, /w-auto max-w-full object-contain/);
    });

    it('prints the payment strip as one static row', () => {
        // UI-07: the print rule named the testimonial marquee only, so this one printed clipped
        // by `overflow: hidden`, moved by a transform, and with its duplicate group still in place.
        assert.match(appCss, /\.home-payment-marquee,\s*\n\s*\.home-payment-track \{\s*\n\s*overflow: visible;/);
        assert.match(appCss, /\.home-payment-group\[aria-hidden='true'\] \{\s*\n\s*display: none !important;/);
    });

    it('discloses the dearer international rail only while that rail is reachable', () => {
        // Owner decision 2026-09-18 (O-116): the markup is not a tax and may not be named one, but
        // it is disclosed. The note sits inside the rail's own conditional, so a page with the rail
        // off carries no claim about it.
        assert.match(
            pricingCardView,
            /@if \(\$internationalRailAvailable\)[\s\S]*?payments_groups\.global\.note[\s\S]*?@endif/,
        );
    });
});

describe('dashboard pagination standard', () => {
    it('uses the TailAdmin icon pagination pattern for all Laravel links', () => {
        assert.match(paginationView, /justify-center/);
        assert.match(paginationView, /name="arrow-left"/);
        assert.match(paginationView, /name="arrow-right"/);
        assert.match(paginationView, /h-10 w-10/);
        assert.doesNotMatch(paginationView, /pagination\.summary/);
    });

    it('sends every page link to its url and keeps it styled', () => {
        // `[^>]*` cannot cross the `->` inside a Blade url call, so the tag is matched
        // from its href to the label it ends with.
        const numberedLink = paginationView.match(/<a href="\{\{ \$paginator->url\(\$page\) \}\}"[\s\S]*?aria-label="\{\{ __\('pagination\.page'[\s\S]*?\}\}">/);

        assert.ok(numberedLink, 'the numbered page link is missing');
        assert.match(numberedLink[0], /class="\{\{ \$pageControl \}\}/);

        for (const link of paginationView.match(/<a\b[^>]*>/g) ?? []) {
            assert.doesNotMatch(link, /href="\{\{ \$(pageControl|arrowControl)/);
        }
    });

    it('keeps the custom online quiz reports pagination on the same TailAdmin pattern', () => {
        const blockStart = onlineQuizReportsView.indexOf('$arrowControl');
        const blockEnd = onlineQuizReportsView.indexOf('@endif', onlineQuizReportsView.indexOf("rel=\"next\"", blockStart));
        const paginationBlock = onlineQuizReportsView.slice(blockStart, blockEnd);

        assert.match(paginationBlock, /justify-center/);
        assert.match(paginationBlock, /name="arrow-left"/);
        assert.match(paginationBlock, /name="arrow-right"/);
        assert.match(paginationBlock, /h-10 w-10/);
        assert.doesNotMatch(paginationBlock, /name="chevron-left"|name="chevron-right"|name="dots-horizontal"/);
    });

    it('pages every game hub by the one admin-configurable page size', () => {
        assert.doesNotMatch(gameHubController, /TUG_OF_WAR_HUB_PER_PAGE/);
        assert.match(gameHubController, /\$perPage = \$this->hubPerPage\(\)/);
    });
});

describe('landing scroll restore', () => {
    it('restores the homepage position only for reload or browser history traversal', () => {
        assert.match(appScript, /navigationEntry\(\)\?\.type/);
        assert.match(appScript, /restoreNavigationTypes\s*=\s*new Set\(\['reload', 'back_forward'\]\)/);
        assert.match(appScript, /if \(! restoreNavigationTypes\.has\(navigationType\)\)/);
    });
});
