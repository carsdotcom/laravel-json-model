<?php

/**
 * A caller asked to expand a field that the model does not permit.
 * That is bad input from the caller, so it is an HTTP 400.
 *
 * The message lists the permitted fields. The permit list is static and does not depend on who is calling,
 * so naming it reveals nothing. Document it in your API description too.
 *
 * The field can be deeper than the top level, for example `pets.secret`. Then `$parent` is the path
 * to the field that owns the permit list (`pets`), and the message names the whole path.
 */

declare(strict_types=1);

namespace Carsdotcom\LaravelJsonModel\Exceptions;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

class FieldNotExpandableException extends HttpException
{
    /**
     * @param string $field  the field that was asked for, without its parent path
     * @param array<string> $permitted  the fields that may be expanded at this level
     * @param string $parent  dot path of the field that owns the permit list, empty at the top level
     * @param string|null $reason  replaces the list of permitted fields, for a parent that has no permit list
     */
    public function __construct(
        public readonly string $field,
        public readonly array $permitted = [],
        public readonly string $parent = '',
        public readonly ?string $reason = null,
    ) {
        $path = $parent === '' ? $field : "{$parent}.{$field}";
        $detail =
            $reason ??
            'Permitted fields' .
                ($parent === '' ? '' : " of [{$parent}]") .
                ': ' .
                ($permitted ? implode(', ', $permitted) : 'none') .
                '.';

        parent::__construct(Response::HTTP_BAD_REQUEST, "Cannot expand [{$path}]. {$detail}");
    }

    /**
     * The same problem, seen from a model above. Used while the error travels up through nested plans.
     */
    public function underParent(string $parent): self
    {
        return new self(
            $this->field,
            $this->permitted,
            $this->parent === '' ? $parent : "{$parent}.{$this->parent}",
            $this->reason,
        );
    }
}
