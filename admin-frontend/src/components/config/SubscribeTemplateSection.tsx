import { useState } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { Trans, useTranslation } from 'react-i18next';
import { Loader2, Save } from 'lucide-react';
import { toast } from 'sonner';
import { saveConfig, type ConfigMappings } from '@/api/config';
import { CodeEditor, type CodeLanguage } from '@/components/shared/CodeEditor';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import type { TemplateToolKind } from '@/lib/templateTools';

type TemplateKey = keyof ConfigMappings['subscribe_template'];

const TEMPLATE_DEFS: Array<{
  name: keyof ConfigMappings['subscribe_template_meta'];
  label: string;
  language: CodeLanguage;
  tools: TemplateToolKind;
}> = [
  { name: 'singbox', label: 'sing-box', language: 'json', tools: 'singbox' },
  { name: 'clash', label: 'Clash', language: 'yaml', tools: 'clash' },
  { name: 'clashmeta', label: 'Clash Meta', language: 'yaml', tools: 'clash' },
  { name: 'stash', label: 'Stash', language: 'yaml', tools: 'clash' },
  { name: 'surge', label: 'Surge', language: 'conf', tools: 'conf' },
  { name: 'surfboard', label: 'Surfboard', language: 'surfboard', tools: 'surfboard' },
  { name: 'loon', label: 'Loon', language: 'loon', tools: 'loon' },
];

export function SubscribeTemplateSection({
  initial,
  meta,
}: {
  meta: ConfigMappings['subscribe_template_meta'];
  initial: ConfigMappings['subscribe_template'];
}) {
  const { t, i18n } = useTranslation();
  const docLang = ['zh-CN', 'en-US', 'ru-RU'].includes(i18n.resolvedLanguage ?? '')
    ? i18n.resolvedLanguage
    : 'zh-CN';
  const guideUrl = `https://github.com/Toto0912/Xboard-u/blob/main/docs/subscription-templates/${docLang}.md`;
  const queryClient = useQueryClient();
  const [activeTab, setActiveTab] = useState<TemplateKey>('subscribe_template_singbox');
  const [edits, setEdits] = useState<Partial<Record<TemplateKey, { base: string; value: string | null }>>>({});
  const change = (key: TemplateKey, value: string | null) => {
    setEdits(prev => {
      const next = { ...prev };
      const base = prev[key]?.base ?? initial[key];
      if (value === base) delete next[key];
      else next[key] = { base, value };
      return next;
    });
  };
  const saveMutation = useMutation({
    mutationFn: () => saveConfig(Object.fromEntries(Object.entries(edits).map(([key, edit]) => [key, edit.value]))),
    onSuccess: async () => {
      await queryClient.invalidateQueries({ queryKey: ['admin-config'] });
      setEdits({});
      toast.success(t('common.saveSuccess'));
    },
    onError: (error) => toast.error(error.message),
  });

  return (
    <Card>
      <CardHeader className="flex flex-row flex-wrap items-center justify-between gap-3 space-y-0 border-b px-6 py-4">
        <div>
          <CardTitle className="text-base">{t('config.tabs.subscribe_template')}</CardTitle>
          <CardDescription>
            <Trans i18nKey="config.subscribeTemplateDesc" components={{
              guide: <a href={guideUrl} target="_blank" rel="noopener noreferrer" className="text-primary underline underline-offset-2" />,
            }} />
          </CardDescription>
        </div>
        <Button onClick={() => saveMutation.mutate()} disabled={saveMutation.isPending || !Object.keys(edits).length}>
          {saveMutation.isPending ? (
            <Loader2 className="h-4 w-4 animate-spin" />
          ) : (
            <Save className="h-4 w-4" />
          )}
          {t('common.save')}
        </Button>
      </CardHeader>
      <CardContent className="p-6">
        <Tabs
          value={activeTab}
          onValueChange={(v) => setActiveTab(v as TemplateKey)}
        >
          <TabsList className="flex h-auto flex-wrap justify-start">
            {TEMPLATE_DEFS.map((tpl) => (
              <TabsTrigger key={tpl.name} value={`subscribe_template_${tpl.name}`}>
                {tpl.label}
              </TabsTrigger>
            ))}
          </TabsList>

          {TEMPLATE_DEFS.map((tpl) => {
            const key = `subscribe_template_${tpl.name}` as const;
            const state = meta[tpl.name];
            return (
              <TabsContent key={key} value={key}>
                <div className="mb-2 flex flex-wrap items-center gap-2 text-sm">
                  <span>{t('config.templateState.' + state.source)}</span>
                  {state.error && <span role="alert">{state.error}</span>}
                  <Button type="button" size="sm" variant="outline" disabled={saveMutation.isPending}
                    onClick={() => change(key, null)}>{t('config.templateState.reset')}</Button>
                  {edits[key] && !edits[key]?.value?.trim() && <span>{t('config.templateState.pending')}</span>}
                </div>
                <CodeEditor
                  value={edits[key] ? (edits[key]?.value ?? '') : initial[key] ?? ''}
                  language={tpl.language}
                  height="460px"
                  readOnly={saveMutation.isPending}
                  templateTools={tpl.tools}
                  allowEmpty
                  onChange={(value) => change(key, value)}
                />
              </TabsContent>
            );
          })}
        </Tabs>
      </CardContent>
    </Card>
  );
}
