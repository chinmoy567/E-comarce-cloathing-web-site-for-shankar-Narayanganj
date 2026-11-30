<?php

namespace App\Services\Cms;

use App\Enums\SectionType;
use Illuminate\Validation\Rule;

/**
 * The fixed content_config schema of each section_type (13-homepage-cms §13.3, §13.13; spec 17).
 * Applied on every create and update; unknown keys are rejected by the Form Request's strict-fields
 * check, so an invalid shape is refused instead of stored.
 */
final class ContentConfigRules
{
    public const RULES = ['LATEST', 'FEATURED', 'CATEGORY', 'ON_SALE'];

    /** @return array<string, list<mixed>> rules keyed "content_config.<key>" */
    public static function for(SectionType $type, string $prefix = 'content_config'): array
    {
        $rules = match ($type) {
            SectionType::HERO => [
                'overlayPosition' => ['sometimes', 'nullable', Rule::in(['left', 'center', 'right'])],
            ],
            SectionType::CATEGORY_GRID => [
                'mode' => ['required', Rule::in(['ALL_ACTIVE_TOP_LEVEL', 'MANUAL'])],
                'columns' => ['sometimes', 'nullable', 'integer', Rule::in([2, 3, 4])],
            ],
            SectionType::PRODUCT_CAROUSEL => [
                'mode' => ['required', Rule::in(['AUTOMATIC', 'MANUAL'])],
                'rule' => ['required_if:'.$prefix.'.mode,AUTOMATIC', 'prohibited_if:'.$prefix.'.mode,MANUAL', 'nullable', Rule::in(self::RULES)],
                'limit' => ['required_if:'.$prefix.'.mode,AUTOMATIC', 'prohibited_if:'.$prefix.'.mode,MANUAL', 'nullable', 'integer', 'min:1', 'max:24'],
                'categoryId' => ['sometimes', 'nullable', 'uuid', 'prohibited_if:'.$prefix.'.mode,MANUAL'],
                'sort' => ['sometimes', 'nullable', Rule::in(['newest', 'manually_selected'])],
            ],
            SectionType::CAMPAIGN_BANNER => [],
            SectionType::PROMO_BANNER => [
                'linkType' => ['sometimes', 'nullable', Rule::in(['CATEGORY', 'COUPON', 'URL'])],
                'categoryId' => ['sometimes', 'nullable', 'uuid'],
                'couponCode' => ['sometimes', 'nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/'],
            ],
            SectionType::CUSTOM_CONTENT => [
                'body' => ['required', 'string', 'max:20000'],
            ],
        };

        $out = [];
        foreach ($rules as $key => $rule) {
            $out["{$prefix}.{$key}"] = $rule;
        }

        return $out;
    }

    /**
     * Cross-field rules that single-field rules cannot say.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, string> field => message
     */
    public static function crossChecks(SectionType $type, array $config, ?string $campaignId, string $prefix = 'content_config'): array
    {
        $errors = [];

        if ($type === SectionType::CAMPAIGN_BANNER && $campaignId === null) {
            $errors['campaign_id'] = 'A campaign banner needs a campaign.';
        }
        if ($type === SectionType::PRODUCT_CAROUSEL
            && ($config['mode'] ?? null) === 'AUTOMATIC'
            && ($config['rule'] ?? null) === 'CATEGORY'
            && empty($config['categoryId'])) {
            $errors["{$prefix}.categoryId"] = 'Choose a category for the Category rule.';
        }
        if ($type === SectionType::PROMO_BANNER) {
            if (($config['linkType'] ?? null) === 'CATEGORY' && empty($config['categoryId'])) {
                $errors["{$prefix}.categoryId"] = 'Choose a category.';
            }
            if (($config['linkType'] ?? null) === 'COUPON' && empty($config['couponCode'])) {
                $errors["{$prefix}.couponCode"] = 'Enter the coupon code to show.';
            }
        }

        return $errors;
    }
}
