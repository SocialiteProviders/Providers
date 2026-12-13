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
            'mixed' => [
                'base_url'      => 'https://mixed.test',
                'client_id'     => 'mixed-client',
                'client_secret' => 'mixed-secret',
                'redirect'      => 'https://app.test/mixed/callback',
                'scopes'        => ['openid profile', 'profile groups'],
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

    public function test_list_items_holding_several_scopes_are_requested_once(): void
    {
        $this->assertSame(['openid', 'profile', 'groups'], Socialite::driver('oidc_mixed')->getScopes());
    }

    public function test_fluent_scopes_still_extend_a_string_config(): void
    {
        $driver = Socialite::driver('oidc_string')->scopes(['offline_access']);

        $this->assertSame(['openid', 'profile', 'groups', 'offline_access'], $driver->getScopes());
    }
}
