<?php

/**
 * The to-one side of Owner's relation, so we can test dot-notation expansion.
 */

declare(strict_types=1);

namespace Tests\Mocks\Models;

use Carsdotcom\LaravelJsonModel\Contracts\ExpandsFields;
use Carsdotcom\LaravelJsonModel\Traits\HasFieldExpansion;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Pet extends Model implements ExpandsFields
{
    use HasFieldExpansion;

    protected $table = 'pets';
    public $timestamps = false;
    protected $guarded = [];

    public const EXPANDABLE = ['owner'];

    public function owner(): BelongsTo
    {
        return $this->belongsTo(Owner::class);
    }
}
