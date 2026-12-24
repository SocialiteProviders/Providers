<?php

namespace SocialiteProviders\TelegramWebApp;

use InvalidArgumentException;
use LogicException;
use SocialiteProviders\Manager\OAuth2\AbstractProvider;
use SocialiteProviders\Manager\OAuth2\User;

/**
 * Logs in the user of a Telegram Mini App from the signed Telegram.WebApp.initData
 * the Mini App sends to its backend. There is no OAuth redirect or token.
 *
 * @see https://core.telegram.org/bots/webapps#validating-data-received-via-the-mini-app
 */
class Provider extends AbstractProvider
{
    /**
     * Unique Provider Identifier.
     */
    public const IDENTIFIER = 'TELEGRAMWEBAPP';

    /**
     * How long initData stays valid, in seconds, unless `max_age` is configured.
     */
    public const DEFAULT_MAX_AGE = 86400;

    /**
     * {@inheritdoc}
     */
    public static function additionalConfigKeys(): array
    {
        return ['max_age'];
    }

    /**
     * Telegram hands initData straight to the Mini App: there is nothing to redirect to.
     */
    public function redirect()
    {
        throw $this->noOAuthFlow();
    }

    protected function getAuthUrl($state): string
    {
        throw $this->noOAuthFlow();
    }

    protected function getTokenUrl(): string
    {
        throw $this->noOAuthFlow();
    }

    /**
     * {@inheritdoc}
     */
    protected function getUserByToken($token)
    {
        throw $this->noOAuthFlow();
    }

    /**
     * {@inheritdoc}
     */
    protected function mapUserToObject(array $user)
    {
        $name = trim(sprintf('%s %s', $user['first_name'] ?? '', $user['last_name'] ?? ''));

        return (new User)->setRaw($user)->map([
            'id'       => $user['id'],
            'nickname' => $user['username'] ?? $user['first_name'] ?? null,
            'name'     => ! empty($name) ? $name : null,
            'avatar'   => $user['photo_url'] ?? null,
        ]);
    }

    /**
     * Validates initData spread over the query string, e.g. a request to
     * "/auth/telegram?" + Telegram.WebApp.initData. The query string must carry
     * nothing else, and it ends up in access logs: prefer userFromInitData().
     */
    public function user()
    {
        return $this->userFromData($this->request->query());
    }

    /**
     * Validates the raw Telegram.WebApp.initData string, e.g. sent in a request header.
     */
    public function userFromInitData(string $initData): User
    {
        // Too many fields raise a PHP warning; whatever is parsed still has to match the hash.
        @parse_str($initData, $data);

        return $this->userFromData($data);
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    protected function userFromData(array $data): User
    {
        // Anyone can sign initData with an empty token, so a missing one must not validate.
        if (! is_string($this->clientSecret) || $this->clientSecret === '') {
            throw new LogicException('Telegram WebApp: the bot token (client_secret) is not configured.');
        }

        if (! $this->validateTelegramHash($data)) {
            throw new InvalidArgumentException('Invalid Telegram WebApp data');
        }

        $authDate = $data['auth_date'] ?? null;

        if (! is_string($authDate) || preg_match('/^\d+$/', $authDate) !== 1) {
            throw new InvalidArgumentException('Invalid Telegram WebApp data');
        }

        if (! $this->isFresh((int) $authDate)) {
            throw new OutdatedInitDataException('Telegram WebApp data is outdated');
        }

        $telegramUser = json_decode((string) ($data['user'] ?? ''), true);

        if (! is_array($telegramUser) || ! isset($telegramUser['id'])) {
            throw new InvalidArgumentException('User data not found in Telegram WebApp response');
        }

        return $this->mapUserToObject($telegramUser);
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    private function validateTelegramHash(array $data): bool
    {
        $hash = $data['hash'] ?? null;
        unset($data['hash']);

        if (! is_string($hash)) {
            return false;
        }

        // initData is flat: every field is a string (null once Laravel's
        // ConvertEmptyStringsToNull has seen an empty query value).
        foreach ($data as $key => $value) {
            if (! is_string($value) && $value !== null) {
                return false;
            }

            // The hash covers the fields joined with newlines, so none may contain one.
            if (str_contains($key.$value, "\n")) {
                return false;
            }
        }

        ksort($data);

        $checkString = implode("\n", array_map(
            fn ($key, $value) => $key.'='.$value,
            array_keys($data),
            $data,
        ));

        $secret = hash_hmac('sha256', $this->clientSecret, 'WebAppData', true);

        return hash_equals(hash_hmac('sha256', $checkString, $secret), $hash);
    }

    /**
     * auth_date is signed, so a replayed initData cannot be refreshed.
     */
    private function isFresh(int $authDate): bool
    {
        $configured = $this->getConfig('max_age');
        $maxAge = is_numeric($configured) ? (int) $configured : static::DEFAULT_MAX_AGE;

        return $maxAge >= time() - $authDate;
    }

    private function noOAuthFlow(): LogicException
    {
        return new LogicException(
            'Telegram Mini Apps have no OAuth redirect or token: validate Telegram.WebApp.initData with userFromInitData() or user().'
        );
    }
}
