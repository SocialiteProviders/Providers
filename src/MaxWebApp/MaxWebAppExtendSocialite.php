<?php

namespace SocialiteProviders\MaxWebApp;

use SocialiteProviders\Manager\SocialiteWasCalled;

class MaxWebAppExtendSocialite
{
    /**
     * Register the provider.
     */
    public function handle(SocialiteWasCalled $socialiteWasCalled): void
    {
        $socialiteWasCalled->extendSocialite('maxwebapp', Provider::class);
    }
}
