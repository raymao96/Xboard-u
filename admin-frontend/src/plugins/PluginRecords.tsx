import { useEffect, useRef, useState } from 'react';
import { useMutationState, useQuery, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { ArrowDown, ArrowUp, ArrowUpDown, Pencil, Plus, RefreshCw, Search, Trash2 } from 'lucide-react';
import { fetchPluginRecords } from '@/api/pluginCrud';
import { DataTablePagination } from '@/components/shared/DataTablePagination';
import { Badge, type BadgeProps } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Skeleton } from '@/components/ui/skeleton';
import { ApiError } from '@/lib/api';
import { cn } from '@/lib/utils';
import { canOpenRecord, recordWrites } from './cache';
import { switchValue } from './fields';
import { RecordDialog } from './RecordDialog';
import { pluginDate, rowPermissions, type ListParams, type RecordAction } from './records';
import type { CrudPage, PluginColumn } from './registry';

const variants = new Set(['default', 'secondary', 'destructive', 'outline', 'success']);

function Cell({ column, value }: { column: PluginColumn; value: unknown }) {
  const { t } = useTranslation();
  if (column.type === 'datetime') return pluginDate(value);
  if (value == null || value === '') return '—';
  if (column.type === 'boolean') {
    const flag = switchValue(value);
    if (flag !== undefined) return (
      <Badge variant={flag ? 'success' : 'secondary'}>{t(flag ? 'plugin.yes' : 'plugin.no')}</Badge>
    );
  }
  if (column.type === 'tag') {
    const option = column.options?.find((item) => item.value === value);
    if (option) {
      const variant = variants.has(option.variant ?? '') ? option.variant as BadgeProps['variant'] : 'secondary';
      return <Badge variant={variant}>{option.label}</Badge>;
    }
  }
  return typeof value === 'object' ? JSON.stringify(value) : String(value);
}

interface Props {
  code: string;
  page: CrudPage;
  url: string;
}

export function PluginRecords({ code, page, url }: Props) {
  const { t } = useTranslation();
  const group = ['plugin-crud', code, url] as const;
  const client = useQueryClient();
  const pending = useMutationState({
    filters: { mutationKey: recordWrites(group, page.id), status: 'pending' },
    select: (mutation) => mutation.options.mutationKey?.at(-1),
  });
  const [params, setParams] = useState<ListParams>({ current: 1, pageSize: 20 });
  const [search, setSearch] = useState('');
  const [saved, setSaved] = useState(false);
  const [dialog, setDialog] = useState<{ action: RecordAction; id: number }>();
  const serial = useRef(0);
  const searchable = page.columns.some((column) => column.searchable);
  const showActions = page.edit || Boolean(page.remove);
  const query = useQuery({
    queryKey: [...group, params],
    queryFn: ({ signal }) => fetchPluginRecords(url, params, signal),
    retry: false,
  });
  const rows = query.data?.rows ?? [];
  const permissions = rowPermissions(page, rows);
  const busy = (row: Record<string, unknown>) => !!page.id && pending.includes(row[page.id]);
  const ready = query.isSuccess && !query.isFetching && !query.isPaused;
  const total = query.data?.total ?? 0;
  const lastPage = Math.max(1, Math.ceil(total / params.pageSize));

  useEffect(() => {
    if (ready && params.current > lastPage) {
      setParams((current) => current === params ? { ...params, current: lastPage } : current);
    }
  }, [ready, params, lastPage]);

  function change(next: Partial<ListParams>) {
    setSaved(false);
    setParams((old) => ({ ...old, current: 1, ...next }));
  }

  function filter() {
    const value = search.trim() || undefined;
    if (value !== params.search) change({ search: value });
  }

  function sort(column: PluginColumn) {
    const order = column.key === params.sort_field ? params.sort_order : undefined;
    if (order === 'desc') change({ sort_field: undefined, sort_order: undefined });
    else change({ sort_field: column.key, sort_order: order === 'asc' ? 'desc' : 'asc' });
  }

  function open(action: RecordAction) {
    if (!ready) return;
    if (action.kind !== 'create' && !canOpenRecord(client, group, params, page.id, action.row)) return;
    setDialog({ action, id: ++serial.current });
  }

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        {searchable && (
          <form className="flex w-full gap-2 sm:max-w-sm" onSubmit={(e) => { e.preventDefault(); filter(); }}>
            <Input type="search" value={search} placeholder={t('plugin.search')}
              onChange={(e) => {
                setSearch(e.target.value);
                if (!e.target.value && params.search) change({ search: undefined });
              }} />
            <Button type="submit" variant="outline" size="icon" aria-label={t('plugin.search')}>
              <Search className="h-4 w-4" />
            </Button>
          </form>
        )}
        <div className="ml-auto flex gap-2">
          <Button variant="outline" size="icon" aria-label={t('common.refresh')}
            disabled={query.isFetching} onClick={() => void query.refetch()}>
            <RefreshCw className="h-4 w-4" />
          </Button>
          {page.create && (
            <Button disabled={!ready} onClick={() => open({ kind: 'create' })}>
              <Plus className="h-4 w-4" />{t('plugin.create')}
            </Button>
          )}
        </div>
      </div>

      {(query.isError || query.isPaused) && (
        <div className="flex flex-wrap items-center gap-3" role="alert">
          <p className="text-sm text-destructive">
            {saved ? t('plugin.staleAfterSave') : t('plugin.fetchError')}
            {query.error instanceof ApiError && query.error.status === 422 && ' ' + query.error.message}
          </p>
          <Button variant="outline" size="sm" onClick={() => void query.refetch()}>
            {t('common.refresh')}
          </Button>
        </div>
      )}
      {(query.isError || query.isPaused) && !query.data && params.pageSize !== 20 && (
        <Button variant="outline" size="sm" onClick={() => change({ pageSize: 20 })}>
          {t('table.perPage')} · 20
        </Button>
      )}
      {query.isLoading ? <Skeleton className="h-64 w-full" /> : query.data && (
        <Card className="overflow-hidden">
          <div className="overflow-x-auto">
            <table className="w-full text-left text-sm max-md:block" aria-label={page.title} aria-busy={query.isFetching}>
              <thead className={cn('border-b bg-muted/40 text-muted-foreground max-md:block',
                !page.columns.some((column) => column.sortable) && 'max-md:hidden')}>
                <tr className="max-md:flex max-md:flex-wrap">
                  {page.columns.map((column) => {
                    const order = column.key === params.sort_field ? params.sort_order : undefined;
                    const Icon = order === 'asc' ? ArrowUp : order === 'desc' ? ArrowDown : ArrowUpDown;
                    return (
                      <th key={column.key} className={cn('whitespace-nowrap px-4 py-3 font-medium max-md:!w-auto',
                        !column.sortable && 'max-md:hidden')}
                        style={{ width: column.width }}
                        aria-sort={order === 'asc' ? 'ascending' : order === 'desc' ? 'descending' : undefined}>
                        {column.sortable ? (
                          <button type="button" className="inline-flex cursor-pointer items-center gap-1.5"
                            onClick={() => sort(column)}>
                            {column.title}<Icon className="h-3.5 w-3.5" />
                          </button>
                        ) : column.title}
                      </th>
                    );
                  })}
                  {showActions && <th className="sticky right-0 bg-card px-4 py-3 text-right font-medium max-md:hidden">{t('common.actions')}</th>}
                </tr>
              </thead>
              <tbody className="divide-y max-md:block">
                {!rows.length && (
                  <tr className="max-md:block"><td colSpan={page.columns.length + Number(showActions)}
                    className="py-12 text-center text-muted-foreground max-md:block">{t('plugin.emptyList')}</td></tr>
                )}
                {rows.map((row, index) => (
                  <tr key={index} className="hover:bg-muted/30 max-md:block max-md:py-2">
                    {page.columns.map((column) => (
                      <td key={column.key} className="px-4 py-3 max-md:flex max-md:items-baseline max-md:justify-between max-md:gap-4 max-md:py-1.5 md:max-w-md">
                        <span className="max-w-[40%] break-words text-muted-foreground md:hidden">{column.title}</span>
                        <div className="min-w-0 whitespace-pre-wrap break-words max-md:text-right">
                          <Cell column={column} value={Object.hasOwn(row, column.key) ? row[column.key] : null} />
                        </div>
                      </td>
                    ))}
                    {showActions && (
                      <td className="bg-card/95 px-3 py-1.5 text-right backdrop-blur-sm max-md:block md:sticky md:right-0 md:border-l">
                        <div className="flex justify-end gap-1">
                          {page.edit && (
                            <Button size="icon" variant="ghost" aria-label={t('common.edit')}
                              title={t(busy(row) ? 'plugin.recordBusy' : permissions[index].edit ? 'common.edit' : 'plugin.invalidRow')}
                              disabled={!ready || busy(row) || !permissions[index].edit}
                              onClick={() => open({ kind: 'edit', row })}>
                              <Pencil className="h-4 w-4" />
                            </Button>
                          )}
                          {page.remove && (
                            <Button size="icon" variant="ghost" aria-label={t('common.delete')}
                              title={t(busy(row) ? 'plugin.recordBusy' : permissions[index].remove ? 'common.delete' : 'plugin.invalidRow')}
                              disabled={!ready || busy(row) || !permissions[index].remove}
                              onClick={() => open({ kind: 'delete', row })}>
                              <Trash2 className="h-4 w-4 text-destructive" />
                            </Button>
                          )}
                        </div>
                      </td>
                    )}
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          <DataTablePagination
            total={total}
            page={params.current}
            pageSize={params.pageSize}
            onPageChange={(current) => change({ current })}
            onPageSizeChange={(pageSize) => change({ pageSize })}
          />
        </Card>
      )}
      {dialog && (
        <RecordDialog
          key={dialog.id} group={group} action={dialog.action} page={page} listReady={ready}
          onClose={() => setDialog(undefined)}
          onSuccess={() => { setSaved(true); setDialog(undefined); }}
        />
      )}
    </div>
  );
}
