<?php

namespace SocialiteProviders\VKID;

use GuzzleHttp\RequestOptions;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Laravel\Socialite\Two\InvalidStateException;
use RuntimeException;
use SocialiteProviders\Manager\OAuth2\AbstractProvider;
use SocialiteProviders\Manager\OAuth2\User;

class Provider extends AbstractProvider
{
    /**
     * Unique Provider Identifier.
     */
    public const IDENTIFIER = 'VKID';

    /**
     * {@inheritdoc}
     */
    protected $scopes = ['email'];

    /**
     * {@inheritdoc}
     */
    protected $scopeSeparator = ' ';

    /**
     * {@inheritdoc}
     */
    protected $usesPKCE = true;

    /**
     * Cached OAuth callback payload (supports both query params and `payload` JSON).
     *
     * @var array{code?: ?string, state?: ?string, device_id?: ?string, type?: ?string}|null
     */
    private $callbackPayload;

    /**
     * {@inheritdoc}
     */
    public static function additionalConfigKeys()
    {
        return [
            'pkce_ttl',
            'cache_store',
            'cache_prefix',
        ];
    }

    /**
     * {@inheritdoc}
     *
     * VK ID requires `state` (at least 32 characters) even when the driver is
     * stateless. Session flows keep the PKCE verifier in the session; only
     * `stateless()` stores it in the cache, keyed by that `state`.
     */
    public function redirect()
    {
        if (! $this->isStateless()) {
            return parent::redirect();
        }

        return new RedirectResponse($this->getAuthUrl($this->getState()));
    }

    /**
     * {@inheritdoc}
     */
    protected function getAuthUrl($state)
    {
        return $this->buildAuthUrlFromBase('https://id.vk.ru/authorize', $state);
    }

    /**
     * {@inheritdoc}
     */
    protected function getTokenUrl()
    {
        return 'https://id.vk.ru/oauth2/auth';
    }

    /**
     * {@inheritdoc}
     */
    protected function getCodeFields($state = null)
    {
        if (! $this->isStateless()) {
            return parent::getCodeFields($state);
        }

        $verifier = $this->getCodeVerifier();

        $fields = array_merge([
            'client_id'     => $this->clientId,
            'redirect_uri'  => $this->redirectUrl,
            'scope'         => $this->formatScopes($this->getScopes(), $this->scopeSeparator),
            'response_type' => 'code',
            'state'         => $state ?: $this->getState(),
        ], $this->parameters);

        $fields['state'] = (string) $fields['state'];
        $fields['code_challenge'] = $this->codeChallengeS256($verifier);
        $fields['code_challenge_method'] = $this->getCodeChallengeMethod();

        $this->cache()->put(
            $this->pkceCacheKey($fields['state']),
            $verifier,
            now()->addMinutes((int) $this->getConfig('pkce_ttl', 10))
        );

        return $fields;
    }

    /**
     * {@inheritdoc}
     */
    protected function getTokenFields($code)
    {
        $payload = $this->callbackPayload();
        $deviceId = $payload['device_id'] ?? null;

        if (! is_string($deviceId) || $deviceId === '') {
            throw new RuntimeException('VK ID: missing device_id in callback.');
        }

        $state = $payload['state'] ?? null;

        if ($this->isStateless()) {
            if (! is_string($state) || $state === '') {
                throw new RuntimeException('VK ID: missing state in callback.');
            }

            $verifier = $this->cache()->pull($this->pkceCacheKey($state));

            if (! is_string($verifier) || $verifier === '') {
                throw new InvalidStateException('VK ID: authorization timed out. Please try again.');
            }

            $fields = array_merge([
                'grant_type'    => 'authorization_code',
                'client_id'     => $this->clientId,
                'client_secret' => $this->clientSecret,
                'code'          => $code,
                'redirect_uri'  => $this->redirectUrl,
            ], $this->parameters);

            $fields['code_verifier'] = $verifier;
            $fields['device_id'] = $deviceId;
            $fields['state'] = $state;

            return $fields;
        }

        $fields = parent::getTokenFields($code);
        $fields['device_id'] = $deviceId;

        if (is_string($state) && $state !== '') {
            $fields['state'] = $state;
        }

        return $fields;
    }

    /**
     * {@inheritdoc}
     */
    protected function getCode()
    {
        $code = $this->callbackPayload()['code'] ?? null;

        if (! is_string($code) || $code === '') {
            throw new RuntimeException('VK ID: missing authorization code.');
        }

        return $code;
    }

    /**
     * {@inheritdoc}
     *
     * VK ID may return `state` inside a `payload` JSON body rather than the
     * query string. Compare that value with the session, same as the verifier.
     */
    protected function hasInvalidState()
    {
        if ($this->isStateless()) {
            return false;
        }

        $state = $this->request->session()->pull('state');
        $requestState = $this->callbackPayload()['state'] ?? null;

        return empty($state) || ! is_string($requestState) || ! hash_equals($state, $requestState);
    }

    /**
     * {@inheritdoc}
     */
    protected function getUserByToken($token)
    {
        $response = $this->getHttpClient()->post('https://id.vk.ru/oauth2/user_info', [
            RequestOptions::HEADERS     => ['Accept' => 'application/json'],
            RequestOptions::FORM_PARAMS => [
                'access_token' => is_array($token) ? $token['access_token'] : $token,
                'client_id'    => $this->clientId,
            ],
            RequestOptions::HTTP_ERRORS => false,
        ]);

        $contents = (string) $response->getBody();
        $decoded = json_decode($contents, true);

        if (! is_array($decoded)) {
            throw new RuntimeException(sprintf(
                'Invalid JSON response from VK: %s',
                $contents
            ));
        }

        if (! isset($decoded['user']) || ! is_array($decoded['user'])) {
            throw new RuntimeException(sprintf(
                'VK ID user_info error: %s',
                $this->userInfoErrorMessage($decoded, $contents)
            ));
        }

        return $decoded['user'];
    }

    /**
     * {@inheritdoc}
     */
    protected function mapUserToObject(array $user)
    {
        return (new User)->setRaw($user)->map([
            'id'     => (string) Arr::get($user, 'user_id'),
            'name'   => trim((string) Arr::get($user, 'first_name').' '.(string) Arr::get($user, 'last_name')) ?: null,
            'email'  => Arr::get($user, 'email'),
            'avatar' => Arr::get($user, 'avatar'),
        ]);
    }

    /**
     * @return array{code?: ?string, state?: ?string, device_id?: ?string, type?: ?string}
     */
    protected function callbackPayload()
    {
        if ($this->callbackPayload !== null) {
            return $this->callbackPayload;
        }

        $rawPayload = $this->request->input('payload');

        if (is_string($rawPayload) && $rawPayload !== '') {
            $decoded = json_decode($rawPayload, true);

            if (is_array($decoded)) {
                return $this->callbackPayload = [
                    'code'      => isset($decoded['code']) ? (string) $decoded['code'] : null,
                    'state'     => isset($decoded['state']) ? (string) $decoded['state'] : null,
                    'device_id' => isset($decoded['device_id']) ? (string) $decoded['device_id'] : null,
                    'type'      => isset($decoded['type']) ? (string) $decoded['type'] : null,
                ];
            }
        }

        return $this->callbackPayload = [
            'code'      => $this->request->input('code') !== null ? (string) $this->request->input('code') : null,
            'state'     => $this->request->input('state') !== null ? (string) $this->request->input('state') : null,
            'device_id' => $this->request->input('device_id') !== null ? (string) $this->request->input('device_id') : null,
        ];
    }

    /**
     * @return string
     */
    protected function pkceCacheKey($state)
    {
        $prefix = (string) $this->getConfig('cache_prefix', 'socialite:vkid:pkce:');

        return $prefix.$state;
    }

    /**
     * @return Repository
     */
    protected function cache()
    {
        $store = $this->getConfig('cache_store');

        if (is_string($store) && $store !== '') {
            return Cache::store($store);
        }

        return Cache::store();
    }

    /**
     * @param  string  $verifier
     * @return string
     */
    protected function codeChallengeS256($verifier)
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    /**
     * @param  array<string, mixed>  $decoded
     */
    protected function userInfoErrorMessage(array $decoded, string $contents): string
    {
        $message = $decoded['error_description'] ?? null;

        if (is_string($message) && $message !== '') {
            return $message;
        }

        $error = $decoded['error'] ?? null;

        if (is_string($error) && $error !== '') {
            return $error;
        }

        if (is_array($error)) {
            $nested = $error['error_msg'] ?? $error['error_description'] ?? null;

            if (is_string($nested) && $nested !== '') {
                return $nested;
            }
        }

        return $contents;
    }
}
