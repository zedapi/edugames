<?php

namespace App\Http\Requests\VideoLesson;

use App\Models\VideoLesson;
use App\Support\Localization;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class ManageVideoLessonRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage-videos') ?? false;
    }

    public function rules(): array
    {
        $lesson = $this->route('lesson');
        $lessonId = $lesson instanceof VideoLesson ? $lesson->getKey() : null;
        $locale = $this->input('locale');

        return [
            'locale' => ['required', 'string', Rule::in(Localization::enabledLocales())],
            'title' => ['required', 'string', 'max:255'],
            'slug' => [
                'required', 'string', 'max:255',
                Rule::unique('video_lessons', 'slug')
                    ->where('locale', $locale)
                    ->ignore($lessonId)
                    ->whereNull('deleted_at'),
            ],
            'description' => ['nullable', 'string', 'max:5000'],
            'youtube_url' => ['required', 'string', 'max:500', 'url'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
            'is_published' => ['nullable', 'boolean'],
            'published_at' => ['nullable', 'date'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'locale' => Localization::normalize($this->input('locale')) ?? '',
            'title' => trim((string) $this->input('title')),
            'slug' => trim((string) $this->input('slug')),
            'youtube_url' => trim((string) $this->input('youtube_url')),
            'is_published' => $this->boolean('is_published'),
            'sort_order' => (int) ($this->input('sort_order') ?? 0),
        ]);
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->has('youtube_url')) {
                return;
            }

            if (! VideoLesson::extractYoutubeId((string) $this->input('youtube_url'))) {
                $validator->errors()->add('youtube_url', __('videos.youtube_invalid'));
            }
        });
    }
}
