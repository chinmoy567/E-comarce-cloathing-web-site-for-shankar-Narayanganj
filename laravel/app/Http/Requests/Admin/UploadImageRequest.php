<?php

namespace App\Http\Requests\Admin;

use App\Exceptions\ValidationFailed;
use App\Http\Requests\BaseFormRequest;
use Illuminate\Http\UploadedFile;

/**
 * A product or category image upload. The file itself is deliberately not checked by a
 * validation rule: StorageService reads its real content and size and answers with the
 * specific codes (UNSUPPORTED_FILE_TYPE, FILE_TOO_LARGE, INVALID_IMAGE).
 */
final class UploadImageRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true; // gated by can:product.image.manage / can:category.manage on the route
    }

    public function rules(): array
    {
        return [
            'file' => ['sometimes'],
            'alt_text' => ['nullable', 'string', 'max:255'],
        ];
    }

    /** @throws ValidationFailed FILE_REQUIRED */
    public function uploadedFile(): UploadedFile
    {
        $file = $this->file('file');
        if (! $file instanceof UploadedFile) {
            throw ValidationFailed::withCode('FILE_REQUIRED', 'Choose an image to upload.', [['field' => 'file', 'message' => 'Choose an image to upload.']]);
        }

        return $file;
    }
}
