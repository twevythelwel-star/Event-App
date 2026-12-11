<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\CulturalCatalogRecordRequest;
use App\Models\Country;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class CulturalCatalogController extends Controller
{
    public function store(CulturalCatalogRecordRequest $request, string $type): JsonResponse
    {
        $model = $request->modelClass();
        $data = $request->validated();
        if ($type === 'categories') {
            $data['id'] ??= Str::slug($data['name']);
        } elseif ($type === 'regions') {
            $data['id'] ??= Str::slug($data['cultural_category_id'].'-'.$data['name']);
        } elseif ($type === 'cuisines') {
            $data['id'] ??= Str::slug($data['country_id'].'-'.$data['name']);
        }
        $regionIds = null;
        if ($type === 'countries') {
            $regionIds = $data['region_ids'];
            unset($data['region_ids']);
        }
        $record = $model::create($data);
        if ($regionIds !== null) {
            $this->syncCountryRegions($record, $regionIds);
        }

        return response()->json(['data' => $record->fresh()], 201);
    }

    public function update(CulturalCatalogRecordRequest $request, string $type): JsonResponse
    {
        $record = $request->record();
        $data = $request->validated();
        if ($type === 'countries' && array_key_exists('region_ids', $data)) {
            $regionIds = $data['region_ids'];
            unset($data['region_ids']);
            $this->syncCountryRegions($record, $regionIds);
        }
        $record->fill($data)->save();

        return response()->json(['data' => $record->fresh()]);
    }

    public function deactivate(Request $request, string $type, string $id): JsonResponse
    {
        $model = $this->model($request, $type);
        $record = $model::query()->findOrFail($id);
        $record->forceFill(['is_active' => false])->save();

        return response()->json(['data' => $record->fresh()]);
    }

    /** @param  list<string>  $regionIds */
    private function syncCountryRegions(Model $record, array $regionIds): void
    {
        if ($record instanceof Country) {
            $record->regions()->sync($regionIds);
        }
    }

    /** @return class-string<Model> */
    private function model(Request $request, string $type): string
    {
        return CulturalCatalogRecordRequest::modelFor($request->user(), $type);
    }
}
