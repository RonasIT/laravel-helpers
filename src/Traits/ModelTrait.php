<?php

namespace RonasIT\Support\Traits;

use BadMethodCallException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

trait ModelTrait
{
    protected bool $disableLazyLoading = true;

    protected bool $isPreviousValueSnapshot = false;

    public static function getFields(): array
    {
        $model = (new static());

        $keyName = $model->getKeyName();
        $guarded = $model->getGuarded();
        $fillable = $model->getFillable();
        $timeStamps = ($model->timestamps) ? ['created_at', 'updated_at'] : [];

        array_unshift($fillable, $keyName);

        return array_merge($fillable, $guarded, $timeStamps);
    }

    public function getAllFieldsWithTable(): array
    {
        $tableName = $this->getTable();
        $fields = Schema::getColumnListing($tableName);

        return array_map(fn ($field) => "{$tableName}.{$field}", $fields);
    }

    /**
     * This method was added, because native Laravel's method addSelect
     * overwrites existed select clause
     */
    public function scopeAddFieldsToSelect(Builder $query, array $fields = []): Builder
    {
        if (is_null($query->getQuery()->columns)) {
            $query->addSelect("{$this->getTable()}.*");
        }

        if (empty($fields)) {
            return $query;
        }

        return $query->addSelect($fields);
    }

    /**
     * Add orderBy By related field,
     * $manyToManyStrategy is affect oneToMany and ManyToMany Relations make orderBy('id', ASC/DESC)
     */
    public function scopeOrderByRelated(
        Builder $query,
        string $relations,
        string $desc = 'DESC',
        ?string $asField = null,
        string $manyToManyStrategy = 'max',
    ): Builder {
        if (empty($asField)) {
            $asField = str_replace('.', '_', $relations);
        }

        $relations = $this->prepareRelations($relations);
        $orderField = $this->getOrderedField($relations);

        if (!empty($relations)) {
            $queries = $this->getQueriesList($query, $relations);
            $prevQuery = array_shift($queries);
            array_pop($queries);

            $this
                ->applyManyToManyStrategy($prevQuery, $manyToManyStrategy)
                ->select($orderField);

            foreach ($queries as $queryInCollection) {
                $prevQuery = $this
                    ->applyManyToManyStrategy($queryInCollection, $manyToManyStrategy)
                    ->selectSub($prevQuery, $asField);
            }

            $query->addFieldsToSelect();
            $query->selectSub($prevQuery, $asField);
        }

        return $query->orderBy($asField ?? $orderField, $desc);
    }

    /**
     * Determine if the field was changed from one non-empty value to another
     * during the last save.
     */
    public function wasExchanged(string $fieldName): bool
    {
        return $this->wasChanged($fieldName)
            && !is_null($this->getRawPreviousValue($fieldName))
            && !is_null($this->getRawSavedValue($fieldName));
    }

    /**
     * Determine if the field was filled during the last save,
     * i.e. its previous value was empty and the new one is not.
     */
    public function wasFilled(string $fieldName): bool
    {
        return $this->wasChanged($fieldName)
            && is_null($this->getRawPreviousValue($fieldName))
            && !is_null($this->getRawSavedValue($fieldName));
    }

    /**
     * Determine if the field was cleared during the last save,
     * i.e. its previous value was not empty and the new one is.
     */
    public function wasCleared(string $fieldName): bool
    {
        return $this->wasChanged($fieldName)
            && !is_null($this->getRawPreviousValue($fieldName))
            && is_null($this->getRawSavedValue($fieldName));
    }

    /**
     * Get the value the field had before the last save.
     *
     * Casts and accessors are applied the same way as when reading the attribute.
     * Available inside the `created`, `updated` and `saved` events and after the save.
     * When the field was not changed during the last save and the model exists in the database,
     * its saved value is returned; unsaved in-memory changes of the model are not taken into account.
     * On creation, inside its events and after it, fields are considered not changed, the same as
     * for `wasChanged()`, so their saved values are returned; use `wasRecentlyCreated` to detect the creation.
     * Inside the `created` / `saved` events of the creation, attributes changed by a listener before the call
     * are returned as saved.
     *
     * `null` is returned when:
     * - the field was not changed during the last save and the model does not exist
     *   in the database (new, replicated or deleted);
     * - the field was not loaded or its previous value is unknown;
     * - the field is not an attribute (unknown name, relation or virtual accessor).
     *
     * Use `wasChanged()` to check whether the field was changed. Values of object casts
     * (dates, collections, custom casts) are new instances on every call,
     * so compare them with `!=` instead of `!==`.
     */
    public function getPreviousValue(string $fieldName): mixed
    {
        $previous = $this->getPrevious();

        if (!array_key_exists($fieldName, $previous) && !$this->hasUnchangedSavedValue($fieldName)) {
            return null;
        }

        $snapshot = clone $this;
        $snapshot->isPreviousValueSnapshot = true;

        return $snapshot
            ->setRawAttributes(array_replace($this->getSavedRawAttributes(), $this->getChanges(), $previous))
            ->syncOriginal()
            ->syncChanges()
            ->getAttribute($fieldName);
    }

    protected function hasUnchangedSavedValue(string $fieldName): bool
    {
        return !$this->isPreviousValueSnapshot
            && $this->exists
            && !array_key_exists($fieldName, $this->getChanges())
            && array_key_exists($fieldName, $this->getSavedRawAttributes());
    }

    protected function getSavedRawAttributes(): array
    {
        return $this->isCreationInProgress() ? $this->getAttributes() : $this->getRawOriginal();
    }

    protected function isCreationInProgress(): bool
    {
        return $this->wasRecentlyCreated && empty($this->getRawOriginal());
    }

    protected function getRawPreviousValue(string $fieldName): mixed
    {
        return Arr::get($this->getPrevious(), $fieldName);
    }

    protected function getRawSavedValue(string $fieldName): mixed
    {
        return Arr::get($this->getChanges(), $fieldName);
    }

    protected function getRelationshipFromMethod($method)
    {
        if ($this->disableLazyLoading) {
            $modelName = static::class;

            throw new BadMethodCallException(
                message: "Attempting to lazy-load relation '{$method}' on model '{$modelName}'. "
                . 'See property $disableLazyLoading.',
            );
        }

        return parent::getRelationshipFromMethod($method);
    }

    protected function getRelationWithoutConstraints(Builder $query, string $relation): Relation
    {
        return Relation::noConstraints(fn () => call_user_func([$query->getModel(), $relation]));
    }

    protected function prepareRelations(string $relations): array
    {
        if (Str::contains($relations, '.')) {
            return explode('.', $relations);
        } else {
            return [
                $relations,
            ];
        }
    }

    protected function getOrderedField(&$relations): string
    {
        if (is_array($relations)) {
            return array_pop($relations);
        }

        return $relations;
    }

    protected function getQueriesList(Builder $query, array $relations): array
    {
        $requiredColumns = [];
        $queryCollection = [$query];

        foreach ($relations as $relationString) {
            $query = Arr::last($queryCollection);

            $relation = $this->getRelationWithoutConstraints($query, $relationString);
            $subQuery = $relation->getRelationExistenceQuery(
                $relation->getQuery(),
                $query,
                $requiredColumns,
            );

            $queryCollection[] = $subQuery;
        }

        return array_reverse($queryCollection);
    }

    protected function applyManyToManyStrategy(Builder $query, string $strategy): Builder
    {
        if ($strategy === 'max') {
            $query->orderBy('id', 'ASC')->limit(1);
        } else {
            $query->orderBy('id', 'DESC')->limit(1);
        }

        return $query;
    }
}
