<?php

use App\Models\AuditLog;
use App\Models\StorageObject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ImageHelpers;
use Tests\Support\StaffHelpers;

/*
| Spec 06: category image upload and clear (routes + can:category.manage), and the cleanup
| when a category is deleted.
*/

uses(RefreshDatabase::class, StaffHelpers::class, ImageHelpers::class);

beforeEach(function () {
    $this->fakeDisks();
    $this->admin = User::factory()->admin()->create(['is_system_admin' => true, 'must_change_password' => false]);
    $this->manager = User::factory()->create(['created_by' => $this->admin->id, 'must_change_password' => false]);
    $this->category = $this->newCategory();
    $this->json = ['Accept' => 'application/json'];
});

it('stores the image, points the category at it and registers the file', function () {
    $res = $this->asStaff($this->admin)->withHeaders($this->json)
        ->post(route('admin.catalogue.categories.image.store', $this->category->id), ['file' => $this->jpegUpload(900, 900)])->assertCreated();

    $object = StorageObject::query()->firstOrFail();
    expect($res->json('data.imageUrl'))->toBe('/storage/'.$object->object_path)
        ->and($this->category->fresh()->image_url)->toBe('/storage/'.$object->object_path)
        ->and([$object->owner_entity_type, $object->owner_entity_id, $object->visibility->value])->toBe(['category', $this->category->id, 'PUBLIC'])
        ->and(Storage::disk('public')->exists($object->object_path))->toBeTrue();
});

it('replaces the image with a new file and removes the old one', function () {
    foreach ([1, 2] as $_) {
        $this->forgetGuards();
        $this->asStaff($this->admin)->withHeaders($this->json)
            ->post(route('admin.catalogue.categories.image.store', $this->category->id), ['file' => $this->jpegUpload(900, 900)])->assertCreated();
    }

    $live = StorageObject::query()->whereNull('deleted_at')->get();
    expect($live)->toHaveCount(1)->and(StorageObject::query()->whereNotNull('deleted_at')->count())->toBe(1)
        ->and($this->category->fresh()->image_url)->toBe('/storage/'.$live[0]->object_path)
        ->and(collect($this->diskFiles())->every(fn ($f) => str_starts_with(basename($f), pathinfo($live[0]->object_path, PATHINFO_FILENAME))))->toBeTrue();
});

it('clears the image and deletes the file', function () {
    $this->asStaff($this->admin)->withHeaders($this->json)->post(route('admin.catalogue.categories.image.store', $this->category->id), ['file' => $this->jpegUpload()])->assertCreated();
    $this->forgetGuards();

    $this->asStaff($this->admin)->withHeaders($this->json)->delete(route('admin.catalogue.categories.image.destroy', $this->category->id))
        ->assertOk()->assertJsonPath('data.imageUrl', null);

    expect($this->category->fresh()->image_url)->toBeNull()->and($this->diskFiles())->toBe([])
        ->and(StorageObject::query()->whereNull('deleted_at')->count())->toBe(0);
});

it('rejects a bad file and leaves the category untouched', function () {
    $this->asStaff($this->admin)->withHeaders($this->json)
        ->post(route('admin.catalogue.categories.image.store', $this->category->id), ['file' => $this->upload('x.png', '<?php echo 1;')])
        ->assertStatus(400)->assertJsonPath('error.code', 'UNSUPPORTED_FILE_TYPE');

    expect($this->category->fresh()->image_url)->toBeNull()->and($this->diskFiles())->toBe([]);
});

it('leaves no file behind when saving the category fails after the write', function () {
    App\Models\Category::saving(fn () => throw new RuntimeException('db down'));
    $this->withoutExceptionHandling();

    expect(fn () => $this->asStaff($this->admin)->withHeaders($this->json)
        ->post(route('admin.catalogue.categories.image.store', $this->category->id), ['file' => $this->jpegUpload()]))->toThrow(RuntimeException::class);

    expect($this->diskFiles())->toBe([])->and(StorageObject::query()->count())->toBe(0);
});

it('answers 404 for an unknown category', function () {
    $this->asStaff($this->admin)->withHeaders($this->json)
        ->post(route('admin.catalogue.categories.image.store', '00000000-0000-0000-0000-000000000000'), ['file' => $this->jpegUpload()])->assertNotFound();
});

it('checks category.manage on both routes (test 13)', function () {
    $this->asStaff($this->manager)->withHeaders($this->json)->post(route('admin.catalogue.categories.image.store', $this->category->id), ['file' => $this->jpegUpload()])->assertCreated();

    DB::table('permissions')->where('key', 'category.manage')->update(['manager_tier' => 'NO']);
    $this->forgetGuards();
    $this->asStaff($this->manager)->withHeaders($this->json)->post(route('admin.catalogue.categories.image.store', $this->category->id), ['file' => $this->jpegUpload()])->assertForbidden();
    $this->forgetGuards();
    $this->asStaff($this->manager)->withHeaders($this->json)->delete(route('admin.catalogue.categories.image.destroy', $this->category->id))->assertForbidden();

    $this->forgetGuards();
    $this->flushHeaders();
    $this->postJson(route('admin.catalogue.categories.image.store', $this->category->id))->assertUnauthorized();
});

it('writes an audit row naming the actor for an upload and a clear', function () {
    $this->asStaff($this->admin)->withHeaders($this->json)->post(route('admin.catalogue.categories.image.store', $this->category->id), ['file' => $this->jpegUpload()]);
    $this->forgetGuards();
    $this->asStaff($this->admin)->withHeaders($this->json)->delete(route('admin.catalogue.categories.image.destroy', $this->category->id));

    $rows = AuditLog::query()->where('entity_type', 'category')->where('entity_id', $this->category->id)->get();
    expect($rows->pluck('action')->sort()->values()->all())->toBe(['category_image_cleared', 'category_image_uploaded'])
        ->and($rows->pluck('actor_user_id')->unique()->all())->toBe([$this->admin->id]);
});

it('removes the stored image when the category is deleted', function () {
    $this->asStaff($this->admin)->withHeaders($this->json)->post(route('admin.catalogue.categories.image.store', $this->category->id), ['file' => $this->jpegUpload()]);

    $this->category->delete();

    expect($this->diskFiles())->toBe([]);
});
