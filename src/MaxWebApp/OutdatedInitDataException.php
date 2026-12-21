<?php

namespace SocialiteProviders\MaxWebApp;

use InvalidArgumentException;

/**
 * Thrown for initData that MAX signed but that is older than `max_age`.
 * Unlike forged or malformed data it is not an attack: the mini app gets fresh
 * initData when the user opens it again, so the app can ask for that.
 */
class OutdatedInitDataException extends InvalidArgumentException {}
