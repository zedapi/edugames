<?php

use App\Support\EmailTypoSuggester;

it('refuses digit-prefixed and wrong-TLD provider domains', function (string $domain): void {
    expect(EmailTypoSuggester::isKnownTypo($domain))->toBeTrue();
})->with([
    '08gmail.com',
    '32gmail.com',
    'gmail.gom',
    'gmail.192',
    'icloud.uz',
]);

it('refuses a one-edit lookalike of a long provider label on the same TLD', function (string $domain): void {
    expect(EmailTypoSuggester::isKnownTypo($domain))->toBeTrue();
})->with([
    'gamil.com',
    'gmeil.com',
    'gmain.com',
    'gimail.com',
    'gamail.com',
    'iclod.com',
]);

it('accepts real domains, allow-listed lookalikes and short labels', function (string $domain): void {
    expect(EmailTypoSuggester::isKnownTypo($domain))->toBeFalse();
})->with([
    'gmail.com',
    'mail.ru',
    'icloud.com',
    'gmail.hu',
    'mai.ru',
    'mil.ru',
    'qmail.com',
    'cloud.com',
    'wahoo.com',
    'ymail.com',
    'umail.uz',
    'qq.com',
    'hotmail.fr',
    'yahoo.de',
    'email.com',
    'school.edugames.uz',
    'gmail.company.uz',
    '',
]);
