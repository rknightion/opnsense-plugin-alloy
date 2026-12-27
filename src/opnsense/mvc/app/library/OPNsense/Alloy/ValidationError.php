<?php

// SPDX-License-Identifier: BSD-2-Clause

declare(strict_types=1);

namespace OPNsense\Alloy;

use InvalidArgumentException;

/** Keep the validation code separate from its field location. */
final class ValidationError extends InvalidArgumentException
{
    public function __construct(string $code, public readonly array $location)
    {
        parent::__construct($code);
    }

    public static function check(bool $valid, string $code, string $field): void
    {
        if (!$valid) {
            throw new self($code, ['field' => $field]);
        }
    }
}
