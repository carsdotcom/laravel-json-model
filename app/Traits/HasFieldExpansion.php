<?php

/**
 * Adds the ability to expand a model.
 * This trait allows us to specify keys of relations and attributes and have them get loaded onto the model.
 *
 * The model must have an `expandable` property or `EXPANDABLE` constant that lists the properties
 * that are allowed to be expanded.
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

use Carsdotcom\LaravelJsonModel\Exceptions\FieldNotExpandableException;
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
                throw new FieldNotExpandableException($requestedToExpand);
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
                throw new LogicException("Field [{$requestedToExpand}] in expandable config array is not valid.");
            }
        }

        $deep = [];
        foreach ($children as $field => $grandchildren) {
            if (!array_key_exists($field, $relations)) {
                $deep[$field] = $grandchildren;
                continue;
            }
            $relation = $this->{$field}();
            if (!$relation instanceof Relation) {
                throw new LogicException("Field [{$field}] in expandable config array is not valid.");
            }
            $related = $relation->getRelated();
            if (!(new ClassUsesTrait())($related, __TRAIT__)) {
                throw new DomainException(
                    get_class($related) . ' does not use HasFieldExpansion, so ' . $field . ' cannot be expanded deeper.',
                );
            }
            $relations[$field] = $related->makeExpansionPlan($grandchildren);
        }

        return new ExpansionPlan($requested, $relations, $appends, $jsonModelAttributes, $deep);
    }

    /**
     * Static version of makeExpansionPlan, for validating input before there is a model.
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
     * @param Builder $query
     * @param array<string> $with  of properties, including nested properties with dot-notation
     */
    public function scopeExpand(Builder $query, array $with): void
    {
        $plan = $this->makeExpansionPlan($with);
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
     * @return array<string> of permitted expand properties names
     * @throws DomainException if the class implementing this trait does not have a config constant or property
     */
    public function getPermittedExpands(): array
    {
        if (property_exists($this, 'expandable') && is_array($this->expandable)) {
            return $this->expandable;
        }
        if (defined(static::class . '::EXPANDABLE') && is_array($this::EXPANDABLE)) {
            return $this::EXPANDABLE;
        }
        throw new DomainException(
            static::class . ' must define an array for property `expandable` or constant `EXPANDABLE`',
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
     * or like
     * ?expand[person]=*&expand[vehicle]=*
     * @param string|array|null $expand
     * @return array  fields to expand (both examples return ['person','vehicle'])
     * @throws DomainException if an array form has a value other than '*'
     */
    public static function parseExpandQuery(string|array|null $expand): array
    {
        $with = [];

        if (is_array($expand)) {
            foreach ($expand as $field => $columns) {
                if ($columns !== '*') {
                    throw new DomainException("Column type of [{$columns}] is not yet implemented.");
                }
                $with[] = $field;
            }
        } elseif (is_string($expand)) {
            $with = array_filter(explode(',', $expand));
        }

        return $with;
    }
}
