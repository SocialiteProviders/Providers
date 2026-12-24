<?php

namespace SocialiteProviders\Tests\MaxWebApp;

use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use SocialiteProviders\Manager\Config;
use SocialiteProviders\MaxWebApp\OutdatedInitDataException;
use SocialiteProviders\MaxWebApp\Provider;
use SocialiteProviders\Tests\TestCase;

class MaxWebAppProviderTest extends TestCase
{
    protected function provider(): string
    {
        return Provider::class;
    }

    /**
     * initData fields as a MAX mini app receives them, signed with $botToken.
     * A null override drops the field.
     *
     * @return array<string, string>
     */
    private static function signedFields(array $overrides = [], string $botToken = self::CLIENT_SECRET): array
    {
        $fields = array_filter(array_merge([
            'query_id'  => '00000000-0000-4000-8000-000000000001',
            'user'      => json_encode([
                'id'            => 100000001,
                'first_name'    => 'Test',
                'last_name'     => 'User',
                'username'      => 'test_user',
                'language_code' => 'ru',
                'photo_url'     => 'https://example.com/avatar.jpg',
            ]),
            'chat'      => json_encode(['id' => -100000002, 'type' => 'DIALOG']),
            'auth_date' => (string) time(),
        ], $overrides), fn ($value) => $value !== null);

        return static::sign($fields, $botToken);
    }

    /**
     * @param  array<string, string>  $fields
     * @return array<string, string>
     */
    private static function sign(array $fields, string $botToken): array
    {
        ksort($fields);

        $checkString = implode("\n", array_map(fn ($key, $value) => $key.'='.$value, array_keys($fields), $fields));
        $fields['hash'] = hash_hmac('sha256', $checkString, hash_hmac('sha256', $botToken, 'WebAppData', true));

        return $fields;
    }

    /**
     * The query string window.WebApp.initData holds.
     */
    private static function encode(array $fields): string
    {
        return http_build_query($fields, '', '&', PHP_QUERY_RFC3986);
    }

    public function test_the_user_is_mapped_from_init_data(): void
    {
        $user = $this->makeProvider()->userFromInitData(static::encode(static::signedFields()));

        $this->assertSame(100000001, $user->getId());
        $this->assertSame('test_user', $user->getNickname());
        $this->assertSame('Test User', $user->getName());
        $this->assertSame('https://example.com/avatar.jpg', $user->getAvatar());
        $this->assertSame('ru', $user->getRaw()['language_code']);
    }

    public function test_init_data_spread_over_the_query_string_still_works(): void
    {
        $user = $this->makeProvider($this->makeRequest(static::signedFields()))->user();

        $this->assertSame(100000001, $user->getId());
    }

    public function test_an_empty_query_value_nulled_by_laravel_middleware_still_validates(): void
    {
        $fields = static::signedFields(['start_param' => '']);
        $fields['start_param'] = null; // what ConvertEmptyStringsToNull leaves in the query bag

        $user = $this->makeProvider($this->makeRequest($fields))->user();

        $this->assertSame(100000001, $user->getId());
    }

    public function test_unrelated_request_parameters_do_not_affect_user_from_init_data(): void
    {
        $request = $this->makeRequest(['redirect' => '/profile']);

        $user = $this->makeProvider($request)->userFromInitData(static::encode(static::signedFields()));

        $this->assertSame(100000001, $user->getId());
    }

    public function test_tampered_data_is_rejected(): void
    {
        $fields = static::signedFields();
        $fields['user'] = str_replace('100000001', '1', $fields['user']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid MAX WebApp data');

        $this->makeProvider()->userFromInitData(static::encode($fields));
    }

    public function test_an_upper_case_hash_is_accepted(): void
    {
        $fields = static::signedFields();
        $fields['hash'] = strtoupper($fields['hash']);

        $this->assertSame(100000001, $this->makeProvider()->userFromInitData(static::encode($fields))->getId());
    }

    public function test_every_field_is_covered_by_the_hash(): void
    {
        $fields = static::signedFields();
        unset($fields['chat']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid MAX WebApp data');

        $this->makeProvider()->userFromInitData(static::encode($fields));
    }

    public function test_data_signed_for_another_bot_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid MAX WebApp data');

        $this->makeProvider()->userFromInitData(static::encode(static::signedFields([], 'another-bot-token')));
    }

    public function test_outdated_data_is_rejected(): void
    {
        $fields = static::signedFields(['auth_date' => (string) (time() - Provider::DEFAULT_MAX_AGE - 1)]);

        $this->expectException(OutdatedInitDataException::class);
        $this->expectExceptionMessage('outdated');

        $this->makeProvider()->userFromInitData(static::encode($fields));
    }

    public static function unusableAuthDates(): array
    {
        return [
            'missing'      => [null],
            'empty'        => [''],
            'not a number' => ['yesterday'],
        ];
    }

    #[DataProvider('unusableAuthDates')]
    public function test_data_without_a_usable_auth_date_is_invalid_rather_than_outdated(?string $authDate): void
    {
        $fields = static::signedFields(['auth_date' => $authDate]);

        try {
            $this->makeProvider()->userFromInitData(static::encode($fields));
            $this->fail('initData without a usable auth_date was accepted.');
        } catch (InvalidArgumentException $e) {
            $this->assertNotInstanceOf(OutdatedInitDataException::class, $e);
            $this->assertSame('Invalid MAX WebApp data', $e->getMessage());
        }
    }

    public function test_max_age_is_configurable(): void
    {
        $provider = $this->makeProvider();
        $provider->setConfig(new Config(static::CLIENT_ID, static::CLIENT_SECRET, static::REDIRECT_URI, ['max_age' => 60]));

        $recent = static::signedFields(['auth_date' => (string) (time() - 30)]);
        $this->assertSame(100000001, $provider->userFromInitData(static::encode($recent))->getId());

        $this->expectException(OutdatedInitDataException::class);
        $this->expectExceptionMessage('outdated');

        $provider->userFromInitData(static::encode(static::signedFields(['auth_date' => (string) (time() - 120)])));
    }

    public static function malformedInitData(): array
    {
        $withoutHash = static::signedFields();
        unset($withoutHash['hash']);

        return [
            'empty string'      => [''],
            'not a query'       => ['garbage'],
            'missing hash'      => [static::encode($withoutHash)],
            'hash as an array'  => [static::encode(array_merge(static::signedFields(), ['hash' => ['x']]))],
            'field as an array' => [static::encode(array_merge(static::signedFields(), ['user' => ['id' => 1]]))],
            'user is not json'  => [static::encode(static::signedFields(['user' => 'not-json']))],
            'user without id'   => [static::encode(static::signedFields(['user' => json_encode(['first_name' => 'X'])]))],
            // Both have the same hash as the two fields x=1 and y=2.
            'newline in key'    => [static::encode(static::signedFields(["x=1\ny" => '2']))],
            'newline in value'  => [static::encode(static::signedFields(['x' => "1\ny=2"]))],
            'too many fields'   => [static::encode(static::signedFields()).str_repeat('&x=1', (int) ini_get('max_input_vars'))],
        ];
    }

    #[DataProvider('malformedInitData')]
    public function test_malformed_data_is_refused_without_php_errors(string $initData): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->makeProvider()->userFromInitData($initData);
    }

    public function test_a_missing_bot_token_never_validates(): void
    {
        // Signed with an empty token, which anyone can do.
        $initData = static::encode(static::signedFields([], ''));

        foreach ([null, ''] as $botToken) {
            $provider = new Provider($this->makeRequest(), null, $botToken, null);

            try {
                $provider->userFromInitData($initData);
                $this->fail('initData must not validate without a bot token.');
            } catch (LogicException $e) {
                $this->assertStringContainsString('not configured', $e->getMessage());
            }
        }
    }

    public function test_redirect_explains_that_mini_apps_have_no_redirect(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('userFromInitData()');

        $this->makeProvider()->redirect();
    }
}
