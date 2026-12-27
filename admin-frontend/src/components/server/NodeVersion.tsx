import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import type { AgentVersion } from '@/lib/nodeVersion';
import type { CheckError } from '@/lib/serverQueries';

export function NodeVersion({ version }: { version: AgentVersion }) {
  const { t } = useTranslation();
  if (version === undefined) return null;
  return (
    <div className="mt-0.5 max-w-44 break-all font-mono text-[11px] leading-tight text-muted-foreground">
      {version ?? t('nodeVersion.unreported')}
    </div>
  );
}

export function VersionQueryError({ reason, retry }: {
  reason: CheckError | 'linkedFailed';
  retry: () => void;
}) {
  const { t } = useTranslation();
  return (
    <div role="alert" className="flex items-center justify-center gap-3 p-4 text-sm">
      {t(`nodeVersion.${reason}`)}
      <Button variant="outline" size="sm" onClick={retry}>{t('nodeVersion.retry')}</Button>
    </div>
  );
}
