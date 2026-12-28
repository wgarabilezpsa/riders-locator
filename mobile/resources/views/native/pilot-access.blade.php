<native:scroll-view class="flex-1 safe-area bg-theme-background">
    <native:column class="w-full gap-4 p-4 lg:px-8 lg:flex-row lg:items-start">
        <native:column class="gap-4 rounded-2xl bg-[#102820] p-5 lg:flex-1">
            <native:row class="w-full items-center gap-4">
                <native:image src="images/riders-locator.png" alt="" class="h-14 w-14 rounded-xl object-cover" />
                <native:text class="flex-1 text-3xl font-bold text-[#F0F6EC]">Wireless setup</native:text>
            </native:row>
            @if ($enabled)
                <native:button label="Use USB pilot" ref="pilot-usb" class="min-h-12 w-full" @press="useUsb" />
            @endif
        </native:column>
        @if ($enabled)
            <native:column class="gap-4 rounded-2xl bg-theme-surface p-5 lg:flex-1">
                <native:text class="text-xl font-bold text-theme-on-surface">Connect this device</native:text>
                <native:text class="text-theme-on-surface-variant">{{ $enrolled ? 'Leave the key blank to reconnect this device.' : 'Enter the address and single-use key from your ride leader.' }}</native:text>
                @if ($message !== '')
                    <native:text class="font-medium text-theme-on-surface">{{ $message }}</native:text>
                @endif
                <native:outlined-text-input label="Pilot HTTPS address" keyboard="url" native:model="address" ref="pilot-address" />
                <native:outlined-text-input label="12-digit device key" keyboard="number" max-length="12" native:model="deviceKey" secure ref="pilot-key" />
                <native:button label="Connect" ref="pilot-connect" class="min-h-12 w-full" @press="connect" />
            </native:column>
        @else
            <native:text class="text-theme-on-surface-variant">Wireless enrollment is disabled in this build.</native:text>
        @endif
    </native:column>
</native:scroll-view>
