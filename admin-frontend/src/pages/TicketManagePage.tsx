import { useEffect, useMemo, useRef, useState, useSyncExternalStore } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { useNavigate, useSearchParams } from 'react-router-dom';
import {
  Activity,
  Archive,
  ArchiveRestore,
  ArrowDown,
  ArrowUp,
  ArrowUpDown,
  CheckCircle2,
  Clock,
  Copy,
  ExternalLink,
  Eye,
  History,
  ImagePlus,
  Loader2,
  Mail,
  MapPin,
  MessageSquare,
  ReceiptText,
  RefreshCw,
  RotateCcw,
  Search,
  Send,
  ShieldCheck,
  X,
  XCircle,
} from 'lucide-react';
import { toast } from 'sonner';
import {
  closeTicket,
  fetchTicketDetail,
  fetchTickets,
  openTicket,
  replyTicket,
  setTicketVisibility,
  TICKET_REPLY_REPLIED,
  TICKET_STATUS_CLOSED,
  TICKET_STATUS_OPEN,
  type TicketAttachment,
  type TicketRecord,
  type TicketVisibilityFilter,
} from '@/api/ticket';
import { ConfirmDialog } from '@/components/shared/ConfirmDialog';
import { DataTablePagination } from '@/components/shared/DataTablePagination';
import { UserTicketsDialog } from '@/components/ticket/UserTicketsDialog';
import {
  UserLoginLogsDialog,
  type UserLoginLogsTarget,
} from '@/components/user/UserLoginLogsDialog';
import {
  UserTrafficLogsDialog,
  type UserTrafficLogsTarget,
} from '@/components/user/UserTrafficLogsDialog';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
  Dialog,
  DialogContent,
  DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from '@/components/ui/select';
import { Skeleton } from '@/components/ui/skeleton';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { Textarea } from '@/components/ui/textarea';
import { copyText } from '@/lib/clipboard';
import {
  formatIpLocation,
  getIpLocationVersion,
  preloadIpLocationConverter,
  subscribeIpLocationReady,
} from '@/lib/ipLocation';
import { getPanelSettings } from '@/lib/settings';
import { formatBytes } from '@/lib/format';

const MAX_REPLY_IMAGES = 3;
const MAX_REPLY_TOTAL_BYTES = 10 * 1024 * 1024;
const ALLOWED_IMAGE_TYPES = new Set(['image/jpeg', 'image/png']);

interface PendingAttachment {
  id: string;
  file: File;
  previewUrl: string;
}

function formatUnixTs(ts?: number | null): string {
  if (!ts) return '—';
  const d = new Date(ts * 1000);
  if (Number.isNaN(d.getTime())) return '—';
  const pad = (n: number) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(d.getHours())}:${pad(d.getMinutes())}`;
}

export default function TicketManagePage() {
  const { t, i18n } = useTranslation();
  useSyncExternalStore(subscribeIpLocationReady, getIpLocationVersion);
  const navigate = useNavigate();
  const [searchParams, setSearchParams] = useSearchParams();
  const queryClient = useQueryClient();

  const [statusTab, setStatusTab] = useState<string>(String(TICKET_STATUS_OPEN));
  const [visibilityFilter, setVisibilityFilter] = useState<TicketVisibilityFilter>('normal');
  const [levelFilter, setLevelFilter] = useState<string>('all');
  const [emailSearch, setEmailSearch] = useState('');
  const [sortField, setSortField] = useState<string>('status');
  const [sortDesc, setSortDesc] = useState<boolean>(false);
  const [page, setPage] = useState(1);
  const [pageSize, setPageSize] = useState(20);

  const [detailOpen, setDetailOpen] = useState(false);
  const [activeTicketId, setActiveTicketId] = useState<number | null>(null);
  const [sidebarSearch, setSidebarSearch] = useState('');
  const [sidebarScope, setSidebarScope] = useState<'list' | 'user'>('list');
  const [replyText, setReplyText] = useState('');
  const [pendingAttachments, setPendingAttachments] = useState<PendingAttachment[]>([]);
  const [previewAttachment, setPreviewAttachment] = useState<TicketAttachment | null>(null);
  const [closingTarget, setClosingTarget] = useState<TicketRecord | null>(null);
  const [trafficLogsOpen, setTrafficLogsOpen] = useState(false);
  const [loginLogsOpen, setLoginLogsOpen] = useState(false);
  const [userTicketsOpen, setUserTicketsOpen] = useState(false);
  const [discardConfirmOpen, setDiscardConfirmOpen] = useState(false);
  const [pendingNavigateUrl, setPendingNavigateUrl] = useState<string | null>(null);
  const [switchTargetTicket, setSwitchTargetTicket] = useState<TicketRecord | null>(null);

  const messagesEndRef = useRef<HTMLDivElement | null>(null);
  const fileInputRef = useRef<HTMLInputElement | null>(null);
  const pendingAttachmentsRef = useRef<PendingAttachment[]>([]);
  pendingAttachmentsRef.current = pendingAttachments;

  useEffect(() => {
    return () => {
      for (const item of pendingAttachmentsRef.current) {
        URL.revokeObjectURL(item.previewUrl);
      }
    };
  }, []);

  const clearPendingAttachments = () => {
    setPendingAttachments((prev) => {
      for (const item of prev) {
        URL.revokeObjectURL(item.previewUrl);
      }
      return [];
    });
  };

  const addAttachmentFiles = (incoming: File[]) => {
    if (incoming.length === 0) return;
    const valid: PendingAttachment[] = [];
    let currentCount = pendingAttachments.length;
    let currentBytes = pendingAttachments.reduce((sum, item) => sum + item.file.size, 0);

    for (const file of incoming) {
      if (!ALLOWED_IMAGE_TYPES.has(file.type)) {
        toast.error(t('ticket.attachmentInvalidType'));
        continue;
      }
      if (currentCount >= MAX_REPLY_IMAGES) {
        toast.error(t('ticket.attachmentMaxCount', { max: MAX_REPLY_IMAGES }));
        break;
      }
      if (currentBytes + file.size > MAX_REPLY_TOTAL_BYTES) {
        toast.error(t('ticket.attachmentMaxSize'));
        break;
      }
      const ext = file.type === 'image/png' ? 'png' : 'jpg';
      const normalized =
        file.name && /\.(jpe?g|png)$/i.test(file.name)
          ? file
          : new File([file], `paste-${Date.now()}-${currentCount + 1}.${ext}`, {
              type: file.type,
            });
      valid.push({
        id: `${Date.now()}-${Math.random().toString(36).slice(2, 8)}`,
        file: normalized,
        previewUrl: URL.createObjectURL(normalized),
      });
      currentCount += 1;
      currentBytes += normalized.size;
    }

    if (valid.length > 0) {
      setPendingAttachments((prev) => [...prev, ...valid]);
    }
  };

  const removePendingAttachment = (id: string) => {
    setPendingAttachments((prev) => {
      const target = prev.find((item) => item.id === id);
      if (target) URL.revokeObjectURL(target.previewUrl);
      return prev.filter((item) => item.id !== id);
    });
  };

  const filters = useMemo(() => {
    const out: Array<{ id: string; value: unknown }> = [
      { id: 'status', value: [Number(statusTab)] },
    ];
    if (levelFilter !== 'all') {
      out.push({ id: 'level', value: [Number(levelFilter)] });
    }
    return out;
  }, [statusTab, levelFilter]);

  const ticketsQuery = useQuery({
    queryKey: ['admin-tickets', page, pageSize, filters, emailSearch, sortField, sortDesc, visibilityFilter],
    queryFn: () =>
      fetchTickets({
        current: page,
        pageSize,
        visibility: visibilityFilter,
        filter: filters,
        sort: [{ id: sortField, desc: sortDesc }],
        ...(emailSearch.trim() ? { email: emailSearch.trim() } : {}),
      }),
  });

  const sidebarQuery = useQuery({
    queryKey: ['admin-tickets-sidebar', detailOpen, statusTab, visibilityFilter],
    queryFn: () =>
      fetchTickets({
        current: 1,
        pageSize: 50,
        visibility: visibilityFilter,
        filter: [{ id: 'status', value: [Number(statusTab)] }],
      }),
    enabled: detailOpen,
  });

  const detailQuery = useQuery({
    queryKey: ['admin-ticket-detail', activeTicketId, i18n.language],
    queryFn: async () => {
      const [ticket] = await Promise.all([
        fetchTicketDetail(activeTicketId!, i18n.language),
        preloadIpLocationConverter(i18n.language).catch(() => {}),
      ]);
      return ticket;
    },
    enabled: detailOpen && activeTicketId !== null,
    refetchInterval: (query) =>
      detailOpen && activeTicketId !== null && query.state.data?.status !== TICKET_STATUS_CLOSED ? 5000 : false,
  });

  const detail = detailQuery.data;
  const userEmailForSidebar = detail?.user?.email ?? '';

  const userSidebarQuery = useQuery({
    queryKey: ['admin-tickets-sidebar-user', userEmailForSidebar],
    queryFn: () =>
      fetchTickets({
        email: userEmailForSidebar,
        pageSize: 100,
        current: 1,
        filter: [],
        sort: [],
      }),
    enabled: detailOpen && sidebarScope === 'user' && Boolean(userEmailForSidebar),
  });

  useEffect(() => {
    const idParam = searchParams.get('id');
    if (!idParam) return;
    const parsedId = Number(idParam);
    if (Number.isFinite(parsedId) && parsedId > 0) {
      setActiveTicketId(parsedId);
      setReplyText('');
      clearPendingAttachments();
      setSidebarScope('list');
      setDetailOpen(true);
    }
    const next = new URLSearchParams(searchParams);
    next.delete('id');
    setSearchParams(next, { replace: true });
  }, [searchParams, setSearchParams]);

  useEffect(() => {
    if (detailOpen && detail?.messages) {
      requestAnimationFrame(() => {
        messagesEndRef.current?.scrollIntoView({ behavior: 'smooth' });
      });
    }
  }, [detailOpen, detail?.messages?.length]);

  const invalidateAll = async () => {
    await Promise.all([
      queryClient.invalidateQueries({ queryKey: ['admin-tickets'] }),
      queryClient.invalidateQueries({ queryKey: ['admin-tickets-sidebar'] }),
      queryClient.invalidateQueries({ queryKey: ['admin-ticket-detail'] }),
    ]);
  };

  const replyMutation = useMutation({
    mutationFn: replyTicket,
    onSuccess: async () => {
      setReplyText('');
      clearPendingAttachments();
      toast.success(t('ticket.replySuccess'));
      await invalidateAll();
    },
  });

  const closeMutation = useMutation({
    mutationFn: closeTicket,
    onSuccess: async () => {
      toast.success(t('ticket.closeSuccess'));
      setClosingTarget(null);
      await invalidateAll();
    },
  });

  const openMutation = useMutation({
    mutationFn: openTicket,
    onSuccess: async () => {
      toast.success(t('ticket.openSuccess'));
      await invalidateAll();
    },
  });

  const visibilityMutation = useMutation({
    mutationFn: setTicketVisibility,
    onSuccess: async (_data, vars) => {
      toast.success(vars.hidden ? t('ticket.hideSuccess') : t('ticket.unhideSuccess'));
      await invalidateAll();
    },
  });

  const toggleSort = (field: string) => {
    if (sortField === field) {
      setSortDesc((v) => !v);
    } else {
      setSortField(field);
      setSortDesc(true);
    }
    setPage(1);
  };

  const renderSortIcon = (field: string) => {
    if (sortField !== field) return <ArrowUpDown className="h-3 w-3" />;
    return sortDesc ? <ArrowDown className="h-3 w-3" /> : <ArrowUp className="h-3 w-3" />;
  };

  const getLevelBadge = (level: number) => {
    if (level === 2) {
      return (
        <Badge variant="destructive" className="shrink-0">
          {t('ticket.levels.2')}
        </Badge>
      );
    }
    if (level === 1) {
      return (
        <Badge variant="secondary" className="shrink-0">
          {t('ticket.levels.1')}
        </Badge>
      );
    }
    return (
      <Badge variant="outline" className="shrink-0 text-muted-foreground">
        {t('ticket.levels.0')}
      </Badge>
    );
  };

  const getStatusBadge = (
    item: Pick<TicketRecord, 'status' | 'reply_status'>,
    context: 'list' | 'sidebar' = 'list',
  ) => {
    if (item.status === TICKET_STATUS_CLOSED) {
      return (
        <Badge
          variant={context === 'sidebar' ? 'secondary' : 'default'}
          className="shrink-0"
        >
          {t('ticket.statuses.closed')}
        </Badge>
      );
    }
    if (item.reply_status === TICKET_REPLY_REPLIED) {
      return <Badge variant="secondary" className="shrink-0">{t('ticket.statuses.replied')}</Badge>;
    }
    return <Badge variant="destructive" className="shrink-0">{t('ticket.statuses.pending')}</Badge>;
  };

  const isReplyDirty = replyText.trim().length > 0 || pendingAttachments.length > 0;

  const forceCloseDetail = () => {
    const nextUrl = pendingNavigateUrl;
    setPendingNavigateUrl(null);
    setDiscardConfirmOpen(false);
    setReplyText('');
    clearPendingAttachments();
    setTrafficLogsOpen(false);
    setUserTicketsOpen(false);
    setDetailOpen(false);
    if (nextUrl) {
      navigate(nextUrl);
    }
  };

  const requestCloseDetail = () => {
    if (isReplyDirty) {
      setPendingNavigateUrl(null);
      setDiscardConfirmOpen(true);
    } else {
      forceCloseDetail();
    }
  };

  const requestNavigateAway = (url: string) => {
    if (isReplyDirty) {
      setPendingNavigateUrl(url);
      setDiscardConfirmOpen(true);
    } else {
      forceCloseDetail();
      navigate(url);
    }
  };

  const openDetail = (ticket: TicketRecord) => {
    setActiveTicketId(ticket.id);
    setSidebarScope('list');
    setReplyText('');
    clearPendingAttachments();
    setDetailOpen(true);
  };

  const trafficLogsUser: UserTrafficLogsTarget | null = detail
    ? {
        id: detail.user?.id || detail.user_id,
        email: detail.user?.email ?? `#${detail.user_id}`,
        transfer_enable: Number(detail.user?.transfer_enable ?? 0),
        u: Number(detail.user?.u ?? 0),
        d: Number(detail.user?.d ?? 0),
      }
    : null;

  const loginLogsUser: UserLoginLogsTarget | null = detail
    ? {
        id: detail.user?.id || detail.user_id,
        email: detail.user?.email ?? `#${detail.user_id}`,
      }
    : null;

  const latestLogin = detail?.latest_login ?? null;
  const latestLoginLocation = latestLogin
    ? formatIpLocation(latestLogin.ip_location, i18n.language)
    : '';
  const latestLoginTooltip = latestLogin
    ? [
        latestLogin.ip_subnet
          ? `${t('ticket.loginSubnet')}: ${latestLogin.ip_subnet}`
          : null,
        latestLogin.device_summary
          ? `${t('ticket.loginDevice')}: ${latestLogin.device_summary}`
          : null,
        latestLogin.created_at
          ? `${t('ticket.loginTime')}: ${formatUnixTs(latestLogin.created_at)}`
          : null,
        t('ticket.copySourceIp'),
      ]
        .filter(Boolean)
        .join(' · ')
    : '';

  const handleSendReply = () => {
    const message = replyText.trim();
    const files = pendingAttachments.map((item) => item.file);
    if ((!message && files.length === 0) || activeTicketId === null || replyMutation.isPending) {
      return;
    }
    replyMutation.mutate({ id: activeTicketId, message, attachments: files });
  };

  const activeSidebarQuery = sidebarScope === 'user' ? userSidebarQuery : sidebarQuery;

  const sidebarItems = useMemo(() => {
    const items = activeSidebarQuery.data?.data ?? [];
    const q = sidebarSearch.trim().toLowerCase();
    if (!q) return items;
    return items.filter(
      (item) =>
        item.subject.toLowerCase().includes(q) ||
        (item.user?.email ?? '').toLowerCase().includes(q) ||
        String(item.id).includes(q),
    );
  }, [activeSidebarQuery.data, sidebarSearch]);

  const tickets = ticketsQuery.data?.data ?? [];
  const total = ticketsQuery.data?.total ?? 0;

  return (
    <div className="space-y-4">
      <div>
        <h2 className="text-2xl font-bold tracking-tight">{t('nav.ticketManagement')}</h2>
        <p className="mt-1 text-sm text-muted-foreground">{t('ticket.pageSubtitle')}</p>
      </div>

      <div className="flex flex-wrap items-center gap-2.5">
        <Tabs
          value={statusTab}
          onValueChange={(v) => {
            setStatusTab(v);
            setPage(1);
          }}
        >
          <TabsList className="h-8">
            <TabsTrigger value={String(TICKET_STATUS_OPEN)} className="h-6 px-3 text-xs">
              {t('ticket.tabs.open')}
            </TabsTrigger>
            <TabsTrigger value={String(TICKET_STATUS_CLOSED)} className="h-6 px-3 text-xs">
              {t('ticket.tabs.closed')}
            </TabsTrigger>
          </TabsList>
        </Tabs>

        <Select
          value={visibilityFilter}
          onValueChange={(v) => {
            setVisibilityFilter(v as TicketVisibilityFilter);
            setPage(1);
          }}
        >
          <SelectTrigger className="h-8 w-[125px] text-xs">
            <SelectValue />
          </SelectTrigger>
          <SelectContent>
            <SelectItem value="normal">{t('ticket.visibility.normal')}</SelectItem>
            <SelectItem value="hidden">{t('ticket.visibility.hidden')}</SelectItem>
            <SelectItem value="all">{t('ticket.visibility.all')}</SelectItem>
          </SelectContent>
        </Select>

        <Select
          value={levelFilter}
          onValueChange={(v) => {
            setLevelFilter(v);
            setPage(1);
          }}
        >
          <SelectTrigger className="h-8 w-[130px] text-xs">
            <SelectValue placeholder={t('ticket.allLevels')} />
          </SelectTrigger>
          <SelectContent>
            <SelectItem value="all">{t('ticket.allLevels')}</SelectItem>
            <SelectItem value="0">{t('ticket.levels.0')}</SelectItem>
            <SelectItem value="1">{t('ticket.levels.1')}</SelectItem>
            <SelectItem value="2">{t('ticket.levels.2')}</SelectItem>
          </SelectContent>
        </Select>

        <div className="relative min-w-[200px] flex-1 max-w-xs">
          <Search className="pointer-events-none absolute left-3 top-2.5 h-4 w-4 text-muted-foreground" />
          <Input
            value={emailSearch}
            onChange={(e) => {
              setEmailSearch(e.target.value);
              setPage(1);
            }}
            placeholder={t('ticket.searchPlaceholder')}
            className="h-8 pl-9 text-xs"
          />
        </div>

        <Button
          variant="outline"
          size="icon"
          className="ml-auto h-8 w-8"
          onClick={() => void ticketsQuery.refetch()}
          disabled={ticketsQuery.isFetching}
          title={t('common.refresh')}
        >
          <RefreshCw className={`h-3.5 w-3.5 ${ticketsQuery.isFetching ? 'animate-spin' : ''}`} />
        </Button>
      </div>

      <div className="overflow-x-auto rounded-lg border bg-card/60">
        {ticketsQuery.isLoading ? (
          <div className="space-y-2 p-4">
            {Array.from({ length: 5 }).map((_, i) => (
              <Skeleton key={i} className="h-12 w-full" />
            ))}
          </div>
        ) : (
          <table className="w-full min-w-[960px] text-sm">
            <thead className="border-b bg-muted/40 text-left text-xs text-muted-foreground">
              <tr>
                <th className="w-24 px-4 py-3 font-medium">{t('ticket.id')}</th>
                <th className="px-3 py-3 font-medium">{t('ticket.subject')}</th>
                <th className="px-3 py-3 font-medium">
                  <button
                    type="button"
                    className="inline-flex items-center gap-1 hover:text-foreground cursor-pointer"
                    onClick={() => toggleSort('level')}
                  >
                    {t('ticket.level')}
                    {renderSortIcon('level')}
                  </button>
                </th>
                <th className="px-3 py-3 font-medium">
                  <button
                    type="button"
                    className="inline-flex items-center gap-1 hover:text-foreground cursor-pointer"
                    onClick={() => toggleSort('status')}
                  >
                    {t('ticket.status')}
                    {renderSortIcon('status')}
                  </button>
                </th>
                <th className="px-3 py-3 font-medium">
                  <button
                    type="button"
                    className="inline-flex items-center gap-1 hover:text-foreground cursor-pointer"
                    onClick={() => toggleSort('updated_at')}
                  >
                    {t('ticket.updatedAt')}
                    {renderSortIcon('updated_at')}
                  </button>
                </th>
                <th className="px-3 py-3 pr-4 font-medium">
                  <button
                    type="button"
                    className="inline-flex items-center gap-1 hover:text-foreground cursor-pointer"
                    onClick={() => toggleSort('created_at')}
                  >
                    {t('ticket.createdAt')}
                    {renderSortIcon('created_at')}
                  </button>
                </th>
                <th className="sticky right-0 w-32 border-l bg-card px-4 py-3 text-right font-medium shadow-[-6px_0_12px_-6px_rgba(0,0,0,0.08)] dark:shadow-[-6px_0_12px_-6px_rgba(0,0,0,0.35)]">
                  {t('common.actions')}
                </th>
              </tr>
            </thead>
            <tbody className="divide-y">
              {tickets.length === 0 ? (
                <tr>
                  <td colSpan={7} className="py-12 text-center text-sm text-muted-foreground">
                    {t('ticket.empty')}
                  </td>
                </tr>
              ) : (
                tickets.map((ticket) => (
                  <tr key={ticket.id} className="hover:bg-muted/30">
                    <td className="whitespace-nowrap px-4 py-3 font-mono text-xs text-muted-foreground">
                      #{ticket.id}
                    </td>
                    <td className="min-w-[220px] max-w-[380px] px-3 py-3">
                      <div className="flex items-center gap-1.5">
                        <button
                          type="button"
                          className="truncate text-left font-medium hover:text-primary hover:underline cursor-pointer"
                          title={ticket.subject}
                          onClick={() => openDetail(ticket)}
                        >
                          {ticket.subject}
                        </button>
                        {ticket.is_hidden && (
                          <Badge variant="outline" className="text-[10px] text-muted-foreground">
                            {t('ticket.hiddenBadge')}
                          </Badge>
                        )}
                      </div>
                      {ticket.user?.email && (
                        <div className="mt-0.5 truncate text-xs text-muted-foreground" title={ticket.user.email}>
                          {ticket.user.email}
                        </div>
                      )}
                    </td>
                    <td className="whitespace-nowrap px-3 py-3">{getLevelBadge(Number(ticket.level ?? 0))}</td>
                    <td className="whitespace-nowrap px-3 py-3">{getStatusBadge(ticket)}</td>
                    <td className="whitespace-nowrap px-3 py-3 font-mono text-xs text-muted-foreground">
                      {formatUnixTs(ticket.updated_at)}
                    </td>
                    <td className="whitespace-nowrap px-3 py-3 pr-4 font-mono text-xs text-muted-foreground">
                      {formatUnixTs(ticket.created_at)}
                    </td>
                    <td className="sticky right-0 border-l bg-card px-4 py-3 text-right shadow-[-6px_0_12px_-6px_rgba(0,0,0,0.08)] dark:shadow-[-6px_0_12px_-6px_rgba(0,0,0,0.35)]">
                      <div className="inline-flex items-center gap-1">
                        <Button
                          variant="ghost"
                          size="sm"
                          onClick={() => openDetail(ticket)}
                          title={t('ticket.viewTicket')}
                        >
                          <Eye className="h-4 w-4" />
                        </Button>
                        <Button
                          variant="ghost"
                          size="sm"
                          disabled={visibilityMutation.isPending}
                          className={
                            ticket.is_hidden
                              ? 'text-emerald-600 hover:text-emerald-700 dark:text-emerald-400 dark:hover:text-emerald-300'
                              : 'text-muted-foreground hover:text-foreground'
                          }
                          onClick={() =>
                            visibilityMutation.mutate({
                              user_id: ticket.user_id,
                              hidden: !ticket.is_hidden,
                            })
                          }
                          title={
                            ticket.is_hidden
                              ? t('ticket.unhideUserTickets')
                              : t('ticket.hideUserTickets')
                          }
                        >
                          {ticket.is_hidden ? (
                            <ArchiveRestore className="h-4 w-4" />
                          ) : (
                            <Archive className="h-4 w-4" />
                          )}
                        </Button>
                        {ticket.status === TICKET_STATUS_CLOSED ? (
                          <Button
                            variant="ghost"
                            size="sm"
                            className="text-muted-foreground hover:text-foreground"
                            disabled={openMutation.isPending}
                            onClick={() => openMutation.mutate(ticket.id)}
                            title={t('ticket.reopenTicket')}
                          >
                            <RotateCcw className="h-4 w-4" />
                          </Button>
                        ) : (
                          <Button
                            variant="ghost"
                            size="sm"
                            className="text-muted-foreground hover:text-foreground"
                            onClick={() => setClosingTarget(ticket)}
                            title={t('ticket.closeTicket')}
                          >
                            <XCircle className="h-4 w-4" />
                          </Button>
                        )}
                      </div>
                    </td>
                  </tr>
                ))
              )}
            </tbody>
          </table>
        )}
      </div>

      <DataTablePagination
        total={total}
        page={page}
        pageSize={pageSize}
        pageSizeOptions={[10, 20, 50, 100]}
        onPageChange={setPage}
        onPageSizeChange={setPageSize}
      />

      {/* Split-pane Ticket Detail & Reply Dialog */}
      <Dialog
        open={detailOpen}
        onOpenChange={(next) => {
          if (next) setDetailOpen(true);
          else requestCloseDetail();
        }}
      >
        <DialogContent
          className="flex h-[85vh] max-w-5xl flex-col gap-0 overflow-hidden p-0"
          onInteractOutside={(e) => e.preventDefault()}
          onEscapeKeyDown={(e) => {
            e.preventDefault();
            requestCloseDetail();
          }}
        >
          <DialogTitle className="sr-only">{detail?.subject ?? t('ticket.viewTicket')}</DialogTitle>
          <div className="flex min-h-0 flex-1">
            {/* Left Ticket List Sidebar */}
            <div className="hidden w-72 shrink-0 flex-col border-r bg-muted/20 md:flex">
              <div className="space-y-2 border-b p-3">
                <div className="relative">
                  <Search className="pointer-events-none absolute left-2.5 top-2.5 h-3.5 w-3.5 text-muted-foreground" />
                  <Input
                    value={sidebarSearch}
                    onChange={(e) => setSidebarSearch(e.target.value)}
                    placeholder={t('ticket.sidebarSearchPlaceholder')}
                    className="h-8 pl-8 text-xs"
                  />
                </div>
                {userEmailForSidebar && (
                  <div className="grid grid-cols-2 gap-1 rounded-md bg-muted p-0.5 text-[11px]">
                    <button
                      type="button"
                      onClick={() => setSidebarScope('list')}
                      className={`rounded px-2 py-1 font-medium transition-colors cursor-pointer ${
                        sidebarScope === 'list'
                          ? 'bg-background text-foreground shadow-sm'
                          : 'text-muted-foreground hover:text-foreground'
                      }`}
                    >
                      {t('ticket.sidebarScopeList')}
                    </button>
                    <button
                      type="button"
                      onClick={() => setSidebarScope('user')}
                      className={`rounded px-2 py-1 font-medium transition-colors cursor-pointer ${
                        sidebarScope === 'user'
                          ? 'bg-background text-foreground shadow-sm'
                          : 'text-muted-foreground hover:text-foreground'
                      }`}
                    >
                      {t('ticket.sidebarScopeUser')}
                    </button>
                  </div>
                )}
              </div>
              <div className="flex-1 space-y-1 overflow-y-auto p-2">
                {activeSidebarQuery.isLoading ? (
                  <div className="space-y-2 p-2">
                    <Skeleton className="h-14 w-full" />
                    <Skeleton className="h-14 w-full" />
                  </div>
                ) : sidebarItems.length === 0 ? (
                  <p className="py-8 text-center text-xs text-muted-foreground">
                    {t('ticket.empty')}
                  </p>
                ) : (
                  sidebarItems.map((item) => {
                    const active = item.id === activeTicketId;
                    return (
                      <button
                        key={item.id}
                        type="button"
                        onClick={() => setActiveTicketId(item.id)}
                        className={`w-full rounded-md border px-3 py-2 text-left transition-colors cursor-pointer ${
                          active
                            ? 'border-primary/40 bg-primary/10'
                            : 'border-transparent hover:bg-muted/60'
                        }`}
                      >
                        <div className="flex items-center justify-between gap-2">
                          <span className="min-w-0 flex-1 truncate text-xs font-medium">
                            {item.subject}
                          </span>
                          <span className="shrink-0 font-mono text-[10px] text-muted-foreground">
                            #{item.id}
                          </span>
                        </div>
                        <div className="mt-1 flex items-center justify-between gap-2 text-[11px] text-muted-foreground">
                          <span className="min-w-0 flex-1 truncate">
                            {item.user?.email ?? `#${item.user_id}`}
                          </span>
                          {getStatusBadge(item, 'sidebar')}
                        </div>
                      </button>
                    );
                  })
                )}
              </div>
            </div>

            {/* Right Conversation Panel */}
            <div className="flex min-w-0 flex-1 flex-col">
              {detailQuery.isLoading && !detail ? (
                <div className="flex flex-1 flex-col gap-4 p-6">
                  <Skeleton className="h-8 w-2/3" />
                  <Skeleton className="h-24 w-full" />
                  <Skeleton className="h-24 w-full" />
                </div>
              ) : !detail ? (
                <div className="flex flex-1 items-center justify-center text-sm text-muted-foreground">
                  {t('ticket.empty')}
                </div>
              ) : (
                <>
                  <div className="shrink-0 border-b bg-[var(--xb-heading)] px-6 py-3.5">
                    <div className="flex flex-col gap-2.5 pr-10">
                      <div className="flex flex-wrap items-center gap-2">
                        <h3 className="min-w-0 break-words text-base font-semibold leading-snug">
                          {detail.subject}
                        </h3>
                        {getLevelBadge(Number(detail.level ?? 0))}
                        {getStatusBadge(detail, 'sidebar')}
                        {detail.is_hidden && (
                          <Badge variant="outline" className="shrink-0 text-[10px] text-muted-foreground">
                            {t('ticket.hiddenBadge')}
                          </Badge>
                        )}
                      </div>

                      <div className="flex flex-wrap items-center gap-x-2.5 gap-y-1 text-xs text-muted-foreground">
                        <button
                          type="button"
                          className="inline-flex min-w-0 cursor-pointer items-center gap-1 whitespace-nowrap hover:text-primary hover:underline"
                          title={detail.user?.email ?? `#${detail.user_id}`}
                          onClick={() => {
                            const targetEmail = detail.user?.email;
                            const targetUrl = targetEmail
                              ? `/user/manage?email=${encodeURIComponent(targetEmail)}`
                              : `/user/manage?user_id=${encodeURIComponent(String(detail.user_id))}`;
                            requestNavigateAway(targetUrl);
                          }}
                        >
                          <Mail className="h-3.5 w-3.5 shrink-0" />
                          <span className="max-w-[260px] truncate">
                            {detail.user?.email ?? `#${detail.user_id}`}
                          </span>
                          <ExternalLink className="h-3 w-3 shrink-0 opacity-70" />
                        </button>
                        <span className="text-muted-foreground/40">·</span>
                        <span className="inline-flex items-center gap-1 whitespace-nowrap font-mono">
                          <Clock className="h-3.5 w-3.5 shrink-0" />
                          {formatUnixTs(detail.created_at)}
                        </span>
                        {detail.user && (
                          <>
                            <span className="text-muted-foreground/40">·</span>
                            <span className="whitespace-nowrap font-mono">
                              {t('ticket.userBalance')}: {getPanelSettings().currency_symbol}{Number(detail.user.balance ?? 0).toFixed(2)}
                            </span>
                            <span className="text-muted-foreground/40">·</span>
                            <span className="whitespace-nowrap font-mono">
                              {t('ticket.userTraffic')}:{' '}
                              {formatBytes(Number(detail.user.u ?? 0) + Number(detail.user.d ?? 0))} /{' '}
                              {formatBytes(Number(detail.user.transfer_enable ?? 0))}
                            </span>
                          </>
                        )}
                        <span className="text-muted-foreground/40">·</span>
                        {latestLogin?.ip ? (
                          <button
                            type="button"
                            className="inline-flex min-w-0 cursor-pointer items-center gap-1 whitespace-nowrap rounded px-1 -mx-1 py-0.5 hover:bg-muted hover:text-foreground"
                            title={latestLoginTooltip}
                            aria-label={`${t('ticket.sourceIp')}: ${latestLoginLocation ? `${latestLoginLocation} ` : ''}${latestLogin.ip}`}
                            onClick={() => void copyText(latestLogin.ip)}
                          >
                            <MapPin className="h-3.5 w-3.5 shrink-0" />
                            <span>
                              {latestLoginLocation ? (
                                <span className="mr-1 font-medium text-foreground">
                                  {latestLoginLocation}
                                </span>
                              ) : null}
                              <span className="font-mono">{latestLogin.ip}</span>
                            </span>
                            <Copy className="h-3 w-3 shrink-0 opacity-60" />
                          </button>
                        ) : (
                          <span className="inline-flex items-center gap-1 whitespace-nowrap">
                            <MapPin className="h-3.5 w-3.5 shrink-0 opacity-60" />
                            <span>{t('ticket.sourceIp')}: —</span>
                          </span>
                        )}
                      </div>

                      <div className="flex flex-wrap items-center gap-1.5">
                        <Button
                          variant="ghost"
                          size="icon"
                          className="h-8 w-8"
                          title={t('ticket.viewLoginLogs')}
                          aria-label={t('ticket.viewLoginLogs')}
                          onClick={() => setLoginLogsOpen(true)}
                        >
                          <ShieldCheck className="h-4 w-4" />
                        </Button>
                        <Button
                          variant="ghost"
                          size="icon"
                          className="h-8 w-8"
                          title={t('ticket.viewOrders')}
                          aria-label={t('ticket.viewOrders')}
                          onClick={() => {
                            requestNavigateAway(`/finance/order?user_id=eq:${detail.user_id}`);
                          }}
                        >
                          <ReceiptText className="h-4 w-4" />
                        </Button>
                        {detail.user?.email && (
                          <Button
                            variant="ghost"
                            size="icon"
                            className="h-8 w-8"
                            title={t('ticket.userTickets')}
                            aria-label={t('ticket.userTickets')}
                            onClick={() => setUserTicketsOpen(true)}
                          >
                            <History className="h-4 w-4" />
                          </Button>
                        )}
                        {detail.user && (
                          <Button
                            variant="ghost"
                            size="icon"
                            className="h-8 w-8"
                            title={t('ticket.viewTrafficLogs')}
                            aria-label={t('ticket.viewTrafficLogs')}
                            onClick={() => setTrafficLogsOpen(true)}
                          >
                            <Activity className="h-4 w-4" />
                          </Button>
                        )}
                        <span className="mx-0.5 h-4 w-px bg-border" />
                        <Button
                          variant="outline"
                          size="sm"
                          className={`h-7 gap-1 px-2.5 text-xs ${
                            detail.is_hidden
                              ? 'border-emerald-500/30 text-emerald-600 hover:bg-emerald-50 hover:text-emerald-700 dark:border-emerald-500/30 dark:text-emerald-400 dark:hover:bg-emerald-500/10'
                              : ''
                          }`}
                          disabled={visibilityMutation.isPending}
                          onClick={() =>
                            visibilityMutation.mutate({
                              user_id: detail.user_id,
                              hidden: !detail.is_hidden,
                            })
                          }
                        >
                          {detail.is_hidden ? (
                            <ArchiveRestore className="h-3.5 w-3.5" />
                          ) : (
                            <Archive className="h-3.5 w-3.5" />
                          )}
                          {detail.is_hidden
                            ? t('ticket.unhideUserTickets')
                            : t('ticket.hideUserTickets')}
                        </Button>
                        {detail.status === TICKET_STATUS_CLOSED ? (
                          <Button
                            variant="ghost"
                            size="sm"
                            className="h-7 gap-1 px-2 text-xs"
                            disabled={openMutation.isPending}
                            onClick={() => openMutation.mutate(detail.id)}
                          >
                            <RotateCcw className="h-3.5 w-3.5" />
                            {t('ticket.reopenTicket')}
                          </Button>
                        ) : (
                          <Button
                            variant="ghost"
                            size="sm"
                            className="h-7 gap-1 px-2 text-xs text-muted-foreground hover:text-foreground"
                            onClick={() => setClosingTarget(detail)}
                          >
                            <XCircle className="h-3.5 w-3.5" />
                            {t('ticket.closeTicket')}
                          </Button>
                        )}
                      </div>
                    </div>
                  </div>

                  <div className="flex-1 space-y-3 overflow-y-auto px-6 py-4">
                    {(detail.messages ?? []).length === 0 ? (
                      <div className="flex h-full flex-col items-center justify-center gap-2 text-muted-foreground">
                        <MessageSquare className="h-8 w-8 opacity-40" />
                        <p className="text-xs">{t('ticket.noMessages')}</p>
                      </div>
                    ) : (
                      (detail.messages ?? []).map((msg) => {
                        const isAdmin = Boolean(msg.is_from_admin);
                        const senderUserId = msg.user_id || detail.user?.id || detail.user_id;
                        return (
                          <div
                            key={msg.id}
                            className={`flex flex-col ${isAdmin ? 'items-end' : 'items-start'}`}
                          >
                            <div
                              className={`max-w-[82%] rounded-lg border px-4 py-2.5 text-sm ${
                                isAdmin
                                  ? 'border-primary/30 bg-primary/10 text-foreground'
                                  : 'bg-muted/40 text-foreground'
                              }`}
                            >
                              <div className="mb-1 flex items-center gap-2 text-[11px] text-muted-foreground">
                                <span className="font-medium">
                                  {isAdmin
                                    ? t('ticket.adminSender')
                                    : senderUserId
                                      ? t('ticket.userSenderWithId', { id: senderUserId })
                                      : t('ticket.userSender')}
                                </span>
                                <span>·</span>
                                <span className="font-mono">{formatUnixTs(msg.created_at)}</span>
                              </div>
                              {msg.message && (
                                <div className="whitespace-pre-wrap break-words leading-relaxed">
                                  {msg.message}
                                </div>
                              )}
                              {msg.attachments && msg.attachments.length > 0 && (
                                <div className={`flex flex-wrap gap-2 ${msg.message ? 'mt-2' : ''}`}>
                                  {msg.attachments.map((att) => (
                                    <button
                                      key={att.id}
                                      type="button"
                                      onClick={() => setPreviewAttachment(att)}
                                      className="group relative overflow-hidden rounded-md border bg-background/80 cursor-pointer"
                                      title={att.original_name}
                                    >
                                      <img
                                        src={att.url}
                                        alt={att.original_name}
                                        className="h-24 w-24 object-cover transition-transform group-hover:scale-105"
                                        loading="lazy"
                                      />
                                    </button>
                                  ))}
                                </div>
                              )}
                            </div>
                          </div>
                        );
                      })
                    )}
                    <div ref={messagesEndRef} />
                  </div>

                  <div className="shrink-0 border-t bg-[var(--xb-heading)] px-6 py-3">
                    {detail.status === TICKET_STATUS_CLOSED ? (
                      <div className="flex flex-wrap items-center justify-center gap-3 py-2 text-xs text-muted-foreground">
                        <span className="inline-flex items-center gap-1.5">
                          <CheckCircle2 className="h-4 w-4" />
                          {t('ticket.closedNotice')}
                        </span>
                        <Button
                          variant="outline"
                          size="sm"
                          className="h-7 text-xs"
                          disabled={openMutation.isPending}
                          onClick={() => openMutation.mutate(detail.id)}
                        >
                          <RotateCcw className="h-3.5 w-3.5" />
                          {t('ticket.reopenTicket')}
                        </Button>
                      </div>
                    ) : (
                      <div className="space-y-2">
                        {pendingAttachments.length > 0 && (
                          <div className="flex flex-wrap gap-2">
                            {pendingAttachments.map((item) => (
                              <div
                                key={item.id}
                                className="relative h-16 w-16 overflow-hidden rounded-md border bg-background"
                              >
                                <img
                                  src={item.previewUrl}
                                  alt={item.file.name}
                                  className="h-full w-full object-cover"
                                />
                                <button
                                  type="button"
                                  onClick={() => removePendingAttachment(item.id)}
                                  className="absolute right-0.5 top-0.5 rounded-full bg-black/70 p-0.5 text-white hover:bg-black cursor-pointer"
                                  title={t('common.delete')}
                                >
                                  <X className="h-3 w-3" />
                                </button>
                              </div>
                            ))}
                          </div>
                        )}
                        <Textarea
                          value={replyText}
                          onChange={(e) => setReplyText(e.target.value)}
                          onPaste={(e) => {
                            const items = Array.from(e.clipboardData?.items ?? []);
                            const imageFiles = items
                              .filter((item) => item.kind === 'file' && item.type.startsWith('image/'))
                              .map((item) => item.getAsFile())
                              .filter((f): f is File => Boolean(f));
                            if (imageFiles.length > 0) {
                              e.preventDefault();
                              addAttachmentFiles(imageFiles);
                            }
                          }}
                          onKeyDown={(e) => {
                            if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') {
                              e.preventDefault();
                              handleSendReply();
                            }
                          }}
                          placeholder={t('ticket.replyPlaceholder')}
                          rows={3}
                          className="resize-none text-sm"
                        />
                        <div className="flex flex-wrap items-center justify-between gap-2">
                          <div className="flex items-center gap-2">
                            <input
                              ref={fileInputRef}
                              type="file"
                              accept="image/jpeg,image/png,.jpg,.jpeg,.png"
                              multiple
                              className="hidden"
                              onChange={(e) => {
                                addAttachmentFiles(Array.from(e.target.files ?? []));
                                e.target.value = '';
                              }}
                            />
                            <Button
                              type="button"
                              variant="outline"
                              size="sm"
                              className="h-7 text-xs"
                              disabled={pendingAttachments.length >= MAX_REPLY_IMAGES}
                              onClick={() => fileInputRef.current?.click()}
                            >
                              <ImagePlus className="h-3.5 w-3.5" />
                              {t('ticket.addImage')}
                            </Button>
                            <span className="text-[11px] text-muted-foreground">
                              {t('ticket.attachmentLimitHint')}
                            </span>
                          </div>
                          <div className="flex items-center gap-2">
                            <span className="hidden text-[11px] text-muted-foreground sm:inline">
                              {t('ticket.replyShortcutHint')}
                            </span>
                            <Button
                              size="sm"
                              onClick={handleSendReply}
                              disabled={
                                (!replyText.trim() && pendingAttachments.length === 0) ||
                                replyMutation.isPending
                              }
                            >
                              {replyMutation.isPending ? (
                                <Loader2 className="h-3.5 w-3.5 animate-spin" />
                              ) : (
                                <Send className="h-3.5 w-3.5" />
                              )}
                              {t('ticket.sendReply')}
                            </Button>
                          </div>
                        </div>
                      </div>
                    )}
                  </div>
                </>
              )}
            </div>
          </div>
        </DialogContent>
      </Dialog>

      <Dialog
        open={Boolean(previewAttachment)}
        onOpenChange={(open) => {
          if (!open) setPreviewAttachment(null);
        }}
      >
        <DialogContent className="max-w-3xl p-4">
          <DialogTitle className="truncate pr-6 text-sm font-medium">
            {previewAttachment?.original_name}
          </DialogTitle>
          {previewAttachment && (
            <div className="flex flex-col items-center gap-3">
              <img
                src={previewAttachment.url}
                alt={previewAttachment.original_name}
                className="max-h-[75vh] w-auto rounded-md border object-contain"
              />
              <a
                href={previewAttachment.url}
                target="_blank"
                rel="noopener noreferrer"
                className="text-xs text-primary hover:underline"
              >
                {t('ticket.openOriginalImage')}
              </a>
            </div>
          )}
        </DialogContent>
      </Dialog>

      <UserTrafficLogsDialog
        open={trafficLogsOpen}
        onOpenChange={setTrafficLogsOpen}
        user={trafficLogsUser}
      />

      <UserLoginLogsDialog
        open={loginLogsOpen}
        onOpenChange={setLoginLogsOpen}
        user={loginLogsUser}
      />

      <UserTicketsDialog
        open={userTicketsOpen}
        onOpenChange={setUserTicketsOpen}
        user={
          detail?.user?.email
            ? { id: detail.user.id || detail.user_id, email: detail.user.email }
            : null
        }
        currentTicketId={detail?.id ?? null}
        onSelectTicket={(ticket) => {
          if (ticket.id === detail?.id) return;
          if (isReplyDirty) {
            setSwitchTargetTicket(ticket);
            return;
          }
          setActiveTicketId(ticket.id);
          setSidebarScope('user');
          setReplyText('');
          clearPendingAttachments();
        }}
      />

      <ConfirmDialog
        open={Boolean(closingTarget)}
        onOpenChange={(open) => {
          if (!open) setClosingTarget(null);
        }}
        title={t('ticket.closeConfirmTitle')}
        description={t('ticket.closeConfirmDesc', { subject: closingTarget?.subject ?? '' })}
        destructive
        loading={closeMutation.isPending}
        onConfirm={() => {
          if (closingTarget) closeMutation.mutate(closingTarget.id);
        }}
      />

      <ConfirmDialog
        open={Boolean(switchTargetTicket)}
        onOpenChange={(open) => {
          if (!open) setSwitchTargetTicket(null);
        }}
        title={t('ticket.discardDraftTitle')}
        description={t('ticket.discardDraftDesc', {
          subject: switchTargetTicket?.subject ?? '',
        })}
        destructive
        onConfirm={() => {
          if (!switchTargetTicket) return;
          setActiveTicketId(switchTargetTicket.id);
          setSidebarScope('user');
          setReplyText('');
          clearPendingAttachments();
          setUserTicketsOpen(false);
          setSwitchTargetTicket(null);
        }}
      />

      <ConfirmDialog
        open={discardConfirmOpen}
        onOpenChange={(open) => {
          setDiscardConfirmOpen(open);
          if (!open) setPendingNavigateUrl(null);
        }}
        title={t('common.unsavedChangesTitle')}
        description={t('common.unsavedReplyDesc')}
        confirmLabel={t('common.discardChanges')}
        destructive
        onConfirm={forceCloseDetail}
      />
    </div>
  );
}
