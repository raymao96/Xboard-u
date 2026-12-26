import { useMemo, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import {
  ArrowUpDown,
  ChevronDown,
  Copy,
  Loader2,
  Pencil,
  Plus,
  RefreshCw,
  Search,
  Trash2,
} from 'lucide-react';
import { toast } from 'sonner';
import { copyText } from '@/lib/clipboard';
import {
  batchGenerateCouponsCsv,
  dropCoupon,
  fetchCoupons,
  saveCoupon,
  toggleCouponShow,
  type CouponRecord,
} from '@/api/coupon';
import { fetchPlans, PLAN_PERIOD_KEYS, LEGACY_PERIOD_MAP } from '@/api/plan';
import { ConfirmDialog } from '@/components/shared/ConfirmDialog';
import { DataTablePagination } from '@/components/shared/DataTablePagination';
import { DateTimePicker, formatLocalDateTime } from '@/components/shared/DateTimePicker';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from '@/components/ui/select';
import { Skeleton } from '@/components/ui/skeleton';
import { Switch } from '@/components/ui/switch';
import { getPanelSettings } from '@/lib/settings';
import { formatCurrency, parseCents } from '@/lib/format';

function formatValidityDateTime(ts: number, includeYear: boolean): string {
  const d = new Date(ts * 1000);
  if (Number.isNaN(d.getTime())) return '—';
  const pad = (n: number) => String(n).padStart(2, '0');
  const month = pad(d.getMonth() + 1);
  const day = pad(d.getDate());
  const hour = pad(d.getHours());
  const minute = pad(d.getMinutes());
  return includeYear
    ? `${d.getFullYear()}/${month}/${day} ${hour}:${minute}`
    : `${month}/${day} ${hour}:${minute}`;
}

function CouponValidityCell({
  startedAt,
  endedAt,
}: {
  startedAt: number;
  endedAt: number;
}) {
  const { t } = useTranslation();
  const [expanded, setExpanded] = useState(false);

  const nowMs = Date.now();
  const startMs = startedAt * 1000;
  const endMs = endedAt * 1000;
  const isExpired = nowMs > endMs;
  const isNotStarted = nowMs < startMs;

  const diffDays = isExpired
    ? Math.max(0, Math.floor((nowMs - endMs) / 86_400_000))
    : isNotStarted
      ? Math.max(1, Math.abs(Math.ceil((startMs - nowMs) / 86_400_000)))
      : Math.max(0, Math.ceil((endMs - nowMs) / 86_400_000));

  const badge = isExpired
    ? {
        label: t('coupon.expired', { days: diffDays }),
        color: 'bg-red-50 text-red-600 dark:bg-red-500/10 dark:text-red-400',
      }
    : isNotStarted
      ? {
          label: t('coupon.notStarted', { days: diffDays }),
          color: 'bg-amber-50 text-amber-600 dark:bg-amber-500/10 dark:text-amber-400',
        }
      : {
          label: t('coupon.remaining', { days: diffDays }),
          color: 'bg-emerald-50 text-emerald-600 dark:bg-emerald-500/10 dark:text-emerald-400',
        };

  const fullStart = formatValidityDateTime(startedAt, true);
  const fullEnd = formatValidityDateTime(endedAt, true);
  const shortStart = formatValidityDateTime(startedAt, false);
  const shortEnd = formatValidityDateTime(endedAt, false);

  return (
    <div className="w-max">
      <button
        type="button"
        onClick={() => setExpanded((v) => !v)}
        title={`${fullStart} → ${fullEnd}`}
        aria-expanded={expanded}
        className="group -m-0.5 inline-flex cursor-pointer items-center gap-1.5 whitespace-nowrap rounded-md p-0.5 text-left transition-colors hover:bg-muted/40"
      >
        <span
          className={`shrink-0 whitespace-nowrap rounded-md px-1.5 py-0.5 text-xs font-medium ${badge.color}`}
        >
          {badge.label}
        </span>
        <span className="inline-flex shrink-0 items-center gap-1 whitespace-nowrap font-mono text-xs text-muted-foreground">
          <span>{shortStart}</span>
          <span className="shrink-0 opacity-40">→</span>
          <span>{shortEnd}</span>
        </span>
        <ChevronDown
          className={`h-3.5 w-3.5 shrink-0 text-muted-foreground/60 transition-transform duration-200 ${
            expanded ? 'rotate-180' : ''
          }`}
        />
      </button>
      {expanded && (
        <div className="mt-1.5 space-y-1 border-l-2 border-muted pl-2.5 text-xs text-muted-foreground">
          <div className="flex items-center justify-between gap-4">
            <span>{t('coupon.startTime')}</span>
            <span className="font-mono font-medium text-foreground">{fullStart}</span>
          </div>
          <div className="flex items-center justify-between gap-4">
            <span>{t('coupon.endTime')}</span>
            <span className="font-mono font-medium text-foreground">{fullEnd}</span>
          </div>
        </div>
      )}
    </div>
  );
}

function fromDatetimeLocal(str: string): number {
  const ms = Date.parse(str);
  return Number.isFinite(ms) ? Math.floor(ms / 1000) : Math.floor(Date.now() / 1000);
}

export default function CouponManagePage() {
  const { t } = useTranslation();
  const queryClient = useQueryClient();

  const [search, setSearch] = useState('');
  const [typeFilter, setTypeFilter] = useState<string>('all');
  const [sortField, setSortField] = useState<string>('created_at');
  const [sortDesc, setSortDesc] = useState(true);
  const [page, setPage] = useState(1);
  const [pageSize, setPageSize] = useState(20);

  const [dialogOpen, setDialogOpen] = useState(false);
  const [discardConfirmOpen, setDiscardConfirmOpen] = useState(false);
  const [initialSnapshot, setInitialSnapshot] = useState('');
  const [editing, setEditing] = useState<CouponRecord | null>(null);
  const [deleting, setDeleting] = useState<CouponRecord | null>(null);

  // Form states
  const [name, setName] = useState('');
  const [generateCount, setGenerateCount] = useState('');
  const [code, setCode] = useState('');
  const [type, setType] = useState<1 | 2>(1);
  const [valueInput, setValueInput] = useState('');
  const [startedAt, setStartedAt] = useState('');
  const [endedAt, setEndedAt] = useState('');
  const [limitUse, setLimitUse] = useState('');
  const [limitUsePerUser, setLimitUsePerUser] = useState('');
  const [limitPeriods, setLimitPeriods] = useState<string[]>([]);
  const [limitPlanIds, setLimitPlanIds] = useState<number[]>([]);

  const serializeCouponSnapshot = (data: {
    name: string;
    generateCount: string;
    code: string;
    type: 1 | 2;
    valueInput: string;
    startedAt: string;
    endedAt: string;
    limitUse: string;
    limitUsePerUser: string;
    limitPeriods: string[];
    limitPlanIds: number[];
  }) => JSON.stringify(data);

  const isDirty =
    dialogOpen &&
    initialSnapshot !== '' &&
    serializeCouponSnapshot({
      name,
      generateCount,
      code,
      type,
      valueInput,
      startedAt,
      endedAt,
      limitUse,
      limitUsePerUser,
      limitPeriods,
      limitPlanIds,
    }) !== initialSnapshot;

  const requestCloseDialog = () => {
    if (isDirty) {
      setDiscardConfirmOpen(true);
    } else {
      setDialogOpen(false);
    }
  };

  const filters = useMemo(() => {
    const arr: Array<{ id: string; value: unknown }> = [];
    if (search.trim()) arr.push({ id: 'name', value: search.trim() });
    if (typeFilter !== 'all') arr.push({ id: 'type', value: [Number(typeFilter)] });
    return arr;
  }, [search, typeFilter]);

  const couponsQuery = useQuery({
    queryKey: ['admin-coupons', page, pageSize, filters, sortField, sortDesc],
    queryFn: () =>
      fetchCoupons({
        current: page,
        pageSize,
        filter: filters.length > 0 ? filters : undefined,
        sort: [{ id: sortField, desc: sortDesc }],
      }),
  });

  const plansQuery = useQuery({
    queryKey: ['admin-plans'],
    queryFn: fetchPlans,
  });

  const invalidate = () => void queryClient.invalidateQueries({ queryKey: ['admin-coupons'] });

  const saveMutation = useMutation({
    mutationFn: saveCoupon,
    onSuccess: () => {
      toast.success(t('common.saveSuccess'));
      setDialogOpen(false);
      invalidate();
    },
  });

  const batchMutation = useMutation({
    mutationFn: batchGenerateCouponsCsv,
    onSuccess: () => {
      toast.success(t('coupon.batchSuccess'));
      setDialogOpen(false);
      invalidate();
    },
  });

  const toggleMutation = useMutation({
    mutationFn: toggleCouponShow,
    onSuccess: () => {
      toast.success(t('common.operationSuccess'));
      invalidate();
    },
  });

  const dropMutation = useMutation({
    mutationFn: dropCoupon,
    onSuccess: () => {
      toast.success(t('common.deleteSuccess'));
      setDeleting(null);
      invalidate();
    },
  });

  const toggleSort = (field: string) => {
    if (sortField === field) setSortDesc((v) => !v);
    else {
      setSortField(field);
      setSortDesc(true);
    }
  };

  const openCreate = () => {
    const now = Math.floor(Date.now() / 1000);
    const nextStartedAt = formatLocalDateTime(new Date(now * 1000));
    const nextEndedAt = formatLocalDateTime(new Date((now + 30 * 86400) * 1000));
    setEditing(null);
    setName('');
    setGenerateCount('');
    setCode('');
    setType(1);
    setValueInput('');
    setStartedAt(nextStartedAt);
    setEndedAt(nextEndedAt);
    setLimitUse('');
    setLimitUsePerUser('');
    setLimitPeriods([]);
    setLimitPlanIds([]);
    setInitialSnapshot(
      serializeCouponSnapshot({
        name: '',
        generateCount: '',
        code: '',
        type: 1,
        valueInput: '',
        startedAt: nextStartedAt,
        endedAt: nextEndedAt,
        limitUse: '',
        limitUsePerUser: '',
        limitPeriods: [],
        limitPlanIds: [],
      }),
    );
    setDiscardConfirmOpen(false);
    setDialogOpen(true);
  };

  const openEdit = (coupon: CouponRecord) => {
    const nextName = coupon.name;
    const nextCode = coupon.code;
    const nextType = coupon.type;
    const nextValueInput =
      coupon.type === 1 ? String(coupon.value / 100) : String(coupon.value);
    const nextStartedAt = formatLocalDateTime(new Date(coupon.started_at * 1000));
    const nextEndedAt = formatLocalDateTime(new Date(coupon.ended_at * 1000));
    const nextLimitUse = coupon.limit_use != null ? String(coupon.limit_use) : '';
    const nextLimitUsePerUser =
      coupon.limit_use_with_user != null ? String(coupon.limit_use_with_user) : '';
    const stored = coupon.limit_period ?? [];
    const nextLimitPeriods = PLAN_PERIOD_KEYS.filter(
      (period) => stored.includes(period) || stored.includes(LEGACY_PERIOD_MAP[period]),
    );
    const nextLimitPlanIds = (coupon.limit_plan_ids ?? []).map(Number);

    setEditing(coupon);
    setName(nextName);
    setGenerateCount('');
    setCode(nextCode);
    setType(nextType);
    setValueInput(nextValueInput);
    setStartedAt(nextStartedAt);
    setEndedAt(nextEndedAt);
    setLimitUse(nextLimitUse);
    setLimitUsePerUser(nextLimitUsePerUser);
    setLimitPeriods(nextLimitPeriods);
    setLimitPlanIds(nextLimitPlanIds);
    setInitialSnapshot(
      serializeCouponSnapshot({
        name: nextName,
        generateCount: '',
        code: nextCode,
        type: nextType,
        valueInput: nextValueInput,
        startedAt: nextStartedAt,
        endedAt: nextEndedAt,
        limitUse: nextLimitUse,
        limitUsePerUser: nextLimitUsePerUser,
        limitPeriods: nextLimitPeriods,
        limitPlanIds: nextLimitPlanIds,
      }),
    );
    setDiscardConfirmOpen(false);
    setDialogOpen(true);
  };

  const handleSubmit = (e: React.FormEvent) => {
    e.preventDefault();
    const trimmedName = name.trim();
    const rawVal = Number(valueInput);
    const intVal = type === 1 ? parseCents(valueInput) : rawVal;
    if (!trimmedName || intVal === null || !Number.isSafeInteger(intVal) || intVal <= 0 || (type === 2 && intVal > 100)) {
      toast.error(t('coupon.validationError'));
      return;
    }

    const startTs = fromDatetimeLocal(startedAt);
    const endTs = fromDatetimeLocal(endedAt);
    if (endTs <= startTs) {
      toast.error(t('coupon.dateRangeError'));
      return;
    }

    const countNum = Number(generateCount);
    if (!editing && Number.isFinite(countNum) && countNum > 0) {
      batchMutation.mutate({
        generate_count: Math.min(500, Math.floor(countNum)),
        name: trimmedName,
        type,
        value: intVal,
        started_at: startTs,
        ended_at: endTs,
        limit_use: limitUse.trim() !== '' ? Number(limitUse) : null,
        limit_use_with_user:
          limitUsePerUser.trim() !== '' ? Number(limitUsePerUser) : null,
        limit_plan_ids: limitPlanIds.length > 0 ? limitPlanIds : null,
        limit_period: limitPeriods.length > 0 ? limitPeriods : null,
      });
      return;
    }

    saveMutation.mutate({
      ...(editing ? { id: editing.id } : {}),
      name: trimmedName,
      type,
      value: intVal,
      started_at: startTs,
      ended_at: endTs,
      limit_use: limitUse.trim() !== '' ? Number(limitUse) : null,
      limit_use_with_user:
        limitUsePerUser.trim() !== '' ? Number(limitUsePerUser) : null,
      limit_plan_ids: limitPlanIds.length > 0 ? limitPlanIds : null,
      limit_period: limitPeriods.length > 0 ? limitPeriods : null,
      ...(code.trim() ? { code: code.trim() } : {}),
    });
  };

  const coupons = couponsQuery.data?.data ?? [];
  const total = couponsQuery.data?.total ?? 0;

  return (
    <div className="space-y-4">
      <div>
        <h2 className="text-2xl font-bold tracking-tight">{t('nav.couponManagement')}</h2>
        <p className="mt-1 text-sm text-muted-foreground">{t('coupon.pageSubtitle')}</p>
      </div>

      <div className="flex flex-wrap items-center gap-2.5">
        <Button variant="outline" size="sm" onClick={openCreate}>
          <Plus className="h-4 w-4" />
          {t('coupon.create')}
        </Button>

        <div className="relative min-w-[200px] flex-1 max-w-xs">
          <Search className="pointer-events-none absolute left-3 top-2.5 h-4 w-4 text-muted-foreground" />
          <Input
            value={search}
            onChange={(e) => {
              setSearch(e.target.value);
              setPage(1);
            }}
            placeholder={t('coupon.searchPlaceholder')}
            className="h-8 pl-9 text-sm"
          />
        </div>

        <Select
          value={typeFilter}
          onValueChange={(v) => {
            setTypeFilter(v);
            setPage(1);
          }}
        >
          <SelectTrigger className="h-8 w-[140px] text-xs">
            <SelectValue />
          </SelectTrigger>
          <SelectContent>
            <SelectItem value="all">{t('coupon.allTypes')}</SelectItem>
            <SelectItem value="1">{t('coupon.typeAmount')}</SelectItem>
            <SelectItem value="2">{t('coupon.typePercent')}</SelectItem>
          </SelectContent>
        </Select>

        <Button
          variant="outline"
          size="icon"
          className="ml-auto h-8 w-8"
          onClick={() => void couponsQuery.refetch()}
          disabled={couponsQuery.isFetching}
          title={t('common.refresh')}
        >
          <RefreshCw className={`h-3.5 w-3.5 ${couponsQuery.isFetching ? 'animate-spin' : ''}`} />
        </Button>
      </div>

      <div className="overflow-x-auto rounded-lg border bg-card/60">
        {couponsQuery.isLoading ? (
          <div className="space-y-2 p-4">
            {Array.from({ length: 4 }).map((_, i) => (
              <Skeleton key={i} className="h-12 w-full" />
            ))}
          </div>
        ) : couponsQuery.isError ? (
          <div role="alert" className="flex flex-col items-center justify-center gap-3 px-4 py-12 text-center">
            <p className="text-sm text-destructive">
              {couponsQuery.error instanceof Error
                ? couponsQuery.error.message
                : t('error.500.description')}
            </p>
            <Button
              variant="outline"
              size="sm"
              onClick={() => void couponsQuery.refetch()}
              disabled={couponsQuery.isFetching}
            >
              <RefreshCw
                className={`h-3.5 w-3.5 ${couponsQuery.isFetching ? 'animate-spin' : ''}`}
              />
              {t('common.refresh')}
            </Button>
          </div>
        ) : (
          <table className="w-full min-w-[900px] text-sm">
            <thead className="border-b bg-muted/40 text-left text-xs text-muted-foreground">
              <tr>
                <th className="py-3 pl-4 pr-2.5 font-medium">
                  <button
                    type="button"
                    className="inline-flex items-center gap-1 hover:text-foreground cursor-pointer"
                    onClick={() => toggleSort('id')}
                  >
                    ID
                    <ArrowUpDown className="h-3 w-3" />
                  </button>
                </th>
                <th className="px-2.5 py-3 font-medium">{t('coupon.enable')}</th>
                <th className="px-2.5 py-3 font-medium">{t('coupon.name')}</th>
                <th className="px-2.5 py-3 font-medium">
                  <button
                    type="button"
                    className="inline-flex items-center gap-1 hover:text-foreground cursor-pointer"
                    onClick={() => toggleSort('type')}
                  >
                    {t('coupon.type')}
                    <ArrowUpDown className="h-3 w-3" />
                  </button>
                </th>
                <th className="px-2.5 py-3 font-medium">
                  <button
                    type="button"
                    className="inline-flex items-center gap-1 hover:text-foreground cursor-pointer"
                    onClick={() => toggleSort('code')}
                  >
                    {t('coupon.code')}
                    <ArrowUpDown className="h-3 w-3" />
                  </button>
                </th>
                <th className="px-2.5 py-3 font-medium">
                  <button
                    type="button"
                    className="inline-flex items-center gap-1 hover:text-foreground cursor-pointer"
                    onClick={() => toggleSort('limit_use')}
                  >
                    {t('coupon.limitUse')}
                    <ArrowUpDown className="h-3 w-3" />
                  </button>
                </th>
                <th className="px-2.5 py-3 font-medium">{t('coupon.limitUsePerUser')}</th>
                <th className="px-2.5 py-3 pr-3 font-medium">{t('coupon.validity')}</th>
                <th className="sticky right-0 w-24 border-l bg-card py-3 pl-2.5 pr-4 text-right font-medium shadow-[-6px_0_12px_-6px_rgba(0,0,0,0.08)] dark:shadow-[-6px_0_12px_-6px_rgba(0,0,0,0.35)]">
                  {t('common.actions')}
                </th>
              </tr>
            </thead>
            <tbody className="divide-y">
              {coupons.length === 0 ? (
                <tr>
                  <td colSpan={9} className="py-12 text-center text-sm text-muted-foreground">
                    {t('coupon.empty')}
                  </td>
                </tr>
              ) : (
                coupons.map((coupon) => (
                  <tr key={coupon.id} className="hover:bg-muted/30">
                    <td className="whitespace-nowrap py-3 pl-4 pr-2.5 font-mono text-xs text-muted-foreground">
                      #{coupon.id}
                    </td>
                    <td className="px-2.5 py-3">
                      <Switch
                        checked={Boolean(coupon.show)}
                        onCheckedChange={() => toggleMutation.mutate(coupon.id)}
                      />
                    </td>
                    <td
                      className="max-w-[200px] truncate whitespace-nowrap px-2.5 py-3 font-medium"
                      title={coupon.name}
                    >
                      {coupon.name}
                    </td>
                    <td className="whitespace-nowrap px-2.5 py-3">
                      <Badge variant="secondary" className="font-mono text-xs">
                        {coupon.type === 1
                          ? `${t('coupon.typeAmount')} · ${formatCurrency(coupon.value)}`
                          : `${t('coupon.typePercent')} · ${coupon.value}%`}
                      </Badge>
                    </td>
                    <td className="whitespace-nowrap px-2.5 py-3 font-mono text-xs">
                      <div className="flex items-center gap-1.5">
                        <code>{coupon.code}</code>
                        <button
                          type="button"
                          className="shrink-0 text-muted-foreground hover:text-foreground cursor-pointer"
                          onClick={() => void copyText(coupon.code)}
                        >
                          <Copy className="h-3 w-3" />
                        </button>
                      </div>
                    </td>
                    <td className="whitespace-nowrap px-2.5 py-3 font-mono text-xs">
                      {coupon.limit_use != null ? coupon.limit_use : '∞'}
                    </td>
                    <td className="whitespace-nowrap px-2.5 py-3 font-mono text-xs">
                      {coupon.limit_use_with_user != null ? coupon.limit_use_with_user : '∞'}
                    </td>
                    <td className="whitespace-nowrap px-2.5 py-3 pr-3 text-xs">
                      <CouponValidityCell
                        startedAt={coupon.started_at}
                        endedAt={coupon.ended_at}
                      />
                    </td>
                    <td className="sticky right-0 border-l bg-card py-3 pl-2.5 pr-4 text-right shadow-[-6px_0_12px_-6px_rgba(0,0,0,0.08)] dark:shadow-[-6px_0_12px_-6px_rgba(0,0,0,0.35)]">
                      <div className="inline-flex items-center gap-1">
                        <Button
                          variant="ghost"
                          size="sm"
                          onClick={() => openEdit(coupon)}
                          title={t('common.edit')}
                        >
                          <Pencil className="h-4 w-4" />
                        </Button>
                        <Button
                          variant="ghost"
                          size="sm"
                          className="text-destructive hover:text-destructive"
                          onClick={() => setDeleting(coupon)}
                          title={t('common.delete')}
                        >
                          <Trash2 className="h-4 w-4" />
                        </Button>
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

      {/* Add / Edit Coupon Dialog */}
      <Dialog
        open={dialogOpen}
        onOpenChange={(next) => {
          if (next) setDialogOpen(true);
          else requestCloseDialog();
        }}
      >
        <DialogContent
          className="flex max-h-[90vh] max-w-2xl flex-col gap-0 overflow-hidden p-0"
          onInteractOutside={(e) => e.preventDefault()}
          onPointerDownOutside={(e) => e.preventDefault()}
          onEscapeKeyDown={(e) => {
            e.preventDefault();
            requestCloseDialog();
          }}
        >
          <DialogHeader className="shrink-0 border-b bg-[var(--xb-heading)] px-6 py-4">
            <DialogTitle>{editing ? t('coupon.editTitle') : t('coupon.createTitle')}</DialogTitle>
            <DialogDescription>{t('coupon.dialogDescription')}</DialogDescription>
          </DialogHeader>

          <form onSubmit={handleSubmit} className="flex min-h-0 flex-1 flex-col">
            <div className="flex-1 space-y-4 overflow-y-auto px-6 py-5">
              <div className="space-y-1.5">
                <Label className="text-sm">{t('coupon.name')} *</Label>
                <Input
                  value={name}
                  onChange={(e) => setName(e.target.value)}
                  placeholder={t('coupon.namePlaceholder')}
                />
              </div>

              {!editing && (
                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                  <div className="space-y-1.5">
                    <Label className="text-sm">{t('coupon.batchCount')}</Label>
                    <Input
                      type="number"
                      min={1}
                      max={500}
                      value={generateCount}
                      onChange={(e) => setGenerateCount(e.target.value)}
                      placeholder={t('coupon.batchCountPlaceholder')}
                    />
                  </div>
                  {(!generateCount || Number(generateCount) <= 0) && (
                    <div className="space-y-1.5">
                      <Label className="text-sm">{t('coupon.customCode')}</Label>
                      <Input
                        value={code}
                        onChange={(e) => setCode(e.target.value)}
                        placeholder={t('coupon.customCodePlaceholder')}
                        className="font-mono text-sm"
                      />
                    </div>
                  )}
                </div>
              )}

              <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div className="space-y-1.5">
                  <Label className="text-sm">{t('coupon.type')}</Label>
                  <Select value={String(type)} onValueChange={(v) => setType(Number(v) as 1 | 2)}>
                    <SelectTrigger>
                      <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                      <SelectItem value="1">{t('coupon.typeAmount')}</SelectItem>
                      <SelectItem value="2">{t('coupon.typePercent')}</SelectItem>
                    </SelectContent>
                  </Select>
                </div>

                <div className="space-y-1.5">
                  <Label className="text-sm">
                    {type === 1 ? t('coupon.valueYuan') : t('coupon.valuePercent')}
                  </Label>
                  <div className="relative flex items-center">
                    <Input
                      type="number"
                      min={type === 1 ? 0.01 : 1}
                      max={type === 2 ? 100 : undefined}
                      step={type === 1 ? '0.01' : '1'}
                      className="pr-10 font-mono text-sm"
                      value={valueInput}
                      onChange={(e) => setValueInput(e.target.value)}
                    />
                    <span className="pointer-events-none absolute right-3 text-xs text-muted-foreground">
                      {type === 1 ? getPanelSettings().currency_symbol : '%'}
                    </span>
                  </div>
                </div>
              </div>

              <div className="space-y-2">
                <div className="flex flex-wrap gap-1.5">
                  {(
                    [
                      [7, 'preset1Week'],
                      [14, 'preset2Weeks'],
                      [30, 'preset1Month'],
                      [90, 'preset3Months'],
                      [180, 'preset6Months'],
                      [365, 'preset1Year'],
                    ] as const
                  ).map(([days, key]) => (
                    <Button
                      key={days}
                      type="button"
                      variant="outline"
                      size="sm"
                      className="h-7 px-2 text-xs"
                      onClick={() => {
                        const now = new Date();
                        const end = new Date(now.getTime() + days * 86_400_000);
                        const fmt = (d: Date) => {
                          const pad = (n: number) => String(n).padStart(2, '0');
                          return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
                        };
                        setStartedAt(fmt(now));
                        setEndedAt(fmt(end));
                      }}
                    >
                      {t(`common.datePicker.${key}`)}
                    </Button>
                  ))}
                </div>

                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                  <div className="space-y-1.5">
                    <Label className="text-sm">{t('coupon.startedAt')}</Label>
                    <DateTimePicker value={startedAt} onChange={setStartedAt} />
                  </div>
                  <div className="space-y-1.5">
                    <Label className="text-sm">{t('coupon.endedAt')}</Label>
                    <DateTimePicker value={endedAt} onChange={setEndedAt} />
                  </div>
                </div>
              </div>

              <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div className="space-y-1.5">
                  <Label className="text-sm">{t('coupon.limitUse')}</Label>
                  <Input
                    type="number"
                    min={1}
                    value={limitUse}
                    onChange={(e) => setLimitUse(e.target.value)}
                    placeholder={t('plan.unlimited')}
                  />
                </div>
                <div className="space-y-1.5">
                  <Label className="text-sm">{t('coupon.limitUsePerUser')}</Label>
                  <Input
                    type="number"
                    min={1}
                    value={limitUsePerUser}
                    onChange={(e) => setLimitUsePerUser(e.target.value)}
                    placeholder={t('plan.unlimited')}
                  />
                </div>
              </div>

              <div className="space-y-1.5">
                <Label className="text-sm">{t('coupon.limitPeriods')}</Label>
                <div className="flex flex-wrap gap-3 rounded-lg border bg-[var(--input-bg)] p-3">
                  {PLAN_PERIOD_KEYS.map((p) => {
                    const checked = limitPeriods.includes(p);
                    return (
                      <label key={p} className="flex items-center gap-1.5 text-xs">
                        <Checkbox
                          checked={checked}
                          onCheckedChange={(c) =>
                            setLimitPeriods(
                              c
                                ? [...limitPeriods, p]
                                : limitPeriods.filter((item) => item !== p),
                            )
                          }
                        />
                        <span>{t(`order.periods.${LEGACY_PERIOD_MAP[p]}`, { defaultValue: p })}</span>
                      </label>
                    );
                  })}
                </div>
              </div>

              <div className="space-y-1.5">
                <Label className="text-sm">{t('coupon.limitPlans')}</Label>
                <div className="flex flex-wrap gap-3 rounded-lg border bg-[var(--input-bg)] p-3">
                  {plansQuery.isError ? (
                    <div role="alert" className="flex w-full items-center justify-between gap-2 text-xs text-destructive">
                      <span>
                        {plansQuery.error instanceof Error
                          ? plansQuery.error.message
                          : t('error.500.description')}
                      </span>
                      <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        className="h-7 px-2 text-xs"
                        onClick={() => void plansQuery.refetch()}
                        disabled={plansQuery.isFetching}
                      >
                        <RefreshCw
                          className={`h-3 w-3 ${plansQuery.isFetching ? 'animate-spin' : ''}`}
                        />
                        {t('common.refresh')}
                      </Button>
                    </div>
                  ) : (plansQuery.data ?? []).length === 0 ? (
                    <span className="text-xs text-muted-foreground">{t('plan.empty')}</span>
                  ) : (
                    (plansQuery.data ?? []).map((p) => {
                      const checked = limitPlanIds.includes(p.id);
                      return (
                        <label key={p.id} className="flex items-center gap-1.5 text-xs">
                          <Checkbox
                            checked={checked}
                            onCheckedChange={(c) =>
                              setLimitPlanIds(
                                c
                                  ? [...limitPlanIds, p.id]
                                  : limitPlanIds.filter((id) => id !== p.id),
                              )
                            }
                          />
                          <span>{p.name}</span>
                        </label>
                      );
                    })
                  )}
                </div>
              </div>
            </div>

            <div className="flex shrink-0 justify-end gap-2 border-t bg-[var(--xb-heading)] px-6 py-3.5">
              <Button
                type="button"
                variant="ghost"
                onClick={requestCloseDialog}
                disabled={saveMutation.isPending || batchMutation.isPending}
              >
                {t('common.cancel')}
              </Button>
              <Button
                type="submit"
                disabled={saveMutation.isPending || batchMutation.isPending}
              >
                {(saveMutation.isPending || batchMutation.isPending) && (
                  <Loader2 className="h-4 w-4 animate-spin" />
                )}
                {t('common.confirm')}
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>

      <ConfirmDialog
        open={Boolean(deleting)}
        onOpenChange={(o) => !o && setDeleting(null)}
        title={t('coupon.deleteTitle')}
        description={t('coupon.deleteDescription', { name: deleting?.name ?? '' })}
        loading={dropMutation.isPending}
        onConfirm={() => deleting && dropMutation.mutate(deleting.id)}
      />

      <ConfirmDialog
        open={discardConfirmOpen}
        onOpenChange={setDiscardConfirmOpen}
        title={t('common.unsavedChangesTitle')}
        description={t('common.unsavedChangesDesc')}
        confirmLabel={t('common.discardChanges')}
        destructive
        onConfirm={() => {
          setDiscardConfirmOpen(false);
          setDialogOpen(false);
        }}
      />
    </div>
  );
}
