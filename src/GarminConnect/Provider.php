<?php

namespace SocialiteProviders\GarminConnect;

use GuzzleHttp\RequestOptions;
use Illuminate\Support\Arr;
use SocialiteProviders\Manager\OAuth2\AbstractProvider;
use SocialiteProviders\Manager\OAuth2\User;

/**
 * @see https://developerportal.garmin.com/sites/default/files/OAuth2PKCE.pdf
 */
class Provider extends AbstractProvider
{
    public const IDENTIFIER = 'GARMIN_CONNECT';

    protected $scopeSeparator = ' ';

    protected $usesPKCE = true;

    protected function getAuthUrl($state): string
    {
        return $this->buildAuthUrlFromBase('https://connect.garmin.com/oauth2Confirm', $state);
    }

    protected function getTokenUrl(): string
    {
        return 'https://connectapi.garmin.com/di-oauth2-service/oauth/token';
    }

    /**
     * Garmin has no scope parameter, permissions are set on the app and by the user on the consent screen.
     *
     * {@inheritdoc}
     */
    protected function getCodeFields($state = null)
    {
        return Arr::except(parent::getCodeFields($state), 'scope');
    }

    /**
     * {@inheritdoc}
     */
    protected function getUserByToken($token)
    {
        $response = $this->getHttpClient()->get('https://apis.garmin.com/wellness-api/rest/user/id', [
            RequestOptions::HEADERS => [
                'Accept'        => 'application/json',
                'Authorization' => 'Bearer '.$token,
            ],
        ]);

        return json_decode((string) $response->getBody(), true);
    }

    /**
     * {@inheritdoc}
     */
    protected function mapUserToObject(array $user)
    {
        return (new User)->setRaw($user)->map([
            'id' => $user['userId'],
        ]);
    }
}
