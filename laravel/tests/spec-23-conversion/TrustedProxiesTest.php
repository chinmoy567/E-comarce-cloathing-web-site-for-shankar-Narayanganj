<?php

use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\Route;

/*
| Spec 23 O-5: client IP behind Cloudflare. The setting is read from config at boot.
*/

it('parses TRUSTED_PROXIES into a list and defaults to none', function () {
    expect(config('frabrilike.trusted_proxies'))->toBe([]);
});

it('reads the real client IP from X-Forwarded-For only from a trusted proxy', function () {
    Route::get('/_ip-probe', fn () => request()->ip());

    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.5'])->withHeaders(['X-Forwarded-For' => '203.0.113.9'])
        ->get('/_ip-probe')->assertSee('10.0.0.5');

    TrustProxies::at(['10.0.0.5']);
    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.5'])->withHeaders(['X-Forwarded-For' => '203.0.113.9'])
        ->get('/_ip-probe')->assertSee('203.0.113.9');
    TrustProxies::at([]);
});

it('configures the r2 disk as a private path-style S3 disk on a custom endpoint', function () {
    $disk = config('filesystems.disks.r2');

    expect($disk['driver'])->toBe('s3')->and($disk['use_path_style_endpoint'])->toBeTrue()
        ->and($disk['region'])->toBe('auto')->and($disk['visibility'])->toBe('private');
    expect(class_exists(League\Flysystem\AwsS3V3\AwsS3V3Adapter::class))->toBeTrue();
});
