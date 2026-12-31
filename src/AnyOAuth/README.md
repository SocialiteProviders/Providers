---
category: Social / Platform
---

# AnyOAuth

[AnyOAuth](https://anyoauth.com) is an OAuth 2.0 broker for Google, GitHub and passwordless email.
This provider adds it to Laravel Socialite using Authorization Code + PKCE (S256). Your application
receives a project-scoped profile and keeps its own session; upstream provider tokens never reach your
application.

Provider documentation and the integration overview live at
[https://anyoauth.com/integrations/](https://anyoauth.com/integrations/).

```bash
composer require socialiteproviders/anyoauth
```

## Installation & Basic Usage

Please see the [Base Installation Guide](https://socialiteproviders.com/usage/), then follow the provider specific instructions below.

### Create an AnyOAuth project

1. Create a project in the AnyOAuth dashboard (see [https://anyoauth.com](https://anyoauth.com)).
2. Register your exact callback URL, e.g. `https://your-app.test/auth/anyoauth/callback`.
3. Copy the project's client ID and client secret.

### Add configuration to `config/services.php`

```php
'anyoauth' => [
  'client_id' => env('ANYOAUTH_CLIENT_ID'),
  'client_secret' => env('ANYOAUTH_CLIENT_SECRET'),
  'redirect' => env('ANYOAUTH_REDIRECT_URI'),
  'base_url' => env('ANYOAUTH_BASE_URL', 'https://api.anyoauth.com'),
  'provider' => env('ANYOAUTH_PROVIDER', 'google'), // google, github or email
],
```

`base_url` is optional and defaults to `https://api.anyoauth.com`. It must be an origin with HTTPS;
HTTP is allowed only for loopback hosts such as `http://localhost:8787`.
`provider` is optional and defaults to `google`.

### Add provider event listener

#### Laravel 11+

In Laravel 11, the default `EventServiceProvider` provider was removed. Instead, add the listener using the `listen` method on the `Event` facade, in your `AppServiceProvider` `boot` method.

* Note: You do not need to add anything for the built-in socialite providers unless you override them with your own providers.

```php
Event::listen(function (\SocialiteProviders\Manager\SocialiteWasCalled $event) {
    $event->extendSocialite('anyoauth', \SocialiteProviders\AnyOAuth\Provider::class);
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
        \SocialiteProviders\AnyOAuth\AnyOAuthExtendSocialite::class.'@handle',
    ],
];
```
</details>

### Usage

You should now be able to use the provider like you would regularly use Socialite (assuming you have the facade installed):

```php
return Socialite::driver('anyoauth')->redirect();
```

Handle the callback in the same route group so the session is available (PKCE and state are stored in
the session):

```php
use Laravel\Socialite\Facades\Socialite;

Route::get('/auth/anyoauth/callback', function () {
    $anyoauth = Socialite::driver('anyoauth')->user();

    // $anyoauth->getId() is the stable, project-scoped subject.
    // Identify accounts by subject; do not merge accounts by email.
});
```

To offer separate Google, GitHub and email buttons, override the configured provider per request:

```php
return Socialite::driver('anyoauth')->provider('github')->redirect();
```

The callback stays the same. `provider()` accepts `google`, `github` or `email` and throws an
`InvalidArgumentException` for anything else; `baseUrl()` accepts a per-request origin with the same
validation as the config key.

### Returned User fields

- `id` - the AnyOAuth `subject` (stable, project-scoped identifier)
- `nickname` - `username` (may be `null`)
- `name` - display name (may be `null`)
- `email` - email address (may be `null`)
- `avatar` - `avatarUrl` (may be `null`)

`getRaw()` returns the full profile from `/v1/profile` (`subject`, `provider`, `providerSubject`,
`name`, `username`, `email`, `emailVerified`, `avatarUrl`).

### Testing

```bash
vendor/bin/phpunit --testsuite Providers --filter 'SocialiteProviders\\Tests\\AnyOAuth\\'
```

The test suite covers the authorization URL, configured and per-request provider selection, PKCE
S256, state, the token exchange, profile mapping and invalid profile responses without contacting
AnyOAuth.
