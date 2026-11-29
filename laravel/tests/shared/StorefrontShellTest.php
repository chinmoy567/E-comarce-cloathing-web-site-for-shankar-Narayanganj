<?php

use App\Services\HealthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

// Spec 01 frontend work and acceptance criteria 9-10.
it('renders the placeholder home page with the Frabrilike identity', function () {
    $this->get('/')
        ->assertOk()
        ->assertSee('<html lang="en">', false)
        ->assertSee('<title>Frabrilike</title>', false)
        ->assertSee('<meta name="viewport" content="width=device-width, initial-scale=1">', false)
        ->assertSee('<meta name="csrf-token"', false)
        ->assertSee('Welcome to Frabrilike')
        ->assertSee('All systems are running.')
        ->assertDontSee('Laravel');
});

it('shows a rendered error message when the database is unavailable', function () {
    $this->mock(HealthService::class)->shouldReceive('check')
        ->andReturn(['status' => 'ok', 'uptimeSeconds' => 0, 'database' => 'unavailable']);

    $this->get('/')->assertOk()->assertSee('We are having trouble connecting right now.');
});

it('renders the 404 page for an unknown web address', function () {
    $this->get('/no-such-page')->assertNotFound()->assertSee('Page not found');
});

it('renders the generic 500 page without exception text on web routes', function () {
    Route::middleware('web')->get('/_test/web-boom', fn () => throw new RuntimeException('boom web-secret'));

    $this->get('/_test/web-boom')
        ->assertStatus(500)
        ->assertSee('Something went wrong')
        ->assertDontSee('boom')
        ->assertDontSee('web-secret');
});

it('never references secrets or connection config from views or scripts', function () {
    $files = collect(File::allFiles(resource_path()))->map->getPathname();

    foreach ($files as $file) {
        $source = File::get($file);
        expect($source)->not->toMatch('/DB_PASSWORD|APP_KEY|config\(\s*[\'"](database|services)\./', $file);
    }
});
