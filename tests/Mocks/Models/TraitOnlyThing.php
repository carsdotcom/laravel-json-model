<?php

/**
 * Uses HasFieldExpansion but does not implement ExpandsFields, so a nested path cannot go through it.
 */

declare(strict_types=1);

namespace Tests\Mocks\Models;

use Carsdotcom\LaravelJsonModel\Traits\HasFieldExpansion;
use Illuminate\Database\Eloquent\Model;

class TraitOnlyThing extends Model
{
    use HasFieldExpansion;

    protected $table = 'pets';
    public $timestamps = false;

    public const EXPANDABLE = ['owner'];
}
