@props(['document', 'slide'])
<p class="ls-task"><x-lessons.text :value="$slide['text']" /></p>
<div @class(['ls-pair', 'ls-words' => mb_strlen($slide['right']) > 22 || $document['subject'] !== 'matematika'])>
    <p class="ls-no"><em><x-lessons.mark :yes="false" /></em><span><x-lessons.text :value="$slide['wrong']" /></span></p>
    <p class="ls-yes" data-step="1"><em><x-lessons.mark /></em><span><x-lessons.text :value="$slide['right']" /></span></p>
</div>
@isset($slide['scene'])
    <x-lessons.scene :scene="$slide['scene']" :alt="$slide['alt']" data-step="1" />
@endisset
<p class="ls-why" data-step="1"><x-lessons.text :value="$slide['why']" /></p>
