---
category: Social / Platform
name: 4O2
---

# 4O2

```bash
composer require socialiteproviders/4o2
```

## Installation & Basic Usage

First install SocialiteProviders Manager by following the [Base Installation Guide](https://socialiteproviders.com/usage/).

Register your application and its callback URL in the [4O2 developer portal](https://4o2.org/dev). Use the registered `app_id` as the Socialite `client_id` and configure the exact callback URL as the redirect URI.

The provider uses the authorization code flow with S256 PKCE and requests the `openid` scope by default. See the [4O2 sign-in guide](https://4o2.org/docs/connect.md).

### Add configuration to `config/services.php`

```php
'4o2' => [
  'client_id' => env('FOURO2_CLIENT_ID'),
  'client_secret' => '',
  'redirect' => env('FOURO2_REDIRECT_URI'),
],
```

SocialiteProviders Manager expects the `client_secret` key. Set its value to an empty string.

### Add provider event listener

#### Laravel 11+

In your `AppServiceProvider` `boot` method, register the listener using the `Event` facade.

```php
Event::listen(function (\SocialiteProviders\Manager\SocialiteWasCalled $event) {
    $event->extendSocialite('4o2', \SocialiteProviders\FourO2\Provider::class);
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
        \SocialiteProviders\FourO2\FourO2ExtendSocialite::class.'@handle',
    ],
];
```
</details>

### Usage

Use session-enabled routes for both the redirect and the callback. Socialite stores the OAuth state and PKCE verifier in the session.

```php
// Redirect route
return Socialite::driver('4o2')->redirect();
```

```php
// Callback route
$user = Socialite::driver('4o2')->user();
```

### Returned User fields

- `id` is the pairwise `sub` returned by the 4O2 token endpoint. Use it as the account identifier for this application.
- `nickname`, `name`, `email` and `avatar` are `null`.
