<?php

/**
 * A model that can expand extra fields on request. Implement it together with the HasFieldExpansion trait,
 * which supplies every method:
 *
 *     class Owner extends Model implements ExpandsFields
 *     {
 *         use HasFieldExpansion;
 *         public const EXPANDABLE = ['pets'];
 *     }
 *
 * When a request goes deeper than one level (`pets.owner`), the planner only follows a related class or a
 * JsonModel attribute type that implements this interface. A class that only uses the trait has nothing to expand.
 */

declare(strict_types=1);

namespace Carsdotcom\LaravelJsonModel\Contracts;

use Carsdotcom\LaravelJsonModel\ExpansionPlan;

interface ExpandsFields
{
    /**
     * @param array<string> $with  of properties, including nested properties with dot-notation
     */
    public function makeExpansionPlan(array $with): ExpansionPlan;

    /**
     * @param array<string> $with  of properties, including nested properties with dot-notation
     */
    public function buildExpandedObject(array $with): self;

    /**
     * @return array<string> of permitted expand field names (the EXPANDABLE constant)
     */
    public static function getPermittedExpands(): array;
}
