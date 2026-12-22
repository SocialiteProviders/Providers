<?php

namespace SocialiteProviders\MaxWebApp;

use InvalidArgumentException;

/**
 * Thrown for initData signed by MAX but older than `max_age`.
 */
class OutdatedInitDataException extends InvalidArgumentException {}
