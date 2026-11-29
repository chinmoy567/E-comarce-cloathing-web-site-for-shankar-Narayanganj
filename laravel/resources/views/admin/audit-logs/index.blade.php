@extends('layouts.admin')

@section('title', 'Audit log')

@section('content')
    <h1 class="text-2xl font-bold text-text-primary">Audit log</h1>

    <form method="GET" action="{{ route('admin.audit-logs.index') }}" class="mt-lg flex flex-wrap items-end gap-md">
        <div>
            <label for="entity_type" class="block text-sm font-medium text-text-primary">Entity type</label>
            <select id="entity_type" name="entity_type" class="mt-xs block min-h-11 rounded border border-border bg-white px-md focus:border-primary">
                <option value="">All</option>
                @foreach ($entityTypes as $type)
                    <option value="{{ $type }}" @selected($entityType === $type)>{{ $type }}</option>
                @endforeach
            </select>
        </div>
        <button type="submit" class="inline-flex min-h-11 items-center rounded bg-primary px-lg font-semibold text-white hover:bg-primary-hover active:bg-primary-active">Filter</button>
    </form>

    @if ($logs->isEmpty())
        <p class="mt-2xl rounded border border-border bg-white p-lg text-text-secondary">No audit entries match.</p>
    @else
        <div class="mt-2xl overflow-x-auto rounded border border-border bg-white">
            <table class="w-full text-left text-sm">
                <thead class="border-b border-border text-text-secondary">
                    <tr>
                        <th scope="col" class="px-lg py-md">When</th>
                        <th scope="col" class="px-lg py-md">Action</th>
                        <th scope="col" class="px-lg py-md">Entity</th>
                        <th scope="col" class="px-lg py-md">By</th>
                        <th scope="col" class="px-lg py-md">Before</th>
                        <th scope="col" class="px-lg py-md">After</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($logs as $log)
                        <tr class="border-b border-border align-top last:border-0">
                            <td class="whitespace-nowrap px-lg py-md text-text-secondary">{{ $log->created_at->setTimezone(config('site.timezone', 'Asia/Dhaka'))->format('j M Y, g:i a') }}</td>
                            <td class="px-lg py-md font-medium text-text-primary">{{ $log->action }}</td>
                            <td class="px-lg py-md text-text-secondary">{{ $log->entity_type }}</td>
                            <td class="px-lg py-md text-text-secondary">{{ $log->actor?->user_identifier ?? ($log->new_value['actor'] ?? ($log->actor_type->value === 'SYSTEM' ? 'System' : 'Deleted account')) }}</td>
                            <td class="px-lg py-md"><code class="break-all text-xs text-text-secondary">{{ $log->previous_value ? json_encode($log->previous_value) : '' }}</code></td>
                            <td class="px-lg py-md"><code class="break-all text-xs text-text-secondary">{{ $log->new_value ? json_encode($log->new_value) : '' }}</code></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <div class="mt-lg">{{ $logs->links() }}</div>
    @endif
@endsection
