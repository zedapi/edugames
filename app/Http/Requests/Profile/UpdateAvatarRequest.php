<?php

namespace App\Http\Requests\Profile;

use App\Support\UploadPolicy;
use Illuminate\Foundation\Http\FormRequest;

class UpdateAvatarRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'avatar' => ['required', 'file', 'max:'.$this->avatarMaxKb(), 'mimetypes:image/jpeg,image/png,image/webp'],
            'crop' => ['required', 'array'],
            'crop.x' => ['required', 'numeric', 'min:0'],
            'crop.y' => ['required', 'numeric', 'min:0'],
            'crop.size' => ['required', 'numeric', 'min:1'],
            'crop.zoom' => ['required', 'numeric', 'min:1', 'max:4'],
            'crop.source_width' => ['required', 'numeric', 'min:1'],
            'crop.source_height' => ['required', 'numeric', 'min:1'],
        ];
    }

    public function messages(): array
    {
        return [
            'avatar.required' => __('profile.avatar_required'),
            'avatar.max' => __('uploads.image_too_large', ['max' => UploadPolicy::sizeLabel($this->avatarMaxKb())]),
            'avatar.mimetypes' => __('profile.avatar_invalid_type'),
            'crop.required' => __('profile.avatar_crop_required'),
            'crop.array' => __('profile.avatar_crop_required'),
            'crop.x.required' => __('profile.avatar_crop_required'),
            'crop.y.required' => __('profile.avatar_crop_required'),
            'crop.size.required' => __('profile.avatar_crop_required'),
            'crop.zoom.required' => __('profile.avatar_crop_required'),
            'crop.source_width.required' => __('profile.avatar_crop_required'),
            'crop.source_height.required' => __('profile.avatar_crop_required'),
        ];
    }

    private function avatarMaxKb(): int
    {
        return max(1, (int) config('edugames.media.photo_max_kb', UploadPolicy::DEFAULT_IMAGE_MAX_KB));
    }
}
