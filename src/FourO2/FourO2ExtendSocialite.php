<?php

namespace SocialiteProviders\FourO2;

use SocialiteProviders\Manager\SocialiteWasCalled;

class FourO2ExtendSocialite
{
    public function handle(SocialiteWasCalled $socialiteWasCalled): void
    {
        $socialiteWasCalled->extendSocialite('4o2', Provider::class);
    }
}
