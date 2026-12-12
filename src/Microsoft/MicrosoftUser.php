<?php

namespace SocialiteProviders\Microsoft;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\RequestOptions;
use SocialiteProviders\Manager\OAuth2\User;

/**
 * @deprecated Will be removed in 5.0. The provider will return SocialiteProviders\Manager\OAuth2\User instead.
 */
class MicrosoftUser extends User
{
    private string $graphUrl = 'https://graph.microsoft.com/v1.0/me';

    /**
     * @internal
     */
    public function setGraphUrl(string $graphUrl): static
    {
        $this->graphUrl = $graphUrl;

        return $this;
    }

    public function getPrincipalName(): ?string
    {
        return $this->userPrincipalName;
    }

    public function getMail(): ?string
    {
        return $this->mail;
    }

    /**
     * {@inheritdoc}
     *
     * In 5.0 this method will no longer send a request. It will return the photo as a
     * data URL if the include_avatar option is enabled, and null otherwise.
     */
    public function getAvatar()
    {
        $client = new Client;

        try {
            $response = $client->get(
                $this->graphUrl.'/photo/$value',
                [
                    RequestOptions::HEADERS => [
                        'Accept'        => 'image/*',
                        'Authorization' => 'Bearer '.$this->token,
                    ],
                ]
            );

            return (new MicrosoftAvatar)->setResponse($response);
        } catch (TransferException) {
            return null;
        }
    }
}
