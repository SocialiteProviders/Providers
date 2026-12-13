<?php

namespace SocialiteProviders\Tests\OpenIDConnect\Feature;

use Laravel\Socialite\Facades\Socialite;
use SocialiteProviders\Tests\OpenIDConnect\TestCase;

class ConfiguredScopesTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        $app['config']->set('oidc.connections', [
            'string' => [
                'base_url'      => 'https://string.test',
                'client_id'     => 'string-client',
                'client_secret' => 'string-secret',
                'redirect'      => 'https://app.test/string/callback',
                'scopes'        => 'openid profile groups',
            ],
            'list' => [
                'base_url'      => 'https://list.test',
                'client_id'     => 'list-client',
                'client_secret' => 'list-secret',
                'redirect'      => 'https://app.test/list/callback',
                'scopes'        => ['openid', 'profile', 'groups'],
            ],
        ]);
    }

    // Socialite also hands the configured scopes to scopes() when it builds the driver.
    public function test_scopes_configured_as_a_string_are_requested_once(): void
    {
        $this->assertSame(['openid', 'profile', 'groups'], Socialite::driver('oidc_string')->getScopes());
    }

    public function test_scopes_configured_as_a_list_are_requested_once(): void
    {
        $this->assertSame(['openid', 'profile', 'groups'], Socialite::driver('oidc_list')->getScopes());
    }

    public function test_fluent_scopes_still_extend_a_string_config(): void
    {
        $driver = Socialite::driver('oidc_string')->scopes(['offline_access']);

        $this->assertSame(['openid', 'profile', 'groups', 'offline_access'], $driver->getScopes());
    }
}
