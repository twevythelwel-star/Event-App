<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOneOrMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use Tests\TestCase;

/**
 * Every relationship every model declares, checked against the migrated schema: the related table exists and the
 * keys the relationship joins on are real columns. A renamed column, a typo in a foreign key or a relationship to a
 * table no migration creates fails here instead of in the first request that loads it.
 */
class EloquentRelationshipIntegrityTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_relationship_joins_on_columns_that_exist(): void
    {
        $problems = [];
        $checked = 0;

        foreach ($this->relationships() as [$model, $method, $relation]) {
            $checked++;
            $where = class_basename($model)."::{$method}()";
            $related = $relation->getRelated();

            if (! Schema::hasTable($related->getTable())) {
                $problems[] = "{$where}: table [{$related->getTable()}] does not exist";

                continue;
            }

            foreach ($this->joinedColumns($model, $relation) as [$table, $column]) {
                if (! Schema::hasColumn($table, $column)) {
                    $problems[] = "{$where}: column [{$table}.{$column}] does not exist";
                }
            }
        }

        $this->assertGreaterThan(250, $checked, 'Expected to find the application\'s relationships.');
        $this->assertSame([], $problems);
    }

    /**
     * @return list<array{0: Model, 1: string, 2: Relation<Model, Model, mixed>}>
     */
    private function relationships(): array
    {
        $found = [];
        foreach (glob(app_path('Models/*.php')) ?: [] as $file) {
            $class = 'App\\Models\\'.basename($file, '.php');
            if (! class_exists($class) || ! is_subclass_of($class, Model::class) || (new ReflectionClass($class))->isAbstract()) {
                continue;
            }
            $model = new $class;
            foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                $type = $method->getReturnType();
                if ($method->class !== $class || $method->getNumberOfRequiredParameters() > 0 || ! $type instanceof ReflectionNamedType
                    || $type->isBuiltin() || ! is_subclass_of($type->getName(), Relation::class)) {
                    continue;
                }
                $found[] = [$model, $method->getName(), $model->{$method->getName()}()];
            }
        }

        return $found;
    }

    /**
     * The table and column pairs a relationship's join depends on.
     *
     * @param  Relation<Model, Model, mixed>  $relation
     * @return list<array{0: string, 1: string}>
     */
    private function joinedColumns(Model $model, Relation $relation): array
    {
        $related = $relation->getRelated();

        return match (true) {
            $relation instanceof BelongsTo => [
                [$model->getTable(), $relation->getForeignKeyName()],
                [$related->getTable(), $relation->getOwnerKeyName()],
            ],
            $relation instanceof BelongsToMany => [
                [$relation->getTable(), $relation->getForeignPivotKeyName()],
                [$relation->getTable(), $relation->getRelatedPivotKeyName()],
                [$model->getTable(), $relation->getParentKeyName()],
                [$related->getTable(), $relation->getRelatedKeyName()],
            ],
            $relation instanceof HasManyThrough => [
                [$relation->getParent()->getTable(), $relation->getFirstKeyName()],
                [$related->getTable(), $relation->getForeignKeyName()],
                [$model->getTable(), $relation->getLocalKeyName()],
            ],
            $relation instanceof HasOneOrMany => [
                [$related->getTable(), $relation->getForeignKeyName()],
                [$model->getTable(), $relation->getLocalKeyName()],
            ],
            default => [],
        };
    }
}
