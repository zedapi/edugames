@isset($editing)
    <input type="hidden" name="revision" value="{{ $editing['revision'] }}" @if ($bound ?? false) :value="revision" @endif @if ($editing['returned']) data-returned="{{ $editing['draftRevision'] }}" @endif autocomplete="off">
    <input type="hidden" name="draft_revision" value="{{ $editing['draftRevision'] }}" @if ($bound ?? false) :value="draftRevision" @endif autocomplete="off">
@endisset

@if ($editing['changedMeanwhile'] ?? false)
    @include('partials.builder-changed-notice', ['savedUrl' => $editing['savedUrl'], 'saveLabel' => $submitLabel, 'pictureNote' => $errors->first('cover_image')])
@else
    @include('partials.builder-error-summary')
@endif
