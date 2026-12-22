<?php

namespace SocialiteProviders\Tests\GarminConnect;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use SocialiteProviders\GarminConnect\Provider;
use SocialiteProviders\Tests\TestCase;

class GarminConnectProviderTest extends TestCase
{
    /** @var array<int, array<string, mixed>> */
    private array $history = [];

    protected function provider(): string
    {
        return Provider::class;
    }

    protected function makeHttpClient(array $responses): Client
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));

        return new Client(['handler' => $stack]);
    }

    public function test_redirect_uses_pkce_and_sends_no_scope(): void
    {
        $request = $this->makeRequestWithSession();

        $url = $this->makeProvider($request)->redirect()->getTargetUrl();
        $verifier = $request->session()->get('code_verifier');

        $this->assertStringStartsWith('https://connect.garmin.com/oauth2Confirm?', $url);
        $this->assertEquals([
            'client_id'             => self::CLIENT_ID,
            'redirect_uri'          => self::REDIRECT_URI,
            'response_type'         => 'code',
            'state'                 => $request->session()->get('state'),
            'code_challenge'        => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ], $this->queryParams($url));
    }

    public function test_user_exchanges_the_code_and_maps_the_garmin_user_id(): void
    {
        $provider = $this->makeProvider(
            $this->makeRequestWithSession(
                ['code' => 'auth-code', 'state' => 'state'],
                ['state' => 'state', 'code_verifier' => 'verifier']
            ),
            [
                $this->tokenResponse(),
                new Response(200, [], json_encode(['userId' => 'd3315b1072421d0dd7c8f6b8e1de4df8'])),
            ]
        );

        $user = $provider->user();

        $this->assertSame('d3315b1072421d0dd7c8f6b8e1de4df8', $user->getId());
        $this->assertNull($user->getEmail());
        $this->assertSame('access-token', $user->token);
        $this->assertSame('refresh-token', $user->refreshToken);
        $this->assertSame(86400, $user->expiresIn);
        $this->assertSame(['PARTNER_READ', 'CONNECT_READ'], $user->approvedScopes);

        [$tokenRequest, $userRequest] = array_column($this->history, 'request');
        parse_str((string) $tokenRequest->getBody(), $fields);

        $this->assertSame('POST', $tokenRequest->getMethod());
        $this->assertSame('https://connectapi.garmin.com/di-oauth2-service/oauth/token', (string) $tokenRequest->getUri());
        $this->assertEquals([
            'grant_type'    => 'authorization_code',
            'client_id'     => self::CLIENT_ID,
            'client_secret' => self::CLIENT_SECRET,
            'code'          => 'auth-code',
            'code_verifier' => 'verifier',
            'redirect_uri'  => self::REDIRECT_URI,
        ], $fields);

        $this->assertSame('https://apis.garmin.com/wellness-api/rest/user/id', (string) $userRequest->getUri());
        $this->assertSame('Bearer access-token', $userRequest->getHeaderLine('Authorization'));
    }

    public function test_refresh_token_returns_the_rotated_token(): void
    {
        $token = $this->makeProvider(null, [$this->tokenResponse()])->refreshToken('old-refresh-token');

        $this->assertSame('access-token', $token->token);
        $this->assertSame('refresh-token', $token->refreshToken);
        $this->assertSame(['PARTNER_READ', 'CONNECT_READ'], $token->approvedScopes);

        parse_str((string) $this->history[0]['request']->getBody(), $fields);
        $this->assertSame('refresh_token', $fields['grant_type']);
        $this->assertSame('old-refresh-token', $fields['refresh_token']);
    }

    private function tokenResponse(): Response
    {
        return new Response(200, [], json_encode([
            'access_token'             => 'access-token',
            'expires_in'               => 86400,
            'token_type'               => 'bearer',
            'refresh_token'            => 'refresh-token',
            'scope'                    => 'PARTNER_READ CONNECT_READ',
            'jti'                      => 'f9eb2316-9b9d-495a-8732-e16c4b5bcafd',
            'refresh_token_expires_in' => 7775998,
        ]));
    }
}
