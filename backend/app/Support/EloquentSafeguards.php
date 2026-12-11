<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

/**
 * Eloquent's safety checks, set once at boot by AppServiceProvider.
 *
 * Outside production everything is strict, so tests and local development fail loudly:
 * - lazy loading a relationship on a model that came from a multi-row query (an N+1 query) throws;
 * - reading an attribute the query never selected, or a column that does not exist, throws instead of reading null;
 * - filling an attribute that is not fillable throws instead of silently dropping it.
 *
 * Production keeps serving pages: missing and unfillable attributes behave as Laravel's defaults (null, dropped), and
 * a lazy load still works but is logged with the model and relationship, so N+1 queries show up in the logs.
 */
final class EloquentSafeguards
{
    public static function configure(bool $isProduction): void
    {
        Model::shouldBeStrict(! $isProduction);

        if ($isProduction) {
            Model::preventLazyLoading();
            Model::handleLazyLoadingViolationUsing(static function (Model $model, string $relation): void {
                Log::warning('eloquent.lazy_loading', ['model' => $model::class, 'relation' => $relation]);
            });
        } else {
            Model::handleLazyLoadingViolationUsing(null);
        }
    }
}
