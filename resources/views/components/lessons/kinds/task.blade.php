@props(['document', 'slide'])
<p class="ls-big"><x-lessons.text :value="$slide['text']" /></p>
<div class="ls-timer" data-minutes="{{ $slide['minutes'] }}">
    <p class="ls-clock" role="timer" data-clock-face><x-menu.icon name="hourglass" aria-hidden="true" /><span data-clock-left>{{ $slide['minutes'] }}:00</span></p>
    <p class="ls-cbtn" hidden><button type="button" data-clock="run">{{ __('lessons.present.script.clock_start') }}</button><button type="button" data-clock="more">{{ __('lessons.present.clock_more') }}</button></p>
</div>
