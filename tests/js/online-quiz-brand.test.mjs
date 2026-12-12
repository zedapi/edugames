import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import test from 'node:test';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');

function read(rel) {
    return readFileSync(path.join(root, rel), 'utf8');
}

test('visible Edu Quiz titles stay in Latin across the five locales', () => {
    for (const locale of ['en', 'uz', 'ru', 'de', 'es']) {
        const quiz = read(`lang/${locale}/online-quiz.php`);
        const seo = read(`lang/${locale}/seo.php`);
        const games = read(`lang/${locale}/games.php`);
        const home = read(`lang/${locale}/home.php`);

        assert.match(quiz, /'page_title' => 'Edu Quiz'/);
        assert.match(quiz, /'lobby_title' => 'Edu Quiz'/);
        // The five SEO titles must differ from each other (EducationalGamesSeoTest), so the brand
        // leads the title and the locale's own words follow it.
        assert.match(seo, /'title' => (['"])Edu Quiz - .+? - EduGames\.uz\1/);
        assert.match(seo, /Edu Quiz:/);
        assert.match(games, /'online_quiz_title' => 'Edu Quiz'/);
        assert.match(home, /'title' => 'Edu Quiz'/);
    }

    const ru = read('lang/ru/online-quiz.php');
    assert.match(ru, /'join_page_title' => 'Присоединиться к Edu Quiz'/);
    assert.match(ru, /'index_title' => 'Наборы вопросов Edu Quiz'/);
    assert.match(ru, /'server_unavailable' => 'Сервер Edu Quiz временно недоступен\.'/);
    assert.equal(ru.includes('Онлайн-викторина'), false);

    for (const locale of ['en', 'uz', 'ru', 'de', 'es']) {
        for (const file of ['online-quiz.php', 'seo.php', 'games.php', 'home.php', 'support.php']) {
            const body = read(`lang/${locale}/${file}`);
            for (const stale of ['Online viktorina', 'Онлайн-викторин', 'онлайн-викторин', 'Online-Quiz', 'Cuestionario en línea', 'cuestionario en línea', 'Online Quiz Game']) {
                assert.equal(body.includes(stale), false, `${locale}/${file} still carries "${stale}"`);
            }
        }
    }
});
