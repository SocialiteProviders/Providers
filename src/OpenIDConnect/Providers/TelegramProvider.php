<?php

namespace SocialiteProviders\OpenIDConnect\Providers;

use InvalidArgumentException;
use SocialiteProviders\OpenIDConnect\Provider;

/**
 * Telegram Login. Telegram's `sub` is an opaque value; the numeric user id
 * that bots and Mini Apps know arrives as the `id` claim of the `profile`
 * scope, so that is what getId() returns.
 *
 * @see https://core.telegram.org/bots/telegram-login
 */
class TelegramProvider extends Provider
{
    // Telegram has no `email` scope.
    protected $scopes = ['openid', 'profile'];

    protected function configDefaults(array $config): array
    {
        return [
            'base_url' => 'https://oauth.telegram.org',
        ];
    }

    /**
     * `profile` is requested even when the scopes are narrowed: without it
     * the id_token carries no Telegram user id.
     */
    public function getScopes(): array
    {
        return array_values(array_unique([...parent::getScopes(), 'profile']));
    }

    /**
     * Telegram has no UserInfo endpoint (its discovery document advertises
     * none), and every claim is already in the id_token.
     */
    protected function getUserByToken($token)
    {
        return null;
    }

    /**
     * A token without `id` is refused rather than keyed by `sub`. Besides a
     * missing `profile` scope, the cause can be the bot's signing algorithm:
     * Telegram keeps EdDSA and ES256K tokens to the `openid` claims, while its
     * token response still reports `profile` as granted.
     */
    protected function mapUserToObject(array $user)
    {
        $id = $user['id'] ?? null;

        if (! is_int($id) && ! (is_string($id) && preg_match('/^\d+$/', $id) === 1)) {
            throw new InvalidArgumentException(
                'JWT: Missing the Telegram user id claim. It needs the profile scope and a bot signing its ID tokens with RS256 or ES256: '
                .'Telegram leaves it out of EdDSA and ES256K tokens.',
                401,
            );
        }

        $mapped = parent::mapUserToObject($user);

        return $mapped->map(array_merge($mapped->attributes, [
            'id'       => (string) $id,
            'nickname' => $user['preferred_username'] ?? null,
            'avatar'   => $user['picture'] ?? null,
        ]));
    }
}
