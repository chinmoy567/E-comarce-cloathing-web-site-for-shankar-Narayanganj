<?php

use App\Exceptions\ValidationFailed;
use App\Support\UploadValidator;
use Illuminate\Http\UploadedFile;

/*
| Spec 04 acceptance 11, test 9 (11-security-hardening §11.6): the type comes from the
| file's bytes, not its name or its header.
*/

function upload(string $name, string $bytes, string $clientMime = 'image/png'): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'up');
    file_put_contents($path, $bytes);

    return new UploadedFile($path, $name, $clientMime, null, true);
}

function pngBytes(): string
{
    return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
}

const IMAGES = ['image/jpeg', 'image/png', 'image/webp'];

it('accepts a real PNG and returns the sniffed type', function () {
    $result = UploadValidator::validate(upload('photo.png', pngBytes()), IMAGES, 1_000_000);

    expect($result)->toMatchArray(['mime' => 'image/png', 'extension' => 'png']);
});

it('accepts a real JPEG under the size cap (acceptance 11)', function () {
    $jpeg = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00\xFF\xD9";

    expect(UploadValidator::validate(upload('a.JPG', $jpeg, 'image/jpeg'), IMAGES, 1_000_000)['mime'])->toBe('image/jpeg');
});

it('rejects a .png file whose bytes are a PHP script (acceptance 11)', function () {
    UploadValidator::validate(upload('shell.png', '<?php system($_GET["c"]);'), IMAGES, 1_000_000);
})->throws(ValidationFailed::class);

it('rejects an SVG even if the caller allowlists it', function () {
    $svg = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>';

    UploadValidator::validate(upload('x.svg', $svg, 'image/svg+xml'), [...IMAGES, 'image/svg+xml'], 1_000_000);
})->throws(ValidationFailed::class);

it('rejects HTML dressed as an image', function () {
    UploadValidator::validate(upload('page.png', '<html><body>hi</body></html>'), IMAGES, 1_000_000);
})->throws(ValidationFailed::class);

it('rejects a real PNG with the wrong extension', function () {
    UploadValidator::validate(upload('photo.jpg', pngBytes()), IMAGES, 1_000_000);
})->throws(ValidationFailed::class, 'extension');

it('rejects a real PNG whose declared Content-Type disagrees', function () {
    UploadValidator::validate(upload('photo.png', pngBytes(), 'image/jpeg'), IMAGES, 1_000_000);
})->throws(ValidationFailed::class);

it('rejects an oversize file', function () {
    UploadValidator::validate(upload('photo.png', pngBytes()), IMAGES, 10);
})->throws(ValidationFailed::class);

it('rejects an empty file', function () {
    UploadValidator::validate(upload('photo.png', ''), IMAGES, 1000);
})->throws(ValidationFailed::class);

it('never uses the caller filename as a storage name', function () {
    expect(UploadValidator::storageName('png'))->toMatch('/^[0-9a-f-]{36}\.png$/');
});
