@props(['card', 'eager' => false, 'heading' => 'h2'])
<x-section-page.card
    kind="maths"
    :card="$card"
    :picture="$card->cover"
    icon="article"
    :chips="$card->chips()"
    :author="__('maths.team')"
    :start="['url' => $card->button['url'], 'label' => $card->playLabel()]"
    :open="__('maths.open')"
    :draft="__('maths.draft')"
    :eager="$eager"
    :heading="$heading"
/>
