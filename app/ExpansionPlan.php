<?php

/**
 * What a model needs in order to expand some requested fields.
 *
 * Planning checks the permit list and sorts each field by how it is expanded. It reads no data and runs no queries.
 * Applying a plan then expands any number of models at once: relations are eager loaded in one query each,
 * so a list of models costs a constant number of queries. See HasFieldExpansion.
 */

declare(strict_types=1);

namespace Carsdotcom\LaravelJsonModel;

use Carsdotcom\LaravelJsonModel\Contracts\ExpandsFields;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use LogicException;

final class ExpansionPlan
{
    /**
     * @param class-string $modelClass  the model this plan was made for
     * @param array<string> $requested  every top-level field the caller asked for, once each
     * @param array<string, ExpansionPlan|null> $relations  relation => plan for the related class (null if no children)
     * @param array<string> $appends  mutators to append
     * @param array<string> $jsonModelAttributes  JsonModel attributes to hydrate
     * @param array<string, array<string>> $deep  mutator or JsonModel field => children to expand on the value
     */
    public function __construct(
        public readonly string $modelClass,
        public readonly array $requested,
        public readonly array $relations,
        public readonly array $appends,
        public readonly array $jsonModelAttributes,
        public readonly array $deep,
    ) {
    }

    /**
     * Was this top-level field requested?
     */
    public function has(string $field): bool
    {
        return in_array($field, $this->requested, true);
    }

    /**
     * Paths to give to with() or load(), including nested paths like `pets.owner`.
     * @return array<string>
     */
    public function relationPaths(): array
    {
        $paths = [];
        foreach ($this->relations as $relation => $child) {
            $childPaths = $child?->relationPaths() ?? [];
            if (!$childPaths) {
                $paths[] = $relation;
                continue;
            }
            foreach ($childPaths as $childPath) {
                $paths[] = $relation . '.' . $childPath;
            }
        }
        return $paths;
    }

    /**
     * Eager load every relation for all the models in one query each, then expand everything else.
     * Relations are always reloaded (load, not loadMissing), so expanding the same model twice
     * returns fresh data even if it changed in between.
     * @param iterable<Model> $models
     */
    public function apply(iterable $models): void
    {
        $models = $models instanceof EloquentCollection ? $models : new EloquentCollection($models);
        $paths = $this->relationPaths();
        if ($paths) {
            $models->load($paths);
        }
        $this->applyLoaded($models);
    }

    /**
     * Expand everything that needs no query: mutators and JsonModel attributes, recursing into loaded relations.
     * Use this after the relations were loaded by the query (see HasFieldExpansion::scopeExpand).
     * @param iterable<Model> $models
     */
    public function applyLoaded(iterable $models): void
    {
        foreach ($models as $model) {
            if ($this->appends) {
                $model->append($this->appends);
            }
            if ($this->jsonModelAttributes) {
                // Only planned for models that use HasJsonModelAttributes (see HasFieldExpansion::makeExpansionPlan).
                // @phpstan-ignore method.notFound
                $model->withJsonModelAttributes($this->jsonModelAttributes);
            }
            foreach ($this->deep as $field => $children) {
                $value = $model->{$field};
                if ($value === null) {
                    continue;
                }
                if (!$value instanceof ExpandsFields) {
                    throw new LogicException(
                        "Field [{$field}] in EXPANDABLE cannot be expanded deeper, " .
                            'its value does not implement ExpandsFields.',
                    );
                }
                $value->expandObject($children);
            }
        }

        foreach ($this->relations as $relation => $child) {
            if ($child === null) {
                continue;
            }
            $related = [];
            foreach ($models as $model) {
                $value = $model->getRelation($relation);
                foreach ($value instanceof Collection ? $value : [$value] as $item) {
                    if ($item !== null) {
                        $related[] = $item;
                    }
                }
            }
            $child->applyLoaded($related);
        }
    }
}
