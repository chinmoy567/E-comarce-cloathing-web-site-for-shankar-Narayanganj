<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Cms\HomepageService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

/**
 * GET /api/homepage: the same visible, resolved sections as the page (spec 17). Public and cookie-free. It has
 * no parameters, so nothing a client sends can reveal unpublished content or move the server clock.
 */
final class HomepageController extends Controller
{
    public function __invoke(HomepageService $homepage): JsonResponse
    {
        $data = $homepage->publicHomepage();

        // startsAt/endsAt were only for the schedule check; the customer needs neither.
        $data['sections'] = array_map(function (array $s) {
            unset($s['startsAt'], $s['endsAt']);

            return $s;
        }, $data['sections']);

        return ApiResponse::ok($data);
    }
}
