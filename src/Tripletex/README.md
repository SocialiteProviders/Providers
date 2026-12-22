---
category: Productivity / Business
---

# Tripletex

Tripletex is a Norwegian online accounting system. This provider connects a Tripletex company to your app as a [partner integration](https://developer.tripletex.no/docs/documentation/partner-integrations/).

```bash
composer require socialiteproviders/tripletex
```

## Installation & Basic Usage

Please see the [Base Installation Guide](https://socialiteproviders.com/usage/), then follow the provider specific instructions below.

Create the integration in your Tripletex partner account. See the [OAuth documentation](https://developer.tripletex.no/docs/documentation/partner-integrations/). The redirect URI must be the activation URL of the integration, exactly as registered.

### Add configuration to `config/services.php`

```php
'tripletex' => [
  'client_id' => env('TRIPLETEX_CLIENT_ID'),
  'client_secret' => env('TRIPLETEX_CLIENT_SECRET'),
  'redirect' => env('TRIPLETEX_REDIRECT_URI'),
  'base_url' => env('TRIPLETEX_BASE_URL'), // optional
],
```

`base_url` defaults to `https://tripletex.no`. For the test environment, set it to `https://api-test.tripletex.tech`. The test environment has its own client ID and secret.

### Add provider event listener

#### Laravel 11+

In Laravel 11, the default `EventServiceProvider` provider was removed. Instead, add the listener using the `listen` method on the `Event` facade, in your `AppServiceProvider` `boot` method.

* Note: You do not need to add anything for the built-in socialite providers unless you override them with your own providers.

```php
Event::listen(function (\SocialiteProviders\Manager\SocialiteWasCalled $event) {
    $event->extendSocialite('tripletex', \SocialiteProviders\Tripletex\Provider::class);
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
        \SocialiteProviders\Tripletex\TripletexExtendSocialite::class.'@handle',
    ],
];
```
</details>

### Usage

You should now be able to use the provider like you would regularly use Socialite (assuming you have the facade installed):

```php
return Socialite::driver('tripletex')->redirect();
```

Tripletex has no scopes. The access of the integration is set in the partner account.

When a customer clicks "Activate" in Tripletex, Tripletex opens the activation URL without a `code`. Start the login with `redirect()` when that happens.

### Returned User fields

The user is the Tripletex company that was connected, not a person.

- `id`
- `name`

The organization number is in the raw data:

```php
$user = Socialite::driver('tripletex')->user();
$user->getRaw()['organizationNumber'];
```

### Refreshing the access token

```php
$token = Socialite::driver('tripletex')->refreshToken($refreshToken);
```

The refresh token stays the same, and is valid until the customer removes the integration in Tripletex. After that, the refresh fails with the error `invalid_grant`.
