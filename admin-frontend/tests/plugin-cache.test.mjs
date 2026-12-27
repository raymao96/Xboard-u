import { test } from 'node:test';
import assert from 'node:assert/strict';
import { registerHooks } from 'node:module';
import { fieldValues } from '../src/plugins/fields.ts';
import { recordBody } from '../src/plugins/records.ts';
import { QueryClient, QueryObserver, onlineManager } from '@tanstack/react-query';

// Only replace the HTTP boundary. Use the same QueryClient, observers and keys as the UI.
let readAll;
const hooks = registerHooks({
  resolve(specifier, context, next) {
    if (specifier !== '@/api/plugin') return next(specifier, context);
    return { shortCircuit: true, url: 'data:text/javascript,' + encodeURIComponent(
      'export const getPlugins = (...args) => globalThis.readPluginFixture(...args)') };
  },
});
globalThis.readPluginFixture = (...args) => readAll(...args);
const {
  afterConfigSave, afterPackageChange, afterPluginAction, allPlugins, canOpenRecord, canSend,
  pluginVersions, refreshPluginQueries, runRecordWrite, watchPluginListFocus,
} = await import('../src/plugins/cache.ts');
hooks.deregister();

const feature = ['admin-plugins', 'feature'];
const core = ['admin-settings'];
const group = ['plugin-crud', 'b', '/items'];
const ten = [...group, { current: 1, pageSize: 10 }];
const twenty = [...group, { current: 1, pageSize: 20 }];
const filtered = [...group, { current: 2, pageSize: 20, search: 'test' }];
const other = ['plugin-crud', 'b', '/second'];
const unrelated = ['plugin-crud', 'a', '/items'];
const plugins = ['a', 'b'].map((code) => ({ code, version: '1.0.0', is_enabled: true, is_installed: true }));
const updated = [{ ...plugins[0] }, { ...plugins[1], version: '1.0.1' }];

function fixture(t) {
  const client = new QueryClient({ defaultOptions: { queries: { staleTime: 30_000, retry: false } } });
  client.setQueryData(allPlugins, plugins);
  client.setQueryData(feature, plugins);
  for (const key of [ten, twenty, filtered, other, unrelated, core]) client.setQueryData(key, 'cached');
  t.after(() => client.clear());
  return client;
}

function observe(t, client, queryKey, queryFn) {
  const observer = new QueryObserver(client, { queryKey, queryFn });
  const stop = observer.subscribe(() => {});
  t.after(stop);
  return observer;
}

test('T10: a write refreshes the active list and invalidates only related inactive queries', async (t) => {
  const client = fixture(t);
  let calls = 0;
  observe(t, client, twenty, () => ++calls);
  await refreshPluginQueries(client, group);
  assert.equal(calls, 1);
  assert.equal(client.getQueryData(twenty), 1);
  for (const key of [ten, filtered]) assert(client.getQueryState(key).isInvalidated);
  for (const key of [other, unrelated, core]) assert(!client.getQueryState(key).isInvalidated);
  assert.equal(await client.fetchQuery({ queryKey: ten, queryFn: () => ++calls }), 2);
  await afterConfigSave(client, 'b');
  assert(client.getQueryState(other).isInvalidated);
  assert(!client.getQueryState(unrelated).isInvalidated);
  assert(client.getQueryState(allPlugins).isInvalidated);
});

test('T10: a save during the first read cannot publish the old configuration or list', async (t) => {
  const client = fixture(t);
  for (const key of [allPlugins, twenty]) {
    client.removeQueries({ queryKey: key });
    const old = Promise.withResolvers();
    let reads = 0;
    observe(t, client, key, () => ++reads === 1 ? old.promise : 'updated');
    assert.equal(reads, 1);
    const refresh = afterConfigSave(client, 'b');
    // The initial request has no cached value. Invalidate alone would reuse its promise.
    setImmediate(() => old.resolve('old'));
    await refresh;
    assert.equal(reads, 2);
    assert.equal(client.getQueryData(key), 'updated');
  }
});

test('T12: the offline guard never enqueues a paused mutation', async (t) => {
  const client = fixture(t);
  t.after(() => onlineManager.setOnline(true));
  let sends = 0;
  const submit = () => {
    if (canSend()) client.getMutationCache().build(client, { mutationFn: async () => ++sends }).execute();
  };
  onlineManager.setOnline(false);
  submit();
  assert.equal(client.getMutationCache().getAll().length, 0);
  onlineManager.setOnline(true);
  await client.resumePausedMutations();
  assert.equal(sends, 0);
});

for (const command of ['disable', 'uninstall']) {
  test('T13: ' + command + ' survives late responses and a failed refresh', async (t) => {
    const client = fixture(t);
    const lateList = Promise.withResolvers();
    const lateRows = Promise.withResolvers();
    const tasks = [allPlugins, feature].map((queryKey) =>
      client.fetchQuery({ queryKey, staleTime: 0, queryFn: () => lateList.promise }).catch(() => {}));
    tasks.push(client.fetchQuery({ queryKey: ten, staleTime: 0, queryFn: () => lateRows.promise }).catch(() => {}));
    for (const key of [allPlugins, feature]) observe(t, client, key, async () => { throw new Error('offline'); });
    await afterPluginAction(client, command, 'b');
    lateList.resolve(plugins);
    lateRows.resolve('late');
    await Promise.all(tasks);
    for (const key of [allPlugins, feature]) {
      assert.equal(client.getQueryState(key).status, 'error');
      const [a, b] = client.getQueryData(key);
      assert.equal(b.is_enabled, false);
      assert.equal(b.is_installed, command === 'disable');
      assert.equal(a.is_enabled, true);
    }
    assert.equal(plugins[1].is_enabled, true);
    assert.equal(client.getQueryCache().findAll({ queryKey: ['plugin-crud', 'b'] }).length, 0);
    assert.equal(client.getQueryData(unrelated), 'cached');
    assert.equal(client.getQueryData(core), 'cached');
  });
}

for (const [name, code, ready, after, targeted] of [
  ['known code, no snapshot', 'b', false, updated, true],
  ['known code, failed refresh', 'b', true, null, true],
  ['old response, one change', undefined, true, updated, true],
  ['old response, no snapshot', undefined, false, updated, false],
  ['old response, same version', undefined, true, plugins, false],
  ['old response, mixed changes', undefined, true, updated.map((p) => ({ ...p, version: '2.0.0' })), false],
  ['old response, incomplete list', undefined, true, [updated[1]], false],
  ['old response, failed refresh', undefined, true, null, false],
]) {
  test('T14: ' + name, async (t) => {
    const client = fixture(t);
    if (!ready) client.removeQueries({ queryKey: allPlugins });
    const snapshot = pluginVersions(client);
    const fresh = Promise.withResolvers();
    const started = Promise.withResolvers();
    const late = Promise.withResolvers();
    const old = client.fetchQuery({ queryKey: twenty, staleTime: 0, queryFn: () => late.promise }).catch(() => {});
    let reads = 0;
    readAll = async (type) => {
      reads++;
      assert.equal(type, 'all');
      started.resolve();
      return fresh.promise;
    };
    const work = afterPackageChange(client, code, snapshot);
    await started.promise;
    if (code) assert.equal(client.getQueryData(ten), undefined);
    if (ready) assert.equal(client.getQueryData(allPlugins)[1].refreshing, true);
    if (after) fresh.resolve(after);
    else fresh.reject(new Error('offline'));
    await work;
    late.resolve('late');
    await old;
    assert.equal(reads, 1);
    for (const key of [ten, twenty, filtered, other]) assert.equal(client.getQueryData(key), undefined);
    assert.equal(client.getQueryData(unrelated), targeted ? 'cached' : undefined);
    assert.equal(client.getQueryData(core), 'cached');
    if (after) assert.deepEqual(client.getQueryData(allPlugins), after);
    else assert.equal(client.getQueryData(allPlugins)[1].refreshing, true);
  });
}

test('T13: a pending record survives closing the editor and waits for the post-write GET', async (t) => {
  const client = fixture(t);
  const field = 'category_id';
  const row = { category_id: 2, name: '公告分类 02', ratio: 80 };
  const second = { category_id: 3, name: 'another row' };
  const textId = { category_id: '2', name: 'string ID' };
  const first = { rows: [row, second, textId], total: 3 };
  for (const key of [ten, twenty]) client.setQueryData(key, first);
  const old = client.getQueryData(twenty).rows[0];
  const sent = Promise.withResolvers(), refresh = Promise.withResolvers(), reading = Promise.withResolvers();
  const observer = observe(t, client, twenty, () => { reading.resolve(); return refresh.promise; });
  const open = (item, params = twenty[3]) => canOpenRecord(client, group, params, field, item);
  assert(open(old));
  const post = runRecordWrite(client, group, field, 2, () => sent.promise);
  assert(!open(old));
  assert(!open(client.getQueryData(ten).rows[0], ten[3]));
  assert(open(client.getQueryData(twenty).rows[1]));
  assert(open(client.getQueryData(twenty).rows[2]));
  assert.equal(await runRecordWrite(client, group, field, 2, () => assert.fail('duplicate POST')), undefined);
  sent.resolve({ result: 'success' });
  await reading.promise;
  assert(!open(old));
  refresh.resolve({ ...first, rows: [{ ...row, name: '节假日服务通知' }, second, textId] });
  await post;
  assert(!open(old));
  const fresh = observer.getCurrentResult().data.rows[0];
  assert(open(fresh));
  const schema = { name: { type: 'string' }, ratio: { type: 'percentage' } };
  const edited = { ...fieldValues(schema, fresh), ratio: 65 };
  assert.deepEqual(recordBody({ kind: 'edit', row: fresh }, field, schema, edited),
    { category_id: 2, name: '节假日服务通知', ratio: 65 });
  assert(!open(client.getQueryData(ten).rows[0], ten[3]), 'inactive page still invalidated');
});

for (const outcome of ['success', 'unknown', 'rejected']) {
  test('T13: ' + outcome + ' and failed GET never reopen stale data or replay a write', async (t) => {
    const client = fixture(t);
    const row = { id: 0, name: 'old' };
    client.setQueryData(twenty, { rows: [row] });
    const old = client.getQueryData(twenty).rows[0];
    let sends = 0, reads = 0;
    const stop = new QueryObserver(client, { queryKey: twenty, queryFn: async () => {
      reads++;
      throw new Error('read failed');
    } }).subscribe(() => {});
    t.after(stop);
    const open = () => canOpenRecord(client, group, twenty[3], 'id', old);
    await runRecordWrite(client, group, 'id', 0, async () => { sends++; return { result: outcome }; });
    assert.equal(open(), outcome === 'rejected');
    assert.equal(reads, outcome === 'rejected' ? 0 : 1);
    if (outcome !== 'rejected') {
      client.setQueryData(twenty, { rows: [] });
      assert(!open(), 'missing record');
    }
    assert.equal(sends, 1);
  });
}

test('T18: an interrupted install hides stale deletion until the server confirms it is safe', async (t) => {
  const client = fixture(t);
  const uninstalled = { ...plugins[1], is_installed: false, is_enabled: false, can_be_deleted: true };
  const list = [plugins[0], uninstalled];
  const payment = ['admin-plugins', 'payment'];
  const delayed = Promise.withResolvers();
  let reads = 0;
  let unavailable = true;
  for (const key of [allPlugins, feature, payment]) client.setQueryData(key, list);
  const old = client.fetchQuery({ queryKey: feature, staleTime: 0, queryFn: () => delayed.promise }).catch(() => {});
  observe(t, client, allPlugins, () => {
    reads++;
    return [plugins[0], { ...uninstalled, can_be_deleted: false }];
  });
  const current = observe(t, client, feature, () => {
    reads++;
    if (unavailable) throw new Error('list temporarily unavailable');
    return list;
  });
  await afterPluginAction(client, 'install', 'b');
  delayed.resolve(list);
  await old;
  assert.equal(reads, 2);
  assert.equal(client.getQueryState(feature).status, 'error');
  for (const key of [allPlugins, feature, payment]) {
    const [a, b] = client.getQueryData(key);
    assert.deepEqual(a, plugins[0]);
    assert.equal(b.is_installed, false);
    assert.equal(b.can_be_deleted, false);
  }
  assert(client.getQueryState(payment).isInvalidated);
  assert.equal(client.getQueryData(ten), 'cached');
  assert.equal(client.getQueryData(unrelated), 'cached');
  unavailable = false;
  await current.refetch();
  assert.equal(client.getQueryData(feature)[1].can_be_deleted, true);
});

test('T18: switching back replaces an old read and coalesces focus and visibility events', async (t) => {
  const client = fixture(t);
  const tab = Object.assign(new EventTarget(), {
    requestAnimationFrame: setImmediate, cancelAnimationFrame: clearImmediate,
  });
  const doc = new EventTarget();
  globalThis.window = tab;
  globalThis.document = doc;
  t.after(() => { delete globalThis.window; delete globalThis.document; });
  const pending = [{ ...plugins[1], is_installed: false, is_enabled: false }];
  const installed = [{ ...plugins[1], is_enabled: false }];
  const delayed = Promise.withResolvers();
  let reads = 0;
  for (const key of [allPlugins, feature]) {
    client.setQueryData(key, pending);
    observe(t, client, key, () => ++reads <= 2 ? delayed.promise : installed);
  }
  const previous = afterPluginAction(client, 'install', 'b');
  await new Promise(setImmediate);
  assert.equal(reads, 2);
  const stop = watchPluginListFocus(client);
  doc.visibilityState = 'hidden';
  doc.dispatchEvent(new Event('visibilitychange'));
  await new Promise(setImmediate);
  assert.equal(reads, 2);
  doc.visibilityState = 'visible';
  doc.dispatchEvent(new Event('visibilitychange'));
  tab.dispatchEvent(new Event('focus'));
  await new Promise(setImmediate);
  delayed.resolve(pending);
  await previous;
  assert.equal(reads, 4);
  for (const key of [allPlugins, feature]) assert.deepEqual(client.getQueryData(key), installed);

  tab.dispatchEvent(new Event('focus'));
  await new Promise(setImmediate);
  assert.equal(reads, 6);
  doc.dispatchEvent(new Event('visibilitychange'));
  stop();
  tab.dispatchEvent(new Event('focus'));
  await new Promise(setImmediate);
  assert.equal(reads, 6);
  assert.equal(client.getMutationCache().getAll().length, 0);
  assert.equal(client.getQueryData(ten), 'cached');
  assert(!client.getQueryState(core).isInvalidated);
});
