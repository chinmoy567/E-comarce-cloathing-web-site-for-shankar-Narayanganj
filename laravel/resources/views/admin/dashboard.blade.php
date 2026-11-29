@extends('layouts.admin')

@section('title', 'Dashboard')

@section('content')
    <h1 class="text-2xl font-bold text-text-primary">Dashboard</h1>
    <p class="mt-sm text-text-secondary">Signed in as {{ $currentStaff['userIdentifier'] }} ({{ ucfirst(strtolower($currentStaff['role'])) }}).</p>

    <ul class="mt-2xl grid gap-md md:grid-cols-2">
        @can('user.manager.create')
            <li><a href="{{ route('admin.managers.index') }}" class="flex min-h-11 flex-col rounded border border-border bg-white p-lg hover:border-primary">
                <span class="font-semibold text-text-primary">Managers</span>
                <span class="text-sm text-text-secondary">Create Manager accounts and choose what they can do.</span>
            </a></li>
        @endcan
        @can('audit.view')
            <li><a href="{{ route('admin.audit-logs.index') }}" class="flex min-h-11 flex-col rounded border border-border bg-white p-lg hover:border-primary">
                <span class="font-semibold text-text-primary">Audit log</span>
                <span class="text-sm text-text-secondary">Who changed what, and when.</span>
            </a></li>
        @endcan
    </ul>

    @cannot('user.manager.create')
        @cannot('audit.view')
            <p class="mt-2xl rounded border border-border bg-white p-lg text-sm text-text-secondary">
                More tools will appear here as they are added to the back office.
            </p>
        @endcannot
    @endcannot
@endsection
