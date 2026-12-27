@props(['items'])

<p {{ $attributes }}>@foreach ($items as $item)<span class="lessons-nowrap">{{ $item }}{{ $loop->last ? '' : ',' }}</span>{{ $loop->last ? '' : ' ' }}@endforeach</p>
