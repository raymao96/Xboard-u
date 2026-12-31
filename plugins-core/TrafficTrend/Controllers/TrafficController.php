<?php

namespace Plugin\TrafficTrend\Controllers;

use App\Http\Controllers\PluginController;
use App\Models\Server;
use App\Models\StatServer;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TrafficController extends PluginController
{
    private function authorizeAdmin(Request $request): ?JsonResponse
    {
        if ($error = $this->beforePluginAction()) {
            return $this->fail($error);
        }
        if (!$request->user('sanctum')?->is_admin) {
            $message = match (app()->getLocale()) {
                'zh-TW' => '權限不足',
                'en-US' => 'Permission denied',
                'ru-RU' => 'Недостаточно прав',
                default => '没有操作权限',
            };
            return $this->fail([403, $message]);
        }
        return null;
    }

    public function daily(Request $request): JsonResponse
    {
        if ($denied = $this->authorizeAdmin($request)) {
            return $denied;
        }

        $params = $request->validate([
            'current' => 'sometimes|integer|min:1',
            'pageSize' => 'sometimes|integer|min:1|max:500',
            'start_date' => 'required_with:end_date|date_format:Y-m-d',
            'end_date' => 'required_with:start_date|date_format:Y-m-d|after_or_equal:start_date',
            'server_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ]);
        $zone = config('app.timezone');
        $today = CarbonImmutable::today($zone);
        $start = isset($params['start_date'])
            ? CarbonImmutable::createFromFormat('!Y-m-d', $params['start_date'], $zone)
            : $today->subDays(29);
        $end = isset($params['end_date'])
            ? CarbonImmutable::createFromFormat('!Y-m-d', $params['end_date'], $zone)
            : $today;

        // reset:log 使用 PHP 的月份进位规则。月初不能重新开放上月末已清理的日期。
        $earliest = max(
            $today->modify('-1 year'),
            $today->startOfMonth()->subDay()->modify('-1 year')
        )->addDay();
        if ($start < $earliest || $end > $today || $end > $start->addDays(365)) {
            $range = match (app()->getLocale()) {
                'zh-TW' => '可查詢日期為 %s 至 %s',
                'en-US' => 'Available dates are %s through %s.',
                'ru-RU' => 'Доступны даты с %s по %s.',
                default => '可查询日期为 %s 至 %s',
            };
            return $this->fail([422, sprintf($range, $earliest->toDateString(), $today->toDateString())]);
        }

        $daysQuery = StatServer::query()
            ->selectRaw('record_at, SUM(u) AS uploaded, SUM(d) AS downloaded')
            ->where('record_type', 'd')
            ->where('record_at', '>=', $start->timestamp)
            ->where('record_at', '<', $end->addDay()->timestamp);
        if (isset($params['server_id'])) {
            $daysQuery->where('server_id', (int) $params['server_id']);
        }
        $days = $daysQuery
            ->groupBy('record_at')
            ->get()->keyBy('record_at');

        $rows = [];
        if ($days->isNotEmpty()) {
            for ($date = $start; $date <= $end; $date = $date->addDay()) {
                $stat = $days->get($date->timestamp);
                $upload = $stat ? (int) $stat->uploaded : null;
                $download = $stat ? (int) $stat->downloaded : null;
                $rows[] = [
                    'date' => $date->toDateString(),
                    'upload' => $upload,
                    'download' => $download,
                    'total' => $stat ? $upload + $download : null,
                ];
            }
        }

        // v2.5.2 以普通表格访问同一接口，先补全自然日，再按旧列表参数分页。
        $size = (int) ($params['pageSize'] ?? 20);
        $page = (int) ($params['current'] ?? 1);
        return response()->json(['data' => array_slice($rows, ($page - 1) * $size, $size), 'total' => count($rows)]);
    }

    public function servers(Request $request): JsonResponse
    {
        if ($denied = $this->authorizeAdmin($request)) {
            return $denied;
        }

        $servers = Server::query()
            ->select(['id', 'name', 'sort'])
            ->orderByRaw('CASE WHEN sort IS NULL THEN 1 ELSE 0 END')
            ->orderBy('sort', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        $nameCounts = $servers
            ->map(fn (Server $server) => trim((string) $server->name))
            ->countBy();

        $options = [];
        $existingIds = [];
        foreach ($servers as $server) {
            $id = (int) $server->id;
            $existingIds[] = $id;
            $name = trim((string) $server->name);
            if ($name === '') {
                $label = "#{$id}";
            } elseif (($nameCounts->get($name) ?? 0) > 1) {
                $label = "{$name} (#{$id})";
            } else {
                $label = $name;
            }
            $options[] = [
                'value' => (string) $id,
                'label' => $label,
            ];
        }

        $deletedIds = StatServer::query()
            ->where('record_type', 'd')
            ->when($existingIds !== [], fn ($query) => $query->whereNotIn('server_id', $existingIds))
            ->distinct()
            ->orderBy('server_id', 'asc')
            ->pluck('server_id');

        $deletedSuffix = match (app()->getLocale()) {
            'zh-TW' => '已刪除',
            'en-US' => 'deleted',
            'ru-RU' => 'удалён',
            default => '已删除',
        };
        foreach ($deletedIds as $serverId) {
            $id = (int) $serverId;
            $options[] = [
                'value' => (string) $id,
                'label' => "#{$id}（{$deletedSuffix}）",
            ];
        }

        return response()->json(['data' => $options]);
    }
}
