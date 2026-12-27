import { useEffect, useLayoutEffect, useRef, useState } from 'react';
import { useQueryClient, type QueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { Loader2 } from 'lucide-react';
import { toast } from 'sonner';
import { getPluginConfig, updatePluginConfig, type PluginItem } from '@/api/plugin';
import { DynamicConfigFields } from '@/components/shared/DynamicConfigFields';
import { Button } from '@/components/ui/button';
import {
  Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle,
} from '@/components/ui/dialog';
import { Skeleton } from '@/components/ui/skeleton';
import { afterConfigSave, canSend, pluginList } from './cache';
import { fieldValues, hasFields, invalidField, sameKeys, validFields, type FieldMap, type Values } from './fields';

// Closing a dialog only detaches its view. An in-flight full replacement still owns this code.
const saves = new Map<string, Promise<void>>();

async function readFields(client: QueryClient, plugin: PluginItem, signal: AbortSignal) {
  const pending = saves.get(plugin.code);
  if (pending) await pending.catch(() => undefined);
  signal.throwIfAborted();
  let expected = plugin.config;
  let fields = await getPluginConfig(plugin.code, signal);
  signal.throwIfAborted();
  if (hasFields(expected) && hasFields(fields) && !sameKeys(expected, fields)) {
    const plugins = await client.fetchQuery({ ...pluginList(), staleTime: 0, retry: false });
    signal.throwIfAborted();
    const latest = plugins.find((item) => item?.code === plugin.code && item.is_installed);
    if (!latest || !hasFields(latest.config)) return;
    expected = latest.config;
    fields = await getPluginConfig(plugin.code, signal);
  }
  if (hasFields(expected) && validFields(fields, true) && sameKeys(expected, fields)) return fields;
}

export function PluginConfigDialog({ plugin, onClose }: { plugin: PluginItem; onClose: () => void }) {
  const { t } = useTranslation();
  const client = useQueryClient();
  const mounted = useRef(false);
  const [attempt, setAttempt] = useState(0);
  const [schema, setSchema] = useState<FieldMap>();
  const [values, setValues] = useState<Values>({});
  const [error, setError] = useState(false);
  const [saving, setSaving] = useState(false);

  useLayoutEffect(() => {
    mounted.current = true;
    return () => { mounted.current = false; };
  }, []);

  useEffect(() => {
    const controller = new AbortController();
    const signal = controller.signal;
    setError(false);
    setSchema(undefined);
    setValues({});
    void readFields(client, plugin, signal).then((fields) => {
      if (signal.aborted) return;
      if (!fields) return setError(true);
      setValues(fieldValues(fields));
      setSchema(fields);
    }).catch(() => {
      if (!signal.aborted) setError(true);
    });
    return () => controller.abort();
  }, [attempt, client, plugin]);

  async function save() {
    const code = plugin.code;
    if (!schema || error || saves.has(code) || !sameKeys(schema, values)) return;
    const field = invalidField(schema, values);
    if (field) return toast.error(t('plugin.invalidField', { field }));
    if (!canSend()) return toast.error(t('plugin.offline'));

    setSaving(true);
    const pending = updatePluginConfig(code, values);
    saves.set(code, pending);
    try {
      await pending;
      void afterConfigSave(client, code);
      if (mounted.current) {
        toast.success(t('common.saveSuccess'));
        onClose();
      }
    } catch (e) {
      if (mounted.current) toast.error(e instanceof Error ? e.message : t('http.unknownError'));
    } finally {
      saves.delete(code);
      if (mounted.current) setSaving(false);
    }
  }

  return (
    <Dialog open onOpenChange={(open) => !open && onClose()}>
      <DialogContent className="max-h-[85vh] max-w-xl overflow-y-auto">
        <DialogHeader>
          <DialogTitle>{plugin.name}</DialogTitle>
          <DialogDescription>{t('plugin.configDesc')}</DialogDescription>
        </DialogHeader>
        <form className="min-w-0 space-y-4" onSubmit={(e) => { e.preventDefault(); void save(); }}>
          {error ? (
            <div className="space-y-3">
              <p role="alert" className="text-sm text-destructive">{t('plugin.configError')}</p>
              <Button type="button" variant="outline" onClick={() => setAttempt((n) => n + 1)}>
                {t('common.refresh')}
              </Button>
            </div>
          ) : schema ? (
            <DynamicConfigFields
              plugin
              disabled={saving}
              schema={schema}
              values={values}
              onChange={(key, value) => setValues((prev) => ({ ...prev, [key]: value }))}
            />
          ) : <Skeleton className="h-40 w-full" />}
          <div className="flex justify-end gap-2 pt-2">
            <Button type="button" variant="outline" onClick={onClose}>{t('common.cancel')}</Button>
            <Button type="submit" disabled={!schema || saving || error}>
              {saving && <Loader2 className="h-4 w-4 animate-spin" />}
              {t('common.save')}
            </Button>
          </div>
        </form>
      </DialogContent>
    </Dialog>
  );
}
