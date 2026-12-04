<?php

namespace SocialiteProviders\FourO2;

use GuzzleHttp\RequestOptions;
use Illuminate\Support\Arr;
use InvalidArgumentException;
use LogicException;
use SocialiteProviders\Manager\OAuth2\AbstractProvider;
use SocialiteProviders\Manager\OAuth2\User;
use UnexpectedValueException;

/**
 * @see https://4o2.org/docs/connect.md
 */
class Provider extends AbstractProvider
{
    public const IDENTIFIER = 'FOURO2';

    protected $scopes = ['openid'];

    protected $scopeSeparator = ' ';

    protected function usesPKCE(): bool
    {
        return true;
    }

    protected function getAuthUrl($state): string
    {
        return $this->buildAuthUrlFromBase('https://4o2.org/auth', $state);
    }

    protected function getTokenUrl(): string
    {
        return 'https://4o2.org/v1/oauth/token';
    }

    public function getAccessTokenResponse($code): array
    {
        if (! is_string($code) || $code === '') {
            throw new InvalidArgumentException('Missing 4O2 authorization code.');
        }

        $fields = $this->getTokenFields($code);

        if (! is_string($fields['code_verifier']) || $fields['code_verifier'] === '') {
            throw new InvalidArgumentException('Missing 4O2 PKCE code verifier.');
        }

        $response = $this->getHttpClient()->post($this->getTokenUrl(), [
            RequestOptions::ALLOW_REDIRECTS => false,
            RequestOptions::HEADERS         => $this->getTokenHeaders($code),
            RequestOptions::JSON            => $fields,
        ]);

        if ($response->getStatusCode() !== 200) {
            throw new UnexpectedValueException('Unexpected HTTP status from the 4O2 token endpoint.');
        }

        $token = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        if (! is_array($token) || array_key_exists('error', $token)) {
            throw new UnexpectedValueException('Invalid 4O2 token response.');
        }

        if (! is_string($token['access_token'] ?? null) || $token['access_token'] === '') {
            throw new UnexpectedValueException('4O2 token response is missing access_token.');
        }

        if (! is_string($token['sub'] ?? null) || $token['sub'] === '') {
            throw new UnexpectedValueException('4O2 token response is missing sub.');
        }

        return $token;
    }

    protected function getTokenFields($code): array
    {
        return Arr::only(parent::getTokenFields($code), [
            'grant_type', 'code', 'client_id', 'redirect_uri', 'code_verifier',
        ]);
    }

    protected function getUserByToken($token): array
    {
        // 4O2 returns the pairwise subject with the token exchange.
        if ($this->credentialsResponseBody === null || $token !== $this->credentialsResponseBody['access_token']) {
            throw new LogicException('A 4O2 user requires the authorization code exchange.');
        }

        return ['sub' => $this->credentialsResponseBody['sub']];
    }

    protected function mapUserToObject(array $user): User
    {
        return (new User)->setRaw($user)->map([
            'id'     => $user['sub'],
            'name'   => null,
            'email'  => null,
            'avatar' => null,
        ]);
    }
}
