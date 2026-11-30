<?php

namespace App\Http\Requests\Admin\Cms;

use App\Http\Requests\ListRequest;

/**
 * The builder and campaign lists. The default page is the full 100-section set (spec 17: the 100-section cap
 * means the whole list always fits one page, so the full-set reorder request is always buildable).
 */
final class CmsListRequest extends ListRequest
{
    public function authorize(): bool
    {
        return true; // can:cms.manage on the route
    }

    public function pageSize(): int
    {
        return (int) ($this->validated('pageSize') ?? 100);
    }
}
