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

Lets an API caller opt in to extra fields with `?expand=a,b` (or `?expand[a]=*`).
Add the trait to a model and list what callers may expand in a constant:

```php
class Owner extends Model
{
    use HasFieldExpansion;
    use HasJsonModelAttributes; // only if you expand JsonModel attributes

    public const EXPANDABLE = ['pets', 'shout_name', 'person'];
}

$owner->buildExpandedObjectFromRequest($request); // or ->buildExpandedObject(['pets'])
```

- `EXPANDABLE` is required, and it is the only way to declare the permit list. It must be an array of non-empty
  strings, or the first use throws a `DomainException`. It is a security feature: without it a caller could expand
  any relation and leak data that was never meant to be returned.
- It is a constant, not a property, so an OpenAPI attribute can read it (see below). The docs and the permit list
  cannot drift apart.
- Each permitted field must be a relation (loaded), a mutator (appended), or a JsonModel attribute.
- Bad input from the caller is an HTTP 400, never a 500:
  - A field outside the permit list throws `FieldNotExpandableException`. Its message names the permitted fields.
    The permit list is static and does not depend on the caller, so list it in your API description too.
  - A malformed `expand` param (`expand[a]=b`, `expand[]=x`, `expand[a][b]=*`) throws `InvalidExpandQueryException`.
  - Spaces around names are ignored: `?expand=a, b` is `a` and `b`.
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

### Lists: expand in a constant number of queries

`buildExpandedObject()` works on one model. For a list, use the query scope. Relations are eager loaded
with `with()`, so a page of 500 rows costs one extra query per relation, not one per row:

```php
Owner::query()->expand(['pets', 'shout_name'])->paginate(500);
Owner::query()->expandFromRequest($request)->get();
```

### Validate before you query

`expansionPlan()` checks the requested fields against the permit lists, with no model data and no queries.
It throws `FieldNotExpandableException` for a field that is not permitted, including children of relations and
JsonModel attributes. Use it to reject bad input early, or to see which fields were asked for with
`$plan->has('field')` (or `$plan->requested`), for example to add an aggregate such as `withMax()` to your own query
only when it is needed. Pass the same plan to the scope so the request is planned once:

```php
$plan = Owner::expansionPlanFromRequest($request);
$query = Owner::query();
if ($plan->has('last_call_at')) {
    $query->withMax('calls as last_call_at', 'updated_at');
}
$page = $query->expand($plan)->paginate(500);
```

Planning creates an empty instance with `new static()`, like Laravel's own `static::query()`,
so the model must be constructible without arguments.

Not supported:
- Mutators that run their own query still run once per row. Preload the data in your query (for example
  with `withMax()`) and have the mutator read it.
- Relations of items inside a `CollectionOfJsonModels` (`vehicles.account`) load once per item.
