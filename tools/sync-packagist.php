<?php

/**
 * Submit providers that are missing from Packagist.
 *
 * Compares the package names in the providers' composer.json files with the
 * packages Packagist lists for the vendor, and submits the split repo of every
 * missing one. This is needed once per provider: later releases reach Packagist
 * through the webhook it sets up on the repo.
 *
 * Usage: PACKAGIST_USERNAME=xxx PACKAGIST_TOKEN=xxx php tools/sync-packagist.php
 *
 * The token must be the account's main API token, the safe one can't create
 * packages. Without credentials the missing packages are only listed.
 */

require_once __DIR__.'/../vendor/autoload.php';

use Illuminate\Http\Client\Factory;

const ORG = 'SocialiteProviders';
const VENDOR = 'socialiteproviders';
const MAINTAINER = 'atymic';

$username = getenv('PACKAGIST_USERNAME');
$token = getenv('PACKAGIST_TOKEN');
$overrides = json_decode(file_get_contents(__DIR__.'/../split-overrides.json'), true);

$http = (new Factory)
    ->withUserAgent(sprintf('%1$s/Providers (https://github.com/%1$s/Providers)', ORG))
    ->baseUrl('https://packagist.org');

$listed = $http->get('/packages/list.json', ['vendor' => VENDOR])->throw()->json('packageNames');

$missing = [];
foreach (glob(__DIR__.'/../src/*/composer.json') as $path) {
    $package = basename(dirname($path));
    $name = json_decode(file_get_contents($path), true)['name'];

    if (! in_array($name, $listed, true)) {
        $missing[$name] = sprintf('https://github.com/%s/%s', ORG, $overrides[$package] ?? $package);
    }
}

if (empty($missing)) {
    echo "Every provider is on Packagist.\n";
    exit(0);
}

echo sprintf("Missing from Packagist: %s\n\n", implode(', ', array_keys($missing)));

if (! $username || ! $token) {
    echo "PACKAGIST_USERNAME and PACKAGIST_TOKEN are not set, skipping\n";
    exit(0);
}

$http->withToken($username.':'.$token);
$failed = false;

foreach ($missing as $name => $repoUrl) {
    $response = $http->post('/api/create-package', ['repository' => $repoUrl]);

    // The list above is cached for five minutes, so a package submitted by the previous run may still look missing
    if (str_contains($response->body(), 'already exists')) {
        echo sprintf("[skip] %s is already on Packagist\n", $name);

        continue;
    }

    if ($response->failed()) {
        echo sprintf("[error] Failed to submit %s: %s\n", $name, $response->body());
        $failed = true;

        continue;
    }

    echo sprintf("[submit] %s (%s)\n", $name, $repoUrl);

    // Only the submitting account maintains a new package. This isn't retried, as the package is no longer missing
    $response = $http->put(sprintf('/api/packages/%s/maintainers/%s', $name, MAINTAINER));

    if ($response->failed()) {
        echo sprintf("[error] Failed to add %s as a maintainer of %s: %s\n", MAINTAINER, $name, $response->body());
        $failed = true;
    }
}

// Fail the run, so that an expired token doesn't go unnoticed
exit($failed ? 1 : 0);
