<native:scroll-view class="flex-1 safe-area bg-theme-background">
    <native:column class="w-full gap-4 p-4 lg:px-8">
        @if ($snapshot === null && (! $configured || ! $storageReady || $pendingJoin || $joined))
            <native:row class="w-full items-center gap-4 rounded-2xl bg-[#102820] p-5">
                <native:image src="images/riders-locator.png" alt="" class="h-16 w-16 rounded-xl object-cover" />
                <native:text class="flex-1 text-3xl font-bold text-[#F0F6EC]">Riders' Locator</native:text>
            </native:row>
        @endif

        @if ($message !== '')
            <native:column class="w-full rounded-xl bg-theme-surface-variant p-4">
                <native:text class="text-theme-on-surface-variant" ref="ride-status">{{ $message }}</native:text>
            </native:column>
        @endif

        @if ($needsEnrollment)
            <native:button label="Retry" ref="retry-ride" @press="retry" />
        @elseif (! $configured)
            <native:text class="text-theme-on-surface-variant">Set up the ride service to join your group.</native:text>
        @elseif (! $storageReady)
            <native:button label="Retry" ref="retry-ride" @press="retry" />
        @elseif ($pendingJoin)
            <native:button label="Retry join" ref="retry-ride" @press="retry" />
        @elseif (! $joined)
            <native:column class="w-full gap-4 lg:flex-row lg:items-start">
                <native:column class="gap-4 rounded-2xl bg-[#102820] p-5 lg:flex-1">
                    <native:row class="w-full items-center gap-4">
                        <native:image src="images/riders-locator.png" alt="" class="h-14 w-14 rounded-xl object-cover" />
                        <native:text class="flex-1 text-3xl font-bold text-[#F0F6EC]">Riders' Locator</native:text>
                    </native:row>
                    <native:button label="Lead a ride" variant="primary" ref="leader-rides" class="min-h-12 w-full" @navigate="'/leader-rides'" />
                </native:column>
                <native:column class="gap-4 rounded-2xl bg-theme-surface p-5 lg:flex-1">
                    <native:text class="text-xl font-bold text-theme-on-surface">Join a ride</native:text>
                    <native:text class="text-theme-on-surface-variant">Enter the eight-digit code from your ride leader.</native:text>
                    <native:outlined-text-input label="8-digit ride code" keyboard="number" native:model="rideCode" secure ref="ride-code" />
                    <native:outlined-text-input label="Display name" native:model="displayName" ref="display-name" />
                    <native:button label="Join ride" ref="join-ride" class="min-h-12 w-full" @press="join" />
                </native:column>
            </native:column>
        @else
            @if ($snapshot !== null)
                @include('native.ride-overview')
                <native:column class="w-full gap-4 lg:flex-row lg:items-start" ref="ride-panes">
                    <native:column class="gap-4 lg:flex-1">
                        @if ($snapshot->status === 'active')
                            @include('native.ride-map-panel')
                        @else
                            @include('native.ride-itinerary', ['stops' => $snapshot->stops, 'canEdit' => false, 'isLeader' => false])
                        @endif
                    </native:column>
                    <native:column class="gap-4 lg:flex-1">
                        @if ($snapshot->status === 'active')
                            @include('native.ride-itinerary', ['stops' => $snapshot->stops, 'canEdit' => false, 'isLeader' => false])
                        @endif
                        @include('native.ride-roster', ['canManage' => false])
                    </native:column>
                </native:column>
            @endif
            @if ($message !== '' || $snapshot === null)
                <native:button label="Retry sync" ref="retry-ride" @press="retry" />
            @endif
            @if ($confirmLeaving)
                <native:column class="w-full gap-3 rounded-2xl bg-theme-surface p-4">
                    <native:text class="text-theme-on-surface">Leave this ride? You’ll need a valid code to rejoin.</native:text>
                    <native:button label="Leave ride" variant="destructive" ref="confirm-leave" @press="leave" />
                    <native:button label="Stay in ride" variant="outlined" @press="cancelLeaving" />
                </native:column>
            @else
                <native:button label="Leave ride" variant="text" ref="leave-ride" @press="askToLeave" />
            @endif
        @endif
        @if (config('rides.pilot_enrollment') && $snapshot === null)
            <native:button label="Wireless setup" variant="text" ref="wireless-setup" @navigate="'/pilot-access'" />
        @endif
    </native:column>
</native:scroll-view>
