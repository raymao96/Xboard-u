import { onlineManager, queryOptions, type QueryClient } from '@tanstack/react-query';
import { getPlugins, type PluginItem } from '@/api/plugin';

const lists = { queryKey: ['admin-plugins'] };
export const allPlugins = ['admin-plugins', 'all'] as const;

export function pluginList(type = 'all') {
  return queryOptions({
    queryKey: ['admin-plugins', type],
    queryFn: ({ signal }) => getPlugins(type, signal),
  });
}

// Only the management page needs fresh cards when switching tabs or windows.
export function watchPluginListFocus(client: QueryClient) {
  let frame: number | undefined;
  const refresh = () => {
    // One tab switch can fire both events. Replace reads started before the switch.
    if (document.visibilityState === 'hidden' || frame !== undefined) return;
    frame = window.requestAnimationFrame(() => {
      frame = undefined;
      void refreshPluginQueries(client, lists.queryKey);
    });
  };
  window.addEventListener('focus', refresh);
  document.addEventListener('visibilitychange', refresh);
  return () => {
    if (frame !== undefined) window.cancelAnimationFrame(frame);
    window.removeEventListener('focus', refresh);
    document.removeEventListener('visibilitychange', refresh);
  };
}

export function canSend() {
  return onlineManager.isOnline() && navigator.onLine !== false;
}

export function pluginVersions(client: QueryClient) {
  const state = client.getQueryState<PluginItem[]>(allPlugins);
  if (state?.status !== 'success' || state.fetchStatus !== 'idle' || state.isInvalidated) return;
  return versions(state.data);
}

function versions(data?: PluginItem[]) {
  if (!Array.isArray(data)) return;
  const result = new Map<string, string>();
  for (const item of data) {
    if (!item || item.refreshing || typeof item.code !== 'string' || !/^[a-z0-9_]+$/.test(item.code)
      || typeof item.version !== 'string' || !item.version.trim() || result.has(item.code)) return;
    result.set(item.code, item.version);
  }
  return result;
}

export function changedPlugin(before: Map<string, string> | undefined, items: PluginItem[]) {
  const after = versions(items);
  if (!before || !after || [...before.keys()].some((code) => !after.has(code))) return;
  const changes = [...after].filter(([code, version]) => before.get(code) !== version);
  return changes.length === 1 ? changes[0][0] : undefined;
}

async function clearBusiness(client: QueryClient, code?: string) {
  const filter = { queryKey: code ? ['plugin-crud', code] : ['plugin-crud'] };
  await client.cancelQueries(filter);
  client.removeQueries(filter);
}

function patchLists(client: QueryClient, code: string | undefined, patch: Partial<PluginItem>) {
  client.setQueriesData<PluginItem[]>(lists, (items) => {
    if (!items || (code && !items.some((entry) => entry?.code === code))) return items;
    return items.map((item) => item && (!code || item.code === code) ? { ...item, ...patch } : item);
  });
}

export async function afterPluginAction(client: QueryClient, kind: string, code: string) {
  if (kind === 'upgrade') return afterPackageChange(client, code);
  await client.cancelQueries(lists);
  if (kind === 'install') {
    // The server decides whether files are still disposable, even if the installation failed.
    patchLists(client, code, { can_be_deleted: false });
  }
  if (kind === 'disable' || kind === 'uninstall') {
    patchLists(client, code, kind === 'disable'
      ? { is_enabled: false }
      : { is_enabled: false, is_installed: false });
    await clearBusiness(client, code);
  }
  await client.invalidateQueries(lists);
}

export async function afterPackageChange(
  client: QueryClient, code?: string, before?: Map<string, string>,
) {
  await client.cancelQueries(lists);
  // An error may leave the last successful list in Query's cache. Do not reuse its declarations.
  patchLists(client, code, { refreshing: true });
  if (code) await clearBusiness(client, code);
  await client.invalidateQueries({ ...lists, refetchType: 'none' });
  try {
    await client.fetchQuery({
      ...pluginList(),
      retry: false,
      networkMode: 'always',
      staleTime: 0,
      queryFn: async ({ signal }) => {
        const fresh = await getPlugins('all', signal);
        // Old upload responses have no code. Clear *before* publishing the new registry.
        if (!code) await clearBusiness(client, changedPlugin(before, fresh));
        return fresh;
      },
    });
  } catch {
    if (!code) await clearBusiness(client);
    // Keep the read error and the refresh flag. A retry may only re-read the list.
  }
  await client.refetchQueries({
    ...lists, type: 'active', predicate: (query) => query.queryKey[1] !== 'all',
  });
}

export async function refreshPluginQueries(client: QueryClient, queryKey: readonly string[]) {
  // invalidateQueries may reuse an in-flight first read even if it started before the write.
  await client.cancelQueries({ queryKey });
  await client.invalidateQueries({ queryKey });
}

export async function afterConfigSave(client: QueryClient, code: string) {
  await Promise.all([
    refreshPluginQueries(client, lists.queryKey),
    refreshPluginQueries(client, ['plugin-crud', code]),
  ]);
}

// Keep the write in the session's MutationCache even after the dialog/page unmounts.
// Pagination is deliberately absent. A numeric primary key and a text key remain distinct.
export function recordWrites(group: readonly string[], field?: string) {
  return [...group, 'write', field] as const;
}

export function canOpenRecord(
  client: QueryClient, group: readonly string[], params: object, field: string | undefined,
  row: Record<string, unknown>,
) {
  const state = client.getQueryState<{ rows: object[] }>([...group, params]);
  // A click can race the render which replaces a stale row or disables the button.
  return !!field && state?.status === 'success' && state.fetchStatus === 'idle'
    && !state.isInvalidated && !!state.data?.rows.includes(row)
    && !client.isMutating({ mutationKey: [...recordWrites(group, field), row[field]], exact: true });
}

export async function runRecordWrite<T extends { result: string }>(
  client: QueryClient, group: readonly string[], field: string | undefined, id: unknown,
  send: () => Promise<T>,
) {
  const mutationKey = id === undefined ? undefined : [...recordWrites(group, field), id];
  if (mutationKey && client.isMutating({ mutationKey, exact: true })) return;
  // Never queue or replay a POST on reconnect. A failed GET leaves the query in
  // error (or invalidated on an inactive page), so its old rows cannot be opened.
  return client.getMutationCache().build<T, Error, void, unknown>(client, {
    mutationKey, networkMode: 'always', retry: false, gcTime: 0,
    mutationFn: send,
    onSettled: (response) => {
      if (response?.result !== 'rejected') return refreshPluginQueries(client, group);
    },
  }).execute();
}
