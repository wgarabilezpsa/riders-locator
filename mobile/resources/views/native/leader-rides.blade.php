<native:scroll-view class="flex-1 safe-area bg-theme-background">
    <native:column class="w-full max-w-[1120px] self-center gap-4 p-4">
        @if ($snapshot === null)
            <native:row class="w-full items-center gap-4 rounded-2xl bg-[#102820] p-5">
                <native:image src="images/riders-locator.png" alt="" class="h-16 w-16 rounded-xl object-cover" />
                <native:text class="flex-1 text-3xl font-bold text-[#F0F6EC]">{{ $signedIn ? 'Your rides' : 'Lead a ride' }}</native:text>
            </native:row>
        @endif
        @if ($message !== '')
            <native:column class="w-full rounded-xl bg-theme-surface-variant p-4">
                <native:text class="text-theme-on-surface-variant" ref="leader-status">{{ $message }}</native:text>
            </native:column>
        @endif

        @if (! $configured)
            <native:text class="text-theme-on-surface-variant">Set up the ride service to lead a ride.</native:text>
        @elseif (! $storageReady)
            <native:button label="Retry" @press="retry" />
        @elseif (! $signedIn)
            <native:column class="w-full max-w-[560px] self-center gap-4 rounded-2xl bg-theme-surface p-5">
                <native:text class="text-xl font-bold text-theme-on-surface">Leader sign-in</native:text>
                <native:outlined-text-input label="Leader email" keyboard="email" native:model="email" />
                <native:outlined-text-input label="Password" native:model="password" secure />
                <native:button label="Sign in" ref="leader-login" class="min-h-12 w-full" @press="signIn" />
            </native:column>
        @elseif (! $inRide)
            @if ($rides !== [])
                <native:column class="w-full gap-2 rounded-2xl bg-theme-surface p-4">
                    @foreach ($rides as $entry)
                        <native:button label="{{ $entry['title'] }} · {{ ucfirst($entry['status']) }}" variant="outlined" @press="open('{{ $entry['id'] }}')" />
                    @endforeach
                </native:column>
            @endif
            @if ($message !== '')
                <native:button label="Refresh rides" variant="outlined" @press="retry" />
            @endif
            <native:column class="w-full gap-4 lg:flex-row lg:items-start">
                <native:column class="gap-4 rounded-2xl bg-theme-surface p-5 lg:flex-1">
                    <native:text class="text-xl font-bold text-theme-on-surface">Ride details</native:text>
                    <native:outlined-text-input label="Ride title" native:model="title" />
                    <native:outlined-text-input label="Your display name" native:model="displayName" />
                    <native:select label="Ride mode" :options="['Scooter', 'Motorcycle']" native:model="mode" />
                </native:column>
                <native:column class="gap-4 rounded-2xl bg-theme-surface p-5 lg:flex-1">
                    <native:text class="text-xl font-bold text-theme-on-surface">Regroup point</native:text>
                    <native:outlined-text-input label="Place name" native:model="checkpoint" />
                    <native:outlined-text-input label="Latitude" native:model="latitude" />
                    <native:outlined-text-input label="Longitude" native:model="longitude" />
                    <native:button label="Create ride" ref="leader-create" class="min-h-12 w-full" @press="create" />
                </native:column>
            </native:column>
            <native:button label="Sign out" variant="text" ref="leader-logout" @press="signOut" />
        @else
            @if ($snapshot !== null)
                @include('native.ride-overview')
                @if ($snapshot->status === 'lobby')
                    <native:button label="Start ride" ref="start-ride" class="min-h-12 w-full" @press="start" />
                @else
                    <native:button label="{{ $canManage ? 'Hide ride controls' : 'Manage ride' }}" variant="outlined" ref="manage-ride" @press="toggleManagement" />
                @endif
                @if ($pendingAction !== null)
                    <native:column class="w-full gap-3 rounded-2xl bg-theme-surface-variant p-4">
                        <native:text class="text-theme-on-surface">{{ $pendingAction === 'remove' ? 'Remove this rider and revoke the current code?' : 'End the ride for everyone?' }}</native:text>
                        <native:button label="{{ $pendingAction === 'remove' ? 'Remove rider' : 'End ride for everyone' }}" variant="destructive" ref="confirm-ride-change" @press="confirm" />
                        <native:button label="Cancel" variant="outlined" @press="cancel" />
                    </native:column>
                @endif
                <native:column class="w-full gap-4 lg:flex-row lg:items-start" ref="ride-panes">
                    <native:column class="gap-4 lg:flex-1">
                        @if ($snapshot->status === 'active')
                            @include('native.ride-map-panel')
                        @else
                            @include('native.ride-checkpoint')
                        @endif
                        @if ($canManage)
                            @include('native.leader-invite')
                        @endif
                    </native:column>
                    <native:column class="gap-4 lg:flex-1">
                        @if ($snapshot->status === 'active')
                            @include('native.ride-checkpoint')
                        @endif
                        @include('native.ride-roster')
                    </native:column>
                </native:column>
                @if ($canManage)
                    <native:button label="End ride" variant="text" ref="end-ride" @press="askEnd" />
                @endif
            @else
                <native:button label="Retry sync" @press="retry" />
            @endif
            <native:button label="Your rides" variant="text" @press="showRides" />
        @endif
    </native:column>
</native:scroll-view>
