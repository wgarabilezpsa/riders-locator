<native:column class="w-full gap-2 rounded-2xl bg-theme-surface p-4">
    <native:text class="text-lg font-bold text-theme-on-surface">Riders ({{ count($roster) }}/{{ $snapshot->capacity }})</native:text>
    @foreach ($roster as $rider)
        <native:column class="w-full gap-2 py-2" key="{{ $rider['id'] }}">
            <native:row class="w-full items-center gap-3">
                <native:column class="h-11 w-11 items-center justify-center rounded-full {{ $rider['role'] === 'leader' ? 'bg-theme-primary' : 'bg-theme-surface-variant' }}">
                    <native:text class="font-bold {{ $rider['role'] === 'leader' ? 'text-theme-on-primary' : 'text-theme-on-surface-variant' }}">{{ \Illuminate\Support\Str::upper(\Illuminate\Support\Str::substr($rider['name'], 0, 1)) }}</native:text>
                </native:column>
                <native:column class="flex-1 gap-1">
                    <native:text class="font-bold text-theme-on-surface">{{ $rider['name'] }}{{ $rider['role'] === 'rider' ? '' : ' · '.ucfirst($rider['role']) }}</native:text>
                    <native:text class="text-sm text-theme-on-surface-variant">{{ $rider['status'] }}{{ $rider['position'] === null ? '' : ' · '.$rider['position']['age'].' s ago' }}</native:text>
                    @if ($rider['position'] !== null)
                        <native:text class="text-sm text-theme-on-surface-variant">{{ $rider['position']['approximate'] ? 'Approximate · ' : '' }}{{ $rider['position']['latitude'] }}, {{ $rider['position']['longitude'] }}</native:text>
                    @endif
                </native:column>
                @if ($rider['position'] !== null)
                    <native:button label="Locate" ref="locate-{{ $rider['id'] }}" variant="text" @press="focusRider('{{ $rider['id'] }}')" />
                @endif
            </native:row>
            @if ($canManage && $rider['role'] !== 'leader')
                <native:row class="w-full flex-wrap items-center gap-2">
                    @if ($rider['role'] === 'sweep')
                        <native:button label="Clear sweep" variant="outlined" @press="clearSweep" />
                    @else
                        <native:button label="Assign sweep" variant="outlined" @press="setSweep('{{ $rider['id'] }}')" />
                    @endif
                    <native:button label="Remove {{ $rider['name'] }}" variant="text" ref="remove-{{ $rider['id'] }}" @press="askRemove('{{ $rider['id'] }}')" />
                </native:row>
            @endif
            @unless ($loop->last)
                <native:divider />
            @endunless
        </native:column>
    @endforeach
</native:column>
