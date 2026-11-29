<?php

namespace Tests\shared\Fixtures;

use App\Http\Requests\ListRequest;

class FixtureListRequest extends ListRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function filters(): array
    {
        return ['q' => 'sometimes|string|max:100'];
    }
}
