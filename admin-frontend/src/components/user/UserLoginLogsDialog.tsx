import { useEffect, useState, useSyncExternalStore } from 'react';
import { useQuery } from '@tanstack/react-query';
import { AlertTriangle, Copy, RefreshCw, RotateCcw, Search, ShieldCheck } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { fetchUserLoginLogs, type UserRecord } from '@/api/user';
import { DataTablePagination } from '@/components/shared/DataTablePagination';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Skeleton } from '@/components/ui/skeleton';
import { copyText } from '@/lib/clipboard';
import {
  formatIpLocation,
  getIpLocationVersion,
  preloadIpLocationConverter,
  subscribeIpLocationReady,
} from '@/lib/ipLocation';
import { cn } from '@/lib/utils';

export type UserLoginLogsTarget = Pick<UserRecord, 'id' | 'email'>;

interface UserLoginLogsDialogProps {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  user: UserLoginLogsTarget | null;
}

function formatLoginTime(ts: number): string {
  const num = Number(ts);
  if (!Number.isFinite(num) || num <= 0) return '—';
  const d = new Date(num > 1e12 ? num : num * 1000);
  if (Number.isNaN(d.getTime())) return '—';
  const pad = (n: number) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(d.getHours())}:${pad(d.getMinutes())}:${pad(d.getSeconds())}`;
}

/** Modal displaying a user's paginated login audit logs with IP filter and region/ISP formatting. */
export function UserLoginLogsDialog({
  open,
  onOpenChange,
  user,
}: UserLoginLogsDialogProps) {
  const { t, i18n } = useTranslation();
  useSyncExternalStore(subscribeIpLocationReady, getIpLocationVersion);
  const [page, setPage] = useState(1);
  const [pageSize, setPageSize] = useState(10);
  const [ipInput, setIpInput] = useState('');
  const [ipFilter, setIpFilter] = useState('');

  useEffect(() => {
    setPage(1);
    setIpInput('');
    setIpFilter('');
  }, [user?.id, open]);

  const logsQuery = useQuery({
    queryKey: ['admin-user-login-logs', user?.id, page, pageSize, ipFilter, i18n.language],
    queryFn: async () => {
      const [logs] = await Promise.all([
        fetchUserLoginLogs({
          user_id: user!.id,
          page,
          pageSize,
          ip: ipFilter || undefined,
          lang: i18n.language,
        }),
        preloadIpLocationConverter(i18n.language).catch(() => {}),
      ]);
      return logs;
    },
    enabled: open && Boolean(user?.id),
  });

  const records = logsQuery.data?.data ?? [];
  const total = logsQuery.data?.total ?? 0;
  const isRefreshing = logsQuery.isFetching;

  const handleSearch = (e: React.FormEvent) => {
    e.preventDefault();
    setPage(1);
    setIpFilter(ipInput.trim());
  };

  const handleReset = () => {
    setIpInput('');
    setIpFilter('');
    setPage(1);
  };

  const getLoginTypeLabel = (loginType: string): string => {
    switch (loginType) {
      case 'quick_login':
        return t('userManage.loginLogs.types.quick_login');
      case 'register':
        return t('userManage.loginLogs.types.register');
      default:
        return t('userManage.loginLogs.types.password');
    }
  };

  const getLoginTypeVariant = (
    loginType: string,
  ): 'default' | 'secondary' | 'outline' => {
    if (loginType === 'register') return 'default';
    if (loginType === 'quick_login') return 'secondary';
    return 'outline';
  };

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent className="flex max-h-[85vh] max-w-4xl flex-col gap-4 overflow-hidden">
        <DialogHeader className="pr-8">
          <div className="flex items-start justify-between gap-3">
            <div className="min-w-0 space-y-1">
              <DialogTitle>{t('userManage.loginLogs.title')}</DialogTitle>
              {user && (
                <DialogDescription className="truncate font-mono text-xs">
                  {t('userManage.loginLogs.subtitle', {
                    id: user.id,
                    email: user.email,
                  })}
                </DialogDescription>
              )}
            </div>
            <Button
              type="button"
              variant="outline"
              size="sm"
              className="h-8 shrink-0 gap-1.5"
              onClick={() => void logsQuery.refetch()}
              disabled={isRefreshing}
            >
              <RefreshCw className={cn('h-3.5 w-3.5', isRefreshing && 'animate-spin')} />
              {t('common.refresh')}
            </Button>
          </div>
        </DialogHeader>

        <form onSubmit={handleSearch} className="flex flex-wrap items-center gap-2">
          <div className="relative flex-1 min-w-[200px]">
            <Search className="pointer-events-none absolute left-2.5 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-muted-foreground" />
            <Input
              value={ipInput}
              onChange={(e) => setIpInput(e.target.value)}
              placeholder={t('userManage.loginLogs.ipPlaceholder')}
              className="h-8 pl-8 font-mono text-xs"
            />
          </div>
          <Button type="submit" size="sm" className="h-8">
            {t('userManage.loginLogs.search')}
          </Button>
          {(ipInput || ipFilter) && (
            <Button
              type="button"
              variant="outline"
              size="sm"
              className="h-8 gap-1.5"
              onClick={handleReset}
            >
              <RotateCcw className="h-3.5 w-3.5" />
              {t('userManage.loginLogs.reset')}
            </Button>
          )}
        </form>

        <div className="flex-1 overflow-auto rounded-lg border">
          {logsQuery.isLoading ? (
            <div className="space-y-2 p-4">
              {Array.from({ length: 4 }).map((_, i) => (
                <Skeleton key={i} className="h-10 w-full" />
              ))}
            </div>
          ) : logsQuery.isError ? (
            <div className="flex flex-col items-center justify-center gap-3 py-14 text-sm text-muted-foreground">
              <AlertTriangle className="h-8 w-8 text-destructive/70" />
              <span>{t('userManage.loginLogs.loadError')}</span>
              <Button
                type="button"
                variant="outline"
                size="sm"
                className="h-8 gap-1.5"
                onClick={() => void logsQuery.refetch()}
                disabled={isRefreshing}
              >
                <RefreshCw className={cn('h-3.5 w-3.5', isRefreshing && 'animate-spin')} />
                {t('userManage.loginLogs.retry')}
              </Button>
            </div>
          ) : records.length === 0 ? (
            <div className="flex flex-col items-center justify-center gap-2 py-14 text-sm text-muted-foreground">
              <ShieldCheck className="h-8 w-8 opacity-40" />
              <span>{t('userManage.loginLogs.empty')}</span>
            </div>
          ) : (
            <table className="w-full min-w-[680px] text-sm">
              <thead className="sticky top-0 border-b bg-muted/60 text-left text-xs text-muted-foreground backdrop-blur-sm">
                <tr>
                  <th className="whitespace-nowrap px-4 py-2.5 font-medium">
                    {t('userManage.loginLogs.time')}
                  </th>
                  <th className="whitespace-nowrap px-4 py-2.5 font-medium">
                    {t('userManage.loginLogs.location')}
                  </th>
                  <th className="whitespace-nowrap px-4 py-2.5 font-medium">
                    {t('userManage.loginLogs.device')}
                  </th>
                  <th className="whitespace-nowrap px-4 py-2.5 text-right font-medium">
                    {t('userManage.loginLogs.loginType')}
                  </th>
                </tr>
              </thead>
              <tbody className="divide-y">
                {records.map((row) => {
                  const formattedLocation = formatIpLocation(row.ip_location, i18n.language);
                  const displayIp = row.ip || '—';
                  return (
                    <tr key={row.id} className="hover:bg-muted/30">
                      <td className="whitespace-nowrap px-4 py-2.5 font-mono text-xs text-muted-foreground">
                        {formatLoginTime(row.created_at)}
                      </td>
                      <td className="px-4 py-2.5">
                        <div className="flex items-center gap-2">
                          <div className="min-w-0">
                            <div className="flex flex-wrap items-center gap-x-2 gap-y-0.5 text-xs">
                              {formattedLocation && (
                                <span className="font-medium text-foreground">
                                  {formattedLocation}
                                </span>
                              )}
                              <span className="font-mono text-foreground/90">
                                {displayIp}
                              </span>
                            </div>
                            {row.ip_subnet && (
                              <div className="mt-0.5 font-mono text-[11px] text-muted-foreground">
                                {t('userManage.loginLogs.subnet')}: {row.ip_subnet}
                              </div>
                            )}
                          </div>
                          {row.ip && (
                            <Button
                              type="button"
                              variant="ghost"
                              size="icon"
                              className="h-6 w-6 shrink-0 text-muted-foreground hover:text-foreground"
                              title={t('userManage.loginLogs.copyIp')}
                              aria-label={t('userManage.loginLogs.copyIp')}
                              onClick={() => void copyText(row.ip)}
                            >
                              <Copy className="h-3 w-3" />
                            </Button>
                          )}
                        </div>
                      </td>
                      <td
                        className="max-w-[260px] truncate px-4 py-2.5 text-xs"
                        title={row.user_agent || undefined}
                      >
                        {row.device_summary || row.user_agent || '—'}
                      </td>
                      <td className="whitespace-nowrap px-4 py-2.5 text-right">
                        <Badge variant={getLoginTypeVariant(row.login_type)}>
                          {getLoginTypeLabel(row.login_type)}
                        </Badge>
                      </td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          )}
        </div>

        {total > 0 && (
          <DataTablePagination
            total={total}
            page={page}
            pageSize={pageSize}
            pageSizeOptions={[10, 20, 50]}
            onPageChange={setPage}
            onPageSizeChange={(size) => {
              setPageSize(size);
              setPage(1);
            }}
          />
        )}
      </DialogContent>
    </Dialog>
  );
}
