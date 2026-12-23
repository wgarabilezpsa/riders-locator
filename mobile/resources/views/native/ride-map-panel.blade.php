<native:column class="w-full gap-2">
    <native:text class="text-lg font-bold text-theme-on-surface">Ride map</native:text>
    @if ($mapPoints !== [])
        <native:ride-map :points="$mapPoints" key="ride-map-{{ $snapshot->id }}" ref="ride-map" class="w-full overflow-hidden rounded-2xl bg-theme-surface-variant" />
    @else
        <native:text class="rounded-xl bg-theme-surface-variant p-4 text-theme-on-surface-variant">Locations will appear here when the group has a regroup point or a shared position.</native:text>
    @endif
</native:column>
