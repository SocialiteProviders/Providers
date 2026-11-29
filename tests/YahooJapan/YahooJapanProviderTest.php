<?php

namespace SocialiteProviders\Tests\YahooJapan;

use Laravel\Socialite\Contracts\User;
use GuzzleHttp\Psr7\Response;
use SocialiteProviders\Tests\TestCase;
use SocialiteProviders\YahooJapan\Provider;

class YahooJapanProviderTest extends TestCase
{
    protected function provider(): string
    {
        return Provider::class;
    }

    public function test_redirect_targets_the_authorize_endpoint(): void
    {
        $request = $this->makeRequestWithSession();

        $url = $this->makeProvider($request)->stateless()->scopes(['profile', 'email'])->redirect()->getTargetUrl();

        $this->assertStringStartsWith('https://auth.login.yahoo.co.jp/yconnect/v2/authorization?', $url);

        $params = $this->queryParams($url);

        $this->assertSame('openid profile email', $params['scope']);
        $this->assertSame('S256', $params['code_challenge_method']);
        $this->assertSame(static::CLIENT_ID, $params['client_id']);
        $this->assertSame(static::REDIRECT_URI, $params['redirect_uri']);
        $this->assertSame('code', $params['response_type']);
    }

    public function test_user_is_mapped_from_the_api_response(): void
    {
        $user = $this->userFromFixture('user.json');

        $this->assertSame('KVNE5DZLWIY4Y57TRDLURJOOEU', $user->getId());
        $this->assertSame('白鷺栞', $user->getName());
        $this->assertSame('shiori.shirasagi@example.com', $user->getEmail());
        $this->assertSame('栞', $user->given_name);
        $this->assertSame('白鷺', $user->family_name);
        $this->assertTrue($user->email_verified);
        $this->assertSame('access-token', $user->token);
    }

    public function test_unverified_email_is_mapped_to_false(): void
    {
        $user = $this->userFromFixture('user_email_unverified.json');

        $this->assertSame('KVNE5DZLWIY4Y57TRDLURJOOEU', $user->getId());
        $this->assertSame('白鷺栞', $user->getName());
        $this->assertSame('shiori.shirasagi@example.com', $user->getEmail());
        $this->assertSame('栞', $user->given_name);
        $this->assertSame('白鷺', $user->family_name);
        $this->assertFalse($user->email_verified);
        $this->assertSame('access-token', $user->token);
    }

    public function test_missing_fields_are_null(): void
    {
        $user = $this->userFromFixture('user_only_openid_scope.json');

        $this->assertSame('KVNE5DZLWIY4Y57TRDLURJOOEU', $user->getId());
        $this->assertNull($user->getName());
        $this->assertNull($user->getEmail());
        $this->assertNull($user->given_name);
        $this->assertNull($user->family_name);
        $this->assertNull($user->email_verified);
        $this->assertSame('access-token', $user->token);
    }

    private function userFromFixture(string $name): User
    {
        $responses = [
            new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
                'access_token' => 'access-token',
            ])),
            new Response(200, ['Content-Type' => 'application/json'], $this->fixture($name)),
        ];

        $request = $this->makeRequestWithSession(['code' => 'code', 'state' => 'state']);

        return $this->makeProvider($request, $responses)->stateless()->user();
    }
}
