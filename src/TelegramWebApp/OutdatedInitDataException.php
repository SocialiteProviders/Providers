<?php

namespace SocialiteProviders\TelegramWebApp;

use InvalidArgumentException;

/**
 * Thrown for initData signed by Telegram but older than `max_age`.
 */
class OutdatedInitDataException extends InvalidArgumentException {}
