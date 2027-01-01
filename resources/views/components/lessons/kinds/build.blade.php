@props(['document', 'slide'])
<p class="ls-task"><x-lessons.text :value="$slide['text']" /></p>
<x-lessons.scene :scene="$slide['scene']" :alt="$slide['alt']" />
<div class="ls-foot">
    <p class="ls-say" hidden></p>
    <p class="ls-why" hidden><x-lessons.text :value="$slide['why']" /></p>
    <button type="button" class="ls-again" hidden><x-menu.icon name="refresh" aria-hidden="true" /><span>{{ __('lessons.present.scene.again') }}</span></button>
</div>
