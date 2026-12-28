const question = (id, text, correct, wrong, extra = {}) => ({
    id,
    text,
    correct,
    options: [correct, ...wrong],
    ...extra,
});

const sums = (first, count) => Array.from({ length: count }, (_, index) => {
    const a = index + 2;
    const sum = a + 7;

    return question(first + index, `${a} + 7 = ?`, String(sum), [String(sum + 1), String(sum - 1), String(sum + 10)]);
});

const picture = (index) => question(
    200 + index,
    `Rasmda ${index} raqami bormi? (${index})`,
    `Ha, ${index}`,
    [`Yo'q, ${index + 1}`, `Yo'q, ${index + 2}`, `Yo'q, ${index + 3}`],
    { imageUrl: `/storage/stand/picture-${index}.svg` },
);

const german = (index, subject) => question(
    300 + index,
    `Welche der folgenden Aussagen beschreibt ${subject} am genauesten, wenn man die Rahmenbedingungen der Aufgabenstellung berücksichtigt?`,
    `Die Selbstverständlichkeitsvermutung Nummer ${index} trifft unter allen genannten Voraussetzungen vollständig zu.`,
    [
        `Die Wahrscheinlichkeitsberechnung Nummer ${index} gilt ausschließlich für Donaudampfschifffahrtsgesellschaften.`,
        `Keine der Rechtsschutzversicherungsbedingungen Nummer ${index} ist hier überhaupt anwendbar.`,
        `Nur die Geschwindigkeitsbegrenzungsverordnung Nummer ${index} liefert eine brauchbare Erklärung.`,
    ],
);

const set = (id, name, language, questions, extra = {}) => ({ id, name, language, questions, ...extra });

export const SETS = Object.freeze({
    short: set(1, 'Qisqa savollar', 'uz', sums(100, 14)),
    pictures: set(2, 'Rasmli savollar', 'uz', Array.from({ length: 8 }, (_, index) => picture(index + 1))),
    german: set(3, 'Lange deutsche Texte', 'de', [
        'die Zeichensetzung', 'die Rechtschreibung', 'den Satzbau', 'die Wortbildung',
        'die Zeitformen', 'die Fallendungen', 'die Aussprache', 'die Satzglieder',
    ].map((subject, index) => german(index + 1, subject))),
    two: set(4, 'Ikkita savol', 'uz', sums(400, 2)),
    small: set(5, 'Juda kichik toʻplam', 'uz', sums(500, 1)),
    failing: set(6, 'Ochilmaydigan toʻplam', 'uz', sums(600, 4), { fails: true }),
});

export const pictureSvg = (index) => {
    const hue = (index * 47) % 360;

    return `<svg xmlns="http://www.w3.org/2000/svg" width="1200" height="800" viewBox="0 0 1200 800"><rect width="1200" height="800" fill="hsl(${hue} 70% 80%)"/><circle cx="600" cy="400" r="300" fill="hsl(${hue} 70% 40%)"/><text x="600" y="500" font-size="300" text-anchor="middle" fill="#fff" font-family="sans-serif">${index}</text></svg>`;
};
