<?php

namespace SocialiteProviders\Tests\TelegramWebApp;

use InvalidArgumentException;
use LogicException;
use SocialiteProviders\Manager\Config;
use SocialiteProviders\TelegramWebApp\Provider;
use SocialiteProviders\Tests\TestCase;

class TelegramWebAppProviderTest extends TestCase
{
    protected function provider(): string
    {
        return Provider::class;
    }

    /**
     * initData fields as a Mini App receives them, signed with $botToken.
     * A null override drops the field.
     *
     * @return array<string, string>
     */
    private static function signedFields(array $overrides = [], string $botToken = self::CLIENT_SECRET): array
    {
        $fields = array_filter(array_merge([
            'query_id'  => 'AAHdF6IQAAAAAN0XohDhrOrc',
            'user'      => json_encode(['id' => 279058397, 'first_name' => 'Vladislav', 'username' => 'vdkfrost']),
            'auth_date' => (string) time(),
        ], $overrides), fn ($value) => $value !== null);

        ksort($fields);

        $checkString = implode("\n", array_map(fn ($key, $value) => $key.'='.$value, array_keys($fields), $fields));
        $fields['hash'] = hash_hmac('sha256', $checkString, hash_hmac('sha256', $botToken, 'WebAppData', true));

        return $fields;
    }

    public function test_fresh_init_data_is_accepted(): void
    {
        $user = $this->makeProvider($this->makeRequest(static::signedFields()))->user();

        $this->assertSame(279058397, $user->getId());
    }

    public function test_outdated_data_is_rejected(): void
    {
        $fields = static::signedFields(['auth_date' => (string) (time() - Provider::DEFAULT_MAX_AGE - 1)]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('outdated');

        $this->makeProvider($this->makeRequest($fields))->user();
    }

    public function test_data_without_auth_date_is_rejected(): void
    {
        $fields = static::signedFields(['auth_date' => null]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('outdated');

        $this->makeProvider($this->makeRequest($fields))->user();
    }

    public function test_max_age_is_configurable(): void
    {
        $recent = $this->makeProvider($this->makeRequest(static::signedFields(['auth_date' => (string) (time() - 30)])));
        $recent->setConfig(new Config(static::CLIENT_ID, static::CLIENT_SECRET, static::REDIRECT_URI, ['max_age' => 60]));
        $this->assertSame(279058397, $recent->user()->getId());

        $stale = $this->makeProvider($this->makeRequest(static::signedFields(['auth_date' => (string) (time() - 120)])));
        $stale->setConfig(new Config(static::CLIENT_ID, static::CLIENT_SECRET, static::REDIRECT_URI, ['max_age' => 60]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('outdated');

        $stale->user();
    }

    public function test_a_missing_bot_token_never_validates(): void
    {
        // Signed with an empty token, which anyone can do.
        $fields = static::signedFields([], '');

        foreach ([null, ''] as $botToken) {
            $provider = new Provider($this->makeRequest($fields), null, $botToken, null);

            try {
                $provider->user();
                $this->fail('initData must not validate without a bot token.');
            } catch (LogicException $e) {
                $this->assertStringContainsString('not configured', $e->getMessage());
            }
        }
    }
}
