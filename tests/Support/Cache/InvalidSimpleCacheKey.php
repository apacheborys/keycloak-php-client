<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\Support\Cache;

use InvalidArgumentException;
use Psr\SimpleCache\InvalidArgumentException as SimpleCacheInvalidArgument;

final class InvalidSimpleCacheKey extends InvalidArgumentException implements SimpleCacheInvalidArgument {}
