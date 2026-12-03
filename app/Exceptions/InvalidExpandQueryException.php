<?php

/**
 * The `expand` query param could not be understood. That is bad input from the caller, so it is an HTTP 400.
 */

declare(strict_types=1);

namespace Carsdotcom\LaravelJsonModel\Exceptions;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

class InvalidExpandQueryException extends HttpException
{
    public function __construct(string $detail)
    {
        parent::__construct(
            Response::HTTP_BAD_REQUEST,
            "Invalid expand query: {$detail}. Use expand=a,b or expand[a]=*.",
        );
    }
}
