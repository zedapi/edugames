import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { describe, it } from 'node:test';

import { formatMoney, MINOR_SCALE } from '../../resources/js/lib/money.js';

/**
 * One amount, two writers: `Money::fromMinor()` renders it server-side and this module
 * renders it in the browser. They must agree byte for byte, so the cases below pin the
 * JS output and the PHP source that produces the same notation.
 */

const moneySource = readFileSync(resolve('app/Support/Money.php'), 'utf8');
// The panel is two files: the markup it fetches, and the behaviour the page pushes.
const checkoutView = readFileSync(resolve('resources/views/pages/billing/partials/checkout-panel.blade.php'), 'utf8')
    + readFileSync(resolve('resources/views/pages/billing/partials/checkout-panel-script.blade.php'), 'utf8');
const teamSection = readFileSync(resolve('resources/views/pages/pricing/partials/team-section.blade.php'), 'utf8');

describe('client money formatter', () => {
    it('renders minor units exactly as Money::fromMinor() does', () => {
        // Money::fromMinor(19999999) === '199 999.99'
        assert.equal(formatMoney(19999999), '199 999.99');
        // Money::fromMinor(2900000) === '29 000'
        assert.equal(formatMoney(2900000), '29 000');
        // Money::fromMinor(9601321) === '96 013.21'
        assert.equal(formatMoney(9601321), '96 013.21');
        assert.equal(formatMoney(0), '0');
        assert.equal(formatMoney(50), '0.50');
    });

    it('groups with U+0020 and separates decimals with a dot, not the uz-UZ locale form', () => {
        const formatted = formatMoney(19999999);

        assert.equal(formatted.includes('\u00a0'), false);
        assert.equal(formatted.includes(','), false);
        assert.equal(formatted.split(' ').length, 2);
    });

    it('keeps the PHP writer on the same notation and scale', () => {
        assert.equal(MINOR_SCALE, 100);
        assert.match(moneySource, /public const SCALE = 100;/);
        assert.match(moneySource, /\$minor % self::SCALE === 0 \? 0 : 2/);
        assert.match(moneySource, /number_format\(\$minor \/ self::SCALE, \$decimals, '\.', ' '\)/);
    });

    it('leaves the checkout and team panels with no formatter of their own', () => {
        assert.doesNotMatch(checkoutView, /Intl\.NumberFormat/);
        assert.doesNotMatch(teamSection, /Intl\.NumberFormat/);
        assert.match(checkoutView, /window\.edugamesMoney\.format\(/);
        assert.match(teamSection, /window\.edugamesMoney\.format\(/);
    });

    it('takes minor units on both call sites, so nothing upstream may pre-divide', () => {
        assert.doesNotMatch(checkoutView, /Money::major/);
        assert.match(checkoutView, /'price_minor' => \(int\) \$plan->price_minor,/);
        // The breakdown states the amount the selected rail charges; reading the plan's own
        // soum base here printed "29 000 USD" above a "4.99 USD" total.
        assert.match(checkoutView, /formatMoney\(planBaseAmount\)/);
        assert.doesNotMatch(checkoutView, /formatMoney\(currentPlan\?\.price_minor/);
    });

    it('prints the cents of every currency but soum, exactly as the PHP writer does', () => {
        // Money::fromMinor(500, 'USD') === '5.00'
        assert.equal(formatMoney(500, 'USD'), '5.00');
        assert.equal(formatMoney(499, 'USD'), '4.99');
        assert.equal(formatMoney(3999, 'USD'), '39.99');
        // Soum keeps its own rule.
        assert.equal(formatMoney(2900000, 'UZS'), '29 000');
        assert.equal(formatMoney(2900000), '29 000');
        assert.match(moneySource, /strtoupper\(trim\(\$currency\)\) === 'UZS'/);
    });

    it('rounds the monthly equivalent on minor units, so a 39.99 annual plan reads 3.33', () => {
        // The template's getter: Math.round(totalAmount / months).
        const monthlyMinor = Math.round(3999 / 12);

        assert.equal(monthlyMinor, 333);
        assert.equal(formatMoney(monthlyMinor, 'USD'), '3.33');
        assert.match(checkoutView, /Math\.round\(monthly\)/);
        // Soum keeps whole-unit rounding, which is what that line has always printed.
        assert.match(checkoutView, /Math\.round\(monthly \/ scale\) \* scale/);
        assert.equal(formatMoney(Math.round(19900000 / 12 / MINOR_SCALE) * MINOR_SCALE, 'UZS'), '16 583');
    });

    it('labels every amount with the currency of the selected rail', () => {
        assert.match(checkoutView, /'rail_prices' => \$railPricesByPlan\[\$plan->code\] \?\? \[\],/);
        assert.match(checkoutView, /x-text="currencyLabel"/);
        assert.doesNotMatch(checkoutView, /\{\{ __\('pricing\.currency_label'\) \}\}/);
    });
});
