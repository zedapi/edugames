{{-- The grade picker's Other chip (O-366): it opens the free-level dialog and,
     once a level is set, shows that level in place of the generic word. --}}
<button
    type="button"
    data-grade-other-chip
    @click="openGradeOther()"
    class="h-10 max-w-full rounded-xl border px-3 text-sm font-medium transition"
    :class="hasGradeOther() ? 'border-brand-400 bg-brand-50 text-brand-600 ring-3 ring-brand-500/10 dark:bg-brand-500/10 dark:text-brand-300' : 'border-gray-200 bg-white text-gray-600 hover:bg-gray-50 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 dark:hover:bg-white/5'"
    :aria-pressed="hasGradeOther() ? 'true' : 'false'"
>
    <span class="block max-w-[14rem] truncate" x-text="hasGradeOther() ? gradeOtherLabel() : @js(__('games.fields.grade_other'))"></span>
</button>
