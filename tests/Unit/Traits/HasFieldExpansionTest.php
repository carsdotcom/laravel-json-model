<?php

/**
 * Tests for the HasFieldExpansion model trait.
 */

declare(strict_types=1);

namespace Tests\Unit\Traits;

use Carsdotcom\LaravelJsonModel\Exceptions\FieldNotExpandableException;
use Carsdotcom\LaravelJsonModel\Traits\HasFieldExpansion;
use BadMethodCallException;
use DomainException;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\BaseTestCase;
use Tests\Mocks\Models\Owner;
use Tests\Mocks\Models\Person;
use Tests\Mocks\Models\Pet;

class HasFieldExpansionTest extends BaseTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        Schema::create('owners', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->json('person')->nullable();
            $table->json('data')->nullable();
        });
        Schema::create('pets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('owner_id');
            $table->string('name');
        });
    }

    private function makeOwner(): Owner
    {
        $owner = Owner::create([
            'name' => 'Pat',
            'person' => ['first_name' => 'Pat', 'address' => ['country' => 'US']],
            'data' => ['vehicles' => [['vin' => '1HGCM82633A004352']]],
        ]);
        $owner->pets()->create(['name' => 'Rex']);
        return $owner->fresh();
    }

    public function testPermitListPropertyIsRequired(): void
    {
        $model = new class {
            use HasFieldExpansion;
        };

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            class_basename($model) . ' must define an array for property `expandable` or constant `EXPANDABLE`',
        );
        $model->buildExpandedObject([]);
    }

    public function testPermitListPropertyMustBeArray(): void
    {
        $model = new class {
            use HasFieldExpansion;

            protected $expandable = 'not an array';
        };

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('must define an array for property `expandable` or constant `EXPANDABLE`');
        $model->buildExpandedObject([]);
    }

    public function testPermitListConstantMustBeArray(): void
    {
        $model = new class {
            use HasFieldExpansion;

            public const EXPANDABLE = 'not an array';
        };

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('must define an array for property `expandable` or constant `EXPANDABLE`');
        $model->buildExpandedObject([]);
    }

    public function testNotPermittedFieldThrows(): void
    {
        $model = new class extends Model {
            use HasFieldExpansion;

            protected $expandable = ['cars'];
        };

        try {
            $model->buildExpandedObject(['money']);
            self::fail('Expected FieldNotExpandableException');
        } catch (FieldNotExpandableException $e) {
            self::assertSame('You are not allowed to expand money', $e->getMessage());
            self::assertSame('money', $e->field);
            self::assertSame(400, $e->getStatusCode());
        }
    }

    public function testFirstNotPermittedFieldIsReported(): void
    {
        $model = new class extends Model {
            use HasFieldExpansion;

            protected $expandable = ['cars'];
        };

        $this->expectException(FieldNotExpandableException::class);
        $this->expectExceptionMessage('You are not allowed to expand money');
        $model->buildExpandedObject(['money', 'cars', 'reach']);
    }

    public function testExpandsRelation(): void
    {
        $owner = $this->makeOwner();
        self::assertArrayNotHasKey('pets', $owner->toArray());

        $owner->buildExpandedObject(['pets']);

        self::assertSame('Rex', $owner->toArray()['pets'][0]['name']);
    }

    public function testExpandsGetMutator(): void
    {
        $model = new class extends Model {
            use HasFieldExpansion;

            protected $expandable = ['magic'];

            public function getMagicAttribute()
            {
                return 'Mike';
            }
        };
        self::assertSame([], $model->toArray());

        $model->buildExpandedObject(['magic']);

        self::assertSame(['magic' => 'Mike'], $model->toArray());
    }

    public function testExpandsGetMutatorWithConstantPermitList(): void
    {
        $model = new class extends Model {
            use HasFieldExpansion;

            public const EXPANDABLE = ['magic'];

            public function getMagicAttribute()
            {
                return 'Mike';
            }
        };

        $model->buildExpandedObject(['magic']);

        self::assertSame(['magic' => 'Mike'], $model->toArray());
    }

    public function testExpandsAttributeClassMutator(): void
    {
        $model = new class extends Model {
            use HasFieldExpansion;

            protected $expandable = ['magic'];

            public function magic(): Attribute
            {
                return new Attribute(get: fn() => 'Mike');
            }
        };

        $model->buildExpandedObject(['magic']);

        self::assertSame(['magic' => 'Mike'], $model->toArray());
    }

    public function testExpandsJsonModelAttribute(): void
    {
        $owner = $this->makeOwner();
        self::assertIsArray($owner->toArray()['person'], 'raw column data before expansion');

        $owner->buildExpandedObject(['person']);

        self::assertInstanceOf(Person::class, $owner->toArray()['person']);
        self::assertSame('Pat', $owner->toArray()['person']['first_name']);
    }

    public function testExpandsRelationMutatorAndJsonModelAttributeTogether(): void
    {
        $owner = $this->makeOwner();

        $owner->buildExpandedObject(['pets', 'shout_name', 'person']);

        $array = $owner->toArray();
        self::assertSame('Rex', $array['pets'][0]['name']);
        self::assertSame('PAT', $array['shout_name']);
        self::assertSame('Pat', $array['person']['first_name']);
    }

    public function testDotNotationExpandsThroughToOneRelation(): void
    {
        $pet = $this->makeOwner()->pets()->first();

        $pet->buildExpandedObject(['owner.shout_name', 'owner.person']);

        $array = $pet->toArray();
        self::assertSame('PAT', $array['owner']['shout_name']);
        self::assertSame('Pat', $array['owner']['person']['first_name']);
    }

    public function testExpandsJsonModelCollectionAttribute(): void
    {
        $owner = $this->makeOwner();

        $owner->buildExpandedObject(['vehicles']);

        self::assertCount(1, $owner->vehicles);
    }

    /**
     * CollectionOfJsonModels::buildExpandedObject() forwards to each item,
     * so dot-notation through a collection of JsonModels works.
     */
    public function testDotNotationThroughJsonModelCollectionExpandsEachItem(): void
    {
        $owner = $this->makeOwner();

        $owner->buildExpandedObject(['vehicles.label']);

        self::assertSame('Vehicle 1HGCM82633A004352', $owner->vehicles->first()->label);
        self::assertSame('Vehicle 1HGCM82633A004352', $owner->vehicles->first()->toArray()['label']);
    }

    public function testDotNotationThroughJsonModelCollectionValidatesItemPermitList(): void
    {
        $owner = $this->makeOwner();

        $this->expectException(FieldNotExpandableException::class);
        $this->expectExceptionMessage('You are not allowed to expand secret');
        $owner->buildExpandedObject(['vehicles.secret']);
    }

    public function testDotNotationStillValidatesPermitList(): void
    {
        $pet = $this->makeOwner()->pets()->first();

        $this->expectException(FieldNotExpandableException::class);
        $this->expectExceptionMessage('You are not allowed to expand secret');
        $pet->buildExpandedObject(['owner.secret']);
    }

    public function testExpandingFieldThatIsNeitherRelationMutatorNorJsonModelAttributeThrows(): void
    {
        $model = new class extends Model {
            use HasFieldExpansion;

            public const EXPANDABLE = ['foo'];
        };

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Field [foo] in expandable config array is not valid.');
        $model->buildExpandedObject(['foo']);
    }

    /**
     * A permitted to-one relation with no related row is still a relation.
     * It expands to null, it is not a configuration error.
     */
    public function testRelationThatResolvesToNullExpandsToNull(): void
    {
        $pet = Pet::create(['owner_id' => 999, 'name' => 'Orphan']);

        $pet->buildExpandedObject(['owner']);

        self::assertTrue($pet->relationLoaded('owner'));
        self::assertNull($pet->owner);
        self::assertArrayHasKey('owner', $pet->toArray());
        self::assertNull($pet->toArray()['owner']);
    }

    public function testNothingIsLoadedWhenALaterFieldIsNotPermitted(): void
    {
        $owner = $this->makeOwner();

        try {
            $owner->buildExpandedObject(['pets', 'secret']);
            self::fail('Expected FieldNotExpandableException');
        } catch (FieldNotExpandableException) {
            self::assertFalse($owner->relationLoaded('pets'));
        }
    }

    public function testRelationIsQueriedOnlyOnce(): void
    {
        $owner = $this->makeOwner();
        $queries = [];
        Owner::getConnectionResolver()
            ->connection()
            ->listen(function ($query) use (&$queries) {
                $queries[] = $query->sql;
            });

        $owner->buildExpandedObject(['pets']);

        self::assertCount(1, $queries, implode("
", $queries));
    }

    /**
     * KNOWN LIMITATION, pinned so a change is deliberate.
     * Deep expansion through a to-many *Eloquent* relation calls buildExpandedObject()
     * on an Eloquent Collection, which has no such method.
     * (A CollectionOfJsonModels does support it, see the tests above.)
     */
    public function testDotNotationThroughEloquentToManyRelationIsNotSupported(): void
    {
        $owner = $this->makeOwner();

        $this->expectException(BadMethodCallException::class);
        $this->expectExceptionMessage('Collection::buildExpandedObject does not exist');
        $owner->buildExpandedObject(['pets.owner']);
    }

    #[DataProvider('provideParseExpandQuerySuccess')]
    public function testParseExpandQuerySuccess(string|array|null $query, array $expected): void
    {
        self::assertSame($expected, array_values(Owner::parseExpandQuery($query)));
    }

    public static function provideParseExpandQuerySuccess(): iterable
    {
        return [
            'null' => [null, []],
            'empty array' => [[], []],
            'empty string' => ['', []],
            'array form' => [['person' => '*', 'pets' => '*'], ['person', 'pets']],
            'comma form' => ['person,pets', ['person', 'pets']],
            'dot notation' => ['pets.owner,person', ['pets.owner', 'person']],
        ];
    }

    public function testParseExpandQueryRejectsColumnSelection(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Column type of [name] is not yet implemented.');
        Owner::parseExpandQuery(['pets' => 'name']);
    }

    #[DataProvider('provideParseExpandQuerySuccess')]
    public function testBuildExpandedObjectFromRequestParsesQuery(string|array|null $expand, array $expected): void
    {
        $model = new class extends Model {
            use HasFieldExpansion;

            public array $received = [];
            protected $expandable = [];

            public function buildExpandedObject(array $with): self
            {
                $this->received = $with;
                return $this;
            }
        };
        $request = new Request();
        $request->query->add(['expand' => $expand]);

        $model->buildExpandedObjectFromRequest($request);

        self::assertSame($expected, array_values($model->received));
    }

    public function testBuildExpandedObjectFromRequestExpands(): void
    {
        $owner = $this->makeOwner();
        $request = Request::create('/owners/1', 'GET', ['expand' => 'pets,person']);

        $owner->buildExpandedObjectFromRequest($request);

        $array = $owner->toArray();
        self::assertArrayHasKey('pets', $array);
        self::assertInstanceOf(Person::class, $owner->person);
        self::assertArrayHasKey('person', $array);
    }
}
