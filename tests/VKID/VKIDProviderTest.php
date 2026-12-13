<?php

namespace SocialiteProviders\Tests\VKID;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Cache\CacheManager;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use Laravel\Socialite\Two\InvalidStateException;
use RuntimeException;
use SocialiteProviders\Manager\Config;
use SocialiteProviders\Tests\TestCase;
use SocialiteProviders\VKID\Provider;

class VKIDProviderTest extends TestCase
{
    protected function provider(): string
    {
        return Provider::class;
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->bootArrayCache();
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);

        parent::tearDown();
    }

    private static function s256(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    private function bootArrayCache(): void
    {
        $container = new Container;
        $container->instance('config', new Repository([
            'cache' => [
                'default' => 'array',
                'stores'  => [
                    'array' => ['driver' => 'array'],
                ],
            ],
        ]));
        $container->singleton('cache', fn ($app) => new CacheManager($app));

        Facade::setFacadeApplication($container);
    }

    private function configured(?Request $request = null): Provider
    {
        /** @var Provider $provider */
        $provider = $this->makeProvider($request ?? $this->makeRequestWithSession());
        $provider->setConfig(new Config(
            static::CLIENT_ID,
            static::CLIENT_SECRET,
            static::REDIRECT_URI
        ));

        return $provider;
    }

    /**
     * @param  array<int, Response>  $responses
     * @param  array<int, array<string, mixed>>  $history
     */
    private function httpClient(array $responses, array &$history): Client
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($history));

        return new Client(['handler' => $stack]);
    }

    /**
     * @return array{access_token: string, user: array<string, mixed>}
     */
    private function successResponses(): array
    {
        return [
            new Response(200, [], json_encode([
                'access_token'  => 'vk-access-token',
                'refresh_token' => 'vk-refresh-token',
                'expires_in'    => 3600,
            ])),
            new Response(200, [], json_encode([
                'user' => [
                    'user_id'    => 42,
                    'first_name' => 'Ivan',
                    'last_name'  => 'Petrov',
                    'email'      => 'ivan@example.com',
                    'avatar'     => 'https://example.com/a.jpg',
                ],
            ])),
        ];
    }

    public function test_session_redirect_stores_state_and_verifier(): void
    {
        $request = $this->makeRequestWithSession();
        $provider = $this->configured($request)->scopes(['phone']);

        $params = $this->queryParams($provider->redirect()->getTargetUrl());

        $this->assertSame(static::CLIENT_ID, $params['client_id']);
        $this->assertSame('email phone', $params['scope']);
        $this->assertGreaterThanOrEqual(32, strlen($params['state']));
        $this->assertSame($request->session()->get('state'), $params['state']);

        $verifier = $request->session()->get('code_verifier');
        $this->assertIsString($verifier);
        $this->assertSame('S256', $params['code_challenge_method']);
        $this->assertSame(self::s256($verifier), $params['code_challenge']);
        $this->assertFalse(Cache::store()->has('socialite:vkid:pkce:'.$params['state']));
    }

    public function test_second_redirect_on_the_same_instance_issues_a_new_state(): void
    {
        $request = $this->makeRequestWithSession();
        $provider = $this->configured($request);

        $first = $this->queryParams($provider->redirect()->getTargetUrl())['state'];
        $second = $this->queryParams($provider->redirect()->getTargetUrl())['state'];

        $this->assertNotSame($first, $second);
        $this->assertSame($second, $request->session()->get('state'));
    }

    public function test_session_callback_keeps_the_verifier_in_the_session_and_sends_client_secret(): void
    {
        $request = $this->makeRequestWithSession();
        $provider = $this->configured($request);
        $params = $this->queryParams($provider->redirect()->getTargetUrl());
        $verifier = $request->session()->get('code_verifier');

        $callback = $this->makeRequest([
            'code'      => 'authorization-code',
            'state'     => $params['state'],
            'device_id' => 'device-1',
        ]);
        $callback->setLaravelSession($request->session());
        $provider->setRequest($callback);

        $history = [];
        $provider->setHttpClient($this->httpClient($this->successResponses(), $history));

        $user = $provider->user();

        parse_str((string) $history[0]['request']->getBody(), $token);

        $this->assertSame('42', $user->getId());
        $this->assertSame('Ivan Petrov', $user->getName());
        $this->assertNull($user->getNickname());
        $this->assertSame('ivan@example.com', $user->getEmail());
        $this->assertSame(static::CLIENT_SECRET, $token['client_secret']);
        $this->assertSame($verifier, $token['code_verifier']);
        $this->assertSame('device-1', $token['device_id']);
        $this->assertSame($params['state'], $token['state']);
        $this->assertArrayNotHasKey('service_token', $token);
    }

    public function test_payload_callback_checks_state_from_the_json_body(): void
    {
        $request = $this->makeRequestWithSession();
        $provider = $this->configured($request);
        $params = $this->queryParams($provider->redirect()->getTargetUrl());

        $callback = $this->makeRequest([
            'payload' => json_encode([
                'code'      => 'authorization-code',
                'state'     => $params['state'],
                'device_id' => 'device-1',
                'type'      => 'code_v2',
            ]),
        ]);
        $callback->setLaravelSession($request->session());
        $provider->setRequest($callback);

        $history = [];
        $provider->setHttpClient($this->httpClient($this->successResponses(), $history));

        $user = $provider->user();

        $this->assertSame('42', $user->getId());
        $this->assertFalse($request->session()->has('state'));
    }

    public function test_missing_device_id_is_not_an_invalid_state(): void
    {
        $request = $this->makeRequestWithSession();
        $provider = $this->configured($request);
        $params = $this->queryParams($provider->redirect()->getTargetUrl());

        $callback = $this->makeRequest([
            'code'  => 'authorization-code',
            'state' => $params['state'],
        ]);
        $callback->setLaravelSession($request->session());
        $provider->setRequest($callback);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('missing device_id');

        try {
            $provider->user();
        } catch (InvalidStateException $e) {
            $this->fail('Missing device_id was reported as InvalidStateException.');
        }
    }

    public function test_user_info_error_json_is_not_reported_as_invalid_json(): void
    {
        $request = $this->makeRequestWithSession();
        $provider = $this->configured($request);
        $params = $this->queryParams($provider->redirect()->getTargetUrl());

        $callback = $this->makeRequest([
            'code'      => 'authorization-code',
            'state'     => $params['state'],
            'device_id' => 'device-1',
        ]);
        $callback->setLaravelSession($request->session());
        $provider->setRequest($callback);
        $history = [];
        $provider->setHttpClient($this->httpClient([
            new Response(200, [], json_encode(['access_token' => 'vk-access-token'])),
            new Response(401, [], json_encode([
                'error'             => 'invalid_token',
                'error_description' => 'token has expired',
            ])),
        ], $history));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('token has expired');

        $provider->user();
    }

    public function test_stateless_redirect_caches_the_verifier_and_still_sends_state(): void
    {
        $provider = $this->configured($this->makeRequest())->stateless();

        $first = $this->queryParams($provider->redirect()->getTargetUrl());
        $second = $this->queryParams($provider->redirect()->getTargetUrl());

        $this->assertGreaterThanOrEqual(32, strlen($first['state']));
        $this->assertNotSame($first['state'], $second['state']);
        $this->assertTrue(Cache::store()->has('socialite:vkid:pkce:'.$first['state']));
        $this->assertTrue(Cache::store()->has('socialite:vkid:pkce:'.$second['state']));
        $this->assertSame(self::s256(Cache::store()->get('socialite:vkid:pkce:'.$second['state'])), $second['code_challenge']);

        $callback = $this->makeRequest([
            'code'      => 'authorization-code',
            'state'     => $first['state'],
            'device_id' => 'device-1',
        ]);
        $provider->setRequest($callback);

        $history = [];
        $provider->setHttpClient($this->httpClient($this->successResponses(), $history));

        $user = $provider->user();

        parse_str((string) $history[0]['request']->getBody(), $token);

        $this->assertSame('42', $user->getId());
        $this->assertSame(Cache::store()->get('socialite:vkid:pkce:'.$first['state']), null);
        $this->assertNotSame($token['code_verifier'], Cache::store()->get('socialite:vkid:pkce:'.$second['state']));
        $this->assertSame(self::s256($token['code_verifier']), $first['code_challenge']);
    }
}
