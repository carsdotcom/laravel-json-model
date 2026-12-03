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
- Dot notation (`pet.owner`) expands through a to-one relation. Each level checks its own permit list.
- A field outside the list throws `FieldNotExpandableException`. It is not an HTTP exception, because the right
  status depends on your API. Catch it in your exception handler and render the status you use.
- This works on one model. For a list of models, loading per row costs one query per row.
