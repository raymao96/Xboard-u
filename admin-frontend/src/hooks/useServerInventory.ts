import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { fetchServerMachines, latestNodeVersion } from '@/api/serverMachine';
import { getServerNodes } from '@/api/serverNode';
import { indexMachines, missingMachine } from '@/lib/nodeVersion';
import { checkVersions, machinesKey, nodesKey, versionKey, type VersionCheck } from '@/lib/serverQueries';

export function useServerInventory(page: 'nodes' | 'machines', outdated: boolean) {
  const client = useQueryClient();
  const withNodes = page === 'nodes';
  const options = outdated ? { retry: false, refetchOnReconnect: false } : {};
  const machinesQuery = useQuery({
    queryKey: machinesKey,
    queryFn: ({ signal }) => fetchServerMachines({ signal, silentError: outdated }),
    ...options,
  });
  const nodesQuery = useQuery({
    queryKey: nodesKey,
    queryFn: ({ signal }) => getServerNodes({ signal, silentError: outdated }),
    enabled: withNodes,
    ...options,
  });
  // Only explicit checks may issue this request, including on reconnect and remount.
  const latest = useQuery({
    queryKey: versionKey,
    queryFn: ({ signal }) => latestNodeVersion(signal),
    enabled: false,
    staleTime: 0,
    retry: false,
    refetchOnReconnect: false,
  });

  const [result, setResult] = useState<VersionCheck>({});
  const running = useRef<AbortController | null>(null);
  const { refetch: loadMachines } = machinesQuery;
  const { refetch: loadNodes } = nodesQuery;
  const { refetch: loadVersion } = latest;

  const check = useCallback(async () => {
    if (running.current) return;
    const round = new AbortController();
    running.current = round;
    setResult({});
    const next = await checkVersions(client, round, {
      machines: loadMachines, nodes: withNodes ? loadNodes : undefined, latest: loadVersion,
    });
    if (running.current === round) {
      running.current = null;
      setResult(next);
    }
  }, [client, withNodes, loadMachines, loadNodes, loadVersion]);

  useEffect(() => {
    if (outdated) void check();
    else setResult({});
    return () => {
      running.current?.abort();
      running.current = null;
    };
  }, [outdated, check]);

  const listsBusy = machinesQuery.isFetching || (withNodes && nodesQuery.isFetching);
  const listError = machinesQuery.isError || (withNodes && nodesQuery.isError);
  const mismatch = useMemo(() => withNodes && !!machinesQuery.data && !!nodesQuery.data &&
    missingMachine(nodesQuery.data, machinesQuery.data), [withNodes, nodesQuery.data, machinesQuery.data]);
  const reconciling = useRef(false);
  useEffect(() => {
    if (!mismatch) reconciling.current = false;
    if (!outdated && mismatch && !reconciling.current && !listsBusy && !listError) {
      reconciling.current = true;
      void loadMachines();
      void loadNodes();
    }
  }, [mismatch, outdated, listsBusy, listError, loadMachines, loadNodes]);

  const machines = useMemo(
    () => indexMachines(machinesQuery.data ?? [], Date.now() / 1000),
    [machinesQuery.data, machinesQuery.dataUpdatedAt, nodesQuery.dataUpdatedAt],
  );
  const paused = machinesQuery.isPaused || (withNodes && nodesQuery.isPaused);
  const listIssue = paused ? 'offline' : listError || mismatch ? 'listFailed' : undefined;
  const error = outdated ? result.error ?? (result.version ? listIssue : undefined) : undefined;
  const loading = outdated && !error && (!result.version || listsBusy);
  const refresh = () => {
    if (outdated) void check();
    else {
      void loadMachines();
      if (withNodes) void loadNodes();
    }
  };

  return {
    nodesQuery, machinesQuery, machines, refresh, loading, error,
    busy: outdated ? loading : listsBusy,
    version: outdated && !loading && !error ? result.version : undefined,
  };
}
