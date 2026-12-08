<?php

declare(strict_types=1);

namespace App\Exceptions;

class SecurityException extends \RuntimeException {}

if (! class_exists('SecurityException')) {
    class_alias(SecurityException::class, 'SecurityException');
}
