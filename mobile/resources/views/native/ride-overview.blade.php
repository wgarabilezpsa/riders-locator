<native:column class="w-full gap-2 rounded-2xl bg-[#102820] p-4">
    <native:row class="w-full flex-wrap items-center gap-3">
        <native:badge label="{{ $snapshot->status === 'active' ? 'Active ride' : 'Lobby' }}" variant="accent" />
        <native:text class="text-sm text-[#B9D8C4]">Last synced {{ $syncAge }} s ago</native:text>
    </native:row>
    <native:text class="text-2xl font-bold text-[#F0F6EC]">{{ $snapshot->title }}</native:text>
</native:column>
