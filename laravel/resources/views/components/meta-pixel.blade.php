{{--
    The Meta Pixel loader (spec 18, 08-analytics-meta 6.1, 6.7). Included by layouts/storefront only, so back-office pages
    never reach Meta. It publishes the event names (the same MetaEvent enum the server uses) as window.FRABRILIKE_META and,
    only when a pixel is enabled, loads fbevents.js and initialises each Pixel ID. Pixel IDs are public by nature; the
    Conversions API access token exists only on the server and is never passed to a view. With no pixel there is no
    fbq and no third-party script, and the site works normally. No consent banner and no <noscript> image (spec 18, open question 4).
--}}
@php
    try {
        $pixelIds = app(\App\Services\Meta\MetaTargets::class)->publicPixelIds();
    } catch (\Throwable) {
        $pixelIds = []; // analytics must never break a page (6.8)
    }
    $contract = \App\Support\MetaEventContract::forBrowser() + ['pixelIds' => $pixelIds];
@endphp
<script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
window.FRABRILIKE_META = @js($contract);
@if ($pixelIds !== [])
!function(f,b,e,v,n,t,s){if(f.fbq)return;n=f.fbq=function(){n.callMethod?n.callMethod.apply(n,arguments):n.queue.push(arguments)};if(!f._fbq)f._fbq=n;n.push=n;n.loaded=!0;n.version='2.0';n.queue=[];t=b.createElement(e);t.async=!0;t.src=v;s=b.getElementsByTagName(e)[0];s.parentNode.insertBefore(t,s)}(window,document,'script','https://connect.facebook.net/en_US/fbevents.js');
window.FRABRILIKE_META.pixelIds.forEach(function(id){fbq('init',id);});
@endif
</script>
