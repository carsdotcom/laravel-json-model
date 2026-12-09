# Laravel Json Model

We really love Laravel as an ORM. But we have a part of our application that persists to a document store,
not a relational database. Json Models let us use the best parts of the Eloquent Models, 
but instead of being backed by a row in a table, they're always serialized to JSON. (Which can include 
being serialized to an attribute on a traditional Laravel Model!)

## Setup

For now, you will need to add the following for events to work properly.
1. In AppServiceProvider boot method: `JsonModel::setEventDispatcher($this->app['events']);`
2. In AppServiceProvider register method: `JsonModel::clearBootedModels();`

## Field expansion (`HasFieldExpansion`)

Lets an API return more of a model than its default shape. The caller can ask for extra fields with `?expand=a,b`,
or the endpoint can always include them.

This is designed for JsonModel attributes, where expansion is basically free (typically decoding a column and
hydrating the model). We found it so useful that it also works with normal Laravel relations and attribute mutators
(computed fields). Those can cost queries, so see "Known performance gaps" below.

### Declare what may be expanded

Implement the `ExpandsFields` interface, add the trait, and list the fields in a constant:

```php
class Owner extends Model implements ExpandsFields
{
    use HasFieldExpansion;
    use HasJsonModelAttributes; // only if you expand JsonModel attributes

    public const EXPANDABLE = ['pets', 'shout_name', 'person'];
}
```

- The trait supplies every method of `ExpandsFields`. The interface is a marker the planner can check. For a nested
  path such as `pets.owner`, the planner only goes through a related class (or JsonModel attribute type) that
  implements `ExpandsFields`. A class that only uses the trait, without `implements ExpandsFields`, answers a nested
  path with a 400 (`[pets] has nothing to expand`). Declare both on every model that can be expanded.
  A `CollectionOfJsonModels` implements `ExpandsFields` too, by passing on to its item class.
- `EXPANDABLE` is required, and it is the only way to declare the permit list. It must be an array of non-empty
  strings, or the first use throws a `DomainException`. Do not put dots in the names: a request is split on dots
  first, so such an entry can never match.
- It is a security feature: without it a caller could expand any relation and leak data that was never meant to be
  returned. It also applies to expansions you write in code, so a typo fails loudly.
- It is a constant, not a property, so an OpenAPI attribute can read it (see below). The docs and the permit list
  cannot drift apart.
- Each permitted field must be a JsonModel attribute (the main use), a relation (loaded), or a mutator (appended).
  Only JsonModel attributes are free. Relations and mutators can run queries.

### Let the caller choose (the usual way)

Make a plan from the request, then return the result. Planning checks the request against the permit lists
before any query runs, so bad input is a 400 and costs nothing.

```php
public function index(Request $request)
{
    $plan = Owner::expansionPlanFromRequest($request);

    return Owner::query()->expand($plan)->paginate(500);
}

public function show(Request $request, Owner $owner)
{
    return $owner->expandObjectFromRequest($request);
}
```

A list costs a constant number of queries: relations are eager loaded with `with()`, so a page of 500 rows costs one
extra query per relation, not one per row.

The plan also tells you what was asked for. Use that to add data only when it is needed, for example an aggregate
that a computed field reads:

```php
$plan = Owner::expansionPlanFromRequest($request);
$query = Owner::query();
if ($plan->has('last_call_at')) {
    $query->withMax('calls as last_call_at', 'updated_at');
}

return $query->expand($plan)->paginate(500);
```

### Build the expansion into the endpoint

When an endpoint always returns the same extra fields, expand them in code. Dot notation reaches inside a field.

```php
return $owner->fresh()->expandObject(['pets.owner', 'person', 'shout_name']);
```

### What the caller can send, and what they get back

The caller sends `?expand=a,b`. Spaces around names are ignored.

- Bad input from the caller is an HTTP 400:
  - A field outside the permit list, at any depth, throws `FieldNotExpandableException`. Its message names the
    permitted fields. The permit list does not depend on the caller, so list it in your API description too.
  - A child path on a field with nothing to expand (`shout_name.x`) is the same exception.
  - A malformed `expand` param throws `InvalidExpandQueryException`.
- A bad permit list or model setup is a developer mistake and throws a `DomainException` or `LogicException`.
- A permitted to-one relation with no related row expands to `null`.
- Dot notation works through to-one and to-many relations (each related model must use the trait and has its own
  permit list) and through a `CollectionOfJsonModels` (each item must use the trait).

### Documenting `expand` in OpenAPI

`EXPANDABLE` is designed to feed an [swagger-php](https://zircote.github.io/swagger-php/) `OA\Parameter`.
Attribute arguments must be constant expressions, which is why the permit list is a constant.
Define the parameter once and reference it from each operation that supports `expand`:

```php
use OpenApi\Attributes as OA;

#[
    OA\Parameter(
        parameter: 'OwnerExpandParameter',
        name: 'expand',
        description: 'Expand one or more related fields on this Owner. Takes a comma separated list like expand=pets,person. '
            . 'Dot notation expands inside a field, like expand=pets.owner.',
        in: 'query',
        required: false,
        schema: new OA\Schema(type: 'array', items: new OA\Items(enum: Owner::EXPANDABLE)),
        style: 'form',
        explode: false,
    ),
]
class ApiController extends Controller
{
}

// On each operation:
//     parameters: [new OA\Parameter(ref: '#/components/parameters/OwnerExpandParameter')],
```

`style: 'form'` with `explode: false` is what makes clients send one comma separated value, `?expand=pets,person`,
which is what `parseExpandQuery()` reads. With OpenAPI's default for `form` (`explode: true`), a client sends
`?expand=pets&expand=person`. PHP keeps only the last repeated key, so only `person` would expand.
The `enum` lists the top level fields. Mention dot notation in the description, as above.
This library does not depend on swagger-php. The sample is documentation only.

### Known performance gaps

These work, but they cost more queries than you might expect.

- **Mutators in a list.** You can expand a mutator on a list or a paginated list. The planner cannot read the code
  of a mutator. So it cannot batch what the mutator does. A mutator that uses the database (even through a
  relation) works, but it runs its queries once per row (the N+1 pattern), unless you do extra work. Preload the
  data in your own query (for example with `withMax()` or `with()`), and have the mutator read the preloaded value.
- **Relations of items inside a `CollectionOfJsonModels`** (`vehicles.account`) load once per item.
