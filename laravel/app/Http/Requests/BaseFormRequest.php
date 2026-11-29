<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\RejectsUnknownFields;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Every write endpoint (and every filtered list) has a Form Request extending this.
 * Controllers read only $request->validated(). Authorization stays in authorize()
 * or route middleware, never in the view.
 */
abstract class BaseFormRequest extends FormRequest
{
    use RejectsUnknownFields;

    /** Deny by default; each request opts in (or relies on route middleware) explicitly. */
    public function authorize(): bool
    {
        return false;
    }

    abstract public function rules(): array;
}
