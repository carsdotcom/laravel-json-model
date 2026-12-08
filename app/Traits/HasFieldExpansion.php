<?php

/**
 * Adds the ability to expand a model.
 * This trait allows us to specify keys of relations and attributes and have them get loaded onto the model.
 *
 * The model must also implement the `ExpandsFields` interface, which this trait fully supplies.
 * Nested paths (`pets.owner`) only go through classes that implement it.
 *
 * The model must declare `public const EXPANDABLE = ['field', ...]`, the fields that are allowed to be expanded.
 * It is a constant (not a property) so an OpenAPI attribute can use it, for example
 * `new OA\Items(enum: Owner::EXPANDABLE)`, and the docs and the permit list cannot drift apart.
 * The permit list is an important security feature. Without it, a caller could expand any relation
 * (for example `account.credentials`) and leak data that was never meant to be returned.
 *
 * Each permitted field must be one of:
 *  - a mutator (`getFooAttribute()` or an `Attribute` method), which is appended
 *  - a relation, which is loaded
 *  - a JsonModel attribute (see HasJsonModelAttributes)
 */

declare(strict_types=1);

namespace Carsdotcom\LaravelJsonModel\Traits;

use Carsdotcom\LaravelJsonModel\Contracts\ExpandsFields;
use Carsdotcom\LaravelJsonModel\Exceptions\FieldNotExpandableException;
use Carsdotcom\LaravelJsonModel\Exceptions\InvalidExpandQueryException;
use Carsdotcom\LaravelJsonModel\ExpansionPlan;
use Carsdotcom\LaravelJsonModel\Helpers\ClassUsesTrait;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use LogicException;

trait HasFieldExpansion
{
    /**
     * Builds an expanded object with the given fields.
     *
     * @param array<string> $with  of properties, including nested properties with dot-notation
     * The properties to be expanded can be relations, magic attributes, or JsonModel attributes.
     * @throws FieldNotExpandableException if a requested field is not in the permit list
     * @throws DomainException if the model has no permit list
     * @throws LogicException if a permitted field is not a relation, mutator, or JsonModel attribute
     */
    public function buildExpandedObject(array $with): self
    {
        $this->makeExpansionPlan($with)->apply([$this]);

        return $this;
    }

    /**
     * Check the requested fields against the permit lists and decide how to expand each one.
     * Reads no data and runs no queries, so it is safe to call before a query to validate user input.
     *
     * @param array<string> $with  of properties, including nested properties with dot-notation
     * @throws FieldNotExpandableException if a requested field is not in a permit list
     * @throws DomainException if a model has no permit list
     * @throws LogicException if a permitted field is not a relation, mutator, or JsonModel attribute
     */
    public function makeExpansionPlan(array $with): ExpansionPlan
    {
        $expandable = $this->getPermittedExpands();
        $requested = [];
        $relations = [];
        $appends = [];
        $jsonModelAttributes = [];
        $children = [];

        foreach ($with as $requestedToExpand) {
            if (preg_match('/^([^.]+)\.(.+)$/', $requestedToExpand, $matches)) {
                $requestedToExpand = $matches[1];
                $children[$requestedToExpand][] = $matches[2];
            }

            if (!in_array($requestedToExpand, $expandable, true)) {
                throw new FieldNotExpandableException($requestedToExpand, $expandable);
            }

            if (in_array($requestedToExpand, $requested, true)) {
                continue;
            }
            $requested[] = $requestedToExpand;

            if ($this->hasGetMutator($requestedToExpand) || $this->hasAttributeMutator($requestedToExpand)) {
                $appends[] = $requestedToExpand;
            } elseif ($this->isRelation($requestedToExpand)) {
                $relations[$requestedToExpand] = null;
            } elseif (
                (new ClassUsesTrait())($this, HasJsonModelAttributes::class) &&
                $this->isJsonModelAttribute($requestedToExpand)
            ) {
                $jsonModelAttributes[] = $requestedToExpand;
            } else {
                throw new LogicException("Field [{$requestedToExpand}] in EXPANDABLE is not valid.");
            }
        }

        $deep = [];
        foreach ($children as $field => $grandchildren) {
            if (in_array($field, $appends, true)) {
                // The value of a mutator is unknown until it runs, so there is nothing to check its children against.
                // Refuse now, so the answer does not depend on the data and fails before any query runs.
                throw new FieldNotExpandableException(
                    explode('.', $grandchildren[0])[0],
                    [],
                    $field,
                    "[{$field}] is a computed field, so it has nothing to expand.",
                );
            }
            if (in_array($field, $jsonModelAttributes, true)) {
                // Check the children now, so bad input fails before any query runs.
                $type = $this->isJsonModelAttribute($field)[0];
                if (!is_a($type, ExpandsFields::class, true)) {
                    throw new FieldNotExpandableException(
                        explode('.', $grandchildren[0])[0],
                        [],
                        $field,
                        "[{$field}] has nothing to expand.",
                    );
                }
                try {
                    (new $type())->makeExpansionPlan($grandchildren);
                } catch (FieldNotExpandableException $e) {
                    throw $e->underParent($field);
                }
            }
            if (!array_key_exists($field, $relations)) {
                $deep[$field] = $grandchildren;
                continue;
            }
            $relation = $this->{$field}();
            if (!$relation instanceof Relation) {
                throw new LogicException("Field [{$field}] in EXPANDABLE is not valid.");
            }
            $related = $relation->getRelated();
            if (!$related instanceof ExpandsFields) {
                throw new FieldNotExpandableException(
                    explode('.', $grandchildren[0])[0],
                    [],
                    $field,
                    "[{$field}] has nothing to expand.",
                );
            }
            try {
                $relations[$field] = $related->makeExpansionPlan($grandchildren);
            } catch (FieldNotExpandableException $e) {
                throw $e->underParent($field);
            }
        }

        return new ExpansionPlan(static::class, $requested, $relations, $appends, $jsonModelAttributes, $deep);
    }

    /**
     * Static version of makeExpansionPlan, for validating input before there is a model.
     * It creates an empty instance with `new static()` (like Laravel's own `static::query()`),
     * so the model must be constructible without arguments.
     * @param array<string> $with
     */
    public static function expansionPlan(array $with): ExpansionPlan
    {
        return (new static())->makeExpansionPlan($with);
    }

    /**
     * Plan the expansion of the `expand` query param of the request.
     */
    public static function expansionPlanFromRequest(Request $request): ExpansionPlan
    {
        return static::expansionPlan(static::parseExpandQuery($request->query('expand')));
    }

    /**
     * Query scope: expand every model the query returns, in a constant number of queries.
     * Relations are eager loaded with with(), so a page of 500 rows costs one extra query per relation,
     * not one per row.
     *
     *   Owner::query()->expand(['pets', 'shout_name'])->paginate(500);
     *
     * Pass a plan you already made (to inspect it first) to avoid planning twice.
     *
     * @param Builder $query
     * @param array<string>|ExpansionPlan $with  properties (including nested ones with dot-notation), or a plan
     * @throws LogicException if the plan was made for a different model class
     */
    public function scopeExpand(Builder $query, array|ExpansionPlan $with): void
    {
        $plan = $with instanceof ExpansionPlan ? $with : $this->makeExpansionPlan($with);
        if ($plan->modelClass !== static::class) {
            throw new LogicException("This expansion plan is for {$plan->modelClass}, not " . static::class . '.');
        }
        $query->with($plan->relationPaths())->afterQuery(function ($result) use ($plan) {
            if ($result instanceof Collection) {
                $plan->applyLoaded($result);
            }
            return $result;
        });
    }

    /**
     * Query scope: like scopeExpand, using the `expand` query param of the request.
     */
    public function scopeExpandFromRequest(Builder $query, Request $request): void
    {
        $this->scopeExpand($query, static::parseExpandQuery($request->query('expand')));
    }

    /**
     * @return array<string> of permitted expand field names (the EXPANDABLE constant)
     * @throws DomainException if the class implementing this trait does not define EXPANDABLE as an array
     *                         of non-empty strings
     */
    public static function getPermittedExpands(): array
    {
        $problem = null;
        if (!defined(static::class . '::EXPANDABLE')) {
            $problem = 'does not define it';
        } elseif (!is_array(static::EXPANDABLE)) {
            $problem = 'is not an array';
        } elseif (array_filter(static::EXPANDABLE, fn($field) => !is_string($field) || $field === '')) {
            $problem = 'has an entry that is not a non-empty string';
        }
        if ($problem === null) {
            return static::EXPANDABLE;
        }

        throw new DomainException(
            static::class .
                ' must define `public const EXPANDABLE`, an array of non-empty strings, but ' .
                $problem .
                (property_exists(static::class, 'expandable')
                    ? '. The `$expandable` property is no longer supported, rename it to a constant'
                    : ''),
        );
    }

    /**
     * Given a request with a query param 'expand', expand those properties on $this
     */
    public function buildExpandedObjectFromRequest(Request $request): self
    {
        $with = self::parseExpandQuery($request->query('expand'));
        return $this->buildExpandedObject($with);
    }

    /**
     * Expects a query param like
     * ?expand=person,vehicle
     *
     * The array form `?expand[person]=*&expand[vehicle]=*` is also accepted.
     * It is deprecated: we keep it only for historical reasons, because the project this trait came from
     * has callers that still send it. Do not use it in new work. It is not in the README on purpose.
     * It will be removed in a future major version.
     * @param string|array|null $expand
     * @return array<string>  fields to expand (both examples return ['person','vehicle'])
     * @throws InvalidExpandQueryException (HTTP 400) if the value is not one of those forms
     */
    public static function parseExpandQuery(string|array|null $expand): array
    {
        $with = [];

        if (is_array($expand)) {
            foreach ($expand as $field => $columns) {
                if (is_int($field)) {
                    throw new InvalidExpandQueryException('expand[] needs a field name');
                }
                if ($columns !== '*') {
                    throw new InvalidExpandQueryException("expand[{$field}] must be *");
                }
                $with[] = $field;
            }
        } elseif (is_string($expand)) {
            foreach (explode(',', $expand) as $field) {
                $field = trim($field);
                if ($field !== '') {
                    $with[] = $field;
                }
            }
        }

        return $with;
    }
}
