# GarminConnect

```bash
composer require socialiteproviders/garmin-connect
```

## Installation & Basic Usage

Please see the [Base Installation Guide](https://socialiteproviders.com/usage/), then follow the provider specific instructions below.

### Add configuration to `config/services.php`

```php
'garmin-connect' => [    
  'client_id' => env('GARMINCONNECT_CLIENT_ID'),  
  'client_secret' => env('GARMINCONNECT_CLIENT_SECRET'),  
  'redirect' => env('GARMINCONNECT_REDIRECT_URI') 
],
```

### Add provider event listener

#### Laravel 11+

In Laravel 11, the default `EventServiceProvider` provider was removed. Instead, add the listener using the `listen` method on the `Event` facade, in your `AppServiceProvider` `boot` method.

* Note: You do not need to add anything for the built-in socialite providers unless you override them with your own providers.

```php
Event::listen(function (\SocialiteProviders\Manager\SocialiteWasCalled $event) {
    $event->extendSocialite('garmin-connect', \SocialiteProviders\GarminConnect\Provider::class);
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
        \SocialiteProviders\GarminConnect\GarminConnectExtendSocialite::class.'@handle',
    ],
];
```
</details>

### Usage

You should now be able to use the provider like you would regularly use Socialite (assuming you have the facade installed):

```php
return Socialite::driver('garmin-connect')->redirect();
```

Garmin access tokens expire after 24 hours. Garmin returns a new refresh token with every refresh, so store both:

```php
$token = Socialite::driver('garmin-connect')->refreshToken($refreshToken);
```

### Returned User fields

- ``id``

Garmin doesn't return a name, email or avatar.

### Upgrading from 4.x

Garmin has moved from OAuth 1.0a to OAuth 2.0 with PKCE.

- Remove the `Server::class` argument if you call `extendSocialite()` yourself, the class no longer exists.
- `$user->tokenSecret` is gone. Store `$user->token`, `$user->refreshToken` and `$user->expiresIn` instead.
- OAuth 1.0a tokens can't be used with `userFromToken()` or `refreshToken()`, users need to connect again.
