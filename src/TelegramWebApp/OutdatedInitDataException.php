<?php

namespace SocialiteProviders\TelegramWebApp;

use InvalidArgumentException;

/**
 * Thrown for initData that Telegram signed but that is older than `max_age`.
 * Unlike forged or malformed data it is not an attack: the Mini App gets fresh
 * initData when the user opens it again, so the app can ask for that.
 */
class OutdatedInitDataException extends InvalidArgumentException {}
