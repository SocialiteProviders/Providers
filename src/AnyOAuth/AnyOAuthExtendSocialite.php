<?php

namespace SocialiteProviders\AnyOAuth;

use SocialiteProviders\Manager\SocialiteWasCalled;

class AnyOAuthExtendSocialite
{
    public function handle(SocialiteWasCalled $socialiteWasCalled): void
    {
        $socialiteWasCalled->extendSocialite('anyoauth', Provider::class);
    }
}
