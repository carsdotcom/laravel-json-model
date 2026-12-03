<?php

/**
 * A caller asked to expand a field that the model does not permit.
 *
 * This is deliberately not an HttpException. The right HTTP status depends on the consuming
 * service (some answer 400 for bad input, some answer 403), so each consumer maps it.
 * For example, catch it in the exception handler and render the status your API uses.
 */

declare(strict_types=1);

namespace Carsdotcom\LaravelJsonModel\Exceptions;

use RuntimeException;

class FieldNotExpandableException extends RuntimeException
{
    public function __construct(
        public readonly string $field,
    ) {
        parent::__construct('You are not allowed to expand ' . $field);
    }
}
