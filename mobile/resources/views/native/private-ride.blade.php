<native:scroll-view class="flex-1 safe-area bg-theme-background">
    <native:column class="w-full gap-5 p-6">
        <native:text class="text-2xl font-bold text-theme-on-surface">{{ $snapshot?->title ?? 'Private rides' }}</native:text>
        @if ($message !== '')
            <native:text class="text-theme-on-surface" ref="ride-status">{{ $message }}</native:text>
        @endif

        @if (! $configured)
            <native:text class="text-theme-on-surface-variant">This build needs a private ride API address.</native:text>
        @elseif (! $storageReady)
            <native:button label="Retry" ref="retry-ride" @press="retry" />
        @elseif ($pendingJoin)
            <native:button label="Retry join" ref="retry-ride" @press="retry" />
        @elseif (! $joined)
            <native:outlined-text-input label="Ride code" native:model="rideCode" secure ref="ride-code" />
            <native:outlined-text-input label="Display name" native:model="displayName" ref="display-name" />
            <native:button label="Join ride" ref="join-ride" @press="join" />
        @else
            @if ($snapshot !== null)
                <native:text class="text-theme-on-surface-variant">{{ $snapshot->status === 'lobby' ? 'Lobby' : 'Active ride' }} · Last synced {{ $syncAge }} s ago</native:text>
                @if ($snapshot->checkpoint !== null)
                    <native:column class="w-full gap-1 rounded-xl bg-theme-surface p-4">
                        <native:text class="text-lg font-bold text-theme-on-surface">Regroup point</native:text>
                        <native:text>{{ $snapshot->checkpoint['label'] }}</native:text>
                        <native:text class="text-theme-on-surface-variant">{{ $snapshot->checkpoint['address'] ?? ($snapshot->checkpoint['latitude'].', '.$snapshot->checkpoint['longitude']) }}</native:text>
                    </native:column>
                @endif
                <native:column class="w-full gap-3">
                    <native:text class="text-lg font-bold text-theme-on-surface">Riders ({{ count($roster) }}/20)</native:text>
                    @foreach ($roster as $rider)
                        <native:column class="w-full gap-1 rounded-xl bg-theme-surface p-4" key="{{ $rider['id'] }}">
                            <native:text class="font-bold text-theme-on-surface">{{ $rider['name'] }}{{ $rider['role'] === 'rider' ? '' : ' · '.ucfirst($rider['role']) }}</native:text>
                            <native:text class="text-theme-on-surface-variant">{{ $rider['status'] }}{{ $rider['position'] === null ? '' : ' · '.$rider['position']['age'].' s ago' }}</native:text>
                            @if ($rider['position'] !== null)
                                <native:text class="text-theme-on-surface-variant">{{ $rider['position']['approximate'] ? 'Approximate · ' : '' }}{{ $rider['position']['latitude'] }}, {{ $rider['position']['longitude'] }}</native:text>
                            @endif
                        </native:column>
                    @endforeach
                </native:column>
            @endif
            @if ($message !== '' || $snapshot === null)
                <native:button label="Retry sync" ref="retry-ride" @press="retry" />
            @endif
            @if ($confirmLeaving)
                <native:text class="text-theme-on-surface">Leave this ride? You’ll need a valid code to rejoin.</native:text>
                <native:button label="Leave ride" ref="confirm-leave" @press="leave" />
                <native:button label="Stay in ride" variant="outlined" @press="cancelLeaving" />
            @else
                <native:button label="Leave ride" variant="outlined" ref="leave-ride" @press="askToLeave" />
            @endif
        @endif
    </native:column>
</native:scroll-view>
