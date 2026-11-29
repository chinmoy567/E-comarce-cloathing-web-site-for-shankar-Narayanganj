<?php

namespace App\Http\Controllers\Storefront;

use App\Http\Controllers\Controller;
use App\Support\SiteUrl;
use Illuminate\Http\Response;

/** GET /robots.txt (spec 07). Dynamic so the sitemap line always uses the configured domain; no static public/robots.txt. */
class RobotsController extends Controller
{
    public function __invoke(): Response
    {
        $lines = [
            'User-agent: *',
            'Allow: /',
            'Disallow: /admin',
            'Disallow: /api',
            'Disallow: /account',
            'Disallow: /auth',
            'Disallow: /cart',
            'Disallow: /checkout',
            'Disallow: /preview',
            '',
            'Sitemap: '.SiteUrl::to('sitemap.xml'),
            '',
        ];

        return response(implode("\n", $lines), 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }
}
