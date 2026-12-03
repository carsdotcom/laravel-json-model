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
Add the trait to a model and list what callers may expand:

```php
class Owner extends Model
{
    use HasFieldExpansion;
    use HasJsonModelAttributes; // only if you expand JsonModel attributes

    protected $expandable = ['pets', 'shout_name', 'person']; // or `const EXPANDABLE`
}

$owner->buildExpandedObjectFromRequest($request); // or ->buildExpandedObject(['pets'])
```

- The permit list is required and is a security feature. A model with no list throws `DomainException`.
- Each permitted field must be a relation (loaded), a mutator (appended), or a JsonModel attribute.
- A field outside the list throws `FieldNotExpandableException`, an `HttpException` with status 400.
- A permitted to-one relation with no related row expands to `null`.
- Dot notation works through to-one and to-many relations (each related model must use the trait and has its own
  permit list) and through a `CollectionOfJsonModels` (each item must use the trait).

### Lists: expand in a constant number of queries

`buildExpandedObject()` works on one model. For a list, use the query scope. Relations are eager loaded
with `with()`, so a page of 500 rows costs one extra query per relation, not one per row:

```php
Owner::query()->expand(['pets', 'shout_name'])->paginate(500);
Owner::query()->expandFromRequest($request)->get();
```

### Validate before you query

`planExpansion()` checks the requested fields against the permit lists, with no model data and no queries.
It throws `FieldNotExpandableException` for a field that is not permitted.
Use it to reject bad input early, or to see which fields were asked for (`$plan->requested`),
for example to add an aggregate such as `withMax()` to your own query only when it is needed:

```php
$plan = Owner::planExpansionFromRequest($request);
if (in_array('last_call_at', $plan->requested, true)) {
    $query->withMax('calls', 'updated_at');
}
```

Not supported:
- Mutators that run their own query still run once per row. Preload the data in your query (for example
  with `withMax()`) and have the mutator read it.
- Relations of items inside a `CollectionOfJsonModels` (`vehicles.account`) load once per item.
