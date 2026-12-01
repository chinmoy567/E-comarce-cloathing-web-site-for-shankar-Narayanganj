<?php

use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

// Spec 23 acceptance 1 (Step 24): the head of each storefront page matches what the old Next.js page declared
// (frontend/src/app/**/page.tsx): the same title, meta description and canonical URL. Pages the old site marked noindex stay
// noindex; login, register and the cart were indexable there and are now noindex on purpose.
dataset('old pages', [
    ['/products', 'Shop | Frabrilike', 'Browse our collection of fashion and clothing', '/products'],
    ['/cart', 'Shopping Cart | Frabrilike', 'Review your shopping cart', '/cart'],
    ['/orders/lookup', 'Find Your Order | Frabrilike', 'Look up your order using your Order Number and phone number', '/orders/lookup'],
    ['/track-order', 'Track Order | Frabrilike', 'Track your parcel with the Order ID or Tracking ID from the courier.', '/track-order'],
    ['/auth/login', 'Login | Frabrilike', 'Log in to your Frabrilike account', '/auth/login'],
    ['/auth/register', 'Sign Up | Frabrilike', 'Create a new Frabrilike account', '/auth/register'],
    ['/auth/forgot-password', 'Forgot Password | Frabrilike', 'Reset your Frabrilike account password', '/auth/forgot-password'],
]);

it('declares the same title, description and canonical as the old page', function (string $path, string $title, string $description, string $canonicalPath) {
    $html = $this->get($path)->assertOk()->getContent();

    expect($html)->toContain('<title>'.$title.'</title>')
        ->toContain('<meta name="description" content="'.$description.'">')
        ->toContain('<link rel="canonical" href="'.site_url(ltrim($canonicalPath, '/')).'">');
})->with('old pages');
