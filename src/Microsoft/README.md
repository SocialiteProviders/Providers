# Microsoft

```bash
composer require socialiteproviders/microsoft
```

## Installation & Basic Usage

Please see the [Base Installation Guide](https://socialiteproviders.com/usage/), then follow the provider specific instructions below.

### Add configuration to `config/services.php`

```php
'microsoft' => [    
  'client_id' => env('MICROSOFT_CLIENT_ID'),  
  'client_secret' => env('MICROSOFT_CLIENT_SECRET'),  
  'redirect' => env('MICROSOFT_REDIRECT_URI'),
  'proxy' => env('PROXY')  // Optional, will be used for all requests
],
```

### Add provider event listener

#### Laravel 11+

In Laravel 11, the default `EventServiceProvider` provider was removed. Instead, add the listener using the `listen` method on the `Event` facade, in your `AppServiceProvider` `boot` method.

* Note: You do not need to add anything for the built-in socialite providers unless you override them with your own providers.

```php
Event::listen(function (\SocialiteProviders\Manager\SocialiteWasCalled $event) {
    $event->extendSocialite('microsoft', \SocialiteProviders\Microsoft\Provider::class);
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
        \SocialiteProviders\Microsoft\MicrosoftExtendSocialite::class.'@handle',
    ],
];
```
</details>

### Usage

You should now be able to use the provider like you would regularly use Socialite (assuming you have the facade installed):

```php
return Socialite::driver('microsoft')->redirect();
```

## Extended features

### Custom endpoints

`base_url` and `graph_url` point the provider at a [national cloud](https://learn.microsoft.com/en-us/entra/identity-platform/authentication-national-cloud) or a local mock. `graph_url` is the full URL of the `/me` endpoint. The photo and tenant URLs are derived from it. Fields in a `$select` query are requested in addition to the default ones. For example, for US Government:

```php
'microsoft' => [
    // ...
    'base_url' => 'https://login.microsoftonline.us',
    'graph_url' => 'https://graph.microsoft.us/v1.0/me',
],
```

Only use hosts you trust: `base_url` receives the client secret and `graph_url` receives access tokens.

### ID token validation and key rollover

When using the `openid` scope, Microsoft returns an `id_token` JWT. This provider validates the `id_token` signature and claims so it can expose `roles`, `groups`, and other claims.

Microsoft (Entra ID / Azure AD) periodically rotates signing keys. During rollover there can be a short window where a token is signed with a new key that is not yet available from the published JWKS endpoints. To reduce intermittent login failures, the provider caches JWKS briefly and will refresh the JWKS and retry validation once when it encounters an unknown `kid`.

If the key is still unknown after that, the login continues without the ID token claims and a warning is logged:

- `getClaims()` returns `null`.
- `$user->roles` and `$user->groups` are `null`, not `[]`. If you sync roles at login, skip the sync when they are `null`. `getRoles()` and `getGroups()` still return `[]`.
- `$user->tenant` is `null`, even with `include_tenant_info`. Don't treat that as a personal account unless `getClaims()` is available.
- `isConsumerTenant()` throws an `InvalidStateException`, because the account type is unknown.

Any other validation failure, such as a bad signature, a wrong issuer or audience, or an expired token, always aborts the login. Set `validate_id_token` to `true` to also abort when the key is unknown:

```php
'microsoft' => [
    'client_id' => env('MICROSOFT_CLIENT_ID'),
    'client_secret' => env('MICROSOFT_CLIENT_SECRET'),
    'redirect' => env('MICROSOFT_REDIRECT_URI'),
    'validate_id_token' => true,
],
```

The exception and the warning include the token `kid`, the `jwks_uri` and the available kids.

### Roles

`Socialite::driver('microsoft')->getRoles()` returns an array of strings taken from the `roles` claim of the ID token: the app roles assigned to the user, or the names of the Microsoft 365/Azure AD groups the user belongs to if groups are emitted as role claims. You can use this information to assign users to application roles at login. The roles are also available on the user object as `$user->roles`.

- ref. [Emit groups as role claims in Entra ID](https://learn.microsoft.com/en-us/entra/identity/hybrid/connect/how-to-connect-fed-group-claims)

### Groups

`Socialite::driver('microsoft')->getGroups()` returns an array of the group IDs the authenticated user belongs to, taken from the `groups` claim of the ID token. The groups are also available on the user object as `$user->groups`.

**Note:** the `groups` claim is not emitted by default. It has to be enabled in the Entra app registration (**Token configuration** → **Add groups claim**, or via `groupMembershipClaims` in the app manifest).

**Note:** when a user is a member of too many groups (more than 200 for a JWT), Entra omits the `groups` claim entirely and emits `_claim_names`/`_claim_sources` claims pointing to a Microsoft Graph endpoint instead. In that case `getGroups()` returns an empty array and you need to query Graph for the user's groups yourself.

- ref. [Configure group claims](https://learn.microsoft.com/en-us/entra/identity/hybrid/connect/how-to-connect-fed-group-claims)
- ref. [Groups overage claim](https://learn.microsoft.com/en-us/security/zero-trust/develop/configure-tokens-group-claims-app-roles#group-overages)

### Claims

`Socialite::driver('microsoft')->getClaims()` returns all claims from the validated ID token as a `\stdClass`, or `null` when no ID token is present (e.g. the `openid` scope was not requested) or its signing key is unknown (see [above](#id-token-validation-and-key-rollover)). This gives access to any [optional claims](https://learn.microsoft.com/en-us/entra/identity-platform/optional-claims-reference) configured for the app registration:

```php
$user = Socialite::driver('microsoft')->user();
$ipAddress = Socialite::driver('microsoft')->getClaims()?->ipaddr;
```

### User fields

The provider requests these fields from Microsoft Graph and maps them onto the user object: `id`, `displayName`, `givenName`, `surname`, `mail`, `userPrincipalName`, `businessPhones`, `mobilePhone`, `jobTitle`, `department`, `officeLocation`, `preferredLanguage` and `employeeId`. They are available as properties, e.g. `$user->jobTitle`. `getName()` returns the `displayName`.

**Note:** `getEmail()` returns the `userPrincipalName`, which is the sign-in name and not necessarily the mail address. The mail address is available as `$user->mail`, which is `null` for accounts without a mailbox.

Further [user properties](https://learn.microsoft.com/en-us/graph/api/resources/user?view=graph-rest-1.0#properties) can be requested with the `fields` key:

```php
'microsoft' => [
    // ...
    'fields' => ['accountEnabled', 'companyName'],
],
```

They are not mapped onto the user object. Read them from the raw response instead:

```php
$user = Socialite::driver('microsoft')->user();
$companyName = $user->user['companyName'] ?? null;
```

### Avatar

Microsoft Graph has no public URL for a profile photo. The photo is only available from an endpoint that requires the access token of the user. By default the provider does not fetch it, and `$user->getAvatar()` returns `null`.

#### As a data URL

Enable `include_avatar` to let the provider fetch the photo during the sign-in:

```php
'microsoft' => [
    // ...
    'include_avatar'      => true,
    'include_avatar_size' => \SocialiteProviders\Microsoft\MicrosoftAvatarSize::Size240, // Optional
],
```

`$user->getAvatar()` then returns the photo as a data URL (`data:image/jpeg;base64,...`), which can be used as the `src` of an `<img>` tag. It returns `null` if the user has no photo or the request failed, the sign-in goes on in both cases.

- The data URL contains the whole image and does not fit into a `VARCHAR(255)` column. Use a text column, or save the photo to a file as shown below.
- Without `include_avatar_size`, the provider requests the photo in 648x648 and falls back to the largest photo available. With a size, the avatar is `null` if the photo isn't available in that size, see [Photo sizes](#photo-sizes).
- The option adds one request to every sign-in, or two without `include_avatar_size` if the user has no 648x648 photo.
- The fallback photo can be larger than 648x648 if it is stored in Microsoft Entra ID. Set `include_avatar_size` if you need a fixed limit, for example because you keep the user in the session.

#### As a file

`getAvatarResponse()` on the provider returns the PSR-7 response of Microsoft Graph, or `null` if the user has no photo in that size. Any other failure, such as an expired token, throws a Guzzle exception. The body of the response is the image as a stream, the `Content-Type` header holds its MIME type. The method does not depend on `include_avatar`.

```php
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use SocialiteProviders\Microsoft\MicrosoftAvatarSize;
use Symfony\Component\Mime\MimeTypes;

$provider = Socialite::driver('microsoft');
$user = $provider->user();

$response = $provider->getAvatarResponse(MicrosoftAvatarSize::Size240);

if ($response !== null) {
    $mimeType = trim(Str::before($response->getHeaderLine('Content-Type'), ';'));
    $extension = MimeTypes::getDefault()->getExtensions($mimeType)[0] ?? 'jpg';

    Storage::put("avatars/{$user->getId()}.{$extension}", $response->getBody());
}
```

Both arguments are optional. Without a size, Graph returns the largest photo available. The request uses the access token of the user loaded with `user()`. To fetch the photo without loading the user first, for example in a queued job, pass the access token as the second argument:

```php
$response = Socialite::driver('microsoft')->getAvatarResponse(null, $token);
```

#### Photo sizes

Microsoft Graph serves the photo in the fixed sizes `48x48`, `64x64`, `96x96`, `120x120`, `240x240`, `360x360`, `432x432`, `504x504` and `648x648`, available as the cases of `MicrosoftAvatarSize`. A size can also be given as a string.

Graph doesn't scale a photo up. Only the sizes up to the uploaded photo are available: a photo uploaded in 504x504 is available in every size except 648x648. A request for a size that isn't available fails as if the user had no photo, so the avatar is `null`. Photos stored in Microsoft Entra ID instead of Exchange Online can have any dimension. See [Get profilePhoto](https://learn.microsoft.com/en-us/graph/api/profilephoto-get?view=graph-rest-1.0) for details.

To be sure to get a photo, leave out the size and scale the largest photo yourself. To prefer a size, fall back to the largest photo:

```php
$response = $provider->getAvatarResponse(MicrosoftAvatarSize::Size240)
    ?? $provider->getAvatarResponse();
```

The fallback costs a second request if the user has no photo at all.

#### Proxy and timeouts

The avatar requests are sent through the HTTP client of the provider, like all its other requests. The `proxy` option applies to them, and so do the options under the `guzzle` key. Guzzle waits indefinitely by default, so with `include_avatar` enabled a slow Microsoft Graph can stall the sign-in. Set a timeout to prevent that:

```php
'microsoft' => [
    // ...
    'guzzle' => [
        'connect_timeout' => 5,
        'timeout'         => 10,
    ],
],
```

- ref. [Get profilePhoto](https://learn.microsoft.com/en-us/graph/api/profilephoto-get?view=graph-rest-1.0)

### Tenant Details
You can also retrieve Tenant information at the same time as you retrieve users, this can be useful if you need to allow only your tenant/s or filter certain tenants.

To do this you first need to edit your `config/services.php` file and within your microsoft settings array include 'include_tenant_info' like the following:

```php
'microsoft' => [
        'client_id' => env('MICROSOFT_CLIENT_ID'),
        'client_secret' => env('MICROSOFT_CLIENT_SECRET'),
        'redirect' => env('MICROSOFT_REDIRECT_URI'),
        'tenant' => 'common',
        'include_tenant_info' => true,
    ],
```
**NOTE: if you use `'tenant' => env('MICROSOFT_TENANT_ID')` then you should ensure that your .env file still uses 'common' as the tenant ID.**

The default tenant fields returned are:
* ID
* displayName
* city
* country
* countryLetterCode
* state
* street
* verifiedDomains

#### Tenant types

The [supported values (defined by MS Identity Platform)](https://learn.microsoft.com/en-au/azure/active-directory/develop/active-directory-v2-protocols#endpoints)
for 'tenant' are listed below and can be used to control who can sign into the application.
- `common` - for both Microsoft accounts and work or school accounts (**most permissive**),
- `organizations` - for work or school accounts only,
- `consumers` - for Microsoft accounts only (_only services like Xbox, Teams for Life, or Outlook_),
- `tenant identifiers` - such as the tenant ID or domain name (**most restrictive**).

**Note:** when configuring the services.php microsoft entry with

- `tenant => 'common'`
- `include_tenant_info => true`

and attempting to login with a 'consumer' account, the user's tenant value will be null

e.g.

```
$user = Socialite::driver('microsoft')->user();
if ($user->tenant === null) {

    // do some consumer/public specific workflow
    
} else {

    // do your work / school tenant workflow
    Log::info(sprintf("Tenant found - %s", $user->tenant['displayName']));
     
}
```


#### Additional tenant fields `tenant_fields`

Any additional fields can be returned with the attribute names detailed [here](https://learn.microsoft.com/en-us/graph/api/resources/organization?view=graph-rest-1.0).

e.g. `'tenantType', 'technicalNotificationMails'` can be requested as such

```
    'microsoft' => [
        'client_id' => env('MICROSOFT_CLIENT_ID'), 
        'client_secret' => env('MICROSOFT_CLIENT_SECRET'),
        'redirect' => env('MICROSOFT_REDIRECT_URI'), 
        'tenant' => env('MICROSOFT_TENANT_ID', 'common'), 
        'include_tenant_info' => true,
        'tenant_fields' => [ 'tenantType', 'technicalNotificationMails' ],
    ], 
```

### Refresh token
By default Microsoft doesn't return a refresh token. But if you do need a refresh token you need to add the `offline_access` scope. 
Adding the scope is done on the `redirect` method as is described in the Laravel [docs](https://laravel.com/docs/master/socialite#access-scopes).

## Upgrading from 4.x

- `$user->getAvatar()` no longer sends a request and no longer returns a `MicrosoftAvatar` object. It returns a data URL if `include_avatar` is enabled, and `null` otherwise. Enable `include_avatar` if you use `getAvatar()`. If you used `getContents()` or `getContentType()` of the `MicrosoftAvatar` object, use `getAvatarResponse()` instead.
- `MicrosoftUser` and `MicrosoftAvatar` are removed. The provider returns `SocialiteProviders\Manager\OAuth2\User`, so update type hints that refer to `MicrosoftUser`. Replace `getPrincipalName()` with `$user->principalName` and `getMail()` with `$user->mail`.
- With `include_avatar` enabled, `$user->avatar` used to be the bare base64 string of the photo. It is a complete data URL now. If you prepended `data:image/jpeg;base64,` yourself, use the value as it is.
- `include_avatar_size` used to default to `648x648`. Without it, the provider now falls back to the largest photo available, so users whose photo is smaller than 648x648 get an avatar now. Set it to `MicrosoftAvatarSize::Size648` to disable the fallback.
