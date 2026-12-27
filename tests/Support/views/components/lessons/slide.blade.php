@props(['lesson', 'slide', 'number'])

<section class="slide-double" data-slide="{{ $number }}">
    <img src="{{ asset('images/lessons/'.$lesson->document['art'][$slide['art']]['file']) }}" alt="{{ $lesson->document['art'][$slide['art']]['alt'] }}" width="1536" height="864" loading="lazy">
    <div>
        <h3>{{ $slide['title'] }}</h3>
        <p>{{ $slide['text'] ?? $slide['math'] ?? implode(', ', \Illuminate\Support\Arr::flatten($slide['items'] ?? $slide['lines'] ?? [])) }}</p>
    </div>
</section>
