<?php

namespace SocialiteProviders\Tripletex;

use GuzzleHttp\RequestOptions;
use Illuminate\Support\Arr;
use Laravel\Socialite\Two\Token;
use SocialiteProviders\Manager\OAuth2\AbstractProvider;
use SocialiteProviders\Manager\OAuth2\User;

/**
 * @see https://developer.tripletex.no/docs/documentation/partner-integrations/
 */
class Provider extends AbstractProvider
{
    public const IDENTIFIER = 'TRIPLETEX';

    protected $usesPKCE = true;

    public static function additionalConfigKeys(): array
    {
        return ['base_url'];
    }

    protected function getBaseUrl(): string
    {
        return rtrim((string) $this->getConfig('base_url', 'https://tripletex.no'), '/');
    }

    protected function getAuthUrl($state): string
    {
        return $this->buildAuthUrlFromBase($this->getBaseUrl().'/v2/oauth/authorize', $state);
    }

    protected function getTokenUrl(): string
    {
        return $this->getBaseUrl().'/v2/oauth/token';
    }

    /**
     * Tripletex has no scopes.
     */
    protected function getCodeFields($state = null): array
    {
        return Arr::except(parent::getCodeFields($state), ['scope']);
    }

    /**
     * Tripletex wants the client id and secret as Basic auth.
     */
    protected function getTokenHeaders($code): array
    {
        return [
            'Accept'        => 'application/json',
            'Authorization' => 'Basic '.base64_encode($this->clientId.':'.$this->clientSecret),
        ];
    }

    protected function getTokenFields($code): array
    {
        return Arr::except(parent::getTokenFields($code), ['client_id', 'client_secret']);
    }

    protected function getRefreshTokenResponse($refreshToken): array
    {
        $response = $this->getHttpClient()->post($this->getTokenUrl(), [
            RequestOptions::HEADERS     => $this->getTokenHeaders($refreshToken),
            RequestOptions::FORM_PARAMS => [
                'grant_type'    => 'refresh_token',
                'refresh_token' => $refreshToken,
            ],
        ]);

        return json_decode((string) $response->getBody(), true);
    }

    /**
     * The response has no new refresh token: the one that was used stays valid.
     */
    public function refreshToken($refreshToken): Token
    {
        $response = $this->getRefreshTokenResponse($refreshToken);

        return new Token(
            Arr::get($response, 'access_token'),
            Arr::get($response, 'refresh_token', $refreshToken),
            Arr::get($response, 'expires_in'),
            []
        );
    }

    /**
     * The user is the company that was connected, not a person. The response to an authorization
     * code has the company. With any other access token, look it up.
     */
    protected function getUserByToken($token): array
    {
        $response = $this->credentialsResponseBody;

        if (isset($response['company']) && $response['access_token'] === $token) {
            return $response['company'];
        }

        return $this->getCompanyByToken($token);
    }

    /**
     * The "company" of whoAmI is null, so get it by its id.
     */
    protected function getCompanyByToken(string $token): array
    {
        $companyId = $this->getApiValue('/token/session/>whoAmI', $token, 'companyId')['companyId'];

        return $this->getApiValue('/company/'.$companyId, $token, 'id,name,organizationNumber');
    }

    protected function getApiValue(string $path, string $token, string $fields): array
    {
        $response = $this->getHttpClient()->get($this->getBaseUrl().'/v2'.$path, [
            RequestOptions::HEADERS => [
                'Accept'        => 'application/json',
                'Authorization' => 'Bearer '.$token,
            ],
            RequestOptions::QUERY => ['fields' => $fields],
        ]);

        return json_decode((string) $response->getBody(), true)['value'];
    }

    protected function mapUserToObject(array $user): User
    {
        return (new User)->setRaw($user)->map([
            'id'   => $user['id'],
            'name' => $user['name'],
        ]);
    }
}
