import { useLayoutEffect, useRef, useState } from 'react';
import { useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { Loader2 } from 'lucide-react';
import { toast } from 'sonner';
import { writePluginRecord } from '@/api/pluginCrud';
import { DynamicConfigFields } from '@/components/shared/DynamicConfigFields';
import { Button } from '@/components/ui/button';
import {
  Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle,
} from '@/components/ui/dialog';
import { canSend, refreshPluginQueries, runRecordWrite } from './cache';
import { fieldValues, invalidField } from './fields';
import { recordBody, type RecordAction } from './records';
import type { CrudPage } from './registry';

interface Props {
  action: RecordAction;
  page: CrudPage;
  group: readonly string[];
  listReady: boolean;
  onClose: () => void;
  onSuccess: () => void;
}

export function RecordDialog({ action, page, group, listReady, onClose, onSuccess }: Props) {
  const { t } = useTranslation();
  const client = useQueryClient();
  const mounted = useRef(false);
  const sending = useRef(false);
  const [pending, setPending] = useState(false);
  const [unknown, setUnknown] = useState(false);
  const [message, setMessage] = useState('');
  const [values, setValues] = useState(() =>
    fieldValues(page.form, action.kind === 'edit' ? action.row : undefined));
  const deleting = action.kind === 'delete';
  const endpoint = deleting ? page.remove : page.save;
  const title = t(deleting ? 'common.delete' : action.kind === 'edit' ? 'common.edit' : 'plugin.create');

  useLayoutEffect(() => {
    mounted.current = true;
    return () => { mounted.current = false; };
  }, []);

  function refresh() {
    return refreshPluginQueries(client, group);
  }

  async function submit() {
    if (sending.current || !endpoint || (unknown && !listReady)) return;
    const field = !deleting && invalidField(page.form, values);
    if (field) return setMessage(t('plugin.invalidField', { field }));
    if (!canSend()) return setMessage(t('plugin.offline'));
    const body = recordBody(action, page.id, page.form, values);
    if (!body) return setMessage(t('plugin.invalidRow'));

    sending.current = true;
    setPending(true);
    setMessage('');
    try {
      const id = action.kind === 'create' ? undefined : body[page.id!];
      await runRecordWrite(client, group, page.id, id, async () => {
        const response = await writePluginRecord(endpoint, body);
        if (mounted.current) {
          if (response.result === 'success') {
            toast.success(t(deleting ? 'common.deleteSuccess' : 'common.saveSuccess'));
            onSuccess();
          } else if (response.result === 'unknown') {
            setUnknown(true);
          } else {
            setUnknown(false);
            setMessage(response.message || t('plugin.rejected'));
          }
        }
        return response;
      });
    } finally {
      sending.current = false;
      if (mounted.current) setPending(false);
    }
  }

  return (
    <Dialog open onOpenChange={(open) => !open && onClose()}>
      <DialogContent className="max-h-[85vh] max-w-xl overflow-y-auto">
        <DialogHeader>
          <DialogTitle>{title}</DialogTitle>
          <DialogDescription>
            {deleting ? t('plugin.confirmRemove', { id: String(action.row[page.id!]) }) : page.title}
          </DialogDescription>
        </DialogHeader>
        <form className="min-w-0 space-y-4" onSubmit={(e) => { e.preventDefault(); void submit(); }}>
          {!deleting && (
            <DynamicConfigFields
              plugin
              disabled={pending}
              schema={page.form}
              values={values}
              onChange={(key, value) => setValues((prev) => ({ ...prev, [key]: value }))}
            />
          )}
          {message && <p role="alert" className="text-sm text-destructive">{message}</p>}
          {unknown && (
            <div className="space-y-2">
              <p role="alert" className="text-sm">{t('plugin.unknownResult')}</p>
              <Button type="button" variant="outline" disabled={pending} onClick={() => void refresh()}>
                {t('common.refresh')}
              </Button>
            </div>
          )}
          <div className="flex justify-end gap-2">
            <Button type="button" variant="outline" onClick={onClose}>{t('common.cancel')}</Button>
            <Button type="submit" variant={deleting ? 'destructive' : 'default'}
              disabled={pending || (unknown && !listReady)}>
              {pending && <Loader2 className="h-4 w-4 animate-spin" />}
              {t(deleting ? 'common.confirm' : 'common.save')}
            </Button>
          </div>
        </form>
      </DialogContent>
    </Dialog>
  );
}
