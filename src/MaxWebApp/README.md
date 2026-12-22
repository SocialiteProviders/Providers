---
category: Social / Platform
name: MAX Web App
---

# MaxWebApp

```bash
composer require socialiteproviders/maxwebapp
```

## Installation & Basic Usage

Please see the [Base Installation Guide](https://socialiteproviders.com/usage/), then follow the provider specific instructions below.

This provider logs in the user of a [MAX mini app](https://dev.max.ru/docs/webapps/introduction). There is no OAuth redirect: MAX hands the mini app a signed `window.WebApp.initData` string, the mini app sends it to your backend, and the provider [validates it](https://dev.max.ru/docs/webapps/validation) with your bot token. MAX signs initData the same way Telegram does, so this provider works like [Telegram Web App](https://socialiteproviders.com/TelegramWebApp/).

## Configuration

Bots and mini apps are created on the [MAX platform for partners](https://business.max.ru/self), which is open to Russian legal entities, sole proprietors and self-employed people: the profile is verified and the bot goes through moderation (see [connection](https://dev.max.ru/docs/maxbusiness/connection/) and [creating a bot](https://dev.max.ru/docs/chatbots/bots-create/create/)). The mini app page needs the [MAX Bridge script](https://dev.max.ru/docs/webapps/bridge) (`https://st.max.ru/js/max-web-app.js`).

Then add the bot to `config/services.php`. `client_secret` is the bot's access token; there is no client id or redirect.

```php
'maxwebapp' => [
    'client_id' => null,
    'client_secret' => env('MAX_BOT_TOKEN'),
    'redirect' => null,
    // Optional: how long initData stays valid, in seconds (default 3600).
    'max_age' => env('MAX_WEBAPP_MAX_AGE'),
],
```

initData older than `max_age` is rejected, and nothing validates while `client_secret` is empty.

### Add provider event listener

#### Laravel 11+

In Laravel 11, the default `EventServiceProvider` provider was removed. Instead, add the listener using the `listen` method on the `Event` facade, in your `AppServiceProvider` `boot` method.

* Note: You do not need to add anything for the built-in socialite providers unless you override them with your own providers.

```php
Event::listen(function (\SocialiteProviders\Manager\SocialiteWasCalled $event) {
    $event->extendSocialite('maxwebapp', \SocialiteProviders\MaxWebApp\Provider::class);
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
        \SocialiteProviders\MaxWebApp\MaxWebAppExtendSocialite::class.'@handle',
    ],
];
```
</details>

### Usage

Send the raw `initData` from the mini app, for example in a header:

```js
await fetch('/auth/max', {
    method: 'POST',
    headers: { 'X-Max-Init-Data': window.WebApp.initData },
});
```

and validate it on the backend:

```php
$user = Socialite::driver('maxwebapp')->userFromInitData($request->header('X-Max-Init-Data', ''));
```

`user()` reads initData spread over the query string of the current request (`'/auth/max?' + initData`) instead. The query string must then carry nothing else, and signed initData ends up in access logs, so prefer a header.

Both throw an `InvalidArgumentException` when the data is forged, malformed or older than `max_age`. For data that is only older than `max_age` it is an `OutdatedInitDataException`, so the app can tell the user to reopen the mini app instead of refusing them:

```php
use InvalidArgumentException;
use SocialiteProviders\MaxWebApp\OutdatedInitDataException;

try {
    $user = Socialite::driver('maxwebapp')->userFromInitData($initData);
} catch (OutdatedInitDataException) {
    // Signed by MAX, but too old: fresh initData comes with the next launch.
} catch (InvalidArgumentException) {
    // Forged or malformed.
}
```

Mini apps have no redirect step, so `redirect()` throws a `LogicException`.

### Returned User fields

- `id`: the MAX user id
- `nickname`: `username`, or `first_name` for users without one
- `name`: `first_name` and `last_name`
- `avatar`: `photo_url`, when present

`getRaw()` holds the whole `user` object of initData (`language_code` and so on). Other initData fields, such as `chat` or `start_param`, are not part of the user.
