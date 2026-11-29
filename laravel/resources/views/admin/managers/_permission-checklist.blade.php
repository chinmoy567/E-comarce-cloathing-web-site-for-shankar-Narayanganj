{{--
    Only ASSIGNED-tier permissions can be given to a Manager. Operational ones come
    first, then the administrative ones (06-rbac §5.17). A permission the signed-in
    Admin does not hold is disabled, with the reason; the server enforces the same rule.
    Expects: $assignable (collection), $granted (list of keys).
--}}
<input type="hidden" name="permissions[]" value="">

@foreach ([false => 'Operational', true => 'Administrative'] as $administrative => $heading)
    @php($group = $assignable->where('administrative', $administrative))
    @if ($group->isNotEmpty())
        <fieldset class="mt-lg">
            <legend class="text-sm font-semibold text-text-primary">{{ $heading }}</legend>
            <div class="mt-sm space-y-xs">
                @foreach ($group as $permission)
                    @php($checked = in_array($permission['key'], old('permissions', $granted), true))
                    <label class="flex min-h-11 items-center gap-md {{ $permission['held'] ? '' : 'opacity-60' }}">
                        <input type="checkbox" name="permissions[]" value="{{ $permission['key'] }}" class="size-5 accent-primary"
                               @checked($checked) @disabled(! $permission['held'] && ! $checked)>
                        <span class="text-sm text-text-primary">
                            {{ $permission['label'] }} <span class="text-text-tertiary">({{ $permission['key'] }})</span>
                            @unless ($permission['held'])
                                <span class="block text-text-secondary">You do not hold this permission, so you cannot grant it.</span>
                            @endunless
                        </span>
                    </label>
                @endforeach
            </div>
        </fieldset>
    @endif
@endforeach

@error('permissions')<p role="alert" class="mt-sm text-sm text-error">{{ $message }}</p>@enderror
