<?php

declare(strict_types=1);

namespace App\Services\Probing;

use RuntimeException;

/**
 * The message becomes the incident reason, which is shown in the UI and emailed, so it never
 * names the address the host resolved to.
 */
final class ProbeTargetRefused extends RuntimeException
{
    public static function malformed(): self
    {
        return new self('Refused: not an http or https URL');
    }

    public static function unresolvable(): self
    {
        return new self('Could not resolve host');
    }

    public static function privateAddress(): self
    {
        return new self('Refused: host resolves to a private or reserved address');
    }
}
