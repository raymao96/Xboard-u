import { isObject, type Values } from './fields.ts';
import type { ListParams } from './records.ts';
import type { PluginColumn } from './registry.ts';

const limit = 90;

export interface PluginChartSpec {
  type: 'line' | 'bar' | 'area';
  xAxis: string;
  series: { key: string; title: string }[];
  unit: 'number' | 'bytes' | 'currency' | 'percent';
  dateRange: boolean;
}

export function readChart(raw: unknown, columns: PluginColumn[]): PluginChartSpec | undefined {
  if (!isObject(raw)) return;
  const { type, x_axis: xAxis, series, unit = 'number', date_range: dateRange = false } = raw;
  if (type !== 'line' && type !== 'bar' && type !== 'area') return;
  if (unit !== 'number' && unit !== 'bytes' && unit !== 'currency' && unit !== 'percent') return;
  const axis = columns.find((col) => col.key === xAxis);
  if (typeof dateRange !== 'boolean' || !axis || (dateRange && axis.type !== 'string')) return;
  if (!Array.isArray(series) || !series.length || new Set(series).size !== series.length) return;
  const lines: PluginChartSpec['series'] = [];
  for (const key of series) {
    const column = columns.find((col) => col.key === key);
    if (!column || column.type !== 'number' || key === xAxis) return;
    lines.push({ key: column.key, title: column.title });
  }
  return { type, xAxis: axis.key, series: lines, unit, dateRange };
}

export type ChartParams = ListParams & { start_date?: string; end_date?: string };
type Range = { from: Date; to: Date };
interface ChartRequest { params: ChartParams; dates?: string[] }

// The picker compares local calendar fields. Carry the panel's date, not its UTC instant.
export function chartRange(timeZone: string, preset: 7 | 30 | 'month', now = new Date()): Range {
  const parts = new Intl.DateTimeFormat('en-US', {
    timeZone, year: 'numeric', month: 'numeric', day: 'numeric',
  }).formatToParts(now);
  const field = (type: string) => Number(parts.find((part) => part.type === type)?.value);
  const year = field('year');
  const month = field('month') - 1;
  const day = field('day');
  return {
    from: new Date(year, month, preset === 'month' ? 1 : day - preset + 1, 12),
    to: new Date(year, month, day, 12),
  };
}

function dateKey(d: Date) {
  return [d.getFullYear(), d.getMonth() + 1, d.getDate()].map((n) => String(n).padStart(2, '0')).join('-');
}

export function chartRequest(range?: Range): ChartRequest | undefined {
  if (!range) return { params: { current: 1, pageSize: limit } };
  const { from, to } = range;
  if (!Number.isFinite(from.getTime()) || !Number.isFinite(to.getTime())) return;
  const dates: string[] = [];
  const cursor = new Date(from.getFullYear(), from.getMonth(), from.getDate(), 12);
  const end = dateKey(to);
  while (dateKey(cursor) <= end) {
    if (dates.length === limit) return;
    dates.push(dateKey(cursor));
    cursor.setDate(cursor.getDate() + 1);
  }
  if (!dates.length) return;
  return { params: { current: 1, pageSize: dates.length, start_date: dates[0], end_date: end }, dates };
}

export function chartKey(code: string, url: string, path: string, params?: ChartParams) {
  return ['plugin-crud', code, url, 'chart', path, params?.start_date ?? null, params?.end_date ?? null] as const;
}

export interface ChartPoint {
  label: string;
  values: (number | null)[];
}

type ChartResult = { points: ChartPoint[]; gaps: number } | { error: 'tooManyDates' | 'tooManyGroups' | 'incomplete' | 'invalid' };

function validNumber(value: unknown, unit: PluginChartSpec['unit']): value is number {
  if (typeof value !== 'number' || !Number.isFinite(value)) return false;
  if (unit === 'bytes') return Number.isInteger(value) && value >= 0;
  return unit !== 'currency' || Number.isInteger(value);
}

// Validate the response before passing it to Recharts. Use positional series so duplicate
// categories and literal column keys (including dots) don't change the mapping.
export function chartData(
  spec: PluginChartSpec, request: ChartRequest, { rows, total }: { rows: Values[]; total: number },
): ChartResult {
  if (total > limit || rows.length > limit) return { error: spec.dateRange ? 'tooManyDates' : 'tooManyGroups' };
  if (total !== rows.length) return { error: 'incomplete' };
  if (!total) return { points: [], gaps: 0 };
  if (spec.dateRange && total !== request.dates?.length) return { error: 'incomplete' };

  const points: ChartPoint[] = [];
  let gaps = 0;
  for (const row of rows) {
    const label = row[spec.xAxis];
    if (!Object.hasOwn(row, spec.xAxis)) return { error: 'invalid' };
    if (spec.dateRange) {
      if (label !== request.dates?.[points.length]) return { error: 'incomplete' };
    } else if (!(typeof label === 'string' && label.trim()) && !Number.isFinite(label)) {
      return { error: 'invalid' };
    }
    const values: ChartPoint['values'] = [];
    for (const { key } of spec.series) {
      const value = row[key];
      if (!Object.hasOwn(row, key)) return { error: 'invalid' };
      if (spec.dateRange && value === null) values.push(null);
      else if (validNumber(value, spec.unit)) values.push(value);
      else return { error: 'invalid' };
    }
    if (values.includes(null)) {
      if (values.some((v) => v !== null)) return { error: 'invalid' };
      gaps++;
    }
    points.push({ label: String(label), values });
  }
  return gaps === total ? { error: 'invalid' } : { points, gaps };
}

export function chartFormatter(
  unit: PluginChartSpec['unit'], locale: string, bytes: (n: number) => string, currency: (n: number) => string,
) {
  if (unit === 'bytes') return bytes;
  if (unit === 'currency') return currency;
  const numbers = new Intl.NumberFormat(locale, { maximumSignificantDigits: 15 });
  return (value: number) => numbers.format(value) + (unit === 'percent' ? '%' : '');
}
