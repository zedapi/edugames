const CONDITION = /^[{[]([-?\d|*,.*]*)[}\]]([\s\S]*)/;

const conditionHolds = (condition, number) => {
    const comma = condition.indexOf(',');

    if (comma >= 0) {
        const from = condition.slice(0, comma);
        const to = condition.slice(comma + 1);

        if (to === '*' && number >= Number(from)) {
            return true;
        }

        if (from === '*' && number <= Number(to)) {
            return true;
        }

        if (number >= Number(from) && number <= Number(to)) {
            return true;
        }
    }

    return condition !== '' && Number(condition) === number;
};

const pluralIndex = (locale, number) => {
    const language = String(locale || '').toLowerCase().split(/[-_]/)[0];
    const whole = Math.trunc(number);

    if (language === 'ru') {
        if (whole % 10 === 1 && whole % 100 !== 11) {
            return 0;
        }

        return whole % 10 >= 2 && whole % 10 <= 4 && (whole % 100 < 10 || whole % 100 >= 20) ? 1 : 2;
    }

    if (language === 'en' || language === 'de' || language === 'es') {
        return number === 1 ? 0 : 1;
    }

    return 0;
};

export const choosePlural = (line, count, locale) => {
    const number = Number(count) || 0;
    const segments = String(line ?? '').split('|');

    for (const segment of segments) {
        const match = segment.match(CONDITION);

        if (match && conditionHolds(match[1], number)) {
            return match[2].trim();
        }
    }

    const stripped = segments.map((segment) => segment.replace(/^[{[][-?\d|*,.*]*[}\]]/, ''));

    return stripped[pluralIndex(locale, number)] ?? stripped[0];
};
