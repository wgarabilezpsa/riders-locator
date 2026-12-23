<native:column class="w-full gap-3 rounded-2xl bg-theme-surface p-4">
    <native:text class="text-lg font-bold text-theme-on-surface">Ride invite</native:text>
    @if ($code !== null)
        <native:text class="select-text rounded-xl bg-theme-surface-variant p-3 text-2xl font-mono text-theme-on-surface-variant">{{ $code }}</native:text>
        <native:button label="Copy ride code" ref="copy-code" @press="copyInvite" />
    @elseif ($inviteActive)
        <native:text class="text-sm text-theme-on-surface-variant">An invite is active. Replace it to copy a new code.</native:text>
    @endif
    <native:row class="w-full flex-wrap gap-2">
        <native:button label="{{ $inviteActive ? 'Replace ride code' : 'Issue ride code' }}" variant="outlined" ref="replace-code" @press="replaceInvite" />
        @if ($inviteActive)
            <native:button label="Revoke ride code" variant="text" ref="revoke-code" @press="revokeInvite" />
        @endif
    </native:row>
</native:column>
