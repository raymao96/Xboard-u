import { useEffect, useMemo, useRef, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import {
  ArrowUpCircle,
  BookText,
  Download,
  Loader2,
  Plug,
  Search,
  Settings,
  Shield,
  Trash2,
  Upload,
} from 'lucide-react';
import { toast } from 'sonner';
import {
  deletePlugin,
  disablePlugin,
  enablePlugin,
  getPluginTypes,
  installPlugin,
  uninstallPlugin,
  upgradePlugin,
  uploadPlugin,
  type PluginItem,
} from '@/api/plugin';
import { ApiError } from '@/lib/api';
import { ConfirmDialog } from '@/components/shared/ConfirmDialog';
import { usePluginNavigation } from '@/plugins/PluginNavigation';
import { PluginConfigDialog } from '@/plugins/PluginConfigDialog';
import {
  afterPackageChange, afterPluginAction, canSend, pluginList, pluginVersions, watchPluginListFocus,
} from '@/plugins/cache';
import { hasFields } from '@/plugins/fields';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Skeleton } from '@/components/ui/skeleton';
import { Switch } from '@/components/ui/switch';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';

const actions = {
  install: installPlugin, uninstall: uninstallPlugin, enable: enablePlugin,
  disable: disablePlugin, upgrade: upgradePlugin, delete: deletePlugin,
};

type PluginAction = { kind: keyof typeof actions; code: string }
  | { kind: 'upload'; file: File; before?: Map<string, string> };

export default function PluginManagementPage() {
  const { t } = useTranslation();
  const queryClient = useQueryClient();
  const fileInputRef = useRef<HTMLInputElement>(null);

  const [typeFilter, setTypeFilter] = useState('all');
  const [search, setSearch] = useState('');
  const sequence = useRef(0);
  const submitting = useRef(false);
  const [dialog, setDialog] = useState<{ plugin: PluginItem; id: number } | null>(null);
  const [readmePlugin, setReadmePlugin] = useState<PluginItem | null>(null);
  const [confirmAction, setConfirmAction] = useState<{
    type: 'uninstall' | 'delete';
    plugin: PluginItem;
  } | null>(null);

  const typesQuery = useQuery({
    queryKey: ['admin-plugin-types'],
    queryFn: getPluginTypes,
  });

  const pluginsQuery = useQuery(pluginList(typeFilter));
  const navigation = usePluginNavigation();
  useEffect(() => watchPluginListFocus(queryClient), [queryClient]);

  const actionMutation = useMutation({
    retry: false,
    networkMode: 'always',
    mutationFn: async (action: PluginAction) => {
      if (action.kind === 'upload') return uploadPlugin(action.file);
      await actions[action.kind](action.code);
    },
    onSuccess: async (code, action) => {
      setConfirmAction(null);
      if (action.kind === 'upload') {
        toast.success(t('plugin.uploadSuccess'));
        await afterPackageChange(queryClient, code, action.before);
      } else {
        toast.success(t('common.operationSuccess'));
        await afterPluginAction(queryClient, action.kind, action.code);
      }
    },
    onError: async (error, action) => {
      // Even a failed install can leave migrations that prevent file deletion.
      if (action.kind === 'install') return afterPluginAction(queryClient, action.kind, action.code);
      // A rejected ZIP leaves caches intact unless the upgrade was interrupted.
      if (!(error instanceof ApiError) || error.status !== 409) return;
      if (action.kind === 'upload') await afterPackageChange(queryClient, undefined, action.before);
      if (action.kind === 'upgrade') await afterPackageChange(queryClient, action.code);
    },
    onSettled: () => { submitting.current = false; },
  });

  function submit(action: PluginAction) {
    if (submitting.current) return;
    if (!canSend()) return toast.error(t('plugin.offline'));
    submitting.current = true;
    actionMutation.mutate(action);
  }

  const filteredPlugins = useMemo(() => {
    const q = search.trim().toLowerCase();
    const list = (pluginsQuery.data ?? []).filter((p) =>
      p && typeof p.name === 'string' && typeof p.code === 'string' && /^[a-z0-9_]+$/.test(p.code)
      && [p.author, p.type, p.version, p.description, p.readme].every((v) => v == null || typeof v === 'string'));
    if (!q) return list;
    return list.filter(
      (p) =>
        p.name.toLowerCase().includes(q) ||
        p.code.toLowerCase().includes(q) ||
        String(p.description || '').toLowerCase().includes(q),
    );
  }, [pluginsQuery.data, search]);

  return (
    <div className="space-y-6">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h1 className="text-2xl font-semibold tracking-tight">{t('nav.pluginManagement')}</h1>
          <p className="text-sm text-muted-foreground">{t('plugin.subtitle')}</p>
        </div>
        <div>
          <input
            ref={fileInputRef}
            type="file"
            accept=".zip"
            className="hidden"
            onChange={(e) => {
              const file = e.target.files?.[0];
              if (file) submit({ kind: 'upload', file, before: pluginVersions(queryClient) });
              e.target.value = '';
            }}
          />
          <Button
            onClick={() => fileInputRef.current?.click()}
            disabled={actionMutation.isPending}
          >
            {actionMutation.isPending && actionMutation.variables.kind === 'upload' ? (
              <Loader2 className="h-4 w-4 animate-spin" />
            ) : (
              <Upload className="h-4 w-4" />
            )}
            {t('plugin.upload')}
          </Button>
        </div>
      </div>

      <div className="flex flex-wrap items-center justify-between gap-3">
        <Tabs value={typeFilter} onValueChange={setTypeFilter}>
          <TabsList>
            <TabsTrigger value="all">{t('common.all')}</TabsTrigger>
            {(typesQuery.data ?? []).map((pt) => (
              <TabsTrigger key={pt.value} value={pt.value}>
                {pt.value === 'feature'
                  ? t('plugin.types.feature')
                  : pt.value === 'payment'
                    ? t('plugin.types.payment')
                    : pt.label}
              </TabsTrigger>
            ))}
          </TabsList>
        </Tabs>

        <div className="relative w-full sm:w-64">
          <Search className="absolute left-2.5 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
          <Input
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            placeholder={t('plugin.searchPlaceholder')}
            className="pl-8"
          />
        </div>
      </div>

      {(pluginsQuery.isError || navigation.failed) && (
        <div role="alert" className="flex items-center gap-3 text-sm text-destructive">
          {t('plugin.listError')}
          <Button variant="outline" size="sm" onClick={() => {
            if (pluginsQuery.isError) void pluginsQuery.refetch();
            if (navigation.failed && typeFilter !== 'all') navigation.retry();
          }}>
            {t('common.refresh')}
          </Button>
        </div>
      )}
      {pluginsQuery.isLoading ? (
        <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
          <Skeleton className="h-44 w-full" />
          <Skeleton className="h-44 w-full" />
          <Skeleton className="h-44 w-full" />
        </div>
      ) : pluginsQuery.isError && !filteredPlugins.length ? null : filteredPlugins.length === 0 ? (
        <Card>
          <CardContent className="flex flex-col items-center justify-center gap-2 py-14 text-muted-foreground">
            <Plug className="h-8 w-8 opacity-40" />
            <p className="text-sm">{t('plugin.empty')}</p>
          </CardContent>
        </Card>
      ) : (
        <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
          {filteredPlugins.map((plugin) => (
            <Card key={plugin.code} className="flex flex-col justify-between">
              <CardHeader className="space-y-2">
                <div className="flex items-start justify-between gap-2">
                  <div className="min-w-0">
                    <CardTitle className="flex items-center gap-2 text-base">
                      <span className="truncate">{plugin.name}</span>
                      {plugin.is_protected && (
                        <Shield className="h-3.5 w-3.5 shrink-0 text-muted-foreground" />
                      )}
                    </CardTitle>
                    <div className="mt-1 flex flex-wrap items-center gap-1.5 text-xs text-muted-foreground">
                      <span className="font-mono">{plugin.code}</span>
                      <span>·</span>
                      <span>v{plugin.version}</span>
                      {plugin.author && (
                        <>
                          <span>·</span>
                          <span>{plugin.author}</span>
                        </>
                      )}
                    </div>
                  </div>
                  {plugin.is_installed && (
                    <Switch
                      checked={Boolean(plugin.is_enabled)}
                      disabled={actionMutation.isPending || plugin.refreshing || plugin.upgrade_pending}
                      onCheckedChange={(checked) =>
                        submit({
                          kind: checked ? 'enable' : 'disable',
                          code: plugin.code,
                        })
                      }
                    />
                  )}
                </div>

                <div className="flex flex-wrap gap-1.5">
                  <Badge variant="outline">{plugin.type}</Badge>
                  {plugin.is_installed ? (
                    <Badge variant={plugin.is_enabled ? 'success' : 'secondary'}>
                      {plugin.is_enabled ? t('plugin.enabled') : t('plugin.disabled')}
                    </Badge>
                  ) : (
                    <Badge variant="secondary">{t('plugin.notInstalled')}</Badge>
                  )}
                  {plugin.need_upgrade && (
                    <Badge variant="default">{t(plugin.upgrade_pending ? 'plugin.upgradePending' : 'plugin.upgradeAvailable')}</Badge>
                  )}
                </div>

                <CardDescription className="min-h-[2.5rem]">
                  {plugin.description || t('plugin.noDescription')}
                </CardDescription>
              </CardHeader>

              <CardContent className="flex flex-wrap items-center justify-between gap-2 border-t py-3">
                <div className="flex min-h-8 flex-wrap items-center gap-1.5">
                  {!plugin.is_installed ? (
                    <Button
                      size="sm"
                      disabled={actionMutation.isPending || plugin.refreshing}
                      onClick={() =>
                        submit({ kind: 'install', code: plugin.code })
                      }
                    >
                      <Download className="h-3.5 w-3.5" />
                      {t('plugin.install')}
                    </Button>
                  ) : (
                    <>
                      {hasFields(plugin.config) && (
                        <Button
                          variant="outline"
                          size="sm"
                          disabled={plugin.refreshing || actionMutation.isPending || plugin.upgrade_pending}
                          onClick={() => setDialog({ plugin, id: ++sequence.current })}
                        >
                          <Settings className="h-3.5 w-3.5" />
                          {t('plugin.configure')}
                        </Button>
                      )}
                      {plugin.need_upgrade && (
                        <Button
                          size="sm"
                          disabled={actionMutation.isPending || plugin.refreshing}
                          onClick={() =>
                            submit({ kind: 'upgrade', code: plugin.code })
                          }
                        >
                          <ArrowUpCircle className="h-3.5 w-3.5" />
                          {t('plugin.upgrade')}
                        </Button>
                      )}
                      {!plugin.is_enabled && !plugin.upgrade_pending && (
                        <Button
                          variant="outline"
                          size="sm"
                          className="border-destructive/40 text-destructive hover:bg-destructive/10 hover:text-destructive"
                          disabled={actionMutation.isPending || plugin.refreshing}
                          onClick={() => setConfirmAction({ type: 'uninstall', plugin })}
                        >
                          <Trash2 className="h-3.5 w-3.5" />
                          {t('plugin.uninstall')}
                        </Button>
                      )}
                    </>
                  )}
                </div>

                <div className="flex items-center gap-1">
                  {plugin.readme && (
                    <Button
                      variant="ghost"
                      size="icon"
                      className="h-8 w-8"
                      onClick={() => setReadmePlugin(plugin)}
                      title="README"
                    >
                      <BookText className="h-4 w-4" />
                    </Button>
                  )}
                  {plugin.can_be_deleted && !plugin.is_installed && (
                    <Button
                      variant="ghost"
                      size="icon"
                      className="h-8 w-8 text-destructive hover:text-destructive"
                      disabled={actionMutation.isPending || plugin.refreshing}
                      onClick={() => setConfirmAction({ type: 'delete', plugin })}
                    >
                      <Trash2 className="h-4 w-4" />
                    </Button>
                  )}
                </div>
              </CardContent>
            </Card>
          ))}
        </div>
      )}

      {dialog && (
        <PluginConfigDialog
          key={dialog.id}
          plugin={dialog.plugin}
          onClose={() => setDialog((current) => current === dialog ? null : current)}
        />
      )}

      {/* README Dialog */}
      <Dialog open={Boolean(readmePlugin)} onOpenChange={(open) => !open && setReadmePlugin(null)}>
        <DialogContent className="max-h-[85vh] max-w-2xl overflow-y-auto">
          <DialogHeader>
            <DialogTitle>{readmePlugin?.name} — README</DialogTitle>
          </DialogHeader>
          <pre className="whitespace-pre-wrap rounded-lg border bg-muted/30 p-4 text-xs leading-relaxed">
            {readmePlugin?.readme}
          </pre>
        </DialogContent>
      </Dialog>

      <ConfirmDialog
        open={Boolean(confirmAction)}
        onOpenChange={(open) => !open && setConfirmAction(null)}
        title={
          confirmAction?.type === 'delete'
            ? t('plugin.deleteTitle')
            : t('plugin.uninstallTitle')
        }
        description={
          confirmAction?.type === 'delete'
            ? t('plugin.deleteDesc', { name: confirmAction.plugin.name })
            : t('plugin.uninstallDesc', { name: confirmAction?.plugin.name ?? '' })
        }
        loading={actionMutation.isPending}
        onConfirm={() =>
          confirmAction &&
          submit({
            kind: confirmAction.type,
            code: confirmAction.plugin.code,
          })
        }
      />
    </div>
  );
}
