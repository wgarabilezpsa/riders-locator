@if ($snapshot->checkpoint !== null)
    <native:row class="w-full items-center gap-4 rounded-2xl bg-theme-surface p-4">
        <native:column class="h-12 w-12 items-center justify-center rounded-xl bg-theme-accent">
            <native:icon name="flag" size="24" class="text-theme-on-accent" />
        </native:column>
        <native:column class="flex-1 gap-1">
            <native:text class="text-sm font-medium text-theme-on-surface-variant">Regroup point</native:text>
            <native:text class="text-xl font-bold text-theme-on-surface">{{ $snapshot->checkpoint['label'] }}</native:text>
            <native:text class="text-theme-on-surface-variant">{{ ($snapshot->checkpoint['address'] ?? null) ?: $snapshot->checkpoint['latitude'].', '.$snapshot->checkpoint['longitude'] }}</native:text>
        </native:column>
    </native:row>
@endif
