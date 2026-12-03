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
use Carsdotcom\LaravelJsonModel\Helpers\ClassUsesTrait;
use DomainException;
use Illuminate\Http\Request;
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
        $expandable = $this->getPermittedExpands();
        $relations = [];
        $getMutatorAttributes = [];
        $jsonModelAttributes = [];

        $needsDeepExpansion = [];

        foreach ($with as $requestedToExpand) {
            if (preg_match('/^([^.]+)\.(.+)$/', $requestedToExpand, $matches)) {
                $requestedToExpand = $matches[1];
                if (isset($needsDeepExpansion[$requestedToExpand])) {
                    $needsDeepExpansion[$requestedToExpand][] = $matches[2];
                } else {
                    $needsDeepExpansion[$requestedToExpand] = [$matches[2]];
                }
            }

            if (!in_array($requestedToExpand, $expandable, true)) {
                throw new FieldNotExpandableException($requestedToExpand);
            }

            /**
             * We batch up attributes and load them all at once because
             * ->load and ->withJsonModelAttributes can't be called iteratively,
             * they reset every time they're called
             */
            if ($this->hasGetMutator($requestedToExpand) || $this->hasAttributeMutator($requestedToExpand)) {
                $getMutatorAttributes[] = $requestedToExpand;
            } elseif ($this->getRelationValue($requestedToExpand)) {
                $relations[] = $requestedToExpand;
            } elseif (
                (new ClassUsesTrait())($this, HasJsonModelAttributes::class) &&
                $this->isJsonModelAttribute($requestedToExpand)
            ) {
                $jsonModelAttributes[] = $requestedToExpand;
            } else {
                throw new LogicException("Field [{$requestedToExpand}] in expandable config array is not valid.");
            }
        }

        if ($relations) {
            $this->load($relations);
        }

        if ($getMutatorAttributes) {
            $this->append($getMutatorAttributes);
        }

        if ($jsonModelAttributes) {
            $this->withJsonModelAttributes($jsonModelAttributes);
        }

        foreach ($needsDeepExpansion as $child => $grandchildren) {
            $this->{$child}->buildExpandedObject($grandchildren);
        }

        return $this;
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
