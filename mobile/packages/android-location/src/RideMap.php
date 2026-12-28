<?php

namespace Riders\AndroidLocation;

use Native\Mobile\Edge\Element;

class RideMap extends Element
{
    protected string $type = 'ride_map';

    public function applyAttributes(array $attrs): void
    {
        $this->setProp('points', json_encode($attrs['points'] ?? [], JSON_INVALID_UTF8_SUBSTITUTE));
        $this->setProp('focus', $attrs['focus'] ?? '');
        $this->setProp('focusVersion', (string) ($attrs['focus-version'] ?? $attrs['focusVersion'] ?? 0));
    }
}
