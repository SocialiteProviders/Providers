<?php

namespace SocialiteProviders\Tripletex;

use SocialiteProviders\Manager\SocialiteWasCalled;

class TripletexExtendSocialite
{
    public function handle(SocialiteWasCalled $socialiteWasCalled): void
    {
        $socialiteWasCalled->extendSocialite('tripletex', Provider::class);
    }
}
