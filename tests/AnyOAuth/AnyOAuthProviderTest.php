<?php

namespace SocialiteProviders\Tests\AnyOAuth;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Request;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use SocialiteProviders\AnyOAuth\Provider;
use SocialiteProviders\Manager\Config;
use SocialiteProviders\Tests\TestCase;

class AnyOAuthProviderTest extends TestCase
{
    private const VERIFIER = 'vvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvv';

    protected function provider(): string
    {
        return Provider::class;
    }

    /**
     * @param  array<int, Response>  $responses
     * @param  array<string, mixed>  $config
     */
    private function configured(?Request $request = null, array $responses = [], array $config = []): Provider
    {
        /** @var Provider $provider */
        $provider = $this->makeProvider($request, $responses);

        $provider->setConfig(new Config(
            static::CLIENT_ID,
            static::CLIENT_SECRET,
            static::REDIRECT_URI,
            $config
        ));

        return $provider;
    }

    /**
     * A provider backed by a Guzzle client that records every request it sends.
     *
     * @param  array<int, Response>  $responses
     * @param  array<int, array<string, mixed>>  $history
     */
    private function recording(Provider $provider, array $responses, array &$history): Provider
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($history));

        $provider->setHttpClient(new Client(['handler' => $stack]));

        return $provider;
    }

    public function test_redirect_targets_the_authorize_endpoint_with_state_and_pkce(): void
    {
        $request = $this->makeRequestWithSession();

        $url = $this->configured($request)->redirect()->getTargetUrl();

        $this->assertStringStartsWith('https://api.anyoauth.com/authorize?', $url);

        $params = $this->queryParams($url);
        $verifier = $request->session()->get('code_verifier');

        $this->assertSame(static::CLIENT_ID, $params['client_id']);
        $this->assertSame(static::REDIRECT_URI, $params['redirect_uri']);
        $this->assertSame('code', $params['response_type']);
        $this->assertSame('google', $params['provider']);
        $this->assertSame($request->session()->get('state'), $params['state']);
        $this->assertNotEmpty($params['state']);
        $this->assertSame('S256', $params['code_challenge_method']);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $params['code_challenge']);
        $this->assertSame(
            rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            $params['code_challenge']
        );
    }

    public function test_redirect_uses_configured_provider_and_base_url(): void
    {
        $request = $this->makeRequestWithSession();

        $url = $this->configured($request, [], [
            'base_url' => 'https://auth.example.test/',
            'provider' => 'github',
        ])->redirect()->getTargetUrl();

        $this->assertStringStartsWith('https://auth.example.test/authorize?', $url);
        $this->assertSame('github', $this->queryParams($url)['provider']);
    }

    public function test_per_request_provider_and_base_url_override_config(): void
    {
        $request = $this->makeRequestWithSession();

        $url = $this->configured($request, [], [
            'base_url' => 'https://auth.example.test',
            'provider' => 'email',
        ])
            ->provider('github')
            ->baseUrl('http://localhost:8787/')
            ->redirect()
            ->getTargetUrl();

        $this->assertStringStartsWith('http://localhost:8787/authorize?', $url);
        $this->assertSame('github', $this->queryParams($url)['provider']);
    }

    public function test_loopback_base_url_is_allowed_in_config(): void
    {
        $request = $this->makeRequestWithSession();

        $url = $this->configured($request, [], [
            'base_url' => 'http://127.0.0.1:8787',
        ])->redirect()->getTargetUrl();

        $this->assertStringStartsWith('http://127.0.0.1:8787/authorize?', $url);
    }

    public function test_email_is_a_supported_provider(): void
    {
        $request = $this->makeRequestWithSession();

        $url = $this->configured($request, [], ['provider' => 'email'])->redirect()->getTargetUrl();

        $this->assertSame('email', $this->queryParams($url)['provider']);
    }

    public function test_invalid_provider_in_config_is_rejected(): void
    {
        $request = $this->makeRequestWithSession();

        $this->expectException(InvalidArgumentException::class);

        $this->configured($request, [], ['provider' => 'saml'])->redirect();
    }

    public function test_invalid_provider_override_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->configured()->provider('saml');
    }

    public function test_non_https_base_url_is_rejected(): void
    {
        $request = $this->makeRequestWithSession();

        $this->expectException(InvalidArgumentException::class);

        $this->configured($request, [], ['base_url' => 'http://api.example.com'])->redirect();
    }

    public function test_base_url_with_a_path_is_rejected(): void
    {
        $request = $this->makeRequestWithSession();

        $this->expectException(InvalidArgumentException::class);

        $this->configured($request, [], ['base_url' => 'https://api.example.com/v1'])->redirect();
    }

    public function test_invalid_base_url_override_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->configured()->baseUrl('http://api.example.com');
    }

    public function test_full_authenticate_flow_exchanges_code_and_maps_profile(): void
    {
        $request = $this->makeRequestWithSession(
            ['code' => 'auth-code', 'state' => 'state-value'],
            ['state' => 'state-value', 'code_verifier' => self::VERIFIER]
        );

        $history = [];
        $provider = $this->recording($this->configured($request), [
            new Response(200, ['Content-Type' => 'application/json'], $this->fixture('token.json')),
            new Response(200, ['Content-Type' => 'application/json'], $this->fixture('user.json')),
        ], $history);

        $user = $provider->user();

        $tokenResponse = $this->fixtureJson('token.json');

        $this->assertSame($tokenResponse['access_token'], $user->token);
        $this->assertSame(900, $user->expiresIn);
        $this->assertNull($user->refreshToken);
        $this->assertSame('usr_7f3c2a91b4d84e6fa0c5d2e1b9a84730', $user->getId());
        $this->assertSame('janedoe', $user->getNickname());
        $this->assertSame('Jane Doe', $user->getName());
        $this->assertSame('jane@example.com', $user->getEmail());
        $this->assertSame('https://lh3.googleusercontent.com/a/jane-doe', $user->getAvatar());
        $this->assertSame($this->fixtureJson('user.json'), $user->getRaw());
        $this->assertCount(2, $history);

        $tokenRequest = $history[0]['request'];
        $this->assertSame('POST', $tokenRequest->getMethod());
        $this->assertSame('https://api.anyoauth.com/v1/token', (string) $tokenRequest->getUri());
        $this->assertSame('application/json', $tokenRequest->getHeaderLine('Accept'));

        parse_str((string) $tokenRequest->getBody(), $tokenBody);
        $this->assertSame('authorization_code', $tokenBody['grant_type']);
        $this->assertSame(static::CLIENT_ID, $tokenBody['client_id']);
        $this->assertSame(static::CLIENT_SECRET, $tokenBody['client_secret']);
        $this->assertSame('auth-code', $tokenBody['code']);
        $this->assertSame(static::REDIRECT_URI, $tokenBody['redirect_uri']);
        $this->assertSame(self::VERIFIER, $tokenBody['code_verifier']);
        $this->assertArrayNotHasKey('provider', $tokenBody);

        $profileRequest = $history[1]['request'];
        $this->assertSame('GET', $profileRequest->getMethod());
        $this->assertSame('https://api.anyoauth.com/v1/profile', (string) $profileRequest->getUri());
        $this->assertSame('Bearer '.$tokenResponse['access_token'], $profileRequest->getHeaderLine('Authorization'));
        $this->assertSame('application/json', $profileRequest->getHeaderLine('Accept'));
    }

    public function test_custom_base_url_and_provider_are_used_for_token_and_profile(): void
    {
        $request = $this->makeRequestWithSession(
            ['code' => 'auth-code', 'state' => 'state-value'],
            ['state' => 'state-value', 'code_verifier' => self::VERIFIER]
        );

        $history = [];
        $provider = $this->recording($this->configured($request, [], [
            'base_url' => 'https://auth.example.test',
            'provider' => 'github',
        ]), [
            new Response(200, ['Content-Type' => 'application/json'], $this->fixture('token.json')),
            new Response(200, ['Content-Type' => 'application/json'], $this->fixture('user.json')),
        ], $history);

        $user = $provider->user();

        $this->assertSame('usr_7f3c2a91b4d84e6fa0c5d2e1b9a84730', $user->getId());
        $this->assertSame('https://auth.example.test/v1/token', (string) $history[0]['request']->getUri());
        $this->assertSame('https://auth.example.test/v1/profile', (string) $history[1]['request']->getUri());

        parse_str((string) $history[0]['request']->getBody(), $tokenBody);
        $this->assertArrayNotHasKey('provider', $tokenBody);
    }

    public function test_user_can_be_fetched_from_an_access_token(): void
    {
        $history = [];
        $provider = $this->recording($this->configured(null, [], [
            'base_url' => 'https://auth.example.test',
        ]), [
            new Response(200, ['Content-Type' => 'application/json'], $this->fixture('user.json')),
        ], $history);

        $user = $provider->userFromToken('access-token');

        $this->assertSame('usr_7f3c2a91b4d84e6fa0c5d2e1b9a84730', $user->getId());
        $this->assertSame('access-token', $user->token);
        $this->assertSame('https://auth.example.test/v1/profile', (string) $history[0]['request']->getUri());
        $this->assertSame('Bearer access-token', $history[0]['request']->getHeaderLine('Authorization'));
    }

    public function test_nullable_profile_fields_map_to_null(): void
    {
        $history = [];
        $provider = $this->recording($this->configured(null, [], [
            'provider' => 'email',
        ]), [
            new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
                'subject'         => 'usr_email_only',
                'provider'        => 'email',
                'providerSubject' => 'jane@example.com',
                'name'            => null,
                'username'        => null,
                'email'           => 'jane@example.com',
                'emailVerified'   => true,
                'avatarUrl'       => null,
            ])),
        ], $history);

        $user = $provider->userFromToken('access-token');

        $this->assertSame('usr_email_only', $user->getId());
        $this->assertNull($user->getNickname());
        $this->assertNull($user->getName());
        $this->assertSame('jane@example.com', $user->getEmail());
        $this->assertNull($user->getAvatar());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function invalidProfiles(): array
    {
        return [
            'non-JSON body'         => ['not json'],
            'JSON scalar'           => ['"profile"'],
            'missing subject'       => ['{"email":"jane@example.com"}'],
            'non-string subject'    => ['{"subject":12345}'],
            'null subject'          => ['{"subject":null}'],
        ];
    }

    #[DataProvider('invalidProfiles')]
    public function test_invalid_profile_throws_a_runtime_exception(string $body): void
    {
        $history = [];
        $provider = $this->recording($this->configured(null, [], []), [
            new Response(200, ['Content-Type' => 'application/json'], $body),
        ], $history);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('AnyOAuth returned an invalid profile');

        $provider->userFromToken('access-token');
    }
}
