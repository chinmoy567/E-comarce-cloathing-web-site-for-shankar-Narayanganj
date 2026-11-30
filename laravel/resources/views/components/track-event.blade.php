{{--
    One-shot page event (spec 18). Renders an inert element; resources/js/analytics.js reads it once on load and calls
    track(). $name comes from the MetaEvent enum, never a literal. $payload may hold contentIds, contents (id and quantity
    only), searchString, contentName, and a server-rendered value and currency for the Pixel copy; the server recomputes
    every value for its own copy, so nothing here is trusted.
--}}
@props(['name', 'payload' => []])
<div hidden aria-hidden="true" data-track-event="{{ $name }}" data-track-payload="{{ json_encode($payload, JSON_UNESCAPED_UNICODE) }}"></div>
