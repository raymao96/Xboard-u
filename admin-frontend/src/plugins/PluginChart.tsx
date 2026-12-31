import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useQuery } from '@tanstack/react-query';
import { RefreshCw } from 'lucide-react';
import { Area, Bar, CartesianGrid, ComposedChart, Line, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';
import { fetchPluginFilterOptions, fetchPluginRecords } from '@/api/pluginCrud';
import { DateRangePicker } from '@/components/shared/DateTimePicker';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Skeleton } from '@/components/ui/skeleton';
import { ApiError } from '@/lib/api';
import { formatBytes, formatCurrency } from '@/lib/format';
import { getPanelSettings, useCurrencySymbol } from '@/lib/settings';
import {
  chartData, chartFormatter, chartKey, chartRange, chartRequest, type ChartPoint, type PluginChartSpec,
} from './chart';

const palette = ['#3b82f6', '#0d9488', '#e58b25', '#a855f7', '#f43f5e', '#06b6d4'];
const allFilterValue = '__all__';

function KeyDot({ index }: { index: number }) {
  return <span className="size-2.5 shrink-0 rounded-full" style={{ background: palette[index % palette.length] }} />;
}

function Plot({ spec, points }: { spec: PluginChartSpec; points: ChartPoint[] }) {
  const { t, i18n } = useTranslation();
  const symbol = useCurrencySymbol();
  const [trigger, setTrigger] = useState<'hover' | 'click'>('hover');
  const format = chartFormatter(spec.unit, i18n.language, formatBytes, (n) => formatCurrency(n, symbol));
  const tick = { fill: 'var(--muted-foreground)', fontSize: 11 };
  const dot = { r: points.length <= 31 ? 3 : 2, strokeWidth: 1, stroke: 'var(--card)' };

  function detail(point: ChartPoint) {
    return (
      <div className="max-w-[min(18rem,64vw)] space-y-2 rounded-lg border bg-popover p-3 text-xs text-popover-foreground shadow-md">
        <p className="break-words font-medium">{point.label}</p>
        {point.values[0] === null ? <span>{t('plugin.emptyList')}</span> : spec.series.map(({ key, title }, i) => (
          <div key={key} className="flex items-center gap-2">
            <KeyDot index={i} />
            <span className="min-w-0 flex-1 break-words">{title}</span>
            <span className="font-medium tabular-nums">{format(point.values[i]!)}</span>
          </div>
        ))}
      </div>
    );
  }

  return (
    <div className="space-y-5">
      <ul className="flex flex-wrap gap-x-5 gap-y-2 text-sm">
        {spec.series.map(({ key, title }, i) => (
          <li key={key} className="flex min-w-0 items-center gap-2"><KeyDot index={i} /><span className="break-words">{title}</span></li>
        ))}
      </ul>
      <div
        className="h-72 min-w-0 sm:h-96"
        onPointerDownCapture={(event) => setTrigger(event.pointerType === 'touch' ? 'click' : 'hover')}
        onBlur={() => setTrigger('hover')}
      >
        <ResponsiveContainer width="100%" height="100%">
          <ComposedChart data={points} margin={{ left: 0, right: 14, top: 10, bottom: 4 }}>
            <CartesianGrid stroke="var(--border)" vertical={false} strokeDasharray="4 4" />
            <XAxis dataKey="label" tick={tick} tickLine={false} axisLine={{ stroke: 'var(--border)' }}
              minTickGap={20} tickMargin={10} interval="preserveStartEnd"
              tickFormatter={(value: string) => spec.dateRange ? value.slice(5) : value.length > 12 ? value.slice(0, 11) + '…' : value} />
            <YAxis width="auto" tick={tick} tickLine={false} axisLine={false} tickMargin={8}
              allowDecimals={spec.unit !== 'bytes' && spec.unit !== 'currency'} tickFormatter={format} />
            <Tooltip trigger={trigger} filterNull={false} isAnimationActive={false} cursor={{ stroke: 'var(--ring)', fill: 'var(--muted)' }}
              content={({ active, activeIndex }) => {
                const index = activeIndex === null || activeIndex === undefined || activeIndex === ''
                  ? Number.NaN
                  : Number(activeIndex);
                const point = Number.isInteger(index) ? points[index] : undefined;
                return active && point ? detail(point) : null;
              }} />
            {spec.series.map(({ key, title }, i) => {
              const color = palette[i % palette.length];
              const common = { dataKey: 'values[' + i + ']', name: title, fill: color, isAnimationActive: false };
              if (spec.type === 'bar') return <Bar key={key} {...common} maxBarSize={56} radius={[3, 3, 0, 0]} />;
              const curve = { ...common, stroke: color, strokeWidth: 2, dot, connectNulls: false };
              return spec.type === 'area'
                ? <Area key={key} {...curve} fillOpacity={0.13} />
                : <Line key={key} {...curve} />;
            })}
          </ComposedChart>
        </ResponsiveContainer>
      </div>
    </div>
  );
}

interface Props {
  code: string;
  path: string;
  url: string;
  spec: PluginChartSpec;
}

export default function PluginChart({ code, path, url, spec }: Props) {
  const { t } = useTranslation();
  const { timezone } = getPanelSettings();
  const preset = (kind: 7 | 30 | 90 | 'month') => chartRange(timezone, kind);
  const [range, setRange] = useState(() => spec.dateRange ? preset(30) : undefined);
  const [filterValue, setFilterValue] = useState(allFilterValue);
  const filter = spec.filter;
  const allLabel = filter?.allLabel ?? t('plugin.chart.filterAll');
  const filterQuery = useQuery({
    queryKey: ['plugin-crud', code, filter?.optionsApi ?? null, 'filter-options'] as const,
    enabled: !!filter,
    retry: false,
    queryFn: ({ signal }) => fetchPluginFilterOptions(filter!.optionsApi, signal),
  });
  const selectedOption = filterValue === allFilterValue
    ? undefined
    : filterQuery.data?.find((option) => option.value === filterValue);
  const selectedLabel = filterValue === allFilterValue
    ? allLabel
    : (selectedOption?.label ?? filterValue);
  const activeFilter = filter && filterValue !== allFilterValue
    ? { param: filter.param, value: filterValue }
    : undefined;
  const request = chartRequest(range, activeFilter);
  const query = useQuery({
    queryKey: chartKey(code, url, path, request?.params, filter?.param),
    enabled: !!request,
    retry: false,
    queryFn: ({ signal }) => fetchPluginRecords(url, request!.params, signal),
  });

  function body() {
    if (!request) return <p role="alert">{t('plugin.chart.tooManyDates')}</p>;
    if (query.isPaused) return <p role="alert">{t('plugin.chart.offline')}</p>;
    if (query.isFetching || query.isPending) return <Skeleton className="h-72 w-full" />;
    if (query.isError) {
      return <p role="alert">{query.error instanceof ApiError ? query.error.message : t('plugin.chart.failed')}</p>;
    }
    const data = chartData(spec, request, query.data);
    if ('error' in data) return <p role="alert">{t('plugin.chart.' + data.error)}</p>;
    if (!data.points.length) return <p className="py-16 text-center text-muted-foreground">{t('plugin.emptyList')}</p>;
    return (
      <>
        <Plot points={data.points} spec={spec} />
        {data.gaps > 0 && <p className="text-xs text-muted-foreground">{t('plugin.chart.gaps', { days: data.gaps })}</p>}
      </>
    );
  }

  return (
    <Card>
      <CardContent className="space-y-5 p-4 text-sm sm:p-6 [&_[role=alert]]:text-destructive">
        <div className="flex flex-wrap items-center justify-between gap-3">
          <div className="flex min-w-0 flex-wrap items-center gap-2">
            {range && <DateRangePicker value={range} onChange={setRange} quickRange={preset} showLast90d className="max-w-full" />}
            {filter && (
              <Select value={filterValue} onValueChange={setFilterValue}>
                <SelectTrigger
                  className="w-full min-w-[220px] max-w-full sm:w-auto sm:min-w-[260px] sm:max-w-[400px]"
                  aria-label={allLabel}
                  title={selectedLabel}
                >
                  <SelectValue />
                </SelectTrigger>
                <SelectContent className="max-w-[calc(100vw-2rem)]">
                  <SelectItem value={allFilterValue}>{allLabel}</SelectItem>
                  {(filterQuery.data ?? []).map((option) => (
                    <SelectItem key={option.value} value={option.value}>{option.label}</SelectItem>
                  ))}
                </SelectContent>
              </Select>
            )}
          </div>
          <Button size="sm" variant="outline" className="ml-auto" onClick={() => void query.refetch()}
            disabled={!request || query.isFetching}>
            <RefreshCw className={query.isFetching ? 'animate-spin' : undefined} />
            {t('common.refresh')}
          </Button>
        </div>
        {filter && filterQuery.isError && (
          <div role="alert" className="flex flex-wrap items-center gap-2 text-xs">
            <span>
              {filterQuery.error instanceof ApiError
                ? filterQuery.error.message
                : t('plugin.chart.filterFailed')}
            </span>
            <Button size="sm" variant="ghost" className="h-7 px-2 text-xs"
              onClick={() => void filterQuery.refetch()} disabled={filterQuery.isFetching}>
              {t('common.retry')}
            </Button>
          </div>
        )}
        {body()}
      </CardContent>
    </Card>
  );
}
