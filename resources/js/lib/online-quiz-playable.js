const OPTION_FIELDS = ['option_a', 'option_b', 'option_c', 'option_d'];
const MIN_PLAYABLE_OPTIONS = 2;

export const isPlayableQuizQuestion = (question) => {
    const source = question && typeof question === 'object' ? question : {};
    const correct = Number.parseInt(String(source.correct_option ?? ''), 10);

    if (!Number.isFinite(correct)) {
        return false;
    }

    const filled = OPTION_FIELDS.map((field) => String(source[field] ?? '').trim() !== '');
    const correctIndex = Math.min(OPTION_FIELDS.length - 1, Math.max(0, correct));

    return filled.filter(Boolean).length >= MIN_PLAYABLE_OPTIONS && filled[correctIndex];
};

export const playableQuizQuestionCount = (questions) => (Array.isArray(questions) ? questions : [])
    .filter(isPlayableQuizQuestion)
    .length;
