import { lazy, Suspense } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Skeleton } from '@/components/ui/skeleton';
import { usePluginNavigation } from '@/plugins/PluginNavigation';
import { PluginRecords } from '@/plugins/PluginRecords';

const PluginChart = lazy(() => import('@/plugins/PluginChart'));

export default function PluginPage() {
  const { t } = useTranslation();
  const { loading, failed, current, retry } = usePluginNavigation();
  const { code, path, menu, page, error } = current;
  if (loading) return <Skeleton className="h-36 w-full" />;
  if (error || !code || !path || (!page && !menu)) {
    const message = failed ? 'listError' : error ?? 'notFound';
    return (
      <Card>
        <CardContent className="space-y-3 p-6">
          <p role="alert">{t('plugin.' + message)}</p>
          <Button variant="outline" onClick={retry}>{t('common.refresh')}</Button>
        </CardContent>
      </Card>
    );
  }

  return (
    <div className="space-y-6">
      <div>
        <h1 className="break-words text-2xl font-semibold tracking-tight">{page?.title ?? menu?.title}</h1>
        <p className="whitespace-pre-line break-words text-sm text-muted-foreground">
          {page?.description ?? menu?.description}
        </p>
        {!page && <p className="mt-3 text-sm">{menu?.name}</p>}
      </div>
      {failed && (
        <div role="alert" className="flex items-center gap-3 text-sm text-destructive">
          {t('plugin.listError')}
          <Button variant="outline" size="sm" onClick={retry}>{t('common.refresh')}</Button>
        </div>
      )}
      {page?.issues.map((issue) => (
        <p key={issue} role="alert" className="text-sm text-destructive">
          {t('plugin.issue.' + issue)}
        </p>
      ))}
      {page?.list && (page.chart ? (
        <Suspense fallback={<Skeleton className="h-80 w-full" />}>
          <PluginChart key={code + '/' + path + JSON.stringify(page.chart)} code={code} path={path} url={page.list} spec={page.chart} />
        </Suspense>
      ) : (
        <PluginRecords key={code + '/' + path + JSON.stringify(page)} code={code} page={page} url={page.list} />
      ))}
    </div>
  );
}
