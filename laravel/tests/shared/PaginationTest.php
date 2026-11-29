<?php

use App\Support\ApiResponse;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Route;
use Tests\shared\Fixtures\FixtureListRequest;

// Spec 01, tests required #7 (11-security-hardening.md §11.4).
beforeEach(function () {
    Route::middleware('api')->get('/api/_test/list', fn (FixtureListRequest $r) => ['data' => [
        'page' => $r->page(), 'pageSize' => $r->pageSize(),
    ]]);
});

it('applies defaults page 1 and pageSize 20', function () {
    $this->getJson('/api/_test/list')->assertOk()->assertExactJson(['data' => ['page' => 1, 'pageSize' => 20]]);
});

it('rejects an out-of-range pageSize', function (int $size) {
    $this->getJson("/api/_test/list?pageSize={$size}")
        ->assertStatus(400)
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonPath('error.details.0.field', 'pageSize');
})->with([0, 101, 500]);

it('rejects page below 1 and unknown query parameters', function () {
    $this->getJson('/api/_test/list?page=0')->assertStatus(400)->assertJsonPath('error.details.0.field', 'page');
    $this->getJson('/api/_test/list?sort=price')->assertStatus(400)->assertJsonPath('error.details.0.field', 'sort');
});

it('builds the pagination block', function () {
    $paginator = new LengthAwarePaginator(['a', 'b'], total: 45, perPage: 20, currentPage: 2);

    expect(ApiResponse::paginated($paginator)->getData(true))->toBe([
        'data' => ['a', 'b'],
        'pagination' => ['page' => 2, 'pageSize' => 20, 'total' => 45, 'totalPages' => 3],
    ]);
});
