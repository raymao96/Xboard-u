import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { crudPage } from '../src/plugins/registry.ts';
import {
  chartData, chartFormatter, chartKey, chartRange, chartRequest, readChart,
} from '../src/plugins/chart.ts';

const manifest = JSON.parse(readFileSync(new URL(
  '../../docs/plugin-examples/TrafficTrend/config.json', import.meta.url,
)));
const traffic = manifest.admin_crud.traffic;
const available = { list: true, save: true, delete: true };
const spec = crudPage(traffic, available).chart;
const category = { ...spec, dateRange: false };
const request = chartRequest({
  from: new Date(2026, 11, 26), to: new Date(2026, 11, 28),
});

test('the official traffic page and all three chart types share the read-only list contract', () => {
  assert.equal(spec.unit, 'bytes');
  assert.equal(spec.dateRange, true);
  assert.deepEqual(spec.series.map((s) => s.key), ['upload', 'download', 'total']);
  for (const type of ['line', 'bar', 'area']) {
    const page = crudPage({ ...traffic, chart: { ...traffic.chart, type } }, available);
    assert.equal(page.chart.type, type);
    assert.equal(page.list, traffic.api.list);
    assert.deepEqual([page.create, page.edit, page.save, page.remove], [false, false, undefined, undefined]);
  }
  for (const action of ['create', 'edit', 'delete']) {
    assert.equal(crudPage({ ...traffic, actions: { [action]: true } }, available), undefined);
  }
  assert.equal(crudPage(traffic, {}).list, undefined);
  const { chart, ...legacy } = traffic;
  assert.equal(crudPage(legacy, available).chart, undefined);
});

test('invalid chart declarations do not silently fall back to a table', () => {
  for (const patch of [
    { type: 'pie' }, { x_axis: 'unknown' }, { x_axis: 'upload' }, { series: [] },
    { series: ['upload', 'upload'] }, { series: ['date'] }, { series: ['missing'] },
    { date_range: 'true' }, { unit: 'unknown' },
  ]) {
    assert.equal(crudPage({ ...traffic, chart: { ...traffic.chart, ...patch } }, available), undefined);
  }
  const basic = readChart({ type: 'bar', x_axis: 'date', series: ['total'] }, traffic.columns);
  assert.equal(basic.unit, 'number');
  assert.equal(basic.dateRange, false);
});

test('presets use the panel calendar day across time zones and month boundaries', () => {
  const now = new Date('2026-03-31T16:30:00Z');
  const range = (zone, preset) => chartRequest(chartRange(zone, preset, now)).params;
  assert.deepEqual(range('Asia/Shanghai', 7), {
    current: 1, pageSize: 7, start_date: '2026-03-26', end_date: '2026-04-01',
  });
  assert.equal(range('Asia/Shanghai', 'month').pageSize, 1);
  assert.equal(range('America/Los_Angeles', 'month').pageSize, 31);
  assert.equal(range('America/Los_Angeles', 30).start_date, '2026-03-02');
  assert.deepEqual(range('Asia/Shanghai', 90), {
    current: 1, pageSize: 90, start_date: '2026-01-02', end_date: '2026-04-01',
  });
  assert.deepEqual(range('America/Los_Angeles', 90), {
    current: 1, pageSize: 90, start_date: '2026-01-01', end_date: '2026-03-31',
  });
});

test('requests use inclusive dates, keep leap day and reject invalid ranges', () => {
  const from = new Date(2024, 0, 1);
  const dates = chartRequest({ from, to: new Date(2024, 2, 30) }).dates;
  assert.equal(dates.length, 90);
  assert.equal(dates[59], '2024-02-29');
  const fullYear = chartRequest({ from, to: new Date(2024, 11, 31) }).dates;
  assert.equal(fullYear.length, 366);
  assert.equal(fullYear[365], '2024-12-31');
  for (const to of [new Date(2025, 0, 1), new Date(2023, 11, 31), new Date(NaN)]) {
    assert.equal(chartRequest({ from, to }), undefined);
  }
  assert.deepEqual(chartRequest().params, { current: 1, pageSize: 90 });
});

const rows = request.dates.map((date, i) => ({
  date, upload: i, download: 2 * i, total: 3 * i,
}));
const data = (items, total = items.length) => chartData(spec, request, { rows: items, total });

test('zero, a missing day and an empty period remain distinct', () => {
  const gap = { date: rows[1].date, upload: null, download: null, total: null };
  const result = data([rows[0], gap, rows[2]]);
  assert.equal(result.gaps, 1);
  assert.deepEqual(result.points.map((p) => p.values), [[0, 0, 0], [null, null, null], [2, 4, 6]]);
  assert.deepEqual(data([]), { points: [], gaps: 0 });
  assert.deepEqual(data(rows.map(({ date }) => ({ ...gap, date }))), { error: 'invalid' });
  assert.deepEqual(data([rows[0], { ...gap, total: 0 }, rows[2]]), { error: 'invalid' });
});

test('a partial page, missing dates, duplicates or reordering cannot masquerade as a complete period', () => {
  for (const invalid of [rows.slice(1), [...rows].reverse(), [rows[0], rows[0], rows[2]]]) {
    assert.deepEqual(data(invalid), { error: 'incomplete' });
  }
  assert.deepEqual(data(rows, 4), { error: 'incomplete' });
  assert.deepEqual(data(rows, 367), { error: 'tooManyDates' });
  assert.deepEqual(chartData(category, chartRequest(), { rows, total: 91 }), { error: 'tooManyGroups' });

  const yearReq = chartRequest({ from: new Date(2024, 0, 1), to: new Date(2024, 11, 31) });
  const yearRows = yearReq.dates.map((date, i) => ({ date, upload: i, download: i, total: 2 * i }));
  assert.equal(chartData(spec, yearReq, { rows: yearRows, total: 366 }).points.length, 366);
});

test('category order, duplicates, numeric zero and literal column names are preserved', () => {
  const group = { ...category, series: [{ key: 'in.bytes', title: 'Traffic' }] };
  const render = (labels) => chartData(group, chartRequest(), {
    rows: labels.map((date, i) => ({ date, 'in.bytes': i })), total: labels.length,
  });
  assert.deepEqual(render(['B', 0, 'B']).points, [
    { label: 'B', values: [0] }, { label: '0', values: [1] }, { label: 'B', values: [2] },
  ]);
  for (const label of ['', '  ', null, false, [], {}, NaN]) {
    assert.deepEqual(render([label]), { error: 'invalid' });
  }
});

test('series reject malformed values and apply the correct units', () => {
  const render = (unit, upload) => chartData({ ...category, unit }, chartRequest(), {
    rows: [{ ...rows[0], upload }], total: 1,
  });
  for (const value of ['3', null, undefined, Infinity, NaN, -1, 1.5]) {
    assert.deepEqual(render('bytes', value), { error: 'invalid' });
  }
  assert.deepEqual(render('currency', 1.5), { error: 'invalid' });
  assert.equal(render('currency', -325).points[0].values[0], -325);
  const format = (unit) => chartFormatter(unit, 'en-US', (n) => n / 1024 + ' KiB', (n) => n / 100 + ' USD');
  assert.equal(format('bytes')(2048), '2 KiB');
  assert.equal(format('currency')(325), '3.25 USD');
  assert.equal(format('percent')(12.5), '12.5%');
  assert.equal(format('number')(12345), '12,345');
});

test('chart caches remain scoped to the plugin, endpoint, page and date range', () => {
  const args = [manifest.code, traffic.api.list, 'traffic', request.params];
  const key = chartKey(...args);
  assert.deepEqual(key.slice(0, 4), ['plugin-crud', manifest.code, traffic.api.list, 'chart']);
  for (const [index, replacement] of [
    [0, 'other_plugin'], [1, '/another'], [2, 'another-page'], [3, undefined],
    [3, { ...request.params, start_date: '2026-12-27' }],
  ]) {
    assert.notDeepEqual(chartKey(...args.with(index, replacement)), key);
  }
});

test('optional chart filter parses, preserves backward compatibility and scopes requests and keys', () => {
  assert.equal(spec.filter, undefined);
  assert.equal(Object.hasOwn(spec, 'filter'), false);

  const valid = readChart({
    ...traffic.chart,
    filter: {
      param: 'server_id',
      options_api: '/plugin/traffic_trend/servers',
      all_label: '全部節點',
    },
  }, traffic.columns);
  assert.deepEqual(valid.filter, {
    param: 'server_id',
    optionsApi: '/plugin/traffic_trend/servers',
    allLabel: '全部節點',
  });

  const withoutAllLabel = readChart({
    ...traffic.chart,
    filter: { param: 'server_id', options_api: '/plugin/traffic_trend/servers' },
  }, traffic.columns);
  assert.deepEqual(withoutAllLabel.filter, {
    param: 'server_id',
    optionsApi: '/plugin/traffic_trend/servers',
  });

  for (const invalidFilter of [
    null,
    'server_id',
    { param: '', options_api: '/plugin/traffic_trend/servers' },
    { param: '   ', options_api: '/plugin/traffic_trend/servers' },
    { param: 'server_id', options_api: '/server/manage/fetch' },
    { param: 'server_id', options_api: '/plugin/../secret' },
    { param: 'server_id', options_api: '/plugin/traffic_trend/servers', all_label: 123 },
  ]) {
    assert.equal(readChart({ ...traffic.chart, filter: invalidFilter }, traffic.columns), undefined);
  }

  const range = { from: new Date(2026, 11, 26), to: new Date(2026, 11, 28) };
  const unfiltered = chartRequest(range);
  assert.equal(Object.hasOwn(unfiltered.params, 'server_id'), false);
  const filtered = chartRequest(range, { param: 'server_id', value: '7' });
  assert.equal(filtered.params.server_id, '7');
  assert.deepEqual(chartRequest(range, { param: 'server_id', value: '' }).params, unfiltered.params);

  const keyAll = chartKey(manifest.code, traffic.api.list, 'traffic', unfiltered.params, 'server_id');
  const keyNode = chartKey(manifest.code, traffic.api.list, 'traffic', filtered.params, 'server_id');
  const keyOtherParam = chartKey(manifest.code, traffic.api.list, 'traffic', unfiltered.params, 'group_id');
  assert.notDeepEqual(keyAll, keyNode);
  assert.notDeepEqual(keyAll, keyOtherParam);
  assert.deepEqual(
    chartKey(manifest.code, traffic.api.list, 'traffic', unfiltered.params),
    ['plugin-crud', manifest.code, traffic.api.list, 'chart', 'traffic', '2026-12-26', '2026-12-28'],
  );
});
