<?php

namespace Plugin\NoticeCategory\Controllers;

use App\Http\Controllers\PluginController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

class CategoryController extends PluginController
{
    private const TABLE = 'example_notice_categories';

    private function checkAccess(Request $request): ?JsonResponse
    {
        if ($error = $this->beforePluginAction()) {
            return $this->fail($error);
        }

        $user = $request->user('sanctum');
        if (!$user?->is_admin || (!$request->isMethod('GET') && Gate::has('notice-category.write')
            && Gate::forUser($user)->denies('notice-category.write'))) {
            return $this->fail([403, '没有操作权限']);
        }

        return null;
    }

    private function formatRow(object $row): object
    {
        $row->enabled = (bool) $row->enabled;
        return $row;
    }

    public function fetch(Request $request): JsonResponse
    {
        if ($error = $this->checkAccess($request)) {
            return $error;
        }

        $params = $request->validate([
            'current' => 'sometimes|integer|min:1',
            'pageSize' => 'sometimes|integer|min:1|max:200',
            'search' => 'nullable|string|max:255',
            'sort_field' => 'nullable|in:category_id',
            'sort_order' => 'nullable|in:asc,desc',
        ]);
        Log::info('notice_category.fetch', [
            'mark' => $this->getConfig('mark'),
            'rules_type' => get_debug_type($this->getConfig('rules')),
        ]);

        $query = DB::table(self::TABLE);
        if (isset($params['search'])) {
            $query->where('name', 'like', '%' . $params['search'] . '%');
        }
        $total = $query->count();
        $rows = $query->orderBy('category_id', $params['sort_order'] ?? 'asc')
            ->forPage($params['current'] ?? 1, $params['pageSize'] ?? 20)
            ->get()->map(fn ($row) => $this->formatRow($row));
        return response()->json(['data' => $rows, 'total' => $total]);
    }

    public function save(Request $request): JsonResponse
    {
        if ($error = $this->checkAccess($request)) {
            return $error;
        }

        $values = $request->validate([
            'category_id' => 'sometimes|required|integer|min:0',
            'name' => 'required|string|max:255',
            'enabled' => 'required|boolean',
            'ratio' => 'present|nullable|numeric|between:0,100',
            'rules' => 'present|nullable|json',
            'notes' => 'present|nullable|string',
        ]);
        if (!array_key_exists('category_id', $values)) {
            DB::table(self::TABLE)->insert($values + ['created_at' => time()]);
            return response()->json(['data' => true]);
        }

        $query = DB::table(self::TABLE)->where('category_id', $values['category_id']);
        unset($values['category_id']);
        $query->update($values);
        $record = $query->first();
        if (!$record) {
            return $this->fail([422, '分类不存在']);
        }
        return response()->json(['status' => 'success', 'data' => null]);
    }

    public function delete(Request $request): JsonResponse
    {
        if ($error = $this->checkAccess($request)) {
            return $error;
        }

        $params = $request->validate(['category_id' => 'required|integer|min:0']);
        if (!DB::table(self::TABLE)->where('category_id', $params['category_id'])->delete()) {
            return $this->fail([422, '分类不存在']);
        }
        Log::info('notice_category.delete', ['category_id' => $params['category_id']]);
        return response()->json(['status' => 'success', 'data' => null]);
    }
}
