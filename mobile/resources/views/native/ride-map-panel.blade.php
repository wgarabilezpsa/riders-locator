<native:column class="w-full gap-2">
    @if ($snapshot->checkpoint !== null)
        <native:column class="w-full gap-2 rounded-2xl bg-theme-surface p-4">
            <native:text class="text-sm text-theme-primary">Regroup point</native:text>
            <native:text class="text-xl font-bold text-theme-on-surface">{{ $snapshot->checkpoint['label'] }}</native:text>
            <native:text class="text-theme-on-surface-variant">{{ $snapshot->checkpoint['address'] ?? $snapshot->checkpoint['latitude'].', '.$snapshot->checkpoint['longitude'] }}</native:text>
            <native:button label="Directions" ref="regroup-directions" @press="directions" />
        </native:column>
    @endif
    @if ($placeMessage !== '')
        <native:text class="text-theme-on-surface">{{ $placeMessage }}</native:text>
    @endif
    @if ($pinDraft !== null)
        <native:column class="w-full gap-3 rounded-2xl bg-theme-surface p-4">
            <native:outlined-text-input label="Pin label" native:model="pinLabel" />
            @if (isset($pinDraft['kind']))
                <native:ride-map :points="[$pinDraft]" key="pin-picker-{{ $pinDraft['id'] }}" class="w-full overflow-hidden rounded-2xl" />
            @elseif (isset($pinDraft['latitude']))
                <native:text class="text-theme-on-surface">{{ $pinDraft['latitude'] }}, {{ $pinDraft['longitude'] }}</native:text>
            @endif
            <native:row class="w-full flex-wrap gap-2">
                <native:button label="Choose on map" ref="pick-pin" variant="outlined" @press="pickPin" />
                <native:button label="Use my location" ref="pin-location" variant="outlined" @press="usePinLocation" />
            </native:row>
            <native:button label="Share pin" ref="save-pin" @press="savePin" />
            <native:button label="Cancel" variant="text" @press="cancelPin" />
        </native:column>
    @else
        <native:button label="{{ $ownPin === null ? 'Drop a pin' : 'Edit my pin' }}" ref="edit-pin" variant="outlined" @press="editPin" />
    @endif
    <native:text class="text-lg font-bold text-theme-on-surface">Ride map</native:text>
    @if ($mapPoints !== [])
        <native:ride-map :points="$mapPoints" :focus="$mapFocus" :focus-version="$focusVersion" key="ride-map-{{ $snapshot->id }}" ref="ride-map" class="w-full overflow-hidden rounded-2xl bg-theme-surface-variant" />
    @else
        <native:text class="rounded-xl bg-theme-surface-variant p-4 text-theme-on-surface-variant">Locations will appear here when the group has a regroup point or a shared position.</native:text>
    @endif
    @foreach ($snapshot->pins as $pin)
        <native:column class="w-full gap-2 rounded-2xl bg-theme-surface p-4" key="pin-{{ $pin['id'] }}">
            <native:text class="font-bold text-theme-on-surface">{{ $pin['label'] }}</native:text>
            <native:text class="text-theme-on-surface-variant">{{ $pin['author'] ?? 'Member pin' }} · {{ $pin['latitude'] }}, {{ $pin['longitude'] }}</native:text>
            <native:row class="w-full flex-wrap gap-2">
                <native:button label="Directions" ref="directions-{{ $pin['id'] }}" @press="directions('{{ $pin['id'] }}')" />
                @if ($isLeader && isset($pin['revision']))
                    <native:button label="Set regroup point" ref="promote-{{ $pin['id'] }}" variant="outlined" @press="promotePin('{{ $pin['id'] }}')" />
                @endif
                @if ($isLeader || $ownPin === $pin)
                    <native:button label="Remove pin" ref="remove-pin-{{ $pin['id'] }}" variant="text" @press="removePin('{{ $pin['id'] }}')" />
                @endif
            </native:row>
        </native:column>
    @endforeach
</native:column>
