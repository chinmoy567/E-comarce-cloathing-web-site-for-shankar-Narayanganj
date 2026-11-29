<?php

use App\Models\User;
use App\Support\WhatsAppLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\Support\StorefrontHelpers;

/*
| Spec 19 (WhatsApp click-to-chat) - tests required 1-12, acceptance 1-21 that are checkable on the server.
| Variant switching in the browser (acceptance 8) is covered by the browser check, not here.
*/

uses(RefreshDatabase::class, StorefrontHelpers::class);

beforeEach(function () {
    $this->resetStorefrontState();
    config(['site.whatsapp_number' => '8801712345678']);
    WhatsAppLink::flush();
});

function decodedText(?string $href): string
{
    parse_str((string) parse_url((string) $href, PHP_URL_QUERY), $q);

    return $q['text'];
}

describe('message composition (tests 1-5)', function () {
    it('builds the documented template with every field present', function () {
        $href = WhatsAppLink::build('Premium T-Shirt', 'TSH-001', 'M', 'Navy', 'https://frabrilike.com/product/premium-t-shirt');

        expect($href)->toStartWith('https://wa.me/8801712345678?text=')
            ->and(decodedText($href))->toBe('Hello, I am interested in Premium T-Shirt. Product ID: TSH-001. M, Navy. Is this product available? https://frabrilike.com/product/premium-t-shirt');
    });

    it('omits the SKU clause cleanly', function () {
        foreach ([null, ''] as $sku) {
            $text = decodedText(WhatsAppLink::build('Tee', $sku, 'M', null, 'https://frabrilike.com/product/tee'));
            expect($text)->not->toContain('Product ID')->not->toContain('undefined')->not->toContain('null')->not->toContain('  ');
        }
    });

    it('omits the variant clause when nothing is selected, and handles size-only and colour-only', function () {
        $none = decodedText(WhatsAppLink::build('Tee', 'T1', null, null, 'https://x.test/p'));
        $size = decodedText(WhatsAppLink::build('Tee', 'T1', 'L', null, 'https://x.test/p'));
        $colour = decodedText(WhatsAppLink::build('Tee', 'T1', null, 'Red', 'https://x.test/p'));

        expect($none)->toBe('Hello, I am interested in Tee. Product ID: T1. Is this product available? https://x.test/p')
            ->and($size)->toContain('Product ID: T1. L. Is this')
            ->and($colour)->toContain('Product ID: T1. Red. Is this')
            ->and($none.$size.$colour)->not->toContain('undefined')->not->toContain('null');
    });

    it('round-trips spaces, & # ? quotes, em dash and Bangla names through the URL', function () {
        foreach (['Men\'s Panjabi & Cap — "Eid" Special', 'Shirt #1 ? 100%', 'পাঞ্জাবি ক্লাসিক', 'a+b=c'] as $name) {
            $href = WhatsAppLink::build($name, null, null, null, 'https://frabrilike.com/product/x');
            expect($href)->not->toContain(' ')->and(decodedText($href))->toContain("interested in {$name}.");
            expect(rawurldecode(substr($href, strpos($href, 'text=') + 5)))->toContain($name);
        }
    });
});

describe('the number (tests 6, 7)', function () {
    it('fails closed for an unset, empty, whitespace-only or malformed number', function () {
        foreach ([null, '', '   ', '+8801712345678', '880-171-234-5678', '880 171 234 5678', 'abc', '0123456789', '12345'] as $bad) {
            config(['site.whatsapp_number' => $bad]);
            WhatsAppLink::flush();

            expect(WhatsAppLink::number())->toBeNull()->and(WhatsAppLink::enabled())->toBeFalse()
                ->and(WhatsAppLink::build('Tee', null, null, null, 'https://x.test'))->toBeNull();
        }
    });

    it('accepts a valid international number', function () {
        foreach (['8801712345678', '14155552671'] as $ok) {
            config(['site.whatsapp_number' => $ok]);
            WhatsAppLink::flush();
            expect(WhatsAppLink::number())->toBe($ok);
        }
    });

    it('validates once per request, not on every call', function () {
        expect(WhatsAppLink::number())->toBe('8801712345678');
        config(['site.whatsapp_number' => 'changed-after-first-read']);

        expect(WhatsAppLink::number())->toBe('8801712345678'); // resolved value is reused
        WhatsAppLink::flush();
        expect(WhatsAppLink::number())->toBeNull();
    });
});

describe('on the product page (tests 8-10, acceptance 1, 2, 4, 10, 11, 12, 17, 20, 21)', function () {
    it('renders an <a> with new-tab attributes, the canonical URL, and no window.open', function () {
        $p = $this->makeProduct(['name' => 'Chat Tee', 'sku' => 'CT-1'], 3);

        $html = $this->get("/product/{$p->slug}?utm_source=fb")->assertOk()->getContent();
        preg_match('#<a href="(https://wa\.me/[^"]+)" data-whatsapp target="_blank" rel="noopener noreferrer"#', $html, $m);

        expect($m)->not->toBeEmpty()
            ->and(decodedText(html_entity_decode($m[1])))->toBe("Hello, I am interested in Chat Tee. Product ID: CT-1. Is this product available? https://frabrilike.com/product/{$p->slug}")
            ->and($html)->toContain('Chat on WhatsApp')->and($html)->not->toContain('window.open')->not->toContain('utm_source');
    });

    it('pairs with Buy Now when in stock and with Add to Wishlist when out of stock (test 8)', function () {
        $in = $this->makeProduct([], 3);
        $out = $this->makeProduct([], 0);

        $this->get("/product/{$in->slug}")->assertSee('Buy Now')->assertSee('Chat on WhatsApp')->assertDontSee('Add to Wishlist');
        $this->get("/product/{$out->slug}")->assertSee('Add to Wishlist')->assertSee('Chat on WhatsApp')->assertDontSee('Buy Now');
    });

    it('renders no button at all when the number is unset or malformed', function () {
        $p = $this->makeProduct();
        foreach ([null, '+8801712345678'] as $bad) {
            config(['site.whatsapp_number' => $bad]);
            WhatsAppLink::flush();

            $this->get("/product/{$p->slug}")->assertOk()->assertDontSee('Chat on WhatsApp')->assertDontSee('wa.me');
        }
    });

    it('sends one server-built link per variant, carrying that variant\'s size and colour', function () {
        $p = $this->makeVariantProduct(['name' => 'Var Tee', 'sku' => null], [['M', 'Navy', 2], ['L', 'Red', 0]]);

        $html = $this->get("/product/{$p->slug}")->getContent();
        preg_match('#data-links="([^"]+)"#', $html, $m);
        $links = json_decode(html_entity_decode($m[1]), true);

        $texts = array_map(fn ($href) => decodedText($href), $links['variants']);
        expect($links['variants'])->toHaveCount(2)
            ->and($texts)->each->not->toContain('Product ID')
            ->and(implode('|', $texts))->toContain('M, Navy.')->toContain('L, Red.')
            ->and(decodedText($links['default']))->not->toContain('Navy');
    });

    it('puts no customer data in the message even when a customer is signed in (test 10)', function () {
        $customer = User::factory()->customer()->create();
        $p = $this->makeProduct();

        $html = $this->actingAs($customer, 'customer')->get("/product/{$p->slug}")->getContent();
        preg_match('#href="(https://wa\.me/[^"]+)"#', $html, $m);

        $text = decodedText(html_entity_decode($m[1]));
        foreach (array_filter([$customer->id, $customer->email, $customer->user_identifier, $customer->name ?? null]) as $private) {
            expect($text)->not->toContain((string) $private);
        }
    });

    it('is a pure link: no click handler, no tracking, not a floating widget (acceptance 18, 19)', function () {
        $source = File::get(resource_path('views/components/whatsapp-chat-button.blade.php'));
        // Strip the explanatory comment, then inspect the markup that actually renders.
        $markup = preg_replace('/\{\{--.*?--\}\}/s', '', $source);

        expect($markup)->not->toMatch('/x-on:click|@click|onclick|window\.open|track\(|position:\s*fixed|\bfixed\b/');
    });
});

describe('single source of truth (tests 11, 12)', function () {
    it('builds wa.me in exactly one PHP class and reads the number from exactly one config key', function () {
        $files = collect(File::allFiles(base_path('app')))->merge(File::allFiles(resource_path()))->merge(File::allFiles(base_path('routes')))
            ->filter(fn ($f) => str_ends_with($f->getFilename(), '.php') || str_ends_with($f->getFilename(), '.js'));

        $waMe = $files->filter(fn ($f) => str_contains(File::get($f->getPathname()), 'wa.me'))->map(fn ($f) => $f->getFilename())->values()->all();
        $number = $files->filter(fn ($f) => preg_match('/whatsapp_number|WHATSAPP_NUMBER/', File::get($f->getPathname())))->map(fn ($f) => $f->getFilename())->values()->all();

        // The product controller and a few views mention wa.me only in comments/test hooks; none may build a URL.
        expect($waMe)->toContain('WhatsAppLink.php');
        foreach ($files as $f) {
            if ($f->getFilename() !== 'WhatsAppLink.php') {
                expect(File::get($f->getPathname()))->not->toMatch('#https://wa\.me/#');
            }
        }
        expect($number)->toBe(['WhatsAppLink.php']);
    });

    it('adds no route, migration or dependency for WhatsApp', function () {
        $routes = File::get(base_path('routes/web.php')).File::get(base_path('routes/api.php')).File::get(base_path('routes/admin.php'));
        $migrations = collect(File::files(database_path('migrations')))->map(fn ($f) => File::get($f->getPathname()))->implode("\n");
        $packages = File::get(base_path('package.json')).File::get(base_path('composer.json'));

        expect(strtolower($routes.$migrations.$packages))->not->toContain('whatsapp');
    });
});
