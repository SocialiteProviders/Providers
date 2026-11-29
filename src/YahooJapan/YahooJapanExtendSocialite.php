<?php

namespace SocialiteProviders\YahooJapan;

use SocialiteProviders\Manager\SocialiteWasCalled;

class YahooJapanExtendSocialite
{
    public function handle(SocialiteWasCalled $socialiteWasCalled): void
    {
        $socialiteWasCalled->extendSocialite('yahoojapan', Provider::class);
    }
}
