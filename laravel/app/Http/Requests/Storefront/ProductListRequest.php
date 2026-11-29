<?php

namespace App\Http\Requests\Storefront;

use App\Http\Requests\BaseFormRequest;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Filters of /products, /category/{slug} and /api/catalogue/products (spec 07).
 * Public and read-only. Unknown query keys (utm_*, fbclid) are ignored, not rejected,
 * because marketing links carry them; every declared key is validated.
 */
class ProductListRequest extends BaseFormRequest
{
    public const DEFAULT_PAGE_SIZE = 24;

    public const MAX_PAGE_SIZE = 48;

    public function authorize(): bool
    {
        return true;
    }

    public function withValidator($validator): void
    {
        // Intentionally empty: see the class note.
    }

    /** A page shows the message on the same page without the bad query; JSON gets the 400 envelope. */
    protected function failedValidation(Validator $validator): void
    {
        if ($this->expectsJson() || $this->is('api/*')) {
            parent::failedValidation($validator);
        }

        throw new HttpResponseException(redirect()->to($this->url())->withErrors($validator, 'catalogue'));
    }

    public function rules(): array
    {
        return [
            'category' => ['nullable', 'string', 'max:255'],
            'attribute_value' => ['nullable', 'array', 'max:30'],
            'attribute_value.*' => ['uuid'],
            'min_price' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'max_price' => ['nullable', 'numeric', 'gte:min_price', 'max:99999999'],
            'in_stock_only' => ['nullable', 'boolean'],
            'featured' => ['nullable', 'boolean'],
            'sort' => ['nullable', 'in:newest,price_asc,price_desc'],
            'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'page_size' => ['nullable', 'integer', 'between:1,'.self::MAX_PAGE_SIZE],
        ];
    }

    /** @return array{category: ?string, attribute_value: list<string>, min_price: ?string, max_price: ?string, in_stock_only: bool, featured: bool, sort: string} */
    public function filterValues(): array
    {
        $v = $this->validated();

        return [
            'category' => $v['category'] ?? null,
            'attribute_value' => array_values($v['attribute_value'] ?? []),
            'min_price' => isset($v['min_price']) ? (string) $v['min_price'] : null,
            'max_price' => isset($v['max_price']) ? (string) $v['max_price'] : null,
            'in_stock_only' => (bool) ($v['in_stock_only'] ?? false),
            'featured' => (bool) ($v['featured'] ?? false),
            'sort' => $v['sort'] ?? 'newest',
        ];
    }

    public function page(): int
    {
        return (int) ($this->validated('page') ?? 1);
    }

    public function pageSize(): int
    {
        return (int) ($this->validated('page_size') ?? self::DEFAULT_PAGE_SIZE);
    }
}
