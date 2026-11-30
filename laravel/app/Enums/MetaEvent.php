<?php

namespace App\Enums;

/**
 * The only Meta events the platform sends (08-analytics-meta 6.2). The set is closed: no coupon-application event
 * (10-coupon 8.31) and no second content-view event on the homepage (13-homepage-cms 13.16). The browser receives
 * these names through MetaEventContract::forBrowser(), so no call site hard-codes one (6.9).
 */
enum MetaEvent: string
{
    case PAGE_VIEW = 'PageView';
    case VIEW_CONTENT = 'ViewContent';
    case SEARCH = 'Search';
    case ADD_TO_CART = 'AddToCart';
    case INITIATE_CHECKOUT = 'InitiateCheckout';
    case ADD_PAYMENT_INFO = 'AddPaymentInfo';
    case PURCHASE = 'Purchase';

    /** @return list<string> events the browser may report to POST /api/analytics/event: all but Purchase (6.3) */
    public static function browserInitiated(): array
    {
        return array_values(array_map(
            fn (self $e) => $e->value,
            array_filter(self::cases(), fn (self $e) => $e !== self::PURCHASE),
        ));
    }
}
