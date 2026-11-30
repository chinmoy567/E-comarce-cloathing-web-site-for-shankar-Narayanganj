<?php

namespace App\Http\Requests\Admin\Shipping;

/** PATCH settings/shipping/zones/{zone}: `districts`, when present, is the FULL replacement list. */
final class UpdateZoneRequest extends ZoneRequest
{
    public function rules(): array
    {
        return $this->zoneRules(required: false);
    }

    /** @return array{name?: string, sort_order?: int, districts?: list<array{district: string, metro_only: bool}>} */
    public function zoneData(): array
    {
        $v = $this->validated();
        $data = [];
        if (isset($v['name'])) {
            $data['name'] = trim($v['name']);
        }
        if (isset($v['sort_order'])) {
            $data['sort_order'] = (int) $v['sort_order'];
        }
        if (array_key_exists('districts', $v)) {
            $data['districts'] = $this->districtRows();
        }

        return $data;
    }
}
