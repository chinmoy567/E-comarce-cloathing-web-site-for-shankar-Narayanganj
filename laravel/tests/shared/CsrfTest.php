<?php

use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Route;

// Spec 01, tests required #9. Laravel skips CSRF checks while unit testing,
// so this binds a variant that enforces it, proving the web group runs it.
class EnforcedCsrf extends ValidateCsrfToken
{
    protected function runningUnitTests()
    {
        return false;
    }
}

beforeEach(function () {
    $this->app->bind(ValidateCsrfToken::class, EnforcedCsrf::class);
    Route::middleware('web')->post('/_test/form', fn () => 'saved');
});

it('rejects a web POST without a CSRF token with 419', function () {
    $this->post('/_test/form', ['name' => 'x'])->assertStatus(419);
});

it('accepts a web POST with a valid CSRF token', function () {
    $this->withSession(['_token' => 'known-token'])
        ->post('/_test/form', ['_token' => 'known-token'])
        ->assertOk();
});
