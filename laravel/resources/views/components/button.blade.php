<button {{ $attributes->merge(['type' => 'submit', 'x-bind:disabled' => 'busy']) }}
        class="inline-flex min-h-11 w-full items-center justify-center rounded bg-primary px-lg font-semibold text-white hover:bg-primary-hover active:bg-primary-active disabled:opacity-60">
    {{ $slot }}
</button>