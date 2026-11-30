{{--
    A report table: a real <table> from md, stacked label/value cards below it (spec 20). It formats what the server sent
    and never sums, ranks or derives a figure.
    Props:
      columns  list of ['key', 'label', 'type' => text|int|money|pct|usage|status, 'sort' => ?url, 'dir' => asc|desc|null]
      rows     list of associative arrays; an optional '_href' makes the first column a link
      caption, emptyText
--}}
@props(['columns', 'rows', 'caption', 'emptyText' => 'No data for this period.'])
@php
    $cell = function (array $col, array $row): string {
        $v = $row[$col['key']] ?? null;

        return match ($col['type'] ?? 'text') {
            'int' => number_format((int) $v),
            'money' => format_bdt($v),
            'pct' => $v === null ? 'Not available' : rtrim(rtrim(number_format((float) $v, 2), '0'), '.').'%',
            'usage' => $row['usageCount'].' / '.($row['usageLimit'] === null ? 'No limit' : $row['usageLimit']),
            'status' => status_label($v),
            default => $v === null || $v === '' ? '—' : (string) $v,
        };
    };
    $right = fn (array $col) => in_array($col['type'] ?? 'text', ['int', 'money', 'pct', 'usage'], true);
@endphp
@if (count($rows) === 0)
    <p class="mt-lg rounded border border-border bg-white p-lg text-text-secondary" data-testid="report-empty">{{ $emptyText }}</p>
@else
    <div class="mt-lg hidden overflow-x-auto rounded border border-border bg-white md:block">
        <table class="w-full text-left text-sm">
            <caption class="sr-only">{{ $caption }}</caption>
            <thead class="border-b border-border text-text-secondary">
                <tr>
                    @foreach ($columns as $col)
                        <th scope="col" class="px-lg py-md {{ $right($col) ? 'text-right' : '' }}" @if (! empty($col['dir'])) aria-sort="{{ $col['dir'] === 'asc' ? 'ascending' : 'descending' }}" @endif>
                            @if (! empty($col['sort']))
                                <a href="{{ $col['sort'] }}" class="inline-flex min-h-11 items-center hover:underline">{{ $col['label'] }}@if (! empty($col['dir']))<span aria-hidden="true">&nbsp;{{ $col['dir'] === 'asc' ? '▲' : '▼' }}</span>@endif</a>
                            @else
                                {{ $col['label'] }}
                            @endif
                        </th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @foreach ($rows as $row)
                    <tr class="border-b border-border last:border-0" data-testid="report-row">
                        @foreach ($columns as $col)
                            @if ($loop->first)
                                <th scope="row" class="px-lg py-md font-medium text-text-primary">
                                    @if (! empty($row['_href']))<a href="{{ $row['_href'] }}" class="inline-flex min-h-11 items-center text-primary hover:underline">{{ $cell($col, $row) }}</a>@else{{ $cell($col, $row) }}@endif
                                </th>
                            @else
                                <td class="px-lg py-md text-text-primary {{ $right($col) ? 'text-right tabular-nums' : '' }}">{{ $cell($col, $row) }}</td>
                            @endif
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    <ul class="mt-lg space-y-md md:hidden" aria-label="{{ $caption }}">
        @foreach ($rows as $row)
            <li class="rounded border border-border bg-white p-lg" data-testid="report-card">
                <dl class="space-y-xs text-sm">
                    @foreach ($columns as $col)
                        <div class="flex justify-between gap-md">
                            <dt class="text-text-secondary">{{ $col['label'] }}</dt>
                            <dd class="text-right font-medium text-text-primary">
                                @if ($loop->first && ! empty($row['_href']))<a href="{{ $row['_href'] }}" class="inline-flex min-h-11 items-center text-primary hover:underline">{{ $cell($col, $row) }}</a>@else{{ $cell($col, $row) }}@endif
                            </dd>
                        </div>
                    @endforeach
                </dl>
            </li>
        @endforeach
    </ul>
@endif
