import { createContext, useContext, useEffect, useMemo, type ReactNode } from 'react';
import { useQuery } from '@tanstack/react-query';
import { useLocation } from 'react-router-dom';
import { useTranslation } from 'react-i18next';
import { toast } from 'sonner';
import { pluginList } from './cache';
import { pluginLocation, pluginMenus, type PluginLocation, type PluginMenu } from './registry';

interface Navigation {
  menus: PluginMenu[];
  current: PluginLocation;
  loading: boolean;
  failed: boolean;
  retry: () => void;
}

const Context = createContext<Navigation | null>(null);

export function PluginNavigation({ children }: { children: ReactNode }) {
  const { t } = useTranslation();
  const query = useQuery(pluginList());
  const { pathname } = useLocation();
  const menus = useMemo(() => pluginMenus(query.data ?? []), [query.data]);
  const current = useMemo(
    () => pluginLocation(pathname, query.data ?? [], menus),
    [pathname, query.data, menus],
  );
  const refreshing = current.error === 'refreshing';
  const { isError, refetch } = query;
  const builtIn = !pathname.startsWith('/plugins/') && pathname !== '/config/plugin';
  useEffect(() => {
    if (!isError || !builtIn) return;
    const id = toast.error(t('plugin.listError'), {
      id: 'plugin-list-error',
      action: { label: t('common.refresh'), onClick: () => void refetch() },
    });
    return () => { toast.dismiss(id); };
  }, [isError, builtIn, refetch, t]);
  return (
    <Context.Provider value={{
      menus, current,
      loading: query.isPending || (refreshing && !query.isError),
      failed: query.isError,
      retry: () => void query.refetch(),
    }}>
      {children}
    </Context.Provider>
  );
}

export function usePluginNavigation() {
  const value = useContext(Context);
  if (!value) throw new Error('Missing admin layout');
  return value;
}
