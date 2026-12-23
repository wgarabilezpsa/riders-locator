<native:scroll-view class="flex-1 safe-area bg-theme-background">
    <native:column class="w-full max-w-[560px] self-center gap-4 p-4">
        <native:row class="w-full items-center gap-4 rounded-2xl bg-[#102820] p-5">
            <native:image src="images/riders-locator.png" alt="" class="h-16 w-16 rounded-xl object-cover" />
            <native:text class="flex-1 text-3xl font-bold text-[#F0F6EC]">Wireless setup</native:text>
        </native:row>
        @if ($enabled)
            <native:column class="w-full gap-4 rounded-2xl bg-theme-surface p-5">
                <native:text class="text-theme-on-surface-variant">Use the HTTPS address and key issued to this tablet.</native:text>
                @if ($message !== '')
                    <native:text class="font-medium text-theme-on-surface">{{ $message }}</native:text>
                @endif
                <native:outlined-text-input label="Pilot HTTPS address" keyboard="url" native:model="address" />
                <native:outlined-text-input label="Device key" native:model="deviceKey" secure />
                <native:button label="Connect" ref="pilot-connect" class="min-h-12 w-full" @press="connect" />
            </native:column>
            <native:button label="Use USB pilot" variant="outlined" ref="pilot-usb" @press="useUsb" />
        @else
            <native:text class="text-theme-on-surface-variant">Wireless enrollment is disabled in this build.</native:text>
        @endif
    </native:column>
</native:scroll-view>
