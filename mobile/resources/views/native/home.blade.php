<native:scroll-view class="flex-1 safe-area bg-theme-background">
    <native:column class="w-full gap-5 p-6">
        <native:text class="text-2xl font-bold text-theme-on-surface">{{ config('app.name') }}</native:text>
        @if (config('rides.pilot_enrollment') || app(\App\Services\RideApi::class)->origin() !== null)
            <native:button label="Private rides" ref="private-rides" @navigate="'/private-ride'" />
        @endif
        <native:text class="text-theme-on-surface-variant">Two-phone location test</native:text>

        @if ($message !== '')
            <native:text class="text-theme-on-surface" ref="test-status">{{ $message }}</native:text>
        @endif

        @if (! $configured)
            <native:text class="text-theme-on-surface-variant">This build needs a test API address.</native:text>
        @elseif (! $connected)
            <native:outlined-text-input label="Run ID" native:model="runId" autocapitalize="characters" ref="run-id" />
            <native:outlined-text-input label="Participant token" native:model="participantToken" secure ref="participant-token" />
            <native:button label="Connect" ref="connect" @press="connect" />
        @else
            @if ($synced)
                <native:text class="text-theme-on-surface-variant">Last synced {{ $syncAge }} s ago</native:text>
                <native:column class="w-full gap-2 rounded-xl bg-theme-surface p-4">
                    <native:text class="text-lg font-bold text-theme-on-surface">Test destination</native:text>
                    @if ($destination !== null)
                        <native:text class="text-theme-on-surface">{{ $destination['label'] }}</native:text>
                        <native:text class="text-theme-on-surface-variant">{{ $destination['latitude'] }}, {{ $destination['longitude'] }}</native:text>
                        @if ($canOpenGuidance)
                            <native:button label="Directions" ref="open-guidance" @press="openGuidance" />
                        @endif
                    @else
                        <native:text class="text-theme-on-surface-variant">No destination shared yet.</native:text>
                    @endif
                </native:column>

                <native:column class="w-full gap-2 rounded-xl bg-theme-surface p-4">
                    <native:text class="text-lg font-bold text-theme-on-surface">Sender location</native:text>
                    @if ($location !== null)
                        <native:text class="text-theme-on-surface">{{ $live ? 'Live' : 'Last seen' }} · {{ $age }} s ago</native:text>
                        <native:text class="text-theme-on-surface-variant">{{ $location['latitude'] }}, {{ $location['longitude'] }}</native:text>
                        <native:text class="text-theme-on-surface-variant">Accuracy {{ round($location['accuracy']) }} m</native:text>
                    @else
                        <native:text class="text-theme-on-surface-variant">{{ $sharing ? 'Location unavailable' : 'Sharing off' }}</native:text>
                    @endif
                </native:column>

                @if ($canSendLocation)
                    @if (in_array($senderState, ['starting', 'active'], true))
                        <native:text class="text-theme-on-surface">{{ $senderState === 'active' ? 'This tablet is sharing GPS.' : 'Starting GPS sharing…' }}</native:text>
                        <native:button label="Stop sharing" ref="stop-sharing" @press="stopSharing" />
                    @elseif ($senderState !== null)
                        <native:text class="text-theme-on-surface-variant">Waiting for the server to confirm the stop.</native:text>
                    @else
                        <native:text class="text-theme-on-surface-variant">{{ $sharing ? 'Starting on this device replaces the current test sender.' : 'Anyone in this test run can see your GPS location while you share.' }}</native:text>
                        <native:button label="{{ $sharing ? 'Share from this device' : 'Start sharing' }}" ref="start-sharing" @press="startSharing" />
                    @endif
                @endif

                <native:outlined-text-input label="Destination label" native:model="label" ref="destination-label" />
                <native:outlined-text-input label="Latitude" native:model="latitude" placeholder="25.033" />
                <native:outlined-text-input label="Longitude" native:model="longitude" placeholder="121.5654" />
                <native:button label="Share destination" ref="share-destination" @press="saveDestination" />
            @endif

            <native:button label="Disconnect" ref="disconnect" @press="disconnect" />
        @endif
    </native:column>
</native:scroll-view>
