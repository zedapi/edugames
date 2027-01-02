const CANONICAL = { times: '·', divide: ':', times_first: false, units: {} };
const PRODUCT = /([·:] )?(\d+) · (\d+)/g;
const MEASURE = /(\d) (\p{L}+²?)/gu;

export function shown(text, { signs = CANONICAL } = {}) {
    const { times, divide, times_first: timesFirst, units } = signs;
    const ordered = timesFirst ? text.replace(PRODUCT, (found, sign, size, count) => (sign ? found : `${count} · ${size}`)) : text;

    return units[ordered] ?? ordered
        .replace(MEASURE, (found, digit, unit) => `${digit} ${units[unit] ?? unit}`)
        .replaceAll(' · ', ` ${times} `)
        .replaceAll(' : ', ` ${divide} `);
}
