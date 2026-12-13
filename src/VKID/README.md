# VK ID

```bash
composer require socialiteproviders/vkid
```

## Register an application 

Add new application at [vk.ru](https://id.vk.ru/about/business/go).

## Installation & Basic Usage

Please see the [Base Installation Guide](https://socialiteproviders.com/usage/), then follow the provider specific instructions below.

### Add configuration to `config/services.php`

```php
'vkid' => [
  'client_id' => env('VKID_CLIENT_ID'),
  'client_secret' => env('VKID_CLIENT_SECRET'),
  'redirect' => env('VKID_REDIRECT_URI'),

  // Optional. Used only by stateless() to store the PKCE verifier.
  // 'pkce_ttl' => 10,
  // 'cache_store' => 'redis',
  // 'cache_prefix' => 'socialite:vkid:pkce:',
],
```

### Local development (VK ID)

VK ID only accepts localhost redirects on ports **80** or **443**:

- Base domain: `localhost`
- Trusted redirect URL example: `http://localhost/auth/vkid/callback` (no non-standard port in the URL)

### Add provider event listener

#### Laravel 11+

In Laravel 11, the default `EventServiceProvider` provider was removed. Instead, add the listener using the `listen` method on the `Event` facade, in your `AppServiceProvider` `boot` method.

* Note: You do not need to add anything for the built-in socialite providers unless you override them with your own providers.

```php
Event::listen(function (\SocialiteProviders\Manager\SocialiteWasCalled $event) {
    $event->extendSocialite('vkid', \SocialiteProviders\VKID\Provider::class);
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
        \SocialiteProviders\VKID\VKIDExtendSocialite::class.'@handle',
    ],
];
```
</details>

### Usage

You should now be able to use the provider like you would regularly use Socialite (assuming you have the facade installed):

```php
return Socialite::driver('vkid')->redirect();
```

### Stateless / API / SPA

`stateless()` skips Socialite's session `state` check. The PKCE `code_verifier` is stored in the application cache and looked up by the `state` from the callback, so a callback URL started in one browser can complete login in another if that `state` is reused.

Tie `state` to the client that started the login and check it yourself before calling `user()`. VK ID still requires `state` (at least 32 characters); this provider always sends one.

Use a shared cache between the redirect and the callback (for example Redis). The `array` store and a per-server `file` store will not survive that hop.

The usual session flow is unchanged: the verifier stays in the session, and cache is not used.

```php
return Socialite::driver('vkid')->stateless()->redirect();

$user = Socialite::driver('vkid')->stateless()->user();
```

### Returned User fields
- ``id``
- ``name``
- ``email``
- ``avatar``

### Reference

- [VK ID Reference](https://id.vk.ru/about/business/go/docs/ru/vkid/latest/methods)
