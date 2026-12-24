<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessRuleException;
use App\Models\Setting;
use App\Models\TaskCategory;
use App\Services\AuditService;
use App\Support\SettingsCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AdminCatalogController extends ApiController
{
    public function __construct(private AuditService $audit)
    {
    }

    /** Liste pour les formulaires : accessible à tout utilisateur connecté. */
    public function publicCategories(): JsonResponse
    {
        return response()->json(['data' => TaskCategory::orderBy('name')->get(['id', 'name'])]);
    }

    public function categories(): JsonResponse
    {
        return response()->json(['data' => TaskCategory::withCount('tasks')->orderBy('name')->get()
            ->map(fn (TaskCategory $c) => ['id' => $c->id, 'name' => $c->name, 'tasks_count' => $c->tasks_count])->all()]);
    }

    public function storeCategory(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:100', Rule::unique('task_categories', 'name')]]);

        $category = TaskCategory::create(['name' => trim($data['name'])]);
        $this->audit->log('admin.category_created', $category, ['name' => $category->name]);

        return response()->json(['data' => $category->only(['id', 'name'])], 201);
    }

    public function updateCategory(Request $request, int $id): JsonResponse
    {
        $category = TaskCategory::findOrFail($id);
        $data = $request->validate(['name' => ['required', 'string', 'max:100', Rule::unique('task_categories', 'name')->ignore($category->id)]]);

        $category->update(['name' => trim($data['name'])]);
        $this->audit->log('admin.category_updated', $category, ['name' => $category->name]);

        return response()->json(['data' => $category->only(['id', 'name'])]);
    }

    public function destroyCategory(int $id): JsonResponse
    {
        $category = TaskCategory::withCount('tasks')->findOrFail($id);

        if ($category->tasks_count > 0) {
            throw BusinessRuleException::make('in_use', "Cette catégorie est utilisée par {$category->tasks_count} tâche(s) : renommez-la plutôt que de la supprimer.", [], 409);
        }

        $this->audit->log('admin.category_deleted', $category, ['name' => $category->name]);
        $category->delete();

        return response()->json(['data' => ['ok' => true]]);
    }

    public function settings(): JsonResponse
    {
        return response()->json(['data' => SettingsCatalog::current()]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $values = $request->validate(['values' => ['required', 'array']])['values'];

        $normalized = [];

        foreach ($values as $key => $value) {
            $definition = SettingsCatalog::find((string) $key);

            if ($definition) {
                $normalized[$key] = [$definition, SettingsCatalog::normalize($definition, $value)];
            }
        }

        $changes = [];

        foreach ($normalized as $key => [$definition, $new]) {
            $old = Setting::get($key, $definition['default']);

            if (json_encode($old) !== json_encode($new)) {
                Setting::put($key, $new);
                $changes[$key] = ['old' => $old, 'new' => $new];
            }
        }

        if ($changes) {
            $this->audit->log('admin.settings_updated', null, ['changes' => $changes]);
        }

        return response()->json(['data' => ['changed' => array_keys($changes), 'groups' => SettingsCatalog::current()]]);
    }
}