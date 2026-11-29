<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\ListRequest;

final class ManagerListRequest extends ListRequest
{
    public function authorize(): bool
    {
        return true; // gated by can:user.manager.create on the route
    }
}
