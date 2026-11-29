@extends('layouts.admin')

@section('title', 'Managers')

@section('content')
    <div class="flex flex-wrap items-center justify-between gap-md">
        <h1 class="text-2xl font-bold text-text-primary">Managers</h1>
        <a href="{{ route('admin.managers.create') }}" class="inline-flex min-h-11 items-center rounded bg-primary px-lg font-semibold text-white hover:bg-primary-hover active:bg-primary-active">Add Manager</a>
    </div>

    @if ($managers->isEmpty())
        <p class="mt-2xl rounded border border-border bg-white p-lg text-text-secondary">No Managers yet. Add one to share the day-to-day work.</p>
    @else
        {{-- Phone: one card per Manager. Desktop: a table. --}}
        <ul class="mt-2xl space-y-sm md:hidden">
            @foreach ($managers as $manager)
                <li>
                    <a href="{{ route('admin.managers.show', $manager->id) }}" class="flex min-h-20 flex-col justify-center rounded border border-border bg-white px-lg py-md">
                        <span class="font-semibold text-text-primary">{{ $manager->user_identifier }}</span>
                        <span class="text-sm {{ $manager->is_active ? 'text-accent' : 'text-error' }}">{{ $manager->is_active ? 'Active' : 'Deactivated' }}</span>
                        <span class="text-sm text-text-secondary">Added {{ $manager->created_at->setTimezone(config('site.timezone', 'Asia/Dhaka'))->format('j M Y') }}</span>
                    </a>
                </li>
            @endforeach
        </ul>

        <div class="mt-2xl hidden overflow-x-auto rounded border border-border bg-white md:block">
            <table class="w-full text-left text-sm">
                <thead class="border-b border-border text-text-secondary">
                    <tr><th scope="col" class="px-lg py-md">User ID</th><th scope="col" class="px-lg py-md">Status</th><th scope="col" class="px-lg py-md">Added</th><th scope="col" class="px-lg py-md"><span class="sr-only">Open</span></th></tr>
                </thead>
                <tbody>
                    @foreach ($managers as $manager)
                        <tr class="border-b border-border last:border-0">
                            <td class="px-lg py-md font-medium text-text-primary">{{ $manager->user_identifier }}</td>
                            <td class="px-lg py-md {{ $manager->is_active ? 'text-accent' : 'text-error' }}">{{ $manager->is_active ? 'Active' : 'Deactivated' }}</td>
                            <td class="px-lg py-md text-text-secondary">{{ $manager->created_at->setTimezone(config('site.timezone', 'Asia/Dhaka'))->format('j M Y') }}</td>
                            <td class="px-lg py-md text-right"><a href="{{ route('admin.managers.show', $manager->id) }}" class="inline-flex min-h-11 items-center font-semibold text-primary hover:underline">Open</a></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <div class="mt-lg">{{ $managers->links() }}</div>
    @endif
@endsection
