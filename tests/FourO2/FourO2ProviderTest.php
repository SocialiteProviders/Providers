<?php

namespace SocialiteProviders\Tests\FourO2;

use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Request;
use InvalidArgumentException;
use JsonException;
use Laravel\Socialite\Two\InvalidStateException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use SocialiteProviders\FourO2\Provider;
use SocialiteProviders\Tests\TestCase;
use UnexpectedValueException;

class FourO2ProviderTest extends TestCase
{
    private const VERIFIER = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';

    private array $history = [];

    protected function provider(): string
    {
        return Provider::class;
    }

    private function withHttpHistory(Request $request, array $responses = []): Provider
    {
        $client = $this->makeHttpClient($responses);
        $client->getConfig('handler')->push(Middleware::history($this->history));

        /** @var Provider $provider */
        $provider = $this->makeProvider($request);
        $provider->setHttpClient($client);

        return $provider;
    }

    private function callbackRequest(): Request
    {
        return $this->makeRequestWithSession(
            ['code' => 'code', 'state' => 'state'],
            ['state' => 'state', 'code_verifier' => self::VERIFIER],
        );
    }

    public function test_redirect_uses_openid_state_and_s256_pkce(): void
    {
        $request = $this->makeRequestWithSession();
        $url = $this->makeProvider($request)->redirect()->getTargetUrl();
        $query = $this->queryParams($url);
        $verifier = $request->session()->get('code_verifier');

        $this->assertStringStartsWith('https://4o2.org/auth?', $url);
        $this->assertSame(static::CLIENT_ID, $query['client_id']);
        $this->assertSame(static::REDIRECT_URI, $query['redirect_uri']);
        $this->assertSame('code', $query['response_type']);
        $this->assertSame('openid', $query['scope']);
        $this->assertNotEmpty($query['state']);
        $this->assertSame($request->session()->get('state'), $query['state']);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9._~-]{43,128}$/D', $verifier);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertSame(
            rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            $query['code_challenge'],
        );
        $this->assertArrayNotHasKey('code_verifier', $query);
    }

    public function test_callback_posts_json_and_maps_the_pairwise_subject(): void
    {
        $redirect = $this->makeRequestWithSession();
        $query = $this->queryParams($this->makeProvider($redirect)->redirect()->getTargetUrl());
        $verifier = $redirect->session()->get('code_verifier');
        $callback = $this->makeRequest(['code' => 'code', 'state' => $query['state']]);
        $callback->setLaravelSession($redirect->session());

        $provider = $this->withHttpHistory($callback, [
            new Response(200, ['Content-Type' => 'application/json'], $this->fixture('token.json')),
        ]);
        $user = $provider->user();
        $this->assertSame($user, $provider->user());
        $this->assertCount(1, $this->history);

        $request = $this->history[0]['request'];
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('https://4o2.org/v1/oauth/token', (string) $request->getUri());
        $this->assertSame('application/json', $request->getHeaderLine('Accept'));
        $this->assertSame('application/json', $request->getHeaderLine('Content-Type'));
        $this->assertFalse($request->hasHeader('Authorization'));
        $this->assertEquals([
            'grant_type'    => 'authorization_code',
            'code'          => 'code',
            'client_id'     => static::CLIENT_ID,
            'redirect_uri'  => static::REDIRECT_URI,
            'code_verifier' => $verifier,
        ], json_decode((string) $request->getBody(), true, 512, JSON_THROW_ON_ERROR));
        $this->assertFalse($callback->session()->has('code_verifier'));

        $token = $this->fixtureJson('token.json');
        $this->assertSame($token['sub'], $user->getId());
        $this->assertSame(['sub' => $token['sub']], $user->getRaw());
        $this->assertNull($user->getNickname());
        $this->assertNull($user->getName());
        $this->assertNull($user->getEmail());
        $this->assertNull($user->getAvatar());
        $this->assertSame($token['access_token'], $user->token);
        $this->assertSame(3600, $user->expiresIn);
        $this->assertSame(['openid'], $user->approvedScopes);
        $this->assertNull($user->refreshToken);
        $this->assertSame($token, $user->accessTokenResponseBody);
    }

    public function test_invalid_state_does_not_exchange_the_code(): void
    {
        $request = $this->callbackRequest();
        $request->query->set('state', 'different-state');

        $this->expectException(InvalidStateException::class);

        try {
            $this->withHttpHistory($request)->user();
        } finally {
            $this->assertSame([], $this->history);
        }
    }

    #[DataProvider('incompleteCallbacks')]
    public function test_incomplete_callback_does_not_exchange_the_code(string $missing, string $message): void
    {
        $request = $this->callbackRequest();
        $request->query->remove($missing);
        $request->session()->forget($missing);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        try {
            $this->withHttpHistory($request)->user();
        } finally {
            $this->assertSame([], $this->history);
        }
    }

    public static function incompleteCallbacks(): array
    {
        return [
            'authorization code' => ['code', 'Missing 4O2 authorization code.'],
            'PKCE verifier'      => ['code_verifier', 'Missing 4O2 PKCE code verifier.'],
        ];
    }

    public function test_token_endpoint_rejection_surfaces_the_http_error(): void
    {
        $provider = $this->withHttpHistory($this->callbackRequest(), [
            new Response(400, ['Content-Type' => 'application/json'], '{"error":"invalid_grant"}'),
        ]);

        $this->expectException(ClientException::class);
        $this->expectExceptionMessage('invalid_grant');

        $provider->user();
    }

    public function test_the_token_request_does_not_follow_redirects(): void
    {
        $provider = $this->withHttpHistory($this->callbackRequest(), [
            new Response(307, ['Location' => 'https://other.example/token']),
        ]);

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Unexpected HTTP status');

        try {
            $provider->user();
        } finally {
            $this->assertCount(1, $this->history);
        }
    }

    #[DataProvider('invalidTokenResponses')]
    public function test_invalid_token_response_fails_the_callback(string $body, string $exception): void
    {
        $provider = $this->withHttpHistory($this->callbackRequest(), [new Response(200, [], $body)]);

        $this->expectException($exception);

        $provider->user();
    }

    public static function invalidTokenResponses(): array
    {
        return [
            'invalid JSON'       => ['<html>error</html>', JsonException::class],
            'null body'          => ['null', UnexpectedValueException::class],
            'OAuth error body'   => ['{"error":"invalid_grant"}', UnexpectedValueException::class],
            'missing token'      => ['{"sub":"pairwise-subject"}', UnexpectedValueException::class],
            'empty token'        => ['{"access_token":"","sub":"pairwise-subject"}', UnexpectedValueException::class],
            'missing subject'    => ['{"access_token":"access-token"}', UnexpectedValueException::class],
            'empty subject'      => ['{"access_token":"access-token","sub":""}', UnexpectedValueException::class],
            'non-string subject' => ['{"access_token":"access-token","sub":123}', UnexpectedValueException::class],
        ];
    }

    public function test_an_access_token_alone_cannot_resolve_a_user(): void
    {
        $provider = $this->withHttpHistory($this->makeRequest());

        $this->expectException(LogicException::class);

        $provider->userFromToken('access-token');
    }
}
