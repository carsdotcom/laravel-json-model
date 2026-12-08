<?php

/**
 * A JsonModel that can be expanded, to exercise CollectionOfJsonModels::buildExpandedObject().
 */

declare(strict_types=1);

namespace Tests\Mocks\Models;

use Carsdotcom\LaravelJsonModel\Contracts\ExpandsFields;
use Carsdotcom\LaravelJsonModel\Traits\HasFieldExpansion;

/**
 * @property string $vin
 */
class ExpandableVehicle extends Vehicle implements ExpandsFields
{
    use HasFieldExpansion;

    public const EXPANDABLE = ['label'];

    public function getLabelAttribute(): string
    {
        return 'Vehicle ' . $this->vin;
    }
}
