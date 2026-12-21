# TelegramWebApp

```bash
composer require socialiteproviders/telegramwebapp
```

## Installation & Basic Usage

Please see the [Base Installation Guide](https://socialiteproviders.com/usage/), then follow the provider specific instructions below.

This provider logs in the user of a [Telegram Mini App](https://core.telegram.org/bots/webapps). There is no OAuth redirect: Telegram hands the Mini App a signed `Telegram.WebApp.initData` string, the Mini App sends it to your backend, and the provider [validates it](https://core.telegram.org/bots/webapps#validating-data-received-via-the-mini-app) with your bot token.

## Configuration

Create a bot with [@BotFather](https://t.me/BotFather) and attach your Mini App to it: a menu button (Bot Settings → Menu Button) or a direct link app (`/newapp`). The Mini App page needs the [Telegram Mini App script](https://core.telegram.org/bots/webapps#initializing-mini-apps).

Then add the bot to `config/services.php`. `client_secret` is the bot token; there is no client id or redirect.

```php
'telegramwebapp' => [
    'client_id' => null,
    'client_secret' => env('TELEGRAM_TOKEN'),
    'redirect' => null,
    // Optional: how long initData stays valid, in seconds (default 86400).
    'max_age' => env('TELEGRAM_WEBAPP_MAX_AGE'),
],
```

initData older than `max_age` is rejected, as Telegram recommends, and nothing validates while `client_secret` is empty.

### Add provider event listener

#### Laravel 11+

In Laravel 11, the default `EventServiceProvider` provider was removed. Instead, add the listener using the `listen` method on the `Event` facade, in your `AppServiceProvider` `boot` method.

* Note: You do not need to add anything for the built-in socialite providers unless you override them with your own providers.

```php
Event::listen(function (\SocialiteProviders\Manager\SocialiteWasCalled $event) {
    $event->extendSocialite('telegramwebapp', \SocialiteProviders\TelegramWebApp\Provider::class);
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
        \SocialiteProviders\TelegramWebApp\TelegramWebAppExtendSocialite::class.'@handle',
    ],
];
```
</details>

### Usage

Send the raw `initData` from the Mini App, for example in a header:

```js
await fetch('/auth/telegram', {
    method: 'POST',
    headers: { 'X-Telegram-Init-Data': window.Telegram.WebApp.initData },
});
```

and validate it on the backend:

```php
$user = Socialite::driver('telegramwebapp')->userFromInitData($request->header('X-Telegram-Init-Data', ''));
```

`user()` still reads initData spread over the query string of the current request (`'/auth/telegram?' + initData`). The query string must then carry nothing else, and signed initData ends up in access logs, so prefer a header.

Both throw an `InvalidArgumentException` when the data is forged, malformed or older than `max_age`. For data that is only older than `max_age` it is an `OutdatedInitDataException`, so the app can tell the user to reopen the Mini App instead of refusing them:

```php
use InvalidArgumentException;
use SocialiteProviders\TelegramWebApp\OutdatedInitDataException;

try {
    $user = Socialite::driver('telegramwebapp')->userFromInitData($initData);
} catch (OutdatedInitDataException) {
    // Signed by Telegram, but too old: fresh initData comes with the next launch.
} catch (InvalidArgumentException) {
    // Forged or malformed.
}
```

Mini Apps have no redirect step, so `redirect()` throws a `LogicException`.

### Returned User fields

- `id`: the Telegram user id
- `nickname`: `username`, or `first_name` for users without one
- `name`: `first_name` and `last_name`
- `avatar`: `photo_url`, when present

`getRaw()` holds the whole [WebAppUser](https://core.telegram.org/bots/webapps#webappuser) object (`language_code`, `is_premium`, `allows_write_to_pm` and so on).
