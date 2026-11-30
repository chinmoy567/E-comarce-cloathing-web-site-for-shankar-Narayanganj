<?php

namespace App\Services\Cms;

use App\Enums\CmsStatus;
use App\Models\Campaign;
use App\Models\HomepageSection;
use Carbon\CarbonImmutable;

/**
 * Server-evaluated scheduling (13-homepage-cms §13.7a, §13.10), identical for sections and campaigns.
 * "Now" is always the server clock handed in by the caller; the browser clock is never consulted, and no
 * job flips a stored value: SCHEDULED and EXPIRED are labels derived on every read.
 */
final class Visibility
{
    /** @return array{visible: bool, displayStatus: string} */
    public static function compute(HomepageSection|Campaign $entity, CarbonImmutable $now): array
    {
        return self::fromParts($entity->status, $entity->starts_at, $entity->ends_at, $now);
    }

    /** @return array{visible: bool, displayStatus: string} */
    public static function fromParts(CmsStatus|string $status, ?\DateTimeInterface $startsAt, ?\DateTimeInterface $endsAt, CarbonImmutable $now): array
    {
        $status = $status instanceof CmsStatus ? $status : CmsStatus::from($status);

        if ($status === CmsStatus::DRAFT) {
            return ['visible' => false, 'displayStatus' => 'DRAFT'];
        }
        if ($status === CmsStatus::DISABLED) { // overrides any schedule
            return ['visible' => false, 'displayStatus' => 'DISABLED'];
        }
        if ($startsAt !== null && CarbonImmutable::instance($startsAt)->greaterThan($now)) {
            return ['visible' => false, 'displayStatus' => 'SCHEDULED'];
        }
        if ($endsAt !== null && CarbonImmutable::instance($endsAt)->lessThan($now)) {
            return ['visible' => false, 'displayStatus' => 'EXPIRED'];
        }

        return ['visible' => true, 'displayStatus' => 'ACTIVE'];
    }

    /**
     * A section tagged with a campaign shows only while BOTH are visible (spec 17 assumption 6), and a
     * CAMPAIGN_BANNER with no campaign never shows. The displayStatus is the section's own, unless the
     * section itself is live but its campaign is not, in which case the campaign's label explains why.
     *
     * @return array{visible: bool, displayStatus: string}
     */
    public static function forSection(HomepageSection $section, ?Campaign $campaign, CarbonImmutable $now): array
    {
        $own = self::compute($section, $now);
        if (! $own['visible']) {
            return $own;
        }

        if ($section->campaign_id !== null) {
            if ($campaign === null) {
                return ['visible' => false, 'displayStatus' => 'DISABLED'];
            }
            $theirs = self::compute($campaign, $now);
            if (! $theirs['visible']) {
                return $theirs;
            }
        }

        if ($section->section_type?->value === 'CAMPAIGN_BANNER' && $campaign === null) {
            return ['visible' => false, 'displayStatus' => 'DRAFT'];
        }

        return $own;
    }
}
