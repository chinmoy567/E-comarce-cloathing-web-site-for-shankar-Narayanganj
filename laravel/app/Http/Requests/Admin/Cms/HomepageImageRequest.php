<?php

namespace App\Http\Requests\Admin\Cms;

use App\Exceptions\ValidationFailed;
use App\Http\Requests\BaseFormRequest;
use App\Services\Cms\HomepageImageService;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;

/** The file is checked by StorageService (real content, size, re-encode), not by a validation rule (spec 06). */
final class HomepageImageRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true; // can:cms.manage on the route
    }

    public function rules(): array
    {
        return [
            'kind' => ['required', Rule::in(HomepageImageService::KINDS)],
            'file' => ['sometimes'],
        ];
    }

    public function uploadedFile(): UploadedFile
    {
        $file = $this->file('file');
        if (! $file instanceof UploadedFile) {
            throw ValidationFailed::withCode('FILE_REQUIRED', 'Choose an image to upload.', [['field' => 'file', 'message' => 'Choose an image to upload.']]);
        }

        return $file;
    }
}
