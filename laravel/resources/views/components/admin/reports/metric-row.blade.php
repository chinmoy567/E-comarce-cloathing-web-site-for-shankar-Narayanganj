{{-- Cards scroll sideways on a phone (60% wide, snapping) and form a grid from md. --}}
<div {{ $attributes->class(['mt-lg flex snap-x gap-md overflow-x-auto pb-sm md:grid md:grid-cols-3 md:overflow-visible lg:grid-cols-4']) }}>
    {{ $slot }}
</div>
