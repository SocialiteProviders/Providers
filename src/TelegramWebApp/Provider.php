<?php

namespace SocialiteProviders\TelegramWebApp;

use InvalidArgumentException;
use LogicException;
use SocialiteProviders\Manager\OAuth2\AbstractProvider;
use SocialiteProviders\Manager\OAuth2\User;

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

    protected function getAuthUrl($state): string
    {
        return null;
    }

    protected function getTokenUrl(): string
    {
        return null;
    }

    /**
     * {@inheritdoc}
     */
    protected function getUserByToken($token)
    {
        return null;
    }

    /**
     * {@inheritdoc}
     */
    protected function mapUserToObject(array $user)
    {
        $name = trim(sprintf('%s %s', $user['first_name'] ?? '', $user['last_name'] ?? ''));

        return (new User)->setRaw($user)->map([
            'id'        => $user['id'],
            'nickname'  => $user['username'] ?? $user['first_name'],
            'name'      => ! empty($name) ? $name : null,
            'avatar'    => $user['photo_url'] ?? null,
        ]);
    }

    /**
     * {@inheritdoc}
     */
    public function user()
    {
        // Anyone can sign initData with an empty token, so a missing one must not validate.
        if (! is_string($this->clientSecret) || $this->clientSecret === '') {
            throw new LogicException('Telegram WebApp: the bot token (client_secret) is not configured.');
        }

        $data = $this->request->query();

        if (! $this->validateTelegramHash($data)) {
            throw new InvalidArgumentException('Invalid Telegram WebApp data');
        }

        if (! $this->isFresh($data['auth_date'] ?? null)) {
            throw new InvalidArgumentException('Telegram WebApp data is outdated');
        }

        $userString = $data['user'] ?? null;
        if (! $userString) {
            throw new InvalidArgumentException('User data not found in Telegram WebApp response');
        }

        $telegramUser = json_decode($userString, true);
        if (! $telegramUser) {
            throw new InvalidArgumentException('Invalid user data format');
        }

        return $this->mapUserToObject($telegramUser);
    }

    private function validateTelegramHash(array $data): bool
    {
        $sign = $data['hash'];

        $checkString = collect($data)
            ->except('hash')
            ->sortKeys()
            ->transform(fn ($v, $k) => "$k=$v")
            ->join("\n");

        $secret = hash_hmac('sha256', $this->clientSecret, 'WebAppData', true);
        $calculatedHash = bin2hex(hash_hmac('sha256', $checkString, $secret, true));

        return hash_equals($sign, $calculatedHash);
    }

    /**
     * auth_date is signed, so a replayed initData cannot be refreshed.
     */
    private function isFresh(mixed $authDate): bool
    {
        if (! is_string($authDate) || preg_match('/^\d+$/', $authDate) !== 1) {
            return false;
        }

        $configured = $this->getConfig('max_age');
        $maxAge = is_numeric($configured) ? (int) $configured : static::DEFAULT_MAX_AGE;

        return $maxAge >= time() - (int) $authDate;
    }
}
