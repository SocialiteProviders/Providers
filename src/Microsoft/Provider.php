<?php

namespace SocialiteProviders\Microsoft;

use Exception;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Psr7\Query;
use GuzzleHttp\RequestOptions;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Laravel\Socialite\Two\InvalidStateException;
use LogicException;
use Psr\Http\Message\ResponseInterface;
use SocialiteProviders\Manager\OAuth2\AbstractProvider;
use SocialiteProviders\Manager\OAuth2\User;

class Provider extends AbstractProvider
{
    public const IDENTIFIER = 'MICROSOFT';

    private const OPENID_CONFIGURATION_CACHE_TTL_SECONDS = 3600;

    private const JWKS_CACHE_TTL_SECONDS = 300;

    private ?array $openIdConfiguration = null;

    private ?array $jwtKeys = null;

    private ?\stdClass $claims = null;

    private bool $claimsUnavailable = false;

    /**
     * The tenant id associated with personal Microsoft accounts (services like Xbox, Teams for Life, or Outlook).
     * Note: only reported in JWT ID_TOKENs and not in call's to Graph Organization endpoint.
     */
    public const MS_ENTRA_CONSUMER_TENANT_ID = '9188040d-6c67-4c5b-b112-36a304b66dad';

    /**
     * Default field list to request from Microsoft.
     *
     * @see https://docs.microsoft.com/en-us/graph/permissions-reference#user-permissions
     */
    protected const DEFAULT_FIELDS_USER = [
        'id',
        'displayName',
        'businessPhones',
        'givenName',
        'jobTitle',
        'department',
        'mail',
        'mobilePhone',
        'officeLocation',
        'preferredLanguage',
        'surname',
        'userPrincipalName',
        'employeeId',
    ];

    /**
     * Default tenant field list to request from Microsoft.
     *
     * @see https://docs.microsoft.com/en-us/graph/permissions-reference#user-permissions
     */
    protected const DEFAULT_FIELDS_TENANT = ['id', 'displayName', 'city', 'country', 'countryLetterCode', 'state', 'street', 'verifiedDomains'];

    /**
     * {@inheritdoc}
     * https://learn.microsoft.com/en-us/graph/permissions-overview
     * https://learn.microsoft.com/en-us/entra/identity-platform/scopes-oidc#openid-connect-scopes
     * https://learn.microsoft.com/en-us/entra/identity-platform/id-tokens
     */
    protected $scopes = ['openid', 'profile', 'User.Read'];

    protected $scopeSeparator = ' ';

    protected function getBaseUrl(): string
    {
        return rtrim($this->getConfig('base_url', 'https://login.microsoftonline.com'), '/').'/'.$this->getConfig('tenant', 'common');
    }

    /**
     * The Microsoft Graph URL of the signed-in user, without a query string.
     */
    protected function getGraphUrl(): string
    {
        return rtrim(explode('?', $this->getConfig('graph_url', 'https://graph.microsoft.com/v1.0/me'), 2)[0], '/');
    }

    /**
     * The query of the user request. A query string in graph_url is kept and its $select is added to the default fields.
     */
    private function getUserQuery(): array
    {
        $query = Query::parse((string) parse_url($this->getConfig('graph_url', ''), PHP_URL_QUERY));

        $query['$select'] = implode(',', array_unique(array_filter(array_merge(
            self::DEFAULT_FIELDS_USER,
            explode(',', $query['$select'] ?? ''),
            $this->getConfig('fields', [])
        ))));

        return $query;
    }

    protected function getAuthUrl($state): string
    {
        return $this->buildAuthUrlFromBase($this->getBaseUrl().'/oauth2/v2.0/authorize', $state);
    }

    protected function getTokenUrl(): string
    {
        return $this->getBaseUrl().'/oauth2/v2.0/token';
    }

    /**
     * Return the logout endpoint with an optional post_logout_redirect_uri query parameter.
     *
     * @param  string|null  $redirectUri  The URI to redirect to after logout, if provided.
     *                                    If not provided, no post_logout_redirect_uri parameter will be included.
     * @return string The logout endpoint URL.
     */
    public function getLogoutUrl(?string $redirectUri = null)
    {
        $logoutUrl = $this->getBaseUrl().'/oauth2/v2.0/logout';

        return $redirectUri === null ?
            $logoutUrl :
            $logoutUrl.'?'.http_build_query(['post_logout_redirect_uri' => $redirectUri], '', '&', $this->encodingType);
    }

    /**
     * {@inheritdoc}
     */
    protected function getUserByToken($token)
    {
        $responseUser = $this->getHttpClient()->get(
            $this->getGraphUrl(),
            [
                RequestOptions::HEADERS => [
                    'Accept'        => 'application/json',
                    'Authorization' => 'Bearer '.$token,
                ],
                RequestOptions::QUERY => $this->getUserQuery(),
                RequestOptions::PROXY => $this->getConfig('proxy'),
            ]
        );

        $formattedResponse = json_decode((string) $responseUser->getBody(), true);

        if ($this->getConfig('include_avatar', false)) {
            $formattedResponse['avatar'] = $this->getAvatarDataUrl($token);
        }

        $formattedResponse['tenant'] = null;

        $this->getClaims();

        // Without claims we can't tell whether this is a personal account, which has no organization.
        if ($this->getConfig('include_tenant_info', false) && ! $this->claimsUnavailable && ! $this->isConsumerTenant()) {

            $responseTenant = $this->getHttpClient()->get(
                preg_replace('#/me$#', '', $this->getGraphUrl()).'/organization',
                [
                    RequestOptions::HEADERS => [
                        'Accept'        => 'application/json',
                        'Authorization' => 'Bearer '.$token,
                    ],
                    RequestOptions::QUERY => [
                        '$select' => implode(',', array_merge(self::DEFAULT_FIELDS_TENANT, $this->getConfig('tenant_fields', []))),
                    ],
                    RequestOptions::PROXY => $this->getConfig('proxy'),
                ]
            );

            $formattedResponse['tenant'] = json_decode((string) $responseTenant->getBody(), true)['value'][0] ?? null;
        }

        // null means unknown, so apps don't mistake it for a user without roles or groups.
        $formattedResponse['roles'] = $this->claimsUnavailable ? null : $this->getRoles();
        $formattedResponse['groups'] = $this->claimsUnavailable ? null : $this->getGroups();

        return $formattedResponse;
    }

    /**
     * Fetch the profile photo of a user from Microsoft Graph.
     *
     * The body of the response is the image as a stream, its Content-Type header
     * holds the MIME type of the image. Without a size, Graph returns the largest
     * photo available.
     *
     * @param  string|null  $token  Defaults to the access token of the user loaded with user().
     * @return ResponseInterface|null Null if there is no photo in that size.
     *
     * @throws LogicException If no token is given and no user has been loaded yet.
     * @throws GuzzleException If the request failed, e.g. because the token has expired.
     */
    public function getAvatarResponse(?MicrosoftAvatarSize $size = null, ?string $token = null): ?ResponseInterface
    {
        $token ??= $this->user?->token;

        if ($token === null) {
            throw new LogicException('No access token available. Load the user with user() first or pass a token.');
        }

        try {
            return $this->requestAvatar($size?->value, $token);
        } catch (ClientException $e) {
            if ($e->getResponse()->getStatusCode() === 404) {
                return null;
            }

            throw $e;
        }
    }

    /**
     * Fetch the profile photo in the configured size and encode it as a data URL.
     *
     * Without a configured size, the photo is requested in 648x648, then in the largest size if that one doesn't exist.
     *
     * Returns null if there is no photo in that size or the request failed, so the sign-in goes on without it.
     */
    private function getAvatarDataUrl(string $token): ?string
    {
        $size = $this->getConfig('include_avatar_size');

        try {
            $response = $size === null
                ? $this->getAvatarResponse(MicrosoftAvatarSize::Size648, $token) ?? $this->requestAvatar(null, $token)
                : $this->requestAvatar($size instanceof MicrosoftAvatarSize ? $size->value : $size, $token);
        } catch (TransferException) {
            return null;
        }

        $contents = (string) $response->getBody();

        if ($contents === '') {
            return null;
        }

        $contentType = trim(explode(';', $response->getHeaderLine('Content-Type'))[0]) ?: 'image/jpeg';

        return 'data:'.$contentType.';base64,'.base64_encode($contents);
    }

    /**
     * Request the profile photo in the given size, or the largest one without a size.
     *
     * @throws GuzzleException If the request failed, including a 4xx or 5xx response.
     */
    private function requestAvatar(?string $size, string $token): ResponseInterface
    {
        $options = [
            RequestOptions::HEADERS => [
                'Accept'        => 'image/*',
                'Authorization' => 'Bearer '.$token,
            ],
            RequestOptions::HTTP_ERRORS => true,
        ];

        // A null proxy would override a proxy set under the guzzle key or on a custom HTTP client.
        if (($proxy = $this->getConfig('proxy')) !== null) {
            $options[RequestOptions::PROXY] = $proxy;
        }

        return $this->getHttpClient()->get(
            $size === null
                ? $this->getGraphUrl().'/photo/$value'
                : $this->getGraphUrl()."/photos/{$size}/\$value",
            $options
        );
    }

    public function getAccessTokenResponse($code)
    {
        $response = $this->getHttpClient()->post($this->getTokenUrl(), [
            RequestOptions::HEADERS     => ['Accept' => 'application/json'],
            RequestOptions::FORM_PARAMS => $this->getTokenFields($code),
            RequestOptions::PROXY       => $this->getConfig('proxy'),
        ]);

        return json_decode((string) $response->getBody(), true);
    }

    /**
     * {@inheritdoc}
     */
    protected function mapUserToObject(array $user)
    {
        return (new User)->setRaw($user)->map([
            'id'       => $user['id'],
            'nickname' => null,
            'name'     => $user['displayName'],
            'email'    => $user['userPrincipalName'],
            'avatar'   => Arr::get($user, 'avatar'),

            'businessPhones'    => Arr::get($user, 'businessPhones'),
            'displayName'       => Arr::get($user, 'displayName'),
            'givenName'         => Arr::get($user, 'givenName'),
            'jobTitle'          => Arr::get($user, 'jobTitle'),
            'department'        => Arr::get($user, 'department'),
            'mail'              => Arr::get($user, 'mail'),
            'mobilePhone'       => Arr::get($user, 'mobilePhone'),
            'officeLocation'    => Arr::get($user, 'officeLocation'),
            'preferredLanguage' => Arr::get($user, 'preferredLanguage'),
            'surname'           => Arr::get($user, 'surname'),
            'userPrincipalName' => Arr::get($user, 'userPrincipalName'),
            'principalName'     => Arr::get($user, 'userPrincipalName'),
            'employeeId'        => Arr::get($user, 'employeeId'),
            'roles'             => Arr::get($user, 'roles'),
            'groups'            => Arr::get($user, 'groups'),

            'tenant' => Arr::get($user, 'tenant'),
        ]);
    }

    /**
     * {@inheritdoc}
     */
    protected function getTokenFields($code)
    {
        return array_merge(parent::getTokenFields($code), [
            'scope' => $this->formatScopes($this->getScopes(), $this->scopeSeparator),
        ]);
    }

    public static function additionalConfigKeys(): array
    {
        return [
            'tenant',
            'include_tenant_info',
            'include_avatar',
            'include_avatar_size',
            'fields',
            'tenant_fields',
            'proxy',
            'validate_id_token',
            'base_url',
            'graph_url',
        ];
    }

    /**
     * Get all claims from the ID_TOKEN, or null if there is no ID_TOKEN or its signing key is unknown.
     */
    public function getClaims(): ?\stdClass
    {
        if ($this->claims !== null || $this->claimsUnavailable) {
            return $this->claims;
        }

        if ($idToken = $this->parseIdToken($this->credentialsResponseBody)) {
            return $this->claims = $this->validate($idToken);
        }

        return null;
    }

    /**
     * Get the optional groups from the ID_TOKEN.
     * https://learn.microsoft.com/en-us/entra/identity-platform/optional-claims-reference
     *
     * @return array<string>
     */
    public function getGroups(): array
    {
        return $this->getClaims()?->groups ?? [];
    }

    /**
     * Get user's roles from the ID_TOKEN.
     * https://learn.microsoft.com/en-us/entra/identity-platform/howto-add-app-roles-in-microsoft-entra-apps
     *
     * @return array<string>
     */
    public function getRoles(): array
    {
        return $this->getClaims()?->roles ?? [];
    }

    /**
     * Check the ID_TOKEN for tenant details via JWT decode.
     * https://learn.microsoft.com/en-us/entra/identity-platform/optional-claims
     *
     * @return bool
     *
     * @throws InvalidStateException If the signing key of the ID_TOKEN is unknown.
     */
    public function isConsumerTenant(): bool
    {
        $claims = $this->getClaims();

        if ($this->claimsUnavailable) {
            throw new InvalidStateException('Unable to determine the tenant, the signing key of the id_token is unknown.');
        }

        return ($claims?->tid ?? '') === self::MS_ENTRA_CONSUMER_TENANT_ID;
    }

    /**
     * When Scope includes 'openid' or 'profile' the ID_TOKEN is made available to us.
     * https://learn.microsoft.com/en-us/entra/identity-platform/id-tokens
     *
     * @param  $body
     * @return array|\ArrayAccess|mixed
     */
    protected function parseIdToken($body)
    {
        return Arr::get($body, 'id_token');
    }

    /**
     * Get public keys to verify id_token from jwks_uri.
     * Retrieves the list of public keys in the JWKS format (JSON Web Key Set)
     *
     * @return array
     *
     * @throws GuzzleException
     */
    private function getJWTKeys(): array
    {
        return $this->getJWTKeysWithCache(false);
    }

    /**
     * Get public keys to verify id_token from jwks_uri, optionally forcing a refresh.
     *
     * @throws GuzzleException
     */
    private function getJWTKeysWithCache(bool $forceRefresh): array
    {
        if (! $forceRefresh && $this->jwtKeys !== null) {
            return $this->jwtKeys;
        }

        $jwksUri = $this->getOpenIdConfiguration()['jwks_uri'];
        $cacheKey = 'socialite:microsoft:jwks-v2:'.sha1((string) $jwksUri);

        $fetch = function () use ($jwksUri, $forceRefresh) {
            $options = [
                RequestOptions::PROXY => $this->getConfig('proxy'),
            ];

            if ($forceRefresh) {
                $options[RequestOptions::HEADERS] = [
                    'Cache-Control' => 'no-cache',
                    'Pragma'        => 'no-cache',
                ];
            }

            $response = $this->getHttpClient()->get($jwksUri, $options);

            return json_decode((string) $response->getBody(), true);
        };

        if (class_exists(Cache::class)) {
            if ($forceRefresh) {
                Cache::forget($cacheKey);
            }

            $this->jwtKeys = Cache::remember($cacheKey, self::JWKS_CACHE_TTL_SECONDS, $fetch);

            return $this->jwtKeys;
        }

        $this->jwtKeys = $fetch();

        return $this->jwtKeys;
    }

    /**
     * Get OpenID Configuration.
     *
     * @return array<string, mixed>
     *
     * @throws InvalidStateException
     */
    private function getOpenIdConfiguration(): array
    {
        if ($this->openIdConfiguration !== null) {
            return $this->openIdConfiguration;
        }

        try {
            // URI Discovery Mechanism for the Provider Configuration URI
            //
            // https://learn.microsoft.com/en-us/entra/identity-platform/v2-protocols-oidc#fetch-the-openid-configuration-document
            //
            $discovery = $this->getBaseUrl().'/v2.0/.well-known/openid-configuration';

            $cacheKey = 'socialite:microsoft:openid-v2:'.sha1((string) $discovery);

            if (class_exists(Cache::class)) {
                $this->openIdConfiguration = Cache::remember($cacheKey, self::OPENID_CONFIGURATION_CACHE_TTL_SECONDS, function () use ($discovery) {
                    $response = $this->getHttpClient()->get($discovery, [RequestOptions::PROXY => $this->getConfig('proxy')]);

                    return $this->decodeOpenIdConfiguration((string) $response->getBody());
                });

                return $this->openIdConfiguration;
            }

            $response = $this->getHttpClient()->get($discovery, [RequestOptions::PROXY => $this->getConfig('proxy')]);
        } catch (Exception $ex) {
            throw new InvalidStateException("Error on getting OpenID Configuration. {$ex}");
        }

        $this->openIdConfiguration = $this->decodeOpenIdConfiguration((string) $response->getBody());

        return $this->openIdConfiguration;
    }

    /**
     * Decode the OpenID configuration JSON response as an associative array.
     *
     * @return array<string, mixed>
     *
     * @throws InvalidStateException
     */
    private function decodeOpenIdConfiguration(string $body): array
    {
        try {
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new InvalidStateException("Failed to decode OpenID configuration. {$e->getMessage()}");
        }

        if (! is_array($decoded) || ! isset($decoded['jwks_uri'], $decoded['issuer'])) {
            throw new InvalidStateException('Invalid OpenID configuration: missing required keys (jwks_uri, issuer).');
        }

        return $decoded;
    }

    /**
     * Extract algorithm from header, failing that defer to OIDC speced supported algorithms then service's default.
     *
     * @param  $jwtHeader
     * @return string
     */
    private function getTokenSigningAlgorithm($jwtHeader): string
    {
        return $jwtHeader?->alg ?? (string) collect(
            array_merge(
                $this->getOpenIdConfiguration()['id_token_signing_alg_values_supported'],
                [$this->getConfig('default_algorithm', 'RS256')]
            )
        )->first();
    }

    /**
     * validate id_token
     * - signature validation using firebase/jwt library.
     * - claims validation
     * iss: MUST match iss = issuer value on metadata.
     * aud: MUST include client_id for this client.
     * exp: MUST time() < exp.
     *
     * If the signing key is still unknown after refreshing the JWKS, null is returned,
     * unless `validate_id_token` is enabled. Every other failure throws.
     *
     * @param  string  $idToken
     * @return \stdClass|null
     *
     * @throws InvalidStateException
     */
    private function validate(string $idToken): ?\stdClass
    {
        // https://learn.microsoft.com/en-us/entra/identity-platform/access-token-claims-reference
        $jwtHeaders = null;

        try {
            [$headersB64, $payloadB64, $sig] = explode('.', $idToken);
            $jwtHeaders = JWT::jsonDecode(JWT::urlsafeB64Decode($headersB64));

            // decode body with signature check
            $alg = $this->getTokenSigningAlgorithm($jwtHeaders);
            $headers = new \stdClass;
            try {
                $jwtPayload = JWT::decode($idToken, JWK::parseKeySet($this->getJWTKeysWithCache(false), $alg), $headers);
            } catch (\UnexpectedValueException $e) {
                // During Azure key rotation, tokens may be signed with a key that isn't yet present in the published JWKS.
                // Refresh the JWKS once and retry to avoid intermittent validation failures.
                if ($this->isUnknownKeyException($e)) {
                    $jwtPayload = JWT::decode($idToken, JWK::parseKeySet($this->getJWTKeysWithCache(true), $alg), $headers);
                } else {
                    throw $e;
                }
            }

            // iss validation -  a security token service (STS) URI
            // Identifies the STS that constructs and returns the token, and the Microsoft Entra tenant of the authenticated user.
            // https://learn.microsoft.com/en-au/entra/identity-platform/access-tokens#multitenant-applications
            $issuer = str_replace('{tenantid}', $jwtPayload->tid, $this->getOpenIdConfiguration()['issuer']);
            if (strcmp($iss = $jwtPayload->iss, $issuer)) {
                throw new InvalidStateException('iss on id_token does not match issuer value on the OpenID configuration');
            }

            // aud validation - an Application ID URI or GUID
            // Identifies the intended audience of the token.
            if (! str_contains($jwtPayload->aud, $this->clientId)) {
                throw new InvalidStateException('aud on id_token does not match the client_id for this application');
            }

            // exp validation - int, a Unix timestamp
            // Specifies the expiration time before which the JWT can be accepted for processing.
            if ((int) $jwtPayload->exp < time()) {
                throw new InvalidStateException('id_token is expired');
            }

            return $jwtPayload;
        } catch (Exception $e) {
            if (! $this->isUnknownKeyException($e)) {
                throw new InvalidStateException("Error on validating id_token. {$e->getMessage()}", 0, $e);
            }

            $exception = $this->unknownKeyException($e, $jwtHeaders);

            if (filter_var($this->getConfig('validate_id_token', false), FILTER_VALIDATE_BOOLEAN)) {
                throw $exception;
            }

            $this->claimsUnavailable = true;
            $this->logUnknownKey($exception);

            return null;
        }
    }

    private function isUnknownKeyException(Exception $e): bool
    {
        return $e instanceof \UnexpectedValueException && str_contains($e->getMessage(), '"kid" invalid, unable to lookup correct key');
    }

    /**
     * Add the token kid, jwks_uri and available kids to the message.
     */
    private function unknownKeyException(Exception $e, \stdClass $jwtHeaders): InvalidStateException
    {
        return new InvalidStateException(sprintf(
            'Error on validating id_token. %s (kid=%s, jwks_uri=%s, available_kids=%s)',
            $e->getMessage(),
            $jwtHeaders->kid,
            $this->getOpenIdConfiguration()['jwks_uri'],
            implode(',', array_column($this->getJWTKeys()['keys'], 'kid'))
        ), 0, $e);
    }

    private function logUnknownKey(InvalidStateException $exception): void
    {
        try {
            Log::warning(
                'Microsoft Socialite: id_token signing key is unknown; continuing without claims.',
                ['message' => $exception->getMessage()]
            );
        } catch (\Throwable) {
            // Logging must never break the sign-in.
        }
    }
}
