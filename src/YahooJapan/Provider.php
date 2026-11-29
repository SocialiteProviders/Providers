<?php

namespace SocialiteProviders\YahooJapan;

use GuzzleHttp\RequestOptions;
use Illuminate\Support\Arr;
use SocialiteProviders\Manager\OAuth2\AbstractProvider;
use SocialiteProviders\Manager\OAuth2\User;

/**
 * @see https://developer.yahoo.co.jp/yconnect/v2/
 */
class Provider extends AbstractProvider
{
    public const IDENTIFIER = 'YAHOOJAPAN';

    protected $scopes = ['openid'];

    protected $scopeSeparator = ' ';

    protected $usesPKCE = true;

    protected function getAuthUrl($state): string
    {
        return $this->buildAuthUrlFromBase('https://auth.login.yahoo.co.jp/yconnect/v2/authorization', $state);
    }

    protected function getTokenUrl(): string
    {
        return 'https://auth.login.yahoo.co.jp/yconnect/v2/token';
    }

    /**
     * {@inheritdoc}
     */
    protected function getUserByToken($token)
    {
        $response = $this->getHttpClient()->get('https://userinfo.yahooapis.jp/yconnect/v2/attribute', [
            RequestOptions::HEADERS => [
                'Accept'        => 'application/json',
                'Authorization' => 'Bearer '.$token,
            ],
        ]);

        return json_decode((string) $response->getBody(), true);
    }

    /**
     * NOTE: nickname and avatar (picture) are not mapped because, as of November 2026,
     * Yahoo! JAPAN's UserInfo API documentation states that it currently returns
     * fixed values for them.
     * https://developer.yahoo.co.jp/yconnect/v2/userinfo.html
     *
     * {@inheritdoc}
     */
    protected function mapUserToObject(array $user)
    {
        $emailVerified = Arr::get($user, 'email_verified');

        return (new User)->setRaw($user)->map([
            'id'             => Arr::get($user, 'sub'),
            'name'           => Arr::get($user, 'name'),
            'email'          => Arr::get($user, 'email'),
            'family_name'    => Arr::get($user, 'family_name'),
            'given_name'     => Arr::get($user, 'given_name'),
            'email_verified' => $emailVerified === null
                        ? null
                        : filter_var($emailVerified, FILTER_VALIDATE_BOOLEAN),
        ]);
    }
}
