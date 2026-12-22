<?php
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Plaidgrid;

/** A table definition that cannot work. The field names the place, like "filters[2].op", the same as the core's TableSpecError. */
final class TableSpecError extends \InvalidArgumentException
{
    public function __construct(public readonly string $field, string $message)
    {
        parent::__construct($field . ': ' . $message);
    }
}
