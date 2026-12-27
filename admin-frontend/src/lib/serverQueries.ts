import { onlineManager, type QueryClient } from '@tanstack/react-query';
import type { ServerMachineItem } from '@/api/serverMachine';
import type { ServerNodeItem } from '@/api/serverNode';
import { missingMachine } from './nodeVersion.ts';

export const machinesKey = ['server-machines'] as const;
export const nodesKey = ['server-nodes'] as const;
export const versionKey = ['node-latest-stable-version'] as const;
const linkedKey = ['machine-nodes'] as const;

// Drag sorting always replaces the entire list, even when the table is filtered.
export function fullNodeOrder(draft: ServerNodeItem[], all: ServerNodeItem[] | undefined) {
  if (!all?.length || all.length !== draft.length) return null;
  const remaining = new Set(all.map(({ id }) => id));
  if (!draft.every(({ id }) => remaining.delete(id))) return null;
  return draft.map(({ id }, index) => ({ id, order: index + 1 }));
}

type Change = 'nodes' | 'details' | 'bindings';

export function nodeEditChange(before: ServerNodeItem | null, saved: Record<string, unknown>): Change {
  if (Number(before?.machine_id || 0) !== Number(saved.machine_id || 0)) return 'bindings';
  if (before?.machine_id && (['name', 'type', 'host', 'port', 'server_port'] as const)
    .some((key) => String(before[key] ?? '') !== String(saved[key] ?? ''))) return 'details';
  return 'nodes';
}

export async function refreshNodeLists(client: QueryClient, change: Change = 'nodes') {
  if (change !== 'nodes') await client.cancelQueries({ queryKey: linkedKey });
  await Promise.all([
    client.invalidateQueries({ queryKey: nodesKey }),
    change === 'bindings' && client.invalidateQueries({ queryKey: machinesKey }),
    change !== 'nodes' && client.invalidateQueries({ queryKey: linkedKey }),
  ]);
}

type Refetch<T> = (options: { throwOnError: true }) => Promise<{ data?: T }>;

// Only cancel requests started by this check. An earlier ordinary list read may share its key.
async function checkQuery<T>(
  client: QueryClient,
  key: readonly string[],
  refetch: Refetch<T>,
  signal: AbortSignal,
): Promise<T> {
  const query = client.getQueryCache().find({ queryKey: key, exact: true });
  if (query?.state.fetchStatus === 'fetching') await query.promise?.catch(() => {});
  signal.throwIfAborted();

  const request = refetch({ throwOnError: true });
  const pending = query?.promise;
  const cancel = () => {
    if (pending && query?.promise === pending) void client.cancelQueries({ queryKey: key, exact: true });
  };
  signal.addEventListener('abort', cancel, { once: true });
  try {
    const { data } = await request;
    signal.throwIfAborted();
    if (data === undefined) throw new Error('Missing query result');
    return data;
  } finally {
    signal.removeEventListener('abort', cancel);
  }
}

export type CheckError = 'timeout' | 'offline' | 'versionFailed' | 'listFailed';
export type VersionCheck = { version?: string; error?: CheckError };

export async function checkVersions(client: QueryClient, round: AbortController, load: {
  machines: Refetch<ServerMachineItem[]>;
  nodes?: Refetch<ServerNodeItem[]>;
  latest: Refetch<string>;
}): Promise<VersionCheck> {
  if (!onlineManager.isOnline()) return { error: 'offline' };
  const { signal } = round;
  const timer = setTimeout(() => round.abort('timeout'), 12_000);
  const unsubscribe = onlineManager.subscribe((online) => {
    if (!online) round.abort('offline');
  });
  const interrupted = new Promise<never>((_, reject) => {
    signal.addEventListener('abort', () => reject(signal.reason), { once: true });
  });
  const lists = () => Promise.all([
    checkQuery(client, machinesKey, load.machines, signal),
    load.nodes ? checkQuery(client, nodesKey, load.nodes, signal) : [],
  ]);
  let failure: CheckError = 'listFailed';
  try {
    const latest = checkQuery(client, versionKey, load.latest, signal).catch((error) => {
      failure = 'versionFailed';
      throw error;
    });
    const [version, [machines, nodes]] = await Promise.race([Promise.all([latest, lists()]), interrupted]);
    // A binding may change between responses. Reconcile once on the same deadline.
    if (missingMachine(nodes, machines)) {
      const [freshMachines, freshNodes] = await Promise.race([lists(), interrupted]);
      if (missingMachine(freshNodes, freshMachines)) return { error: 'listFailed' };
    }
    return { version };
  } catch {
    if (signal.reason === 'offline' || signal.reason === 'timeout') return { error: signal.reason };
    return { error: failure };
  } finally {
    clearTimeout(timer);
    unsubscribe();
    round.abort();
  }
}
