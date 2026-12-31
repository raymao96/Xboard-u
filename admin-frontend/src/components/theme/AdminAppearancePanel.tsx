/* JSON admin appearance is paused together with its tab in ThemeConfigPage.
import { useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { Check, Loader2, Moon, Palette, RotateCcw, Sun, Trash2, Upload } from 'lucide-react';
import { appearancesKey, getAppearances, type AppearanceAction, type AppearanceCard, type Swatches } from '@/api/theme';
import { ConfirmDialog } from '@/components/shared/ConfirmDialog';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Skeleton } from '@/components/ui/skeleton';
import { ApiError } from '@/lib/api';
import { cn } from '@/lib/utils';

const samples = ['primary', 'background', 'sidebar', 'card'] as const;

function Colors({ mode, colors }: { mode: 'light' | 'dark'; colors?: Swatches }) {
  const { t } = useTranslation();
  const Icon = mode === 'light' ? Sun : Moon;
  const present = samples.filter((key) => colors?.[key]);
  return (
    <div className="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
      <span className="flex min-w-14 items-center gap-1.5"><Icon size={14} />{t('appearance.' + mode)}</span>
      {present.length > 0 && (
        <div className="flex gap-1.5">
          {samples.map((key) => {
            const color = colors?.[key];
            const label = t('appearance.' + key) + ' · ' + (color ?? t('appearance.inherit'));
            return (
              <span key={key} title={label} aria-label={label} role="img"
                className={cn('h-5 w-7 rounded-sm border border-foreground/20', !color && 'border-dashed')}
                style={{ backgroundColor: color }} />
            );
          })}
        </div>
      )}
      {present.length < samples.length && <span>{t(present.length ? 'appearance.partial' : 'appearance.inherit')}</span>}
    </div>
  );
}

interface Props {
  pending: boolean;
  submit: (action: AppearanceAction) => void;
}

export function AdminAppearancePanel({ pending, submit }: Props) {
  const { t } = useTranslation();
  const client = useQueryClient();
  const fileInput = useRef<HTMLInputElement>(null);
  const [deleting, setDeleting] = useState<AppearanceCard | null>(null);
  const query = useQuery({
    queryKey: appearancesKey,
    queryFn: ({ signal }) => getAppearances(signal),
    retry: false,
    staleTime: 0,
  });
  const { data } = query;
  const blocked = query.isError || query.isPaused;
  const ready = query.isSuccess && query.fetchStatus === 'idle'
    && !client.getQueryState(appearancesKey)?.isInvalidated && !data?.saved;
  const disabled = pending || !ready;
  const issue = query.isPaused
    ? t(data?.saved ? 'appearance.savedOffline' : 'appearance.offline')
    : data?.saved ? t('appearance.savedError')
      : query.error instanceof ApiError ? query.error.message : t('appearance.readError');

  return (
    <div className="space-y-5">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <p className="text-sm text-muted-foreground">{t('appearance.subtitle')}</p>
        <input ref={fileInput} type="file" accept=".json" className="hidden" disabled={disabled}
          onChange={(event) => {
            const file = event.target.files?.[0];
            if (file) submit({ kind: 'upload', file });
            event.target.value = '';
          }} />
        <Button disabled={disabled} onClick={() => fileInput.current?.click()}>
          {pending ? <Loader2 className="animate-spin" /> : <Upload />}
          {t('appearance.upload')}
        </Button>
      </div>
      {blocked ? (
        <Card>
          <CardContent className="flex flex-wrap items-center justify-between gap-3 p-5">
            <p role="alert" className="text-sm text-destructive">{issue}</p>
            <Button variant="outline" size="sm" onClick={() => void query.refetch()} disabled={query.isFetching}>
              <RotateCcw />{t('common.refresh')}
            </Button>
          </CardContent>
        </Card>
      ) : !ready || !data ? (
        <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-3" aria-busy="true">
          <Skeleton className="h-64" /><Skeleton className="h-64" />
        </div>
      ) : (
        <>
          {data.invalid.length > 0 && (
            <p role="alert" className="break-words text-sm text-destructive">
              {t('appearance.invalid', { ids: data.invalid.join(', ') })}
            </p>
          )}
          {data.active === null && <p role="alert" className="text-sm text-destructive">{t('appearance.missing')}</p>}
          <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
            {data.themes.map((theme) => {
              const builtIn = theme.id === 'default';
              const active = theme.id === data.active;
              const meta = [theme.id, theme.version && 'v' + theme.version, theme.author].filter(Boolean).join(' · ');
              return (
                <Card key={theme.id} className={cn('flex flex-col', active && 'border-ring')}>
                  <CardHeader className="gap-1">
                    <div className="flex flex-wrap items-start justify-between gap-2">
                      <CardTitle className="min-w-0 break-words text-base">
                        {builtIn ? t('appearance.default') : theme.name}
                      </CardTitle>
                      {active && <Badge variant="success" className="gap-1"><Check size={14} />{t('themePage.active')}</Badge>}
                    </div>
                    <p className="break-words text-xs text-muted-foreground">{builtIn ? t('themePage.system') : meta}</p>
                    {(builtIn || theme.description) && (
                      <CardDescription className="break-words">{builtIn ? t('appearance.builtIn') : theme.description}</CardDescription>
                    )}
                  </CardHeader>
                  <CardContent className="mt-auto space-y-3">
                    <Colors mode="light" colors={theme.light} />
                    <Colors mode="dark" colors={theme.dark} />
                  </CardContent>
                  <div className="flex min-h-16 flex-wrap items-center gap-2 border-t px-6 py-3">
                    {active ? (
                      <span className="inline-flex items-center gap-2 text-xs text-muted-foreground">
                        <Palette size={15} />{t('appearance.inUse')}
                      </span>
                    ) : (
                      <>
                        <Button size="sm" disabled={disabled} variant={builtIn ? 'outline' : 'default'}
                          onClick={() => submit({ kind: 'activate', id: theme.id })}>
                          {builtIn && <RotateCcw />}{t(builtIn ? 'appearance.restore' : 'themePage.activate')}
                        </Button>
                        {!builtIn && (
                          <Button variant="ghost" size="sm" disabled={disabled} className="ml-auto text-destructive"
                            onClick={() => setDeleting(theme)}>
                            <Trash2 />{t('common.delete')}
                          </Button>
                        )}
                      </>
                    )}
                  </div>
                </Card>
              );
            })}
          </div>
        </>
      )}
      <ConfirmDialog
        open={!!deleting && ready && !!data && data.themes.includes(deleting) && deleting.id !== data.active}
        onOpenChange={(open) => !open && setDeleting(null)}
        title={t('themePage.deleteTitle')}
        description={t('themePage.deleteDesc', { name: deleting?.name ?? '' })}
        loading={disabled}
        onConfirm={() => {
          if (deleting) submit({ kind: 'delete', id: deleting.id });
          setDeleting(null);
        }}
      />
    </div>
  );
}
*/
