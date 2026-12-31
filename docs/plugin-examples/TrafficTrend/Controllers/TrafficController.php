<?php

namespace Plugin\TrafficTrend\Controllers;

use App\Http\Controllers\PluginController;
use App\Models\StatServer;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TrafficController extends PluginController
{
    public function daily(Request $request): JsonResponse
    {
        if ($error = $this->beforePluginAction()) {
            return $this->fail($error);
        }
        if (!$request->user('sanctum')?->is_admin) {
            return $this->fail([403, '没有操作权限']);
        }

        $params = $request->validate([
            'current' => 'sometimes|integer|min:1',
            'pageSize' => 'sometimes|integer|min:1|max:500',
            'start_date' => 'required_with:end_date|date_format:Y-m-d',
            'end_date' => 'required_with:start_date|date_format:Y-m-d|after_or_equal:start_date',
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
            $today->modify('-2 month'),
            $today->startOfMonth()->subDay()->modify('-2 month')
        )->addDay();
        if ($start < $earliest || $end > $today || $end > $start->addDays(89)) {
            $range = match (app()->getLocale()) {
                'en-US' => 'Available dates are %s through %s.',
                'ru-RU' => 'Доступны даты с %s по %s.',
                default => '可查询日期为 %s 至 %s',
            };
            return $this->fail([422, sprintf($range, $earliest->toDateString(), $today->toDateString())]);
        }

        $days = StatServer::query()
            ->selectRaw('record_at, SUM(u) AS uploaded, SUM(d) AS downloaded')
            ->where('record_type', 'd')
            ->where('record_at', '>=', $start->timestamp)
            ->where('record_at', '<', $end->addDay()->timestamp)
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
}
