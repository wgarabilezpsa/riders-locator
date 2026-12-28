<native:column class="w-full gap-3 rounded-2xl bg-theme-surface p-4">
    <native:text class="text-xl font-bold text-theme-on-surface">Ride stops ({{ count($stops) }})</native:text>
    @foreach ($stops as $index => $stop)
        <native:column class="w-full gap-2 py-1" key="stop-{{ $index }}">
            <native:row class="w-full items-center gap-3">
                <native:column class="h-11 w-11 items-center justify-center rounded-full {{ $index === ($snapshot === null ? 0 : $snapshot->currentStop) ? 'bg-theme-accent' : 'bg-theme-surface-variant' }}">
                    <native:text class="font-bold text-theme-on-surface">{{ $index + 1 }}</native:text>
                </native:column>
                <native:column class="flex-1 gap-1">
                    <native:text class="font-bold text-theme-on-surface">{{ $stop['label'] }}</native:text>
                    @if ($index === ($snapshot === null ? 0 : $snapshot->currentStop))
                        <native:text class="text-sm text-theme-primary">{{ $snapshot?->status === 'active' ? 'Current regroup point' : 'First stop' }}</native:text>
                    @elseif (($snapshot === null || $snapshot->currentStop !== null) && $index === ($snapshot?->currentStop ?? 0) + 1)
                        <native:text class="text-sm text-theme-primary">Next stop</native:text>
                    @endif
                    @if (! empty($stop['address']))
                        <native:text class="text-sm text-theme-on-surface-variant">{{ $stop['address'] }}</native:text>
                    @endif
                </native:column>
            </native:row>
            @if ($canEdit)
                <native:row class="w-full flex-wrap gap-2">
                    @if ($index > 0)
                        <native:button variant="text" label="Move up" ref="up-{{ $index }}" @press="moveStop({{ $index }}, -1)" />
                    @endif
                    @if ($index < count($stops) - 1)
                        <native:button variant="text" label="Move down" ref="down-{{ $index }}" @press="moveStop({{ $index }}, 1)" />
                    @endif
                    @if ($snapshot === null || count($stops) > 1)
                        <native:button variant="text" label="Remove" ref="remove-stop-{{ $index }}" @press="removeStop({{ $index }})" />
                    @endif
                </native:row>
            @elseif ($isLeader && $index !== $snapshot->currentStop)
                <native:button variant="outlined" label="{{ $snapshot->currentStop !== null && $index === $snapshot->currentStop + 1 ? 'Advance to this stop' : 'Set regroup point' }}" ref="select-stop-{{ $index }}" @press="selectStop({{ $index }})" />
            @endif
        </native:column>
    @endforeach
    @if ($canEdit && count($stops) < 20)
        @if ($plannerMessage !== '')
            <native:text class="text-theme-on-surface-variant">{{ $plannerMessage }}</native:text>
        @endif
        @if ($preview !== null)
            <native:text class="font-bold text-theme-on-surface">{{ $preview['label'] }}</native:text>
            <native:text class="text-theme-on-surface-variant">Move the map to place the crosshair on your stop.</native:text>
            <native:ride-map :points="[$preview]" key="preview-{{ $preview['id'] }}" class="w-full overflow-hidden rounded-2xl" />
            <native:button label="Add stop" ref="add-stop" @press="addStop" />
            <native:button label="Cancel" variant="text" @press="resetPlace" />
        @else
            <native:outlined-text-input label="Place name or address" native:model="place" />
            <native:row class="w-full flex-wrap gap-2">
                <native:button label="Search" ref="search-places" @press="searchPlaces" />
                <native:button label="Choose on map" variant="outlined" ref="choose-map" @press="chooseOnMap" />
            </native:row>
            @foreach ($results as $index => $result)
                <native:button label="{{ $result['address'] ?: $result['label'] }}" variant="outlined" ref="result-{{ $index }}" @press="previewPlace({{ $index }})" />
            @endforeach
        @endif
    @endif
</native:column>
