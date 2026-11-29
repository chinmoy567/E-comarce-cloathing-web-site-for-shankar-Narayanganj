<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\ListRequest;

final class AuditLogListRequest extends ListRequest
{
    public function authorize(): bool
    {
        return true; // gated by can:audit.view on the route
    }

    protected function filters(): array
    {
        return ['entity_type' => ['sometimes', 'nullable', 'string', 'max:64']];
    }

    public function entityType(): ?string
    {
        $type = $this->validated('entity_type');

        return is_string($type) && $type !== '' ? $type : null;
    }
}
