<?php

/**
 * An Eloquent model that exercises every kind of expandable field:
 * a relation (pets), a mutator (shout_name), and a JsonModelAttribute (person).
 */

declare(strict_types=1);

namespace Tests\Mocks\Models;

use Carsdotcom\LaravelJsonModel\Contracts\ExpandsFields;
use Carsdotcom\LaravelJsonModel\Traits\HasFieldExpansion;
use Carsdotcom\LaravelJsonModel\Traits\HasJsonModelAttributes;
use Carsdotcom\LaravelJsonModel\CollectionOfJsonModels;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $name
 * @property Person $person
 */
class Owner extends Model implements ExpandsFields
{
    use HasFieldExpansion;
    use HasJsonModelAttributes;

    protected $table = 'owners';
    public $timestamps = false;
    protected $guarded = [];
    protected $casts = ['person' => 'array', 'data' => 'array'];

    public const EXPANDABLE = ['pets', 'shout_name', 'person', 'missing', 'vehicles'];

    protected $jsonModelAttributes = [
        'person' => [Person::class, 'person'],
        'vehicles' => [ExpandableVehicle::class, 'data', 'vehicles', CollectionOfJsonModels::IS_A, 'vin'],
    ];

    public function pets(): HasMany
    {
        return $this->hasMany(Pet::class);
    }

    public function missing(): HasMany
    {
        return $this->hasMany(Pet::class)->whereRaw('1 = 0');
    }

    public function getShoutNameAttribute(): string
    {
        return strtoupper($this->name);
    }
}
