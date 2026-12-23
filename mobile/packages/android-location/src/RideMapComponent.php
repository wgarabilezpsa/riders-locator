<?php

namespace Riders\AndroidLocation;

use Native\Mobile\Edge\Components\Native\NativeBladeComponent;

class RideMapComponent extends NativeBladeComponent
{
    protected bool $isSelfClosing = true;

    protected function elementType(): string
    {
        return 'ride_map';
    }
}
