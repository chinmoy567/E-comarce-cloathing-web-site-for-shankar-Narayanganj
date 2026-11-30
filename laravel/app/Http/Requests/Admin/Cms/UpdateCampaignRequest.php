<?php

namespace App\Http\Requests\Admin\Cms;

final class UpdateCampaignRequest extends CampaignRequest
{
    protected function ignoreId(): ?string
    {
        return (string) $this->route('campaign');
    }
}
