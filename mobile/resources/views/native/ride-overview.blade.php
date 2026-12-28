<native:column class="w-full gap-2 rounded-2xl bg-[#102820] p-4">
    <native:row class="w-full flex-wrap items-center gap-3">
        <native:badge label="{{ $snapshot->status === 'active' ? 'Active ride' : 'Lobby' }}" variant="accent" />
        <native:text class="text-sm text-[#B9D8C4]">Last synced {{ $syncAge }} s ago</native:text>
    </native:row>
    <native:text class="text-2xl font-bold text-[#F0F6EC]">{{ $snapshot->title }}</native:text>
    @if ($snapshot->status === 'active')
        <native:column class="w-full gap-3 lg:flex-row lg:items-center">
            <native:column class="gap-1 lg:flex-1">
                <native:text class="font-bold text-[#F0F6EC]">{{ $sharingStatus }}</native:text>
                <native:text class="text-sm text-[#B9D8C4]">{{ $sharingMessage !== '' ? $sharingMessage : 'Everyone in this ride can see your location while you share, even in the background. Stopping GPS leaves your pin visible until you remove it or leave the ride.' }}</native:text>
            </native:column>
            @if ($canStopSharing)
                <native:button label="{{ $sharingPending ? 'Retry stop' : 'Stop sharing' }}" variant="destructive" ref="stop-sharing" class="min-h-12" @press="stopSharing" />
            @endif
            @if ($canStartSharing)
                <native:button label="Start sharing" variant="primary" ref="start-sharing" class="min-h-12" @press="startSharing" />
            @endif
        </native:column>
    @endif
</native:column>
