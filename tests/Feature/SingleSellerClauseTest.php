<?php

/**
 * The appeal against the marketplace classification rests on three published clauses, so
 * each one is asserted where it is stored and where it is rendered. The anchors are
 * pairwise distinct per locale: deleting one clause can never leave another clause's
 * anchor satisfying the assertion.
 */
$anchors = [
    'en' => [
        'offer_services' => 'is not a marketplace',
        'offer_seller' => 'the platform pays users nothing',
        'terms_licence' => 'not a sale, a distribution deal or an agency arrangement',
    ],
    'uz' => [
        'offer_services' => 'savdo maydonchasi (marketplace) emas',
        'offer_seller' => "Platforma foydalanuvchilarga hech narsa to'lamaydi",
        'terms_licence' => 'sotuv, distributsiya yoki vositachilik shartnomasi emas',
    ],
    'ru' => [
        'offer_services' => 'не является маркетплейсом',
        'offer_seller' => 'платформа не платит пользователям ничего',
        'terms_licence' => 'не является договором продажи',
    ],
    'de' => [
        'offer_services' => 'ist kein Marktplatz',
        'offer_seller' => 'zahlt die Plattform Nutzern nichts',
        'terms_licence' => 'kein Kauf-, Vertriebs- oder Agenturvertrag',
    ],
    'es' => [
        'offer_services' => 'no es un marketplace',
        'offer_seller' => 'la plataforma no paga nada a los usuarios',
        'terms_licence' => 'no es un contrato de venta',
    ],
];

it('states in the offer that EduGames.uz is the only seller', function (string $locale) use ($anchors): void {
    $sections = __('legal.pages.offer.sections', [], $locale);

    expect($sections[1]['title'])->toStartWith('2.')
        ->and($sections[1]['body'])->toContain($anchors[$locale]['offer_services'])
        ->and($sections[5]['title'])->toStartWith('6.')
        ->and($sections[5]['body'])->toContain($anchors[$locale]['offer_seller']);
})->with(array_keys($anchors));

it('scopes the content licence in the terms away from sale and payout', function (string $locale) use ($anchors): void {
    $items = __('legal.pages.terms.sections', [], $locale)[3]['items'];

    expect($items)->toHaveCount(4)
        ->and($items[2])->toContain($anchors[$locale]['terms_licence']);
})->with(array_keys($anchors));

it('renders all three clauses on the published pages', function (string $locale) use ($anchors): void {
    $offer = $this->get('/'.$locale.'/public-offer')->assertOk()->getContent();
    $terms = $this->get('/'.$locale.'/terms')->assertOk()->getContent();

    expect($offer)->toContain(e($anchors[$locale]['offer_services']))
        ->toContain(e($anchors[$locale]['offer_seller']))
        ->and($terms)->toContain(e($anchors[$locale]['terms_licence']));
})->with(array_keys($anchors));
