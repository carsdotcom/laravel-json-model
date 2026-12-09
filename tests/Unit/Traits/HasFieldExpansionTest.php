<?php

/**
 * Tests for the HasFieldExpansion model trait.
 */

declare(strict_types=1);

namespace Tests\Unit\Traits;

use Carsdotcom\LaravelJsonModel\Contracts\ExpandsFields;
use Carsdotcom\LaravelJsonModel\Exceptions\FieldNotExpandableException;
use Carsdotcom\LaravelJsonModel\Traits\HasFieldExpansion;
use BadMethodCallException;
use DomainException;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Database\Schema\Blueprint;
use Carsdotcom\LaravelJsonModel\Exceptions\InvalidExpandQueryException;
use Carsdotcom\LaravelJsonModel\ExpansionPlan;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\BaseTestCase;
use Carsdotcom\LaravelJsonModel\CollectionOfJsonModels;
use Tests\Mocks\Models\ExpandableVehicle;
use Tests\Mocks\Models\Owner;
use Tests\Mocks\Models\Person;
use Tests\Mocks\Models\Pet;
use Tests\Mocks\Models\TraitOnlyThing;
use Tests\Mocks\Models\Vehicle;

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

    public function testPermitListConstantIsRequired(): void
    {
        $model = new class {
            use HasFieldExpansion;
        };

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            class_basename($model) .
                ' must define `public const EXPANDABLE`, an array of non-empty strings, but does not define it',
        );
        $model->expandObject([]);
    }

    public function testPermitListConstantMustBeArray(): void
    {
        $model = new class {
            use HasFieldExpansion;

            public const EXPANDABLE = 'not an array';
        };

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('but is not an array');
        $model->expandObject([]);
    }

    #[DataProvider('provideInvalidPermitListEntries')]
    public function testPermitListEntriesMustBeNonEmptyStrings(object $model): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('but has an entry that is not a non-empty string');
        callStaticMethod($model, 'getPermittedExpands');
    }

    public static function provideInvalidPermitListEntries(): iterable
    {
        return [
            'int entry' => [
                new class {
                    use HasFieldExpansion;

                    public const EXPANDABLE = ['ok', 5];
                },
            ],
            'empty string entry' => [
                new class {
                    use HasFieldExpansion;

                    public const EXPANDABLE = ['ok', ''];
                },
            ],
            'nested array entry' => [
                new class {
                    use HasFieldExpansion;

                    public const EXPANDABLE = [['ok']];
                },
            ],
        ];
    }

    public function testOldExpandablePropertyGetsAMigrationHint(): void
    {
        $model = new class {
            use HasFieldExpansion;

            protected $expandable = ['pets'];
        };

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('The `$expandable` property is no longer supported, rename it to a constant');
        $model->expandObject([]);
    }

    public function testNotPermittedFieldThrows(): void
    {
        $model = new class extends Model {
            use HasFieldExpansion;

            public const EXPANDABLE = ['cars'];
        };

        try {
            $model->expandObject(['money']);
            self::fail('Expected FieldNotExpandableException');
        } catch (FieldNotExpandableException $e) {
            self::assertSame('Cannot expand [money]. Permitted fields: cars.', $e->getMessage());
            self::assertSame(['cars'], $e->permitted);
            self::assertSame('money', $e->field);
            self::assertSame(400, $e->getStatusCode());
        }
    }

    public function testFirstNotPermittedFieldIsReported(): void
    {
        $model = new class extends Model {
            use HasFieldExpansion;

            public const EXPANDABLE = ['cars'];
        };

        $this->expectException(FieldNotExpandableException::class);
        $this->expectExceptionMessage('Cannot expand [money]');
        $model->expandObject(['money', 'cars', 'reach']);
    }

    public function testExpandsRelation(): void
    {
        $owner = $this->makeOwner();
        self::assertArrayNotHasKey('pets', $owner->toArray());

        $owner->expandObject(['pets']);

        self::assertSame('Rex', $owner->toArray()['pets'][0]['name']);
    }

    public function testExpandsGetMutator(): void
    {
        $model = new class extends Model {
            use HasFieldExpansion;

            public const EXPANDABLE = ['magic'];

            public function getMagicAttribute()
            {
                return 'Mike';
            }
        };
        self::assertSame([], $model->toArray());

        $model->expandObject(['magic']);

        self::assertSame(['magic' => 'Mike'], $model->toArray());
    }

    public function testExpandsAttributeClassMutator(): void
    {
        $model = new class extends Model {
            use HasFieldExpansion;

            public const EXPANDABLE = ['magic'];

            public function magic(): Attribute
            {
                return new Attribute(get: fn() => 'Mike');
            }
        };

        $model->expandObject(['magic']);

        self::assertSame(['magic' => 'Mike'], $model->toArray());
    }

    public function testExpandsJsonModelAttribute(): void
    {
        $owner = $this->makeOwner();
        self::assertIsArray($owner->toArray()['person'], 'raw column data before expansion');

        $owner->expandObject(['person']);

        self::assertInstanceOf(Person::class, $owner->toArray()['person']);
        self::assertSame('Pat', $owner->toArray()['person']['first_name']);
    }

    public function testExpandsRelationMutatorAndJsonModelAttributeTogether(): void
    {
        $owner = $this->makeOwner();

        $owner->expandObject(['pets', 'shout_name', 'person']);

        $array = $owner->toArray();
        self::assertSame('Rex', $array['pets'][0]['name']);
        self::assertSame('PAT', $array['shout_name']);
        self::assertSame('Pat', $array['person']['first_name']);
    }

    public function testDotNotationExpandsThroughToOneRelation(): void
    {
        $pet = $this->makeOwner()->pets()->first();

        $pet->expandObject(['owner.shout_name', 'owner.person']);

        $array = $pet->toArray();
        self::assertSame('PAT', $array['owner']['shout_name']);
        self::assertSame('Pat', $array['owner']['person']['first_name']);
    }

    public function testExpandsJsonModelCollectionAttribute(): void
    {
        $owner = $this->makeOwner();

        $owner->expandObject(['vehicles']);

        self::assertCount(1, $owner->vehicles);
    }

    /**
     * CollectionOfJsonModels::expandObject() forwards to each item,
     * so dot-notation through a collection of JsonModels works.
     */
    public function testDotNotationThroughJsonModelCollectionExpandsEachItem(): void
    {
        $owner = $this->makeOwner();

        $owner->expandObject(['vehicles.label']);

        self::assertSame('Vehicle 1HGCM82633A004352', $owner->vehicles->first()->label);
        self::assertSame('Vehicle 1HGCM82633A004352', $owner->vehicles->first()->toArray()['label']);
    }

    public function testDotNotationThroughJsonModelCollectionValidatesItemPermitList(): void
    {
        $owner = $this->makeOwner();

        $this->expectException(FieldNotExpandableException::class);
        $this->expectExceptionMessage('Cannot expand [vehicles.secret]. Permitted fields of [vehicles]: label.');
        $owner->expandObject(['vehicles.secret']);
    }

    public function testDotNotationStillValidatesPermitList(): void
    {
        $pet = $this->makeOwner()->pets()->first();

        $this->expectException(FieldNotExpandableException::class);
        $this->expectExceptionMessage('Cannot expand [owner.secret]. Permitted fields of [owner]:');
        $pet->expandObject(['owner.secret']);
    }

    public function testExpandingFieldThatIsNeitherRelationMutatorNorJsonModelAttributeThrows(): void
    {
        $model = new class extends Model {
            use HasFieldExpansion;

            public const EXPANDABLE = ['foo'];
        };

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Field [foo] in EXPANDABLE is not valid.');
        $model->expandObject(['foo']);
    }

    /**
     * A permitted to-one relation with no related row is still a relation.
     * It expands to null, it is not a configuration error.
     */
    public function testRelationThatResolvesToNullExpandsToNull(): void
    {
        $pet = Pet::create(['owner_id' => 999, 'name' => 'Orphan']);

        $pet->expandObject(['owner']);

        self::assertTrue($pet->relationLoaded('owner'));
        self::assertNull($pet->owner);
        self::assertArrayHasKey('owner', $pet->toArray());
        self::assertNull($pet->toArray()['owner']);
    }

    public function testNothingIsLoadedWhenALaterFieldIsNotPermitted(): void
    {
        $owner = $this->makeOwner();

        try {
            $owner->expandObject(['pets', 'secret']);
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

        $owner->expandObject(['pets']);

        self::assertCount(1, $queries, implode("
", $queries));
    }

    public function testDotNotationThroughEloquentToManyRelationExpandsEachChild(): void
    {
        $owner = $this->makeOwner();

        $owner->expandObject(['pets.owner']);

        self::assertSame('Pat', $owner->toArray()['pets'][0]['owner']['name']);
    }

    #[DataProvider('provideParseExpandQuerySuccess')]
    public function testParseExpandQuerySuccess(string|array|null $query, array $expected): void
    {
        self::assertSame($expected, Owner::parseExpandQuery($query));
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
            'spaces are trimmed' => ['pets, person ,  shout_name', ['pets', 'person', 'shout_name']],
            'empty parts are dropped' => [' ,pets,, ', ['pets']],
        ];
    }

    public function testParseExpandQueryRejectsColumnSelection(): void
    {
        $this->expectException(InvalidExpandQueryException::class);
        $this->expectExceptionMessage('expand[pets] must be *');
        Owner::parseExpandQuery(['pets' => 'name']);
    }

    #[DataProvider('provideParseExpandQueryInvalid')]
    public function testParseExpandQueryRejectsMalformedInputWithAn400(string|array $query, string $detail): void
    {
        try {
            Owner::parseExpandQuery($query);
            self::fail('Expected InvalidExpandQueryException');
        } catch (InvalidExpandQueryException $e) {
            self::assertSame(400, $e->getStatusCode());
            self::assertStringContainsString($detail, $e->getMessage());
            self::assertStringContainsString('Use expand=a,b', $e->getMessage());
        }
    }

    public static function provideParseExpandQueryInvalid(): iterable
    {
        return [
            'value is not *' => [['a' => 'b'], 'expand[a] must be *'],
            'no field name' => [['x'], 'expand[] needs a field name'],
            'nested array' => [['a' => ['b' => '*']], 'expand[a] must be *'],
            'empty value' => [['a' => ''], 'expand[a] must be *'],
        ];
    }

    #[DataProvider('provideParseExpandQuerySuccess')]
    public function testExpandObjectFromRequestParsesQuery(string|array|null $expand, array $expected): void
    {
        $model = new class extends Model {
            use HasFieldExpansion;

            public array $received = [];
            public const EXPANDABLE = [];

            public function expandObject(array $with): self
            {
                $this->received = $with;
                return $this;
            }
        };
        $request = new Request();
        $request->query->add(['expand' => $expand]);

        $model->expandObjectFromRequest($request);

        self::assertSame($expected, array_values($model->received));
    }

    public function testExpandObjectFromRequestExpands(): void
    {
        $owner = $this->makeOwner();
        $request = Request::create('/owners/1', 'GET', ['expand' => 'pets,person']);

        $owner->expandObjectFromRequest($request);

        $array = $owner->toArray();
        self::assertArrayHasKey('pets', $array);
        self::assertInstanceOf(Person::class, $owner->person);
        self::assertArrayHasKey('person', $array);
    }

    private function makeOwners(int $count): void
    {
        for ($i = 1; $i <= $count; $i++) {
            $owner = Owner::create(['name' => "Owner {$i}", 'person' => ['first_name' => "P{$i}"]]);
            $owner->pets()->createMany([['name' => "Rex {$i}"], ['name' => "Tom {$i}"]]);
        }
    }

    /** @return array<string> the SQL of every query run by $callback */
    private function queriesDuring(callable $callback): array
    {
        $queries = [];
        $connection = Owner::getConnectionResolver()->connection();
        $connection->listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });
        $callback();
        return $queries;
    }

    public function testListExpansionCostsAConstantNumberOfQueries(): void
    {
        $this->makeOwners(5);

        $owners = null;
        $queries = $this->queriesDuring(function () use (&$owners) {
            $owners = Owner::query()->expand(['pets', 'shout_name', 'person'])->get();
        });

        self::assertCount(2, $queries, implode("\n", $queries));
        self::assertCount(5, $owners);
        self::assertCount(2, $owners->last()->toArray()['pets']);
        self::assertSame('OWNER 5', $owners->last()->toArray()['shout_name']);
        self::assertSame('P5', $owners->last()->toArray()['person']['first_name']);
    }

    public function testPaginatedListExpansionCostsAConstantNumberOfQueries(): void
    {
        $this->makeOwners(5);

        $page = null;
        $queries = $this->queriesDuring(function () use (&$page) {
            $page = Owner::query()->expand(['pets'])->paginate(3);
        });

        // count, select, and one eager load for all pets on the page
        self::assertCount(3, $queries, implode("\n", $queries));
        self::assertCount(3, $page->items());
        self::assertArrayHasKey('pets', $page->items()[2]->toArray());
    }

    public function testNestedListExpansionBatchesEveryLevel(): void
    {
        $this->makeOwners(4);

        $owners = null;
        $queries = $this->queriesDuring(function () use (&$owners) {
            $owners = Owner::query()->expand(['pets.owner'])->get();
        });

        // owners, all their pets, all the pets' owners
        self::assertCount(3, $queries, implode("\n", $queries));
        self::assertSame('Owner 4', $owners->last()->toArray()['pets'][1]['owner']['name']);
    }

    public function testNestedMutatorsAreAppendedOnRelatedModelsInABatch(): void
    {
        $this->makeOwners(3);

        $pets = null;
        $queries = $this->queriesDuring(function () use (&$pets) {
            $pets = Pet::query()->expand(['owner.shout_name'])->get();
        });

        self::assertCount(2, $queries, implode("\n", $queries));
        self::assertSame('OWNER 3', $pets->last()->toArray()['owner']['shout_name']);
    }

    /** @return array<string, array{string}> */
    public static function malformedPathProvider(): array
    {
        return [
            'empty segment' => ['pets..owner'],
            'leading dot' => ['.pets'],
            'trailing dot' => ['pets.'],
            'wrong case' => ['Pets'],
            'wrong case below the top' => ['pets.Owner'],
        ];
    }

    #[DataProvider('malformedPathProvider')]
    public function testMalformedOrMiscasedPathsAreABadRequestBeforeAnyQuery(string $path): void
    {
        $queries = $this->queriesDuring(function () use ($path) {
            try {
                (new Owner())->makeExpansionPlan([$path]);
                self::fail("Expected a 400 for [{$path}]");
            } catch (FieldNotExpandableException $e) {
                self::assertSame(400, $e->getStatusCode());
            }
        });

        self::assertSame([], $queries);
    }

    public function testOrderOfAParentAndItsChildPathDoesNotMatter(): void
    {
        $this->makeOwners(2);

        foreach ([['pets.owner', 'pets'], ['pets', 'pets.owner']] as $with) {
            $owner = Owner::query()->expand($with)->first();

            self::assertSame('Owner 1', $owner->toArray()['pets'][0]['owner']['name']);
        }
    }

    public function testThreeLevelPathsBatchEveryLevelInTheScope(): void
    {
        $this->makeOwners(3);

        $owners = null;
        $queries = $this->queriesDuring(function () use (&$owners) {
            $owners = Owner::query()->expand(['pets.owner.pets'])->get();
        });

        // owners, pets, the pets' owners, those owners' pets
        self::assertCount(4, $queries, implode("\n", $queries));
        self::assertCount(2, $owners->last()->toArray()['pets'][0]['owner']['pets']);
    }

    public function testRepeatedExpandKeyKeepsOnlyTheLastValueLikePhpDoes(): void
    {
        $request = Request::create('/owners?expand=pets&expand=shout_name');

        self::assertSame(['shout_name'], Owner::expansionPlanFromRequest($request)->requested);
    }

    public function testExpandFromRequestScope(): void
    {
        $this->makeOwners(2);
        $request = Request::create('/owners', 'GET', ['expand' => 'pets,shout_name']);

        $owners = Owner::query()->expandFromRequest($request)->get();

        self::assertArrayHasKey('pets', $owners->first()->toArray());
        self::assertSame('OWNER 1', $owners->first()->toArray()['shout_name']);
    }

    public function testExpandScopeAppliesToASingleModelQuery(): void
    {
        $this->makeOwners(1);

        $owner = Owner::query()->expand(['pets'])->first();

        self::assertArrayHasKey('pets', $owner->toArray());
    }

    public function testExpandScopeLeavesNonModelResultsAlone(): void
    {
        $this->makeOwners(2);

        self::assertSame(2, Owner::query()->expand(['pets'])->count());
    }

    public function testPlanValidatesWithoutRunningAnyQuery(): void
    {
        $queries = $this->queriesDuring(function () {
            $plan = (new Owner())->makeExpansionPlan(['pets', 'person', 'shout_name']);
            self::assertInstanceOf(ExpansionPlan::class, $plan);
            self::assertSame(['pets', 'person', 'shout_name'], $plan->requested);
            self::assertSame(['pets'], $plan->relationPaths());
        });
        self::assertSame([], $queries);
    }

    public function testPlanRejectsNotPermittedFieldBeforeAnyQuery(): void
    {
        $queries = $this->queriesDuring(function () {
            try {
                (new Owner())->makeExpansionPlan(['pets', 'secret']);
                self::fail('Expected FieldNotExpandableException');
            } catch (FieldNotExpandableException $e) {
                self::assertSame('secret', $e->field);
            }
        });
        self::assertSame([], $queries);
    }

    public function testPlanChecksThePermitListOfTheRelatedClass(): void
    {
        $this->expectException(FieldNotExpandableException::class);
        $this->expectExceptionMessage('Cannot expand [pets.secret]. Permitted fields of [pets]: owner.');
        (new Owner())->makeExpansionPlan(['pets.secret']);
    }

    public function testNestedPathInTheMessageCoversEveryLevel(): void
    {
        try {
            (new Owner())->makeExpansionPlan(['pets.owner.secret']);
            self::fail('Expected FieldNotExpandableException');
        } catch (FieldNotExpandableException $e) {
            self::assertSame('secret', $e->field);
            self::assertSame('pets.owner', $e->parent);
            self::assertSame(400, $e->getStatusCode());
            self::assertStringStartsWith(
                'Cannot expand [pets.owner.secret]. Permitted fields of [pets.owner]:',
                $e->getMessage(),
            );
        }
    }

    public function testPlanFromRequest(): void
    {
        $plan = Owner::expansionPlanFromRequest(Request::create('/', 'GET', ['expand' => ['pets' => '*']]));

        self::assertSame(['pets'], $plan->requested);
    }

    public function testRepeatedFieldsArePlannedOnce(): void
    {
        $plan = (new Owner())->makeExpansionPlan(['pets', 'pets.owner', 'pets']);

        self::assertSame(['pets'], $plan->requested);
        self::assertSame(['pets.owner'], $plan->relationPaths());
    }

    public function testDotNotationThroughRelatedClassWithoutTheTraitIsABadRequest(): void
    {
        $model = new class extends Model {
            use HasFieldExpansion;

            public const EXPANDABLE = ['things'];

            public function things()
            {
                return $this->hasMany(DatabaseNotification::class);
            }
        };

        $this->expectException(FieldNotExpandableException::class);
        $this->expectExceptionMessage('Cannot expand [things.anything]. [things] has nothing to expand.');
        $model->expandObject(['things.anything']);
    }

    public function testDotNotationThroughRelatedClassWithTheTraitButNotTheInterfaceIsABadRequest(): void
    {
        $model = new class extends Model implements ExpandsFields {
            use HasFieldExpansion;

            public const EXPANDABLE = ['things'];

            public function things()
            {
                return $this->hasMany(TraitOnlyThing::class);
            }
        };

        $this->expectException(FieldNotExpandableException::class);
        $this->expectExceptionMessage('Cannot expand [things.owner]. [things] has nothing to expand.');
        $model->makeExpansionPlan(['things.owner']);
    }

    public function testDotNotationThroughAMethodThatIsNotARelationThrows(): void
    {
        $model = new class extends Model {
            use HasFieldExpansion;

            public const EXPANDABLE = ['helper'];

            public function helper()
            {
                return 'not a relation';
            }
        };

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Field [helper] in EXPANDABLE is not valid.');
        $model->expandObject(['helper.anything']);
    }

    public function testPlanHasReportsRequestedTopLevelFields(): void
    {
        $plan = (new Owner())->makeExpansionPlan(['pets.owner', 'shout_name']);

        self::assertTrue($plan->has('pets'));
        self::assertTrue($plan->has('shout_name'));
        self::assertFalse($plan->has('person'));
        self::assertFalse($plan->has('owner'), 'only top-level fields');
    }

    public function testExpandScopeAcceptsAPlanSoTheRequestIsPlannedOnce(): void
    {
        $this->makeOwners(3);
        $plan = Owner::expansionPlanFromRequest(Request::create('/', 'GET', ['expand' => 'pets.owner,shout_name']));

        $owners = null;
        $queries = $this->queriesDuring(function () use (&$owners, $plan) {
            $owners = Owner::query()->expand($plan)->get();
        });

        self::assertCount(3, $queries, implode("\n", $queries));
        self::assertSame('OWNER 3', $owners->last()->toArray()['shout_name']);
        self::assertSame('Owner 3', $owners->last()->toArray()['pets'][0]['owner']['name']);
    }

    public function testExpandScopeRejectsAPlanForAnotherModel(): void
    {
        $plan = (new Pet())->makeExpansionPlan(['owner']);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('This expansion plan is for ' . Pet::class . ', not ' . Owner::class);
        Owner::query()->expand($plan);
    }

    public function testPlanChecksChildrenOfAJsonModelAttributeBeforeAnyQuery(): void
    {
        $queries = $this->queriesDuring(function () {
            try {
                (new Owner())->makeExpansionPlan(['vehicles.secret']);
                self::fail('Expected FieldNotExpandableException');
            } catch (FieldNotExpandableException $e) {
                self::assertSame(['label'], $e->permitted);
            }
            self::assertSame(['vehicles'], (new Owner())->makeExpansionPlan(['vehicles.label'])->requested);
        });
        self::assertSame([], $queries);
    }

    public function testDotNotationThroughJsonModelAttributeWithoutTheTraitIsABadRequest(): void
    {
        try {
            (new Owner())->makeExpansionPlan(['person.address']);
            self::fail('Expected FieldNotExpandableException');
        } catch (FieldNotExpandableException $e) {
            self::assertSame(400, $e->getStatusCode());
            self::assertSame('Cannot expand [person.address]. [person] has nothing to expand.', $e->getMessage());
        }
    }


    /**
     * A mutator has no related class to check children against, so children are refused at plan time.
     * The answer is a 400 and does not depend on the data or on a query.
     */
    public function testChildrenOfAMutatorAreABadRequestBeforeAnyQuery(): void
    {
        $queries = $this->queriesDuring(function () {
            try {
                (new Owner())->makeExpansionPlan(['shout_name.anything']);
                self::fail('Expected FieldNotExpandableException');
            } catch (FieldNotExpandableException $e) {
                self::assertSame(400, $e->getStatusCode());
                self::assertSame(
                    'Cannot expand [shout_name.anything]. ' .
                        '[shout_name] is a computed field, so it has nothing to expand.',
                    $e->getMessage(),
                );
            }
        });
        self::assertSame([], $queries);
    }

    public function testChildrenOfAMutatorAreABadRequestEvenWhenTheValueIsNull(): void
    {
        $model = new class extends Model {
            use HasFieldExpansion;

            public const EXPANDABLE = ['nothing'];

            public function getNothingAttribute()
            {
                return null;
            }
        };

        $this->expectException(FieldNotExpandableException::class);
        $model->expandObject(['nothing.anything']);
    }

    public function testChildrenOfAMutatorAreABadRequestInTheScope(): void
    {
        $this->expectException(FieldNotExpandableException::class);
        Owner::query()->expand(['shout_name.anything']);
    }

    /**
     * Expanding again on the same instance reloads, so data changed in between is not stale.
     */
    public function testExpandingTwiceOnOneInstanceReloadsRelations(): void
    {
        $owner = Owner::create(['name' => 'Pat']);

        $owner->expandObject(['pets']);
        self::assertSame([], $owner->toArray()['pets']);

        $owner->pets()->create(['name' => 'Rex']);
        $owner->expandObject(['pets']);

        self::assertCount(1, $owner->toArray()['pets']);
    }

    public function testExpandingTwiceReloadsNestedRelations(): void
    {
        $pet = $this->makeOwner()->pets()->first();
        $pet->expandObject(['owner.pets']);
        self::assertCount(1, $pet->toArray()['owner']['pets']);

        $pet->owner->pets()->create(['name' => 'Fido']);
        $pet->expandObject(['owner.pets']);

        self::assertCount(2, $pet->toArray()['owner']['pets']);
    }

    private function vehicles(string $itemClass = ExpandableVehicle::class): CollectionOfJsonModels
    {
        return (new CollectionOfJsonModels())
            ->setType($itemClass)
            ->push(new $itemClass(['vin' => 'A']))
            ->push(new $itemClass(['vin' => 'B']));
    }

    public function testTypedCollectionExpandsEveryItem(): void
    {
        $vehicles = $this->vehicles();

        self::assertInstanceOf(ExpandsFields::class, $vehicles);
        self::assertSame($vehicles, $vehicles->expandObject(['label']));
        self::assertSame(['Vehicle A', 'Vehicle B'], $vehicles->map->toArray()->pluck('label')->all());
    }

    public function testTypedCollectionPlansLikeItsItemClass(): void
    {
        $plan = $this->vehicles()->makeExpansionPlan(['label']);

        self::assertSame(ExpandableVehicle::class, $plan->modelClass);
        self::assertTrue($plan->has('label'));
    }

    public function testTypedCollectionRefusesFieldsItsItemClassDoesNotPermit(): void
    {
        $this->expectException(FieldNotExpandableException::class);
        $this->vehicles()->expandObject(['secret']);
    }

    public function testUntypedCollectionCannotPlanOrExpand(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('cannot expandObject because an untyped collection does not support it.');
        (new CollectionOfJsonModels())->makeExpansionPlan(['label']);
    }

    public function testCollectionOfItemsThatCannotExpandThrows(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('does not support it.');
        $this->vehicles(Vehicle::class)->expandObject(['label']);
    }

    public function testCollectionStillCallsTheOldMethodNameOnItems(): void
    {
        $legacy = new class (['vin' => 'A']) extends Vehicle {
            public array $calls = [];

            public function buildExpandedObject(array $with): self
            {
                $this->calls[] = $with;
                return $this;
            }
        };
        $vehicles = (new CollectionOfJsonModels())->setType($legacy::class)->push($legacy);

        $vehicles->expandObject(['label']);

        self::assertSame([['label']], $legacy->calls);
    }

    public function testDeprecatedBuildExpandedObjectOnACollectionExpandsLikeExpandObject(): void
    {
        $vehicles = $this->vehicles();

        self::assertSame($vehicles, $vehicles->buildExpandedObject(['label']));
        self::assertSame('Vehicle A', $vehicles->first()->toArray()['label']);
    }
}
