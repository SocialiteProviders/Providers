---
category: Social / Platform
name: Yahoo! Japan
---

# Yahoo! Japan

```bash
composer require socialiteproviders/yahoojapan
```

## Installation & Basic Usage

Please see the [Base Installation Guide](https://socialiteproviders.com/usage/), then follow the provider specific instructions below.

- [Yahoo! JAPAN ID Federation v2 documentation](https://developer.yahoo.co.jp/yconnect/v2/) (Japanese)
- [Register an application](https://e.developer.yahoo.co.jp/register)

When registering your application, enable ID federation and select **server-side application** to obtain a client ID and client secret. The redirect URI must exactly match one of the registered URIs.

> **Note:** This provider retrieves user information from the Yahoo! JAPAN UserInfo API, which requires approval from Yahoo! JAPAN, even if you only request the `openid` scope. According to the documentation, only corporations, sole proprietors, universities, and research institutions can apply. You also need to enable the Attribute API for your application. To retrieve the name or email address, also add `姓名・生年・性別` or `メールアドレス` respectively under `利用するスコープ` in the application dashboard.

### Add configuration to `config/services.php`

```php
'yahoojapan' => [
  'client_id' => env('YAHOOJAPAN_CLIENT_ID'),
  'client_secret' => env('YAHOOJAPAN_CLIENT_SECRET'),
  'redirect' => env('YAHOOJAPAN_REDIRECT_URI'),
],
```

### Add provider event listener

#### Laravel 11+

In Laravel 11, the default `EventServiceProvider` provider was removed. Instead, add the listener using the `listen` method on the `Event` facade, in your `AppServiceProvider` `boot` method.

* Note: You do not need to add anything for the built-in socialite providers unless you override them with your own providers.

```php
Event::listen(function (\SocialiteProviders\Manager\SocialiteWasCalled $event) {
    $event->extendSocialite('yahoojapan', \SocialiteProviders\YahooJapan\Provider::class);
});
```

<details>
<summary>
Laravel 10 or below
</summary>
Configure the package's listener to listen for `SocialiteWasCalled` events.

Add the event to your `listen[]` array in `app/Providers/EventServiceProvider`. See the [Base Installation Guide](https://socialiteproviders.com/usage/) for detailed instructions.

```php
protected $listen = [
    \SocialiteProviders\Manager\SocialiteWasCalled::class => [
        // ... other providers
        \SocialiteProviders\YahooJapan\YahooJapanExtendSocialite::class.'@handle',
    ],
];
```
</details>

### Usage

You should now be able to use the provider like you would regularly use Socialite (assuming you have the facade installed):

```php
return Socialite::driver('yahoojapan')->redirect();
```

### Returned User fields

- `id`
- `email` (requires the `email` scope)
- `email_verified` (requires the `email` scope)
- `name` (requires the `profile` scope)
- `given_name` (requires the `profile` scope)
- `family_name` (requires the `profile` scope)

To receive the name and email address, you also need to register privacy policy and terms of use URLs for your application.

`nickname` and `avatar` are not mapped because, as of November 2026, the [UserInfo API documentation](https://developer.yahoo.co.jp/yconnect/v2/userinfo.html) states that it currently returns fixed values for them.

Only the `openid` scope is requested by default. To get the name and email address, add the scopes:

```php
return Socialite::driver('yahoojapan')
    ->scopes(['profile', 'email'])
    ->redirect();
```
