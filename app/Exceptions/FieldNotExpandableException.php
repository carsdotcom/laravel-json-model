<?php

/**
 * A caller asked to expand a field that the model does not permit.
 * That is bad input from the caller, so it is an HTTP 400.
 *
 * The message lists the permitted fields. The permit list is static and does not depend on who is calling,
 * so naming it reveals nothing. Document it in your API description too.
 */

declare(strict_types=1);

namespace Carsdotcom\LaravelJsonModel\Exceptions;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

class FieldNotExpandableException extends HttpException
{
    /**
     * @param string $field  the field that was asked for
     * @param array<string> $permitted  the fields that may be expanded
     */
    public function __construct(
        public readonly string $field,
        public readonly array $permitted = [],
    ) {
        parent::__construct(
            Response::HTTP_BAD_REQUEST,
            "Cannot expand [{$field}]. Permitted fields: " . ($permitted ? implode(', ', $permitted) : 'none') . '.',
        );
    }
}
