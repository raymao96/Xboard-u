import { test } from 'node:test';
import assert from 'node:assert/strict';
import { onlineManager, QueryClient, QueryObserver } from '@tanstack/react-query';
import { displayVersion, indexMachines, indexNodeVersions, needsUpgradeCheck } from '../src/lib/nodeVersion.ts';
import {
  checkVersions, fullNodeOrder, machinesKey, nodeEditChange, nodesKey, refreshNodeLists, versionKey,
} from '../src/lib/serverQueries.ts';

const machine = { id: 1, last_seen_at: 800, load_status: { agent_version: '2.5.8' } };
const node = { id: 10, available_status: 1, load_status: { agent_version: 'dev' } };

test('stable versions compare numerically and only full snapshots can match', () => {
  for (const v of ['v2.4.20', '2.5.8', 'dev', 'v2.6.0-rc.1', '2.5.9+local', null]) {
    assert.equal(needsUpgradeCheck(displayVersion(v), 'v2.5.9'), true);
  }
  for (const v of ['2.5.9', ' v2.5.9 ', 'v2.5.10', '2.6.0', 'v3.0.0', undefined]) {
    assert.equal(needsUpgradeCheck(displayVersion(v), 'v2.5.9'), false);
  }
  assert.equal(displayVersion(' 2.5.9 '), 'v2.5.9');
  assert.equal(displayVersion('v2.5.9-rc.1'), 'v2.5.9-rc.1');
  assert.equal(needsUpgradeCheck('dev', undefined), false);
});

test('own binding, inherited binding and independent snapshots never substitute for one another', () => {
  const list = [
    machine,
    { ...machine, id: 2, load_status: { agent_version: null } },
    { ...machine, id: 3, last_seen_at: 600 },
    { ...machine, id: 4, load_status: {} },
  ];
  const nodes = [
    node,
    { ...node, id: 11, machine_id: 1 },
    { ...node, id: 12, parent_id: 11, available_status: 2 },
    { ...node, id: 13, parent_id: 11, machine_id: 2 },
    { ...node, id: 14, machine_id: 3 },
    { ...node, id: 15, machine_id: 4 },
    { ...node, id: 16, available_status: 0, machine_id: 1 },
    { ...node, id: 17, machine_id: 5 },
    { ...node, id: 18, load_status: null },
  ];
  const versions = indexNodeVersions(nodes, indexMachines(list, 1000));
  assert.deepEqual(nodes.map((n) => versions.get(n.id)), [
    'dev', 'v2.5.8', 'v2.5.8', null, undefined, undefined, undefined, undefined, undefined,
  ]);
  const refreshed = indexMachines(list, 1110);
  assert.equal(refreshed.get(1).online, false);
  assert.equal(indexNodeVersions(nodes, refreshed).get(12), undefined);
});

test('drag sorting submits the full draft only, with each current ID exactly once', () => {
  const all = Array.from({ length: 30 }, (_, i) => ({ id: i + 1 }));
  assert.equal(fullNodeOrder(all.slice(0, 22), all), null);
  assert.equal(fullNodeOrder(all, undefined), null);
  assert.equal(fullNodeOrder([...all.slice(1), all[1]], all), null);
  const draft = [...all.slice(1), all[0]];
  assert.deepEqual(fullNodeOrder(draft, all), draft.map((n, i) => ({ id: n.id, order: i + 1 })));
});

function fixture(t) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false, staleTime: 30_000 } } });
  const refs = {};
  const reads = { machines: () => [machine], nodes: () => [node], latest: () => 'v2.5.9' };
  const calls = [];
  client.mount();
  t.after(() => { client.unmount(); client.clear(); onlineManager.setOnline(true); });
  for (const [name, queryKey] of Object.entries({ machines: machinesKey, nodes: nodesKey, latest: versionKey })) {
    const observer = new QueryObserver(client, {
      queryKey, enabled: false, refetchOnReconnect: false,
      queryFn: ({ signal }) => { calls.push(name); return reads[name](signal); },
    });
    t.after(observer.subscribe(() => {}));
    refs[name] = observer.getCurrentResult().refetch;
  }
  return { client, reads, calls, refs, run: (round = new AbortController()) => checkVersions(client, round, refs) };
}

test('an explicit check re-reads all lists, rejects partial failure with cached data and retries as a group', async (t) => {
  const { run, calls, reads, client, refs } = fixture(t);
  assert.deepEqual(await run(), { version: 'v2.5.9' });
  assert.deepEqual(calls.sort(), ['latest', 'machines', 'nodes']);
  for (const name of ['nodes', 'machines', 'latest']) {
    const good = reads[name];
    reads[name] = () => { throw new Error('temporarily unavailable'); };
    assert.deepEqual(await run(), { error: name === 'latest' ? 'versionFailed' : 'listFailed' });
    assert.ok(client.getQueryData(nodesKey));
    reads[name] = good;
  }
  calls.length = 0;
  reads.latest = () => 'v2.5.10';
  assert.deepEqual(await run(), { version: 'v2.5.10' });
  assert.equal(calls.length, 3);
  calls.length = 0;
  await checkVersions(client, new AbortController(), { ...refs, nodes: undefined });
  assert.deepEqual(calls.sort(), ['latest', 'machines']);
});

test('a missing machine reconciles both lists once without a second release lookup', async (t) => {
  const { run, reads, calls } = fixture(t);
  reads.nodes = () => [{ ...node, machine_id: 2 }];
  assert.deepEqual(await run(), { error: 'listFailed' });
  assert.deepEqual(calls.sort(), ['latest', 'machines', 'machines', 'nodes', 'nodes']);
});

test('a shared deadline cancels pending reads and a late response cannot replace the next check', async (t) => {
  t.mock.timers.enable({ apis: ['setTimeout'] });
  const { run, reads, client } = fixture(t);
  const late = Promise.withResolvers();
  const partial = Promise.withResolvers();
  let pending;
  reads.nodes = (signal) => { pending = signal; return late.promise; };
  reads.machines = () => partial.promise;
  const first = run();
  t.mock.timers.tick(8000);
  partial.resolve([machine]);
  await new Promise(setImmediate);
  t.mock.timers.tick(3999);
  assert.equal(pending.aborted, false);
  t.mock.timers.tick(1);
  assert.deepEqual(await first, { error: 'timeout' });
  assert.equal(pending.aborted, true);
  reads.nodes = () => [node];
  assert.deepEqual(await run(), { version: 'v2.5.9' });
  late.resolve([]);
  await new Promise(setImmediate);
  assert.deepEqual(client.getQueryData(nodesKey), [node]);
  t.mock.timers.tick(12_000);
  assert.equal(client.isFetching(), 0);
});

test('offline checks, reconnect and exit do not silently resume a request', async (t) => {
  const { run, calls, reads, client } = fixture(t);
  onlineManager.setOnline(false);
  assert.deepEqual(await run(), { error: 'offline' });
  onlineManager.setOnline(true);
  assert.deepEqual(calls, []);
  const delayed = Promise.withResolvers();
  let pending;
  reads.latest = (signal) => { pending = signal; return delayed.promise; };
  const first = run();
  onlineManager.setOnline(false);
  assert.deepEqual(await first, { error: 'offline' });
  assert.equal(pending.aborted, true);
  onlineManager.setOnline(true);
  await new Promise(setImmediate);
  assert.equal(calls.length, 3);
  const exit = new AbortController();
  const second = run(exit);
  exit.abort();
  await second;
  assert.equal(pending.aborted, true);
  delayed.resolve('v2.5.8');
  await new Promise(setImmediate);
  assert.equal(client.getQueryData(versionKey), undefined);
});

test('cancelling the check leaves a pre-existing ordinary list request alone', async (t) => {
  const { run, reads, refs } = fixture(t);
  const ordinary = Promise.withResolvers();
  let signal;
  reads.nodes = (s) => { signal = s; return ordinary.promise; };
  const read = refs.nodes();
  const round = new AbortController();
  const check = run(round);
  round.abort();
  await check;
  assert.equal(signal.aborted, false);
  ordinary.resolve([node]);
  assert.deepEqual((await read).data, [node]);
});

test('binding changes cancel linked requests before invalidating, leaving the release and unrelated queries alone', async (t) => {
  const { client } = fixture(t);
  const key = ['machine-nodes', 1];
  const other = ['machine-nodes', 2];
  const late = Promise.withResolvers();
  for (const k of [machinesKey, nodesKey, versionKey, key, other]) client.setQueryData(k, 'prior');
  let signal;
  const read = client.fetchQuery({
    queryKey: key, staleTime: 0, queryFn: (ctx) => { signal = ctx.signal; return late.promise; },
  }).catch(() => {});
  await refreshNodeLists(client, 'bindings');
  assert.equal(signal.aborted, true);
  for (const k of [nodesKey, machinesKey, key, other]) assert.equal(client.getQueryState(k).isInvalidated, true);
  assert.equal(client.getQueryState(versionKey).isInvalidated, false);
  await client.fetchQuery({ queryKey: key, queryFn: () => [node] });
  late.resolve([]);
  await read;
  assert.deepEqual(client.getQueryData(key), [node]);
  const bound = { ...node, machine_id: 1, name: 'A' };
  assert.equal(nodeEditChange(null, bound), 'bindings');
  assert.equal(nodeEditChange(bound, { ...bound, machine_id: 2 }), 'bindings');
  assert.equal(nodeEditChange(bound, { ...bound, name: 'B' }), 'details');
  assert.equal(nodeEditChange(bound, { ...bound, parent_id: 1 }), 'nodes');
});
