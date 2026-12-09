<?php

/**
 * Something that can expand extra fields on request. A model implements it together with the HasFieldExpansion
 * trait, which supplies every method:
 *
 *     class Owner extends Model implements ExpandsFields
 *     {
 *         use HasFieldExpansion;
 *         public const EXPANDABLE = ['pets'];
 *     }
 *
 * A CollectionOfJsonModels implements it by passing on to its item class.
 *
 * When a request goes deeper than one level (`pets.owner`), the planner only follows a related class or a
 * JsonModel attribute type that implements this interface. A class that only uses the trait has nothing to expand.
 * The permit list (`EXPANDABLE`) is not part of this interface. Read the constant if you need it.
 */

declare(strict_types=1);

namespace Carsdotcom\LaravelJsonModel\Contracts;

use Carsdotcom\LaravelJsonModel\ExpansionPlan;

interface ExpandsFields
{
    /**
     * Check the requested fields against the permit lists and decide how to expand each one. Runs no query.
     * @param array<string> $with  of properties, including nested properties with dot-notation
     */
    public function makeExpansionPlan(array $with): ExpansionPlan;

    /**
     * Expand the requested fields on this object (on every item, for a collection) and return it.
     * @param array<string> $with  of properties, including nested properties with dot-notation
     */
    public function expandObject(array $with): self;
}
