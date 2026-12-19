<?php

namespace SocialiteProviders\Tests\Microsoft;

use Firebase\JWT\JWT;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Laravel\Socialite\Two\InvalidStateException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use SocialiteProviders\Manager\Config;
use SocialiteProviders\Manager\OAuth2\User;
use SocialiteProviders\Microsoft\MicrosoftAvatarSize;
use SocialiteProviders\Microsoft\Provider;
use SocialiteProviders\Tests\TestCase;

class MicrosoftProviderTest extends TestCase
{
    private const AVATAR_URL = 'https://graph.microsoft.com/v1.0/me/photo/$value';

    private const DEFAULT_AVATAR_URL = 'https://graph.microsoft.com/v1.0/me/photos/648x648/$value';

    private static array $rsaKeys = [];

    /**
     * The requests sent by the provider, as recorded by Guzzle's history middleware.
     *
     * @var array<int, array{request: RequestInterface, options: array<string, mixed>}>
     */
    private array $history = [];

    protected function setUp(): void
    {
        parent::setUp();

        Cache::swap(new Repository(new ArrayStore));
    }

    protected function tearDown(): void
    {
        Cache::clearResolvedInstances();

        parent::tearDown();
    }

    protected function provider(): string
    {
        return Provider::class;
    }

    public function test_validate_id_token_is_an_additional_config_key(): void
    {
        $this->assertContains('validate_id_token', Provider::additionalConfigKeys());
    }

    public function test_user_returns_graph_profile_when_id_token_kid_is_unresolvable(): void
    {
        $idToken = $this->encodeToken($this->idTokenClaims([
            'roles'  => ['Admin'],
            'groups' => ['group-1'],
        ]), 'missing-kid');

        $provider = $this->callbackProvider($idToken, [
            $this->jwk('other-kid'),
        ]);
        $user = $provider->stateless()->user();

        $this->assertSame('microsoft-user-id', $user->getId());
        $this->assertSame('Microsoft User', $user->getName());
        $this->assertSame('microsoft.user@example.com', $user->getEmail());
        $this->assertNull($user->roles);
        $this->assertNull($user->groups);
        // The mocked responses are used up, so validating again would fail here.
        $this->assertNull($provider->getClaims());
        $this->assertSame([], $provider->getRoles());
    }

    public function test_is_consumer_tenant_throws_when_id_token_kid_is_unresolvable(): void
    {
        $provider = $this->callbackProvider($this->encodeToken($this->idTokenClaims(), 'missing-kid'), [
            $this->jwk('other-kid'),
        ]);
        $provider->stateless()->user();

        $this->expectException(InvalidStateException::class);

        $provider->isConsumerTenant();
    }

    public function test_is_consumer_tenant_detects_personal_accounts(): void
    {
        $tenant = Provider::MS_ENTRA_CONSUMER_TENANT_ID;
        $provider = $this->callbackProvider($this->encodeToken($this->idTokenClaims([
            'iss' => "https://login.microsoftonline.com/{$tenant}/v2.0",
            'tid' => $tenant,
        ]), 'kid-1'), [$this->jwk('kid-1')]);
        $provider->stateless()->user();

        $this->assertTrue($provider->isConsumerTenant());
    }

    public function test_tenant_request_is_skipped_when_id_token_kid_is_unresolvable(): void
    {
        $idToken = $this->encodeToken($this->idTokenClaims(), 'missing-kid');

        // No response is queued for /organization, so requesting it would fail.
        $user = $this->callbackProvider($idToken, [
            $this->jwk('other-kid'),
        ], ['include_tenant_info' => true])->stateless()->user();

        $this->assertSame('microsoft-user-id', $user->getId());
        $this->assertNull($user->tenant);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function invalidClaims(): array
    {
        return [
            'wrong audience' => [['aud' => 'another-client'], 'aud on id_token does not match'],
            'wrong issuer'   => [['iss' => 'https://evil.example.com'], 'iss on id_token does not match'],
            'expired'        => [['exp' => time() - 3600], 'Expired token'],
        ];
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    #[DataProvider('invalidClaims')]
    public function test_invalid_claims_still_abort_the_sign_in(array $claims, string $message): void
    {
        $idToken = $this->encodeToken($this->idTokenClaims($claims), 'kid-1');

        $this->expectException(InvalidStateException::class);
        $this->expectExceptionMessage($message);

        $this->callbackProvider($idToken, [$this->jwk('kid-1')])->stateless()->user();
    }

    public function test_bad_signature_still_aborts_the_sign_in(): void
    {
        [$header, , $signature] = explode('.', $this->encodeToken($this->idTokenClaims(), 'kid-1'));
        $payload = JWT::urlsafeB64Encode(json_encode($this->idTokenClaims(['roles' => ['Admin']])));

        $this->expectException(InvalidStateException::class);
        $this->expectExceptionMessage('Signature verification failed');

        $this->callbackProvider("{$header}.{$payload}.{$signature}", [$this->jwk('kid-1')])->stateless()->user();
    }

    public function test_jwks_outage_still_aborts_the_sign_in(): void
    {
        $provider = $this->callbackProvider($this->encodeToken($this->idTokenClaims(), 'kid-1'), []);
        $provider->setHttpClient($this->makeHttpClient([
            new Response(200, [], json_encode([
                'access_token' => 'access-token',
                'id_token'     => $this->encodeToken($this->idTokenClaims(), 'kid-1'),
            ])),
            new Response(200, [], $this->fixture('user.json')),
            new Response(200, [], json_encode($this->discoveryDocument())),
            new Response(503),
        ]));

        $this->expectException(InvalidStateException::class);
        $this->expectExceptionMessage('503 Service Unavailable');

        $provider->stateless()->user();
    }

    public function test_strict_validate_id_token_still_throws_when_kid_is_unresolvable(): void
    {
        $idToken = $this->encodeToken($this->idTokenClaims(), 'missing-kid');

        $this->expectException(InvalidStateException::class);
        $this->expectExceptionMessage('"kid" invalid');
        $this->expectExceptionMessage('kid=missing-kid');
        $this->expectExceptionMessage('jwks_uri=https://login.microsoftonline.com/common/discovery/v2.0/keys');
        $this->expectExceptionMessage('available_kids=other-kid');

        $this->callbackProvider($idToken, [
            $this->jwk('other-kid'),
        ], ['validate_id_token' => true])->stateless()->user();
    }

    public function test_valid_id_token_still_exposes_roles_and_groups(): void
    {
        $idToken = $this->encodeToken($this->idTokenClaims([
            'roles'  => ['Admin'],
            'groups' => ['group-1'],
        ]), 'kid-1');

        $user = $this->callbackProvider($idToken, [
            $this->jwk('kid-1'),
        ])->stateless()->user();

        $this->assertSame(['Admin'], $user->roles);
        $this->assertSame(['group-1'], $user->groups);
    }

    /**
     * @param  array<int, array<string, string>>  $jwks
     * @param  array<string, mixed>  $config
     */
    private function callbackProvider(string $idToken, array $jwks, array $config = []): Provider
    {
        $request = $this->makeRequest(['code' => 'auth-code', 'state' => 'state']);

        /** @var Provider $provider */
        $provider = $this->makeProvider($request, [
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'access_token' => 'access-token',
                'token_type'   => 'Bearer',
                'expires_in'   => 3600,
                'id_token'     => $idToken,
            ])),
            new Response(200, ['Content-Type' => 'application/json'], $this->fixture('user.json')),
            new Response(200, ['Content-Type' => 'application/json'], json_encode($this->discoveryDocument())),
            // Unknown-kid path refreshes JWKS once; queue the same document twice.
            new Response(200, ['Content-Type' => 'application/json'], json_encode(['keys' => $jwks])),
            new Response(200, ['Content-Type' => 'application/json'], json_encode(['keys' => $jwks])),
        ]);

        $provider->setConfig(new Config(
            static::CLIENT_ID,
            static::CLIENT_SECRET,
            static::REDIRECT_URI,
            $config
        ));

        return $provider;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function idTokenClaims(array $overrides = []): array
    {
        return array_merge([
            'iss' => 'https://login.microsoftonline.com/tenant-123/v2.0',
            'tid' => 'tenant-123',
            'aud' => static::CLIENT_ID,
            'sub' => 'microsoft-user-id',
            'exp' => time() + 3600,
            'iat' => time(),
        ], $overrides);
    }

    /**
     * @return array<string, mixed>
     */
    private function discoveryDocument(): array
    {
        return [
            'issuer'                                => 'https://login.microsoftonline.com/{tenantid}/v2.0',
            'jwks_uri'                              => 'https://login.microsoftonline.com/common/discovery/v2.0/keys',
            'id_token_signing_alg_values_supported' => ['RS256'],
        ];
    }

    /**
     * @return array{private: string, n: string, e: string}
     */
    private static function rsaKey(): array
    {
        if (static::$rsaKeys === []) {
            $resource = openssl_pkey_new([
                'private_key_bits' => 2048,
                'private_key_type' => OPENSSL_KEYTYPE_RSA,
            ]);

            openssl_pkey_export($resource, $privatePem);
            $details = openssl_pkey_get_details($resource);

            static::$rsaKeys = [
                'private' => $privatePem,
                'n'       => rtrim(strtr(base64_encode($details['rsa']['n']), '+/', '-_'), '='),
                'e'       => rtrim(strtr(base64_encode($details['rsa']['e']), '+/', '-_'), '='),
            ];
        }

        return static::$rsaKeys;
    }

    /**
     * @return array<string, string>
     */
    private function jwk(string $kid): array
    {
        $key = static::rsaKey();

        return [
            'kty' => 'RSA',
            'use' => 'sig',
            'alg' => 'RS256',
            'kid' => $kid,
            'n'   => $key['n'],
            'e'   => $key['e'],
        ];
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    private function encodeToken(array $claims, string $kid): string
    {
        return JWT::encode($claims, static::rsaKey()['private'], 'RS256', $kid);
    }

    private function providerWithAvatar(MockHandler $mock): Provider
    {
        /** @var Provider $provider */
        $provider = $this->makeProvider();
        $provider->setConfig(new Config(
            static::CLIENT_ID,
            static::CLIENT_SECRET,
            static::REDIRECT_URI,
            ['include_avatar' => true]
        ));
        $provider->setHttpClient(new Client(['handler' => HandlerStack::create($mock)]));

        return $provider;
    }

    public function test_avatar_is_included_when_requested(): void
    {
        $mock = new MockHandler([
            new Response(200, ['Content-Type' => 'application/json'], $this->fixture('user.json')),
            new Response(200, ['Content-Type' => 'image/jpeg'], 'jpeg-bytes'),
        ]);

        $user = $this->providerWithAvatar($mock)->userFromToken('access-token');

        $this->assertSame('microsoft-user-id', $user->getId());
        $this->assertSame('data:image/jpeg;base64,'.base64_encode('jpeg-bytes'), $user->getAvatar());
    }

    public function test_avatar_is_not_fetched_by_default(): void
    {
        $user = $this->providerWith([
            new Response(200, ['Content-Type' => 'application/json'], $this->fixture('user.json')),
        ])->userFromToken('access-token');

        $this->assertSame(User::class, $user::class);
        $this->assertNull($user->getAvatar());
        $this->assertCount(1, $this->history);
    }

    /**
     * @return array<string, array{0: array<string, string>, 1: string}>
     */
    public static function avatarContentTypes(): array
    {
        return [
            'missing header'         => [[], 'image/jpeg'],
            'header with parameters' => [['Content-Type' => 'image/gif; charset=binary'], 'image/gif'],
        ];
    }

    /**
     * @param  array<string, string>  $headers
     */
    #[DataProvider('avatarContentTypes')]
    public function test_avatar_data_url_takes_the_mime_type_from_the_response(array $headers, string $mimeType): void
    {
        $user = $this->providerWith([
            new Response(200, ['Content-Type' => 'application/json'], $this->fixture('user.json')),
            new Response(200, $headers, 'bytes'),
        ], ['include_avatar' => true])->userFromToken('access-token');

        $this->assertSame('data:'.$mimeType.';base64,'.base64_encode('bytes'), $user->getAvatar());
    }

    /**
     * @return array<string, array{0: Response|ConnectException}>
     */
    public static function failedAvatarResponses(): array
    {
        return [
            'graph outage (502)' => [
                new Response(502),
            ],
            'network error' => [
                new ConnectException('Connection timed out', new Request('GET', self::AVATAR_URL)),
            ],
            'empty body' => [
                new Response(200, ['Content-Type' => 'image/jpeg'], ''),
            ],
        ];
    }

    #[DataProvider('failedAvatarResponses')]
    public function test_failed_avatar_request_does_not_break_the_sign_in(Response|ConnectException $avatarResponse): void
    {
        $mock = new MockHandler([
            new Response(200, ['Content-Type' => 'application/json'], $this->fixture('user.json')),
            $avatarResponse,
        ]);

        $user = $this->providerWithAvatar($mock)->userFromToken('access-token');

        $this->assertSame('microsoft-user-id', $user->getId());
        $this->assertSame('microsoft.user@example.com', $user->getEmail());
        $this->assertNull($user->getAvatar());
        $this->assertSame(0, $mock->count());
    }

    public function test_failed_avatar_request_is_ignored_when_http_errors_are_disabled(): void
    {
        $user = $this->providerWith([
            new Response(200, ['Content-Type' => 'application/json'], $this->fixture('user.json')),
            new Response(404, ['Content-Type' => 'application/json'], '{"error":{}}'),
            new Response(404, ['Content-Type' => 'application/json'], '{"error":{}}'),
        ], ['include_avatar' => true], ['http_errors' => false])->userFromToken('access-token');

        $this->assertNull($user->getAvatar());
    }

    /**
     * @return array<string, array{0: Response|ConnectException, 1: string|null}>
     */
    public static function fallbackAvatarResponses(): array
    {
        return [
            'smaller photo' => [
                new Response(200, ['Content-Type' => 'image/png'], 'png-bytes'),
                'data:image/png;base64,'.base64_encode('png-bytes'),
            ],
            'no photo (404)'     => [new Response(404), null],
            'graph outage (502)' => [new Response(502), null],
            'network error'      => [new ConnectException('Connection timed out', new Request('GET', self::AVATAR_URL)), null],
        ];
    }

    #[DataProvider('fallbackAvatarResponses')]
    public function test_avatar_falls_back_to_the_largest_photo_without_a_configured_size(Response|ConnectException $fallback, ?string $expected): void
    {
        $user = $this->providerWith([
            new Response(200, ['Content-Type' => 'application/json'], $this->fixture('user.json')),
            new Response(404),
            $fallback,
        ], ['include_avatar' => true])->userFromToken('access-token');

        $this->assertSame('microsoft-user-id', $user->getId());
        $this->assertSame($expected, $user->getAvatar());
        $this->assertCount(3, $this->history);
        $this->assertSame(self::DEFAULT_AVATAR_URL, (string) $this->history[1]['request']->getUri());
        $this->assertSame(self::AVATAR_URL, (string) $this->history[2]['request']->getUri());
    }

    /**
     * @param  array<int, Response|ConnectException>  $responses
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $clientOptions
     */
    private function providerWith(array $responses, array $config = [], array $clientOptions = [], ?HttpRequest $request = null): Provider
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));

        /** @var Provider $provider */
        $provider = $this->makeProvider($request);
        $provider->setConfig(new Config(static::CLIENT_ID, static::CLIENT_SECRET, static::REDIRECT_URI, $config));
        $provider->setHttpClient(new Client(['handler' => $stack] + $clientOptions));

        return $provider;
    }

    public function test_get_avatar_response_returns_the_largest_photo(): void
    {
        $response = $this->providerWith(
            [new Response(200, ['Content-Type' => 'image/png'], 'png-bytes')]
        )->getAvatarResponse(null, 'access-token');

        $this->assertNotNull($response);
        $this->assertSame('image/png', $response->getHeaderLine('Content-Type'));
        $this->assertSame('png-bytes', (string) $response->getBody());

        $request = $this->history[0]['request'];

        $this->assertSame(self::AVATAR_URL, (string) $request->getUri());
        $this->assertSame('image/*', $request->getHeaderLine('Accept'));
        $this->assertSame('Bearer access-token', $request->getHeaderLine('Authorization'));
    }

    public function test_get_avatar_response_returns_the_photo_in_the_given_size(): void
    {
        $response = $this->providerWith(
            [new Response(200, ['Content-Type' => 'image/jpeg'], 'jpeg-bytes')]
        )->getAvatarResponse(MicrosoftAvatarSize::Size96, 'access-token');

        $this->assertNotNull($response);
        $this->assertSame(
            'https://graph.microsoft.com/v1.0/me/photos/96x96/$value',
            (string) $this->history[0]['request']->getUri()
        );
    }

    public function test_get_avatar_response_returns_null_without_a_photo(): void
    {
        $response = $this->providerWith([new Response(404)])->getAvatarResponse(null, 'access-token');

        $this->assertNull($response);
    }

    /**
     * @return array<string, array{0: Response|ConnectException}>
     */
    public static function avatarErrors(): array
    {
        return [
            'expired token (401)' => [new Response(401)],
            'throttled (429)'     => [new Response(429)],
            'graph outage (502)'  => [new Response(502)],
            'network error'       => [new ConnectException('Connection timed out', new Request('GET', self::AVATAR_URL))],
        ];
    }

    #[DataProvider('avatarErrors')]
    public function test_get_avatar_response_throws_when_the_request_fails(Response|ConnectException $avatarResponse): void
    {
        $this->expectException(GuzzleException::class);

        $this->providerWith([$avatarResponse], [], ['http_errors' => false])->getAvatarResponse(null, 'access-token');
    }

    public function test_get_avatar_response_returns_null_when_http_errors_are_disabled(): void
    {
        $response = $this->providerWith(
            [new Response(404, ['Content-Type' => 'application/json'], '{"error":{}}')],
            [],
            ['http_errors' => false]
        )->getAvatarResponse(null, 'access-token');

        $this->assertNull($response);
    }

    public function test_get_avatar_response_uses_the_configured_proxy(): void
    {
        $this->providerWith(
            [new Response(200, ['Content-Type' => 'image/jpeg'], 'jpeg-bytes')],
            ['proxy' => 'http://proxy.example.com:8080']
        )->getAvatarResponse(null, 'access-token');

        $this->assertSame('http://proxy.example.com:8080', $this->history[0]['options']['proxy']);
    }

    public static function proxySettings(): array
    {
        return [
            'proxy of the client'      => [[], 'http://client-proxy.example.com:8080'],
            'proxy of the config wins' => [['proxy' => 'http://proxy.example.com:8080'], 'http://proxy.example.com:8080'],
        ];
    }

    /**
     * @param  array<string, mixed>  $config
     */
    #[DataProvider('proxySettings')]
    public function test_every_request_uses_the_expected_proxy(array $config, string $expected): void
    {
        $idToken = $this->encodeToken($this->idTokenClaims(), 'kid-1');

        $provider = $this->providerWith([
            new Response(200, [], json_encode(['access_token' => 'access-token', 'id_token' => $idToken])),
            new Response(200, [], $this->fixture('user.json')),
            new Response(200, [], 'jpeg-bytes'),
            new Response(200, [], json_encode($this->discoveryDocument())),
            new Response(200, [], json_encode(['keys' => [$this->jwk('kid-1')]])),
            new Response(200, [], json_encode(['value' => [['displayName' => 'Example']]])),
            new Response(200, [], 'jpeg-bytes'),
        ], $config + [
            'include_avatar'      => true,
            'include_tenant_info' => true,
        ], ['proxy' => 'http://client-proxy.example.com:8080'], $this->makeRequest(['code' => 'auth-code']));

        $provider->stateless()->user();
        $provider->getAvatarResponse();

        $this->assertCount(7, $this->history);

        foreach ($this->history as $entry) {
            $this->assertSame($expected, $entry['options']['proxy'], (string) $entry['request']->getUri());
        }
    }

    public function test_get_avatar_response_reuses_the_token_of_the_loaded_user(): void
    {
        $provider = $this->providerWith(
            [
                new Response(200, ['Content-Type' => 'application/json'], '{"access_token":"user-token"}'),
                new Response(200, ['Content-Type' => 'application/json'], $this->fixture('user.json')),
                new Response(200, ['Content-Type' => 'image/jpeg'], 'jpeg-bytes'),
            ],
            [],
            [],
            $this->makeRequest(['code' => 'auth-code'])
        );

        $provider->stateless()->user();
        $response = $provider->getAvatarResponse();

        $this->assertNotNull($response);
        $this->assertSame(self::AVATAR_URL, (string) $this->history[2]['request']->getUri());
        $this->assertSame('Bearer user-token', $this->history[2]['request']->getHeaderLine('Authorization'));
    }

    public function test_get_avatar_response_requires_a_token(): void
    {
        $provider = $this->providerWith([]);

        $this->expectException(LogicException::class);

        $provider->getAvatarResponse();
    }

    /**
     * @return array<string, array{0: MicrosoftAvatarSize|string|null, 1: string}>
     */
    public static function configuredAvatarSizes(): array
    {
        return [
            'default' => [null, self::DEFAULT_AVATAR_URL],
            'string'  => ['120x120', 'https://graph.microsoft.com/v1.0/me/photos/120x120/$value'],
            'enum'    => [MicrosoftAvatarSize::Size240, 'https://graph.microsoft.com/v1.0/me/photos/240x240/$value'],
        ];
    }

    #[DataProvider('configuredAvatarSizes')]
    public function test_include_avatar_uses_the_configured_size(MicrosoftAvatarSize|string|null $size, string $expectedUrl): void
    {
        $user = $this->providerWith([
            new Response(200, ['Content-Type' => 'application/json'], $this->fixture('user.json')),
            new Response(200, ['Content-Type' => 'image/jpeg'], 'jpeg-bytes'),
        ], ['include_avatar' => true, 'include_avatar_size' => $size])->userFromToken('access-token');

        $this->assertSame('data:image/jpeg;base64,'.base64_encode('jpeg-bytes'), $user->avatar);
        $this->assertSame($expectedUrl, (string) $this->history[1]['request']->getUri());
    }

    public function test_unsupported_avatar_size_does_not_break_the_sign_in(): void
    {
        $user = $this->providerWith([
            new Response(200, ['Content-Type' => 'application/json'], $this->fixture('user.json')),
            new Response(404),
        ], ['include_avatar' => true, 'include_avatar_size' => '100x100'])->userFromToken('access-token');

        $this->assertSame('microsoft-user-id', $user->getId());
        $this->assertNull($user->getAvatar());
        $this->assertSame(
            'https://graph.microsoft.com/v1.0/me/photos/100x100/$value',
            (string) $this->history[1]['request']->getUri()
        );
        $this->assertCount(2, $this->history);
    }

    public function test_default_endpoints(): void
    {
        /** @var Provider $provider */
        $provider = $this->makeProvider();
        $provider->setConfig(new Config(static::CLIENT_ID, static::CLIENT_SECRET, static::REDIRECT_URI, ['base_url' => '', 'graph_url' => '']));

        $this->assertStringStartsWith(
            'https://login.microsoftonline.com/common/oauth2/v2.0/authorize?',
            $provider->stateless()->redirect()->getTargetUrl()
        );
        $this->assertSame('https://login.microsoftonline.com/common/oauth2/v2.0/logout', $provider->getLogoutUrl());
    }

    public function test_custom_endpoints_are_used_for_every_request(): void
    {
        $idToken = $this->encodeToken($this->idTokenClaims([
            'iss'   => 'https://login.example.test/tenant-123/v2.0',
            'roles' => ['Admin'],
        ]), 'kid-1');

        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, [], json_encode(['access_token' => 'access-token', 'id_token' => $idToken])),
            new Response(200, [], $this->fixture('user.json')),
            new Response(200, [], 'jpeg-bytes'),
            new Response(200, [], json_encode([
                'issuer'   => 'https://login.example.test/{tenantid}/v2.0',
                'jwks_uri' => 'https://login.example.test/keys',
            ])),
            new Response(200, [], json_encode(['keys' => [$this->jwk('kid-1')]])),
            new Response(200, [], json_encode(['value' => [['displayName' => 'Example']]])),
            new Response(200, [], 'jpeg-bytes'),
            new Response(200, [], 'jpeg-bytes'),
        ]));
        $stack->push(Middleware::history($history));

        /** @var Provider $provider */
        $provider = $this->makeProvider($this->makeRequest(['code' => 'auth-code']));
        $provider->setConfig(new Config(static::CLIENT_ID, static::CLIENT_SECRET, static::REDIRECT_URI, [
            'base_url'            => 'https://login.example.test/',
            'graph_url'           => 'https://graph.example.test/v1.0/me',
            'tenant'              => 'tenant-123',
            'include_avatar'      => true,
            'include_tenant_info' => true,
        ]));
        $provider->setHttpClient(new Client(['handler' => $stack]));

        $user = $provider->stateless()->user();

        $provider->getAvatarResponse();
        $provider->getAvatarResponse(MicrosoftAvatarSize::Size96);

        $this->assertSame(['Admin'], $user->roles);
        $this->assertSame('Example', $user->tenant['displayName']);
        $this->assertSame([
            'https://login.example.test/tenant-123/oauth2/v2.0/token',
            'https://graph.example.test/v1.0/me',
            'https://graph.example.test/v1.0/me/photos/648x648/$value',
            'https://login.example.test/tenant-123/v2.0/.well-known/openid-configuration',
            'https://login.example.test/keys',
            'https://graph.example.test/v1.0/organization',
            'https://graph.example.test/v1.0/me/photo/$value',
            'https://graph.example.test/v1.0/me/photos/96x96/$value',
        ], array_map(
            fn (array $entry) => (string) $entry['request']->getUri()->withQuery(''),
            $history
        ));
    }

    public function test_graph_url_query_is_kept_for_the_user_request_only(): void
    {
        $provider = $this->providerWith([
            new Response(200, [], $this->fixture('user.json')),
            new Response(200, [], 'jpeg-bytes'),
            new Response(200, [], json_encode(['value' => [['displayName' => 'Example']]])),
            new Response(200, [], 'jpeg-bytes'),
        ], [
            'graph_url'           => 'https://graph.example.test/v1.0/me?$select=id,companyName&$expand=manager',
            'fields'              => ['accountEnabled'],
            'include_avatar'      => true,
            'include_tenant_info' => true,
        ]);

        $provider->userFromToken('access-token');
        $provider->getAvatarResponse(null, 'access-token');

        $uris = array_map(fn (array $entry) => $entry['request']->getUri(), $this->history);

        $this->assertSame([
            'https://graph.example.test/v1.0/me',
            'https://graph.example.test/v1.0/me/photos/648x648/$value',
            'https://graph.example.test/v1.0/organization',
            'https://graph.example.test/v1.0/me/photo/$value',
        ], array_map(fn ($uri) => (string) $uri->withQuery(''), $uris));

        $query = $this->queryParams((string) $uris[0]);
        $fields = explode(',', $query['$select']);

        $this->assertSame('manager', $query['$expand']);
        $this->assertContains('companyName', $fields);
        $this->assertContains('accountEnabled', $fields);
        $this->assertContains('userPrincipalName', $fields);
        $this->assertSame(array_unique($fields), $fields);
        $this->assertSame('', $uris[1]->getQuery());
    }

    public function test_principal_name_and_mail_properties(): void
    {
        $user = $this->makeProvider(null, [
            new Response(200, [], json_encode([
                'id'                => 'microsoft-user-id',
                'displayName'       => 'Microsoft User',
                'userPrincipalName' => 'upn@example.com',
                'mail'              => null,
            ])),
        ])->userFromToken('access-token');

        $this->assertSame('upn@example.com', $user->principalName);
        $this->assertNull($user->mail);
    }
}
