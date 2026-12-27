@props(['lesson', 'slide', 'number'])

<section data-slide="{{ $number }}">
    <h2>{{ $slide['title'] ?? '' }}</h2>
</section>
