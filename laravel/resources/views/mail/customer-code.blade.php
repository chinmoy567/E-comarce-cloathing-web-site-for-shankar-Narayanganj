{{ $heading }}

{{ $line }}
@if ($code)

Your code: {{ $code }}

It expires in {{ config('frabrilike.otp.ttl_minutes') }} minutes and works once. Never share it with anyone.
@endif
@if ($link)

{{ $link }}
@endif

If you did not ask for this, ignore this email.

{{ config('site.name') }} - {{ config('site.domain') }}
