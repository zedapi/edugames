{{-- The grade picker's Other chip for a builder that is not an Alpine form
     (jeopardy): the island owns the dialog's state, mirrors the level into a
     hidden input inside the form, and announces a change so the builder can
     clear its grade selection (O-366). --}}
<div
    class="contents"
    x-on:jeopardy-clear-grade-other.window="clearGradeOther()"
    x-data="{
        gradeOtherOpen: false,
        gradeOtherDraft: '',
        value: @js($gradeOtherValue ?? ''),
        gradeOtherLabel() {
            return String(this.value || '').trim();
        },
        hasGradeOther() {
            return this.gradeOtherLabel() !== '';
        },
        openGradeOther() {
            this.gradeOtherDraft = this.gradeOtherLabel();
            this.gradeOtherOpen = true;
        },
        closeGradeOther() {
            this.gradeOtherOpen = false;
        },
        confirmGradeOther() {
            this.value = String(this.gradeOtherDraft || '').replace(/\s+/g, ' ').trim().slice(0, 40);
            this.gradeOtherOpen = false;
            this.$dispatch('grade-other-changed', { label: this.value });
        },
        clearGradeOther() {
            this.value = '';
            this.gradeOtherDraft = '';
            this.gradeOtherOpen = false;
            this.$dispatch('grade-other-changed', { label: '' });
        },
    }"
>
    <input type="hidden" name="grade_other" id="{{ $gradeOtherInputId ?? 'builderGradeOther' }}" :value="gradeOtherLabel()">
    @include('pages.games.partials.grade-other-chip')
    @include('pages.games.partials.grade-other-dialog')
</div>
