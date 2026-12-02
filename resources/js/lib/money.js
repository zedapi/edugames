// The one client-side notation for money. It takes minor units (tiyin) and divides
// itself, so a caller that pre-divides converts the same amount twice.
export const MINOR_SCALE = 100;

// Soum keeps its own rule — a whole amount prints without decimals — while every other
// currency always prints its cents, exactly as `App\Support\Money` does server-side.
export function formatMoney(minor, currency = 'UZS') {
    const rounded = Math.round(Number(minor) || 0);
    const code = String(currency || 'UZS').trim().toUpperCase();
    const decimals = code === 'UZS' ? (rounded % MINOR_SCALE === 0 ? 0 : 2) : 2;

    return new Intl.NumberFormat('en-US', {
        useGrouping: true,
        minimumFractionDigits: decimals,
        maximumFractionDigits: decimals,
    })
        .format(rounded / MINOR_SCALE)
        .replace(/,/g, ' ');
}
