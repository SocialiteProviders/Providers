<?php

namespace SocialiteProviders\AnyOAuth;

use GuzzleHttp\RequestOptions;
use Illuminate\Support\Arr;
use InvalidArgumentException;
use RuntimeException;
use SocialiteProviders\Manager\OAuth2\AbstractProvider;
use SocialiteProviders\Manager\OAuth2\User;

/**
 * @see https://anyoauth.com/integrations/
 */
class Provider extends AbstractProvider
{
    public const IDENTIFIER = 'ANYOAUTH';

    public const DEFAULT_BASE_URL = 'https://api.anyoauth.com';

    public const DEFAULT_PROVIDER = 'google';

    /**
     * Upstream providers AnyOAuth can broker.
     */
    public const PROVIDERS = ['google', 'github', 'email'];

    protected $scopes = [];

    /**
     * Per-request upstream provider override set by provider().
     *
     * @var string|null
     */
    protected $upstreamProvider;

    /**
     * Per-request base URL override set by baseUrl().
     *
     * @var string|null
     */
    protected $baseUrl;

    public static function additionalConfigKeys(): array
    {
        return ['base_url', 'provider'];
    }

    /**
     * Select the upstream provider: google, github or email.
     */
    public function provider(string $provider): static
    {
        $this->upstreamProvider = $this->validateProvider($provider);

        return $this;
    }

    /**
     * Override the AnyOAuth API origin, for self-hosted instances, local development or tests.
     */
    public function baseUrl(string $baseUrl): static
    {
        $this->baseUrl = $this->normalizeBaseUrl($baseUrl);

        return $this;
    }

    protected function usesPKCE(): bool
    {
        return true;
    }

    protected function getAuthUrl($state): string
    {
        return $this->buildAuthUrlFromBase($this->getBaseUrl().'/authorize', $state);
    }

    protected function getTokenUrl(): string
    {
        return $this->getBaseUrl().'/v1/token';
    }

    protected function getCodeFields($state = null): array
    {
        $fields = parent::getCodeFields($state);
        $fields['provider'] = $this->getProviderName();

        return $fields;
    }

    protected function getTokenFields($code): array
    {
        $fields = parent::getTokenFields($code);
        unset($fields['provider']);

        return $fields;
    }

    protected function getUserByToken($token): array
    {
        $response = $this->getHttpClient()->get($this->getBaseUrl().'/v1/profile', [
            RequestOptions::HEADERS => [
                'Accept'        => 'application/json',
                'Authorization' => 'Bearer '.$token,
            ],
        ]);

        $user = json_decode((string) $response->getBody(), true);

        if (! is_array($user) || ! isset($user['subject']) || ! is_string($user['subject'])) {
            throw new RuntimeException('AnyOAuth returned an invalid profile: missing string "subject".');
        }

        return $user;
    }

    protected function mapUserToObject(array $user): User
    {
        return (new User)->setRaw($user)->map([
            'id'       => Arr::get($user, 'subject'),
            'nickname' => Arr::get($user, 'username'),
            'name'     => Arr::get($user, 'name'),
            'email'    => Arr::get($user, 'email'),
            'avatar'   => Arr::get($user, 'avatarUrl'),
        ]);
    }

    protected function getProviderName(): string
    {
        if ($this->upstreamProvider !== null) {
            return $this->upstreamProvider;
        }

        $provider = $this->getConfig('provider', self::DEFAULT_PROVIDER);

        if ($provider === null) {
            return self::DEFAULT_PROVIDER;
        }

        if (! is_string($provider)) {
            throw new InvalidArgumentException('AnyOAuth provider must be google, github or email.');
        }

        return $this->validateProvider($provider);
    }

    protected function getBaseUrl(): string
    {
        if ($this->baseUrl !== null) {
            return $this->baseUrl;
        }

        $baseUrl = $this->getConfig('base_url', self::DEFAULT_BASE_URL);

        if (! is_string($baseUrl)) {
            throw new InvalidArgumentException('AnyOAuth base_url must be a string.');
        }

        return $this->normalizeBaseUrl($baseUrl);
    }

    protected function validateProvider(string $provider): string
    {
        if (! in_array($provider, self::PROVIDERS, true)) {
            throw new InvalidArgumentException('AnyOAuth provider must be google, github or email.');
        }

        return $provider;
    }

    protected function normalizeBaseUrl(string $baseUrl): string
    {
        $baseUrl = rtrim(trim($baseUrl), '/');
        $parts = parse_url($baseUrl);
        $scheme = is_array($parts) ? ($parts['scheme'] ?? null) : null;
        $loopback = is_array($parts) && in_array($parts['host'] ?? null, ['localhost', '127.0.0.1', '[::1]'], true);

        if (! is_array($parts) || ($scheme !== 'https' && ! ($scheme === 'http' && $loopback))) {
            throw new InvalidArgumentException('AnyOAuth base_url must use HTTPS (HTTP is allowed only for loopback).');
        }

        if (($parts['path'] ?? '/') !== '/' || isset($parts['query']) || isset($parts['fragment'])) {
            throw new InvalidArgumentException('AnyOAuth base_url must be an origin without a path.');
        }

        return $baseUrl;
    }
}
