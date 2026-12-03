<?php

/**
 * A caller asked to expand a field that the model does not permit.
 * That is bad input from the caller, so it is an HTTP 400.
 */

declare(strict_types=1);

namespace Carsdotcom\LaravelJsonModel\Exceptions;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

class FieldNotExpandableException extends HttpException
{
    public function __construct(
        public readonly string $field,
    ) {
        parent::__construct(Response::HTTP_BAD_REQUEST, 'You are not allowed to expand ' . $field);
    }
}
