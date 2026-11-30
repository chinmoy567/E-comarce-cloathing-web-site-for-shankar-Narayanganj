<?php

namespace App\Http\Requests\Admin\Customers;

use App\Http\Requests\ListRequest;
use Illuminate\Validation\Rule;

/** Page, search and account-type filter of the customer list (05-admin-operations 5.7). */
final class CustomerListRequest extends ListRequest
{
    public function authorize(): bool
    {
        return true; // gated by can:customer.view on the route
    }

    protected function filters(): array
    {
        return [
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'account_type' => ['sometimes', 'nullable', Rule::in(['GUEST', 'REGISTERED'])],
        ];
    }

    /** @return array{q: ?string, account_type: ?string} */
    public function filterValues(): array
    {
        return [
            'q' => ($q = trim((string) $this->validated('q'))) !== '' ? $q : null,
            'account_type' => $this->validated('account_type') ?: null,
        ];
    }
}
