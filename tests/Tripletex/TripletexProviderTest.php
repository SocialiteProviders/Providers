<?php

namespace SocialiteProviders\Tests\Tripletex;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Request;
use SocialiteProviders\Manager\Config;
use SocialiteProviders\Tests\TestCase;
use SocialiteProviders\Tripletex\Provider;

class TripletexProviderTest extends TestCase
{
    private const COMPANY = ['id' => 1234567, 'name' => 'Example AS', 'organizationNumber' => '987654321'];

    /**
     * @var array<int, array<string, mixed>>
     */
    private array $history = [];

    protected function provider(): string
    {
        return Provider::class;
    }

    public function test_redirect_has_pkce_and_no_scope(): void
    {
        $url = $this->makeProvider($this->makeRequestWithSession())->redirect()->getTargetUrl();
        $params = $this->queryParams($url);

        $this->assertStringStartsWith('https://tripletex.no/v2/oauth/authorize?', $url);
        $this->assertSame(static::CLIENT_ID, $params['client_id']);
        $this->assertSame(static::REDIRECT_URI, $params['redirect_uri']);
        $this->assertSame('code', $params['response_type']);
        $this->assertSame('S256', $params['code_challenge_method']);
        $this->assertNotEmpty($params['code_challenge']);
        $this->assertNotEmpty($params['state']);
        $this->assertArrayNotHasKey('scope', $params);
    }

    public function test_base_url_can_be_configured(): void
    {
        $provider = $this->makeProvider($this->makeRequestWithSession());
        $provider->setConfig(new Config(static::CLIENT_ID, static::CLIENT_SECRET, static::REDIRECT_URI, [
            'base_url' => 'https://api-test.tripletex.tech/',
        ]));

        $this->assertStringStartsWith(
            'https://api-test.tripletex.tech/v2/oauth/authorize?',
            $provider->redirect()->getTargetUrl()
        );
    }

    public function test_user_is_the_company_in_the_token_response(): void
    {
        $request = $this->makeRequestWithSession(
            ['code' => 'the-code', 'state' => 'the-state'],
            ['state' => 'the-state', 'code_verifier' => 'the-verifier']
        );
        $provider = $this->providerWithHistory([
            $this->json([
                'access_token'  => 'access-token',
                'token_type'    => 'Bearer',
                'expires_in'    => 3600,
                'refresh_token' => 'refresh-token',
                'company'       => self::COMPANY,
            ]),
        ], $request);

        $user = $provider->user();

        $this->assertSame(1234567, $user->getId());
        $this->assertSame('Example AS', $user->getName());
        $this->assertSame(self::COMPANY, $user->getRaw());
        $this->assertSame('access-token', $user->token);
        $this->assertSame('refresh-token', $user->refreshToken);
        $this->assertSame(3600, $user->expiresIn);

        $this->assertCount(1, $this->history);
        $this->assertTokenRequest(0, [
            'grant_type'    => 'authorization_code',
            'code'          => 'the-code',
            'redirect_uri'  => static::REDIRECT_URI,
            'code_verifier' => 'the-verifier',
        ]);
    }

    public function test_refresh_keeps_the_refresh_token(): void
    {
        $provider = $this->providerWithHistory([
            $this->json(['access_token' => 'new-access-token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        ]);

        $token = $provider->refreshToken('refresh-token');

        $this->assertSame('new-access-token', $token->token);
        $this->assertSame('refresh-token', $token->refreshToken);
        $this->assertSame(3600, $token->expiresIn);
        $this->assertTokenRequest(0, ['grant_type' => 'refresh_token', 'refresh_token' => 'refresh-token']);
    }

    public function test_user_from_token_looks_up_the_company(): void
    {
        $provider = $this->providerWithHistory([
            $this->json(['value' => ['employeeId' => 1, 'companyId' => 1234567, 'company' => null]]),
            $this->json(['value' => self::COMPANY]),
        ]);

        $user = $provider->userFromToken('access-token');

        $this->assertSame(1234567, $user->getId());
        $this->assertSame('Example AS', $user->getName());
        $this->assertSame(self::COMPANY, $user->getRaw());
        $this->assertSame('access-token', $user->token);

        $this->assertSame([
            'https://tripletex.no/v2/token/session/%3EwhoAmI?fields=companyId',
            'https://tripletex.no/v2/company/1234567?fields=id%2Cname%2CorganizationNumber',
        ], array_map(fn (array $transaction) => (string) $transaction['request']->getUri(), $this->history));

        foreach ($this->history as $transaction) {
            $this->assertSame('Bearer access-token', $transaction['request']->getHeaderLine('Authorization'));
        }
    }

    public function test_user_from_token_after_login_looks_up_the_company_of_that_token(): void
    {
        $request = $this->makeRequestWithSession(
            ['code' => 'the-code', 'state' => 'the-state'],
            ['state' => 'the-state', 'code_verifier' => 'the-verifier']
        );
        $provider = $this->providerWithHistory([
            $this->json(['access_token' => 'access-token', 'company' => self::COMPANY]),
            $this->json(['value' => ['companyId' => 7654321]]),
            $this->json(['value' => ['id' => 7654321, 'name' => 'Other AS', 'organizationNumber' => '123456789']]),
        ], $request);

        $this->assertSame(1234567, $provider->user()->getId());
        $this->assertSame(7654321, $provider->userFromToken('other-access-token')->getId());
    }

    /**
     * @param  array<string, string>  $fields
     */
    private function assertTokenRequest(int $index, array $fields): void
    {
        $request = $this->history[$index]['request'];
        parse_str((string) $request->getBody(), $body);

        $this->assertSame('https://tripletex.no/v2/oauth/token', (string) $request->getUri());
        $this->assertFalse($request->hasHeader('Authorization'));
        $this->assertEquals($fields + [
            'client_id'     => static::CLIENT_ID,
            'client_secret' => static::CLIENT_SECRET,
        ], $body);
    }

    /**
     * @param  array<int, Response>  $responses
     */
    private function providerWithHistory(array $responses, ?Request $request = null): Provider
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));

        /** @var Provider $provider */
        $provider = $this->makeProvider($request);
        $provider->setHttpClient(new Client(['handler' => $stack]));

        return $provider;
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function json(array $body): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }
}
