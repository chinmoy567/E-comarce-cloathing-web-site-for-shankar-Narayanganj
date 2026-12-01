<?php

use App\Models\StorageObject;
use App\Models\User;
use App\Services\Storage\StorageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\Support\ImageHelpers;
use Tests\Support\StaffHelpers;

/*
| Spec 06 acceptance 1, 13-15 and tests 6-8 (port of the legacy payment-proof "admin view" cases):
| a private file (a payment screenshot) is reachable only through a signed, expiring link that is
| issued after a permission check, and never through a public URL.
*/

uses(RefreshDatabase::class, StaffHelpers::class, ImageHelpers::class);

beforeEach(function () {
    $this->fakeDisks();
    $this->admin = User::factory()->admin()->create(['is_system_admin' => true, 'must_change_password' => false]);
    $this->manager = User::factory()->create(['created_by' => $this->admin->id, 'must_change_password' => false]);

    // A stored "payment screenshot": a real private-disk file plus its registry row.
    $this->proof = app(StorageService::class)->storeImage($this->jpegUpload(), 'private', 'payment', 'order-1', null);
    $this->proof->forceFill(['owner_entity_type' => 'payment'])->save();
});

describe('issuing a link', function () {
    it('gives a user with payment.view a link that works (acceptance 14)', function () {
        $res = $this->issueUrl($this->admin, $this->proof->id)->assertOk();

        expect($res->json('data.url'))->toContain('/files/private/'.$this->proof->id)->toContain('signature=')
            ->and($res->json('data.expiresAt'))->toBeString();

        $this->flushHeaders();
        $file = $this->get($res->json('data.url'))->assertOk();
        expect($file->headers->get('Content-Type'))->toBe('image/webp')
            ->and($file->headers->get('X-Content-Type-Options'))->toBe('nosniff')
            ->and($file->headers->get('Cache-Control'))->toContain('no-store')->toContain('private')
            ->and($file->headers->get('Content-Disposition'))->toStartWith('inline')
            ->and(substr($file->streamedContent(), 0, 4))->toBe('RIFF');
    });

    it('stops working after the time limit (acceptance 14; test 8)', function () {
        $url = $this->issueUrl($this->admin, $this->proof->id)->json('data.url');
        $this->flushHeaders();

        $this->get($url)->assertOk();
        $this->travel(config('frabrilike.storage.private_url_ttl_seconds') + 5)->seconds();
        $this->get($url)->assertForbidden();
    });

    it('uses a short default time limit, set by PAYMENT_PROOF_URL_TTL_SEC', function () {
        expect(config('frabrilike.storage.private_url_ttl_seconds'))->toBe(120);
    });

    it('refuses a Manager without payment.view with 403, and an unauthenticated caller with 401 (acceptance 15; test 7)', function () {
        DB::table('permissions')->where('key', 'payment.view')->update(['manager_tier' => 'NO']);

        $this->issueUrl($this->manager, $this->proof->id)->assertForbidden();
        $this->forgetGuards();
        $this->flushHeaders();
        $this->getJson(route('admin.storage.private.url', $this->proof->id))->assertUnauthorized();
    });

    it('lets a Manager who has payment.view get one', function () {
        $this->issueUrl($this->manager, $this->proof->id)->assertOk();
    });

    it('fails closed for a private file whose owner type has no permission mapped (test 7)', function () {
        $this->proof->forceFill(['owner_entity_type' => 'homepage_section'])->save();
        $this->issueUrl($this->admin, $this->proof->id)->assertForbidden();

        $this->proof->forceFill(['owner_entity_type' => null])->save();
        $this->forgetGuards();
        $this->issueUrl($this->admin, $this->proof->id)->assertForbidden();
    });

    it('refuses a public file with NOT_A_PRIVATE_OBJECT (error table)', function () {
        $public = StorageObject::factory()->create();

        $this->issueUrl($this->admin, $public->id)->assertStatus(400)->assertJsonPath('error.code', 'NOT_A_PRIVATE_OBJECT');
    });

    it('answers 404 for an unknown or already deleted file', function () {
        $this->issueUrl($this->admin, '00000000-0000-0000-0000-000000000000')->assertNotFound();

        $this->proof->forceFill(['deleted_at' => now()])->save();
        $this->forgetGuards();
        $this->issueUrl($this->admin, $this->proof->id)->assertNotFound();
    });
});

describe('the file route', function () {
    it('refuses a request with no signature (acceptance 13; test 6)', function () {
        $this->get('/files/private/'.$this->proof->id)->assertForbidden();
    });

    it('refuses a tampered signature and a link for another file', function () {
        $url = app(StorageService::class)->temporaryUrl($this->proof);

        // Always change the first signature character (a fixed '0' left the URL intact 1 time in 16).
        $tampered = preg_replace_callback('/signature=(\w)/', fn ($m) => 'signature='.($m[1] === '0' ? '1' : '0'), $url);
        $this->get($tampered)->assertForbidden();

        $other = app(StorageService::class)->storeImage($this->jpegUpload(), 'private', 'payment', 'order-2', null);
        $this->get(str_replace($this->proof->id, $other->id, $url))->assertForbidden();
    });

    it('answers 404 even with a valid link once the file is deleted', function () {
        $url = app(StorageService::class)->temporaryUrl($this->proof);
        app(StorageService::class)->delete($this->proof);

        $this->get($url)->assertNotFound();
    });

    it('will not serve a public file through the private route', function () {
        $public = StorageObject::factory()->create();
        $url = URL::temporarySignedRoute('files.private', now()->addMinute(), ['objectId' => $public->id]);

        $this->get($url)->assertNotFound();
    });
});

describe('a private file is never public (acceptance 1, 13; test 6)', function () {
    it('lives on a disk that is outside the web root and not served', function () {
        $root = str_replace('\\', '/', (string) config('filesystems.disks.private.root'));

        expect($root)->not->toContain(str_replace('\\', '/', public_path()))
            ->and($root)->not->toBe(str_replace('\\', '/', (string) config('filesystems.disks.public.root')))
            ->and(config('filesystems.disks.private.serve'))->toBeFalse()
            ->and(config('filesystems.links'))->toHaveCount(1); // only the public disk is linked into /storage
    });

    it('has no public URL, and stays off the public disk', function () {
        expect(fn () => app(StorageService::class)->publicUrl($this->proof))->toThrow(InvalidArgumentException::class)
            ->and(Storage::disk('public')->allFiles())->toBe([])
            ->and(Storage::disk('private')->exists($this->proof->object_path))->toBeTrue();
    });

    it('cannot be given a link once it is public, and a public file cannot be given a private link', function () {
        $public = StorageObject::factory()->create();

        expect(fn () => app(StorageService::class)->temporaryUrl($public))->toThrow(App\Exceptions\NotFound::class);
    });
});
