<?php

namespace Tests\Support;

use App\Models\User;

/** Helpers for the homepage CMS tests (spec 17). Use with StaffHelpers: `uses(StaffHelpers::class, CmsHelpers::class)`. */
trait CmsHelpers
{
    /** Sign in as the given staff member (default: the test admin) with fresh guards, so one test can make several requests. */
    public function cmsAs(?User $user = null): static
    {
        $this->forgetGuards();

        return $this->asStaff($user ?? $this->admin);
    }
}
