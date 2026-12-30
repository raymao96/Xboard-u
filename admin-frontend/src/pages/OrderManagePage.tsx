import { useEffect, useMemo, useState, useSyncExternalStore } from 'react';
import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useNavigate, useSearchParams } from 'react-router-dom';
import { useTranslation } from 'react-i18next';
import {
  ArrowUpDown,
  CheckCircle2,
  ChevronDown,
  Clock,
  Copy,
  ExternalLink,
  Eye,
  Loader2,
  MinusCircle,
  MoreHorizontal,
  Plus,
  RefreshCw,
  Search,
  XCircle,
} from 'lucide-react';
import { toast } from 'sonner';
import { copyText } from '@/lib/clipboard';
import {
  formatIpLocation,
  getIpLocationVersion,
  preloadIpLocationConverter,
  subscribeIpLocationReady,
} from '@/lib/ipLocation';
import {
  assignOrder,
  cancelOrder,
  fetchOrders,
  getOrderDetail,
  markOrderPaid,
  updateOrderCommission,
  type OrderFilter,
  type OrderRecord,
} from '@/api/order';
import { fetchPlans } from '@/api/plan';
import { AssignOrderFields, initialAssignment } from '@/components/order/AssignOrderFields';
import { ConfirmDialog } from '@/components/shared/ConfirmDialog';
import { DataTablePagination } from '@/components/shared/DataTablePagination';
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
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
  Popover,
  PopoverContent,
  PopoverTrigger,
} from '@/components/ui/popover';
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from '@/components/ui/select';
import { Skeleton } from '@/components/ui/skeleton';
import { Switch } from '@/components/ui/switch';
import { formatCurrency, formatTimestamp, parseCents } from '@/lib/format';

function renderOrderStatusIcon(status: number) {
  switch (status) {
    case 0:
      return <Clock className="h-4 w-4 shrink-0 text-amber-500" />;
    case 1:
      return <RefreshCw className="h-4 w-4 shrink-0 text-blue-500" />;
    case 2:
      return <XCircle className="h-4 w-4 shrink-0 text-red-500" />;
    case 3:
      return <CheckCircle2 className="h-4 w-4 shrink-0 text-emerald-500" />;
    case 4:
      return <MinusCircle className="h-4 w-4 shrink-0 text-muted-foreground" />;
    default:
      return null;
  }
}

function renderCommissionStatusIcon(status: number) {
  switch (status) {
    case 0:
      return <Clock className="h-4 w-4 shrink-0 text-amber-500" />;
    case 1:
      return <RefreshCw className="h-4 w-4 shrink-0 text-blue-500" />;
    case 2:
      return <CheckCircle2 className="h-4 w-4 shrink-0 text-emerald-500" />;
    case 3:
      return <XCircle className="h-4 w-4 shrink-0 text-muted-foreground" />;
    default:
      return null;
  }
}

function hasEffectiveCommission(order: OrderRecord): boolean {
  return (
    Boolean(order.invite_user_id) &&
    (order.commission_balance ?? 0) > 0 &&
    ![0, 2].includes(order.status)
  );
}

export default function OrderManagePage() {
  const { t, i18n } = useTranslation();
  useSyncExternalStore(subscribeIpLocationReady, getIpLocationVersion);
  const navigate = useNavigate();
  const queryClient = useQueryClient();
  const [searchParams] = useSearchParams();

  const [searchDraft, setSearchDraft] = useState('');
  const [search, setSearch] = useState('');
  const [userIdFilter, setUserIdFilter] = useState<string>(() => searchParams.get('user_id') || '');
  const [typeFilter, setTypeFilter] = useState<string>('all');
  const [periodFilter, setPeriodFilter] = useState<string>('all');
  const [statusFilter, setStatusFilter] = useState<string>('all');
  const [commissionFilter, setCommissionFilter] = useState<string>('all');
  const [remarksFilter, setRemarksFilter] = useState<string[]>([]);
  const [paymentFilter, setPaymentFilter] = useState<string[]>([]);
  const [onlyCommission, setOnlyCommission] = useState(false);
  const [sortField, setSortField] = useState<string>('created_at');
  const [sortDesc, setSortDesc] = useState(true);
  const [page, setPage] = useState(1);
  const [pageSize, setPageSize] = useState(20);

  const [assignOpen, setAssignOpen] = useState(false);
  const [assignEmail, setAssignEmail] = useState('');
  const [assignment, setAssignment] = useState(() => initialAssignment());

  const [detailOrderId, setDetailOrderId] = useState<number | null>(null);
  const [confirmPaidTradeNo, setConfirmPaidTradeNo] = useState<string | null>(null);
  const [confirmCancelTradeNo, setConfirmCancelTradeNo] = useState<string | null>(null);

  useEffect(() => {
    const uid = searchParams.get('user_id');
    if (uid) setUserIdFilter(uid);
  }, [searchParams]);

  useEffect(() => {
    const next = searchDraft.trim();
    if (next === search) return;
    const apply = () => {
      setPage(1);
      setSearch(next);
    };
    if (!next) {
      apply();
      return;
    }
    const timer = window.setTimeout(apply, 250);
    return () => window.clearTimeout(timer);
  }, [searchDraft, search]);

  const filters = useMemo<OrderFilter[]>(() => {
    const arr: OrderFilter[] = [];
    const q = search.trim();
    if (q) {
      arr.push({ id: 'trade_no', value: `like:${q}` });
    }
    if (userIdFilter.trim()) {
      const val = userIdFilter.startsWith('eq:') ? userIdFilter : `eq:${userIdFilter}`;
      arr.push({ id: 'user_id', value: val });
    }
    if (typeFilter !== 'all') {
      arr.push({ id: 'type', value: `eq:${typeFilter}` });
    }
    if (periodFilter !== 'all') {
      arr.push({ id: 'period', value: `eq:${periodFilter}` });
    }
    if (statusFilter !== 'all') {
      arr.push({ id: 'status', value: `eq:${statusFilter}` });
    }
    if (commissionFilter !== 'all') {
      arr.push({ id: 'commission_status', value: `eq:${commissionFilter}` });
    }
    if (remarksFilter.length > 0) {
      arr.push({ id: 'user_remarks', value: remarksFilter });
    }
    if (paymentFilter.length > 0) {
      arr.push({ id: 'payment_id', value: paymentFilter });
    }
    return arr;
  }, [search, userIdFilter, typeFilter, periodFilter, statusFilter, commissionFilter, remarksFilter, paymentFilter]);

  const ordersQuery = useQuery({
    queryKey: ['admin-orders', page, pageSize, onlyCommission, filters, sortField, sortDesc],
    placeholderData: keepPreviousData,
    queryFn: () =>
      fetchOrders({
        current: page,
        pageSize,
        is_commission: (onlyCommission || commissionFilter !== 'all') || undefined,
        filter: filters.length > 0 ? filters : undefined,
        sort: [{ id: sortField, desc: sortDesc }],
      }),
  });

  const plansQuery = useQuery({
    queryKey: ['admin-plans'],
    queryFn: fetchPlans,
  });

  const detailQuery = useQuery({
    queryKey: ['admin-order-detail', detailOrderId, i18n.language],
    queryFn: async () => {
      const [order] = await Promise.all([
        getOrderDetail(detailOrderId!, i18n.language),
        preloadIpLocationConverter(i18n.language).catch(() => {}),
      ]);
      return order;
    },
    enabled: Boolean(detailOrderId),
  });

  const invalidate = () => void queryClient.invalidateQueries({ queryKey: ['admin-orders'] });

  const assignMutation = useMutation({
    mutationFn: assignOrder,
    onSuccess: () => {
      toast.success(t('order.assignSuccess'));
      setAssignOpen(false);
      invalidate();
    },
  });

  const paidMutation = useMutation({
    mutationFn: markOrderPaid,
    onSuccess: () => {
      toast.success(t('common.operationSuccess'));
      setConfirmPaidTradeNo(null);
      invalidate();
    },
  });

  const cancelMutation = useMutation({
    mutationFn: cancelOrder,
    onSuccess: () => {
      toast.success(t('common.operationSuccess'));
      setConfirmCancelTradeNo(null);
      invalidate();
    },
  });

  const commissionMutation = useMutation({
    mutationFn: updateOrderCommission,
    onSuccess: () => {
      toast.success(t('common.operationSuccess'));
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

  const handleAssignSubmit = (e: React.FormEvent) => {
    e.preventDefault();
    const email = assignEmail.trim();
    const pid = Number(assignment.planId);
    const cents = parseCents(assignment.amountYuan);
    if (!email || !pid || cents === null || cents < 0) {
      toast.error(t('order.assignValidationError'));
      return;
    }
    assignMutation.mutate({
      email,
      plan_id: pid,
      period: assignment.period,
      total_amount: cents,
    });
  };

  const orders = ordersQuery.data?.data ?? [];
  const total = ordersQuery.data?.total ?? 0;
  const remarksOptions = ordersQuery.data?.remarks_options ?? [];
  const paymentOptions = ordersQuery.data?.payment_options ?? [];

  const toggleMultiFilter = (
    current: string[],
    value: string,
    setter: (next: string[]) => void,
  ) => {
    setter(current.includes(value) ? current.filter((item) => item !== value) : [...current, value]);
    setPage(1);
  };

  const renderPaymentLabel = (order: OrderRecord, size: 'table' | 'detail' = 'table') => {
    const isDetail = size === 'detail';
    if (order.callback_no === 'manual_operation') {
      return (
        <Badge variant="outline">
          {t('order.paymentManual')}
        </Badge>
      );
    }
    if (order.payment?.name) {
      return (
        <span className={isDetail ? 'text-base font-medium' : 'text-xs font-medium'}>
          {order.payment.name}
          {order.payment.payment && (
            <span className={`ml-1 font-mono text-muted-foreground ${isDetail ? 'text-xs font-normal' : 'text-[10px]'}`}>
              ({order.payment.payment})
            </span>
          )}
        </span>
      );
    }
    if (order.payment_id) {
      return (
        <Badge variant="secondary" className="font-mono">
          #{order.payment_id} ({t('order.paymentDeleted')})
        </Badge>
      );
    }
    if ([1, 3, 4].includes(order.status) && order.total_amount <= 0) {
      return (
        <Badge variant="outline">
          {t('order.paymentFree')}
        </Badge>
      );
    }
    return (
      <span className={isDetail ? 'text-base font-medium text-muted-foreground' : 'text-xs text-muted-foreground'}>
        {t('order.paymentEmpty')}
      </span>
    );
  };
  useEffect(() => {
    if (ordersQuery.data) setPage((current) => Math.min(current, Math.max(1, Math.ceil(total / pageSize))));
  }, [ordersQuery.data, total, pageSize]);

  return (
    <div className="space-y-4">
      <div>
        <h2 className="text-2xl font-bold tracking-tight">{t('nav.orderManagement')}</h2>
        <p className="mt-1 text-sm text-muted-foreground">{t('order.pageSubtitle')}</p>
      </div>

      {/* Single-Row Toolbar */}
      <div className="flex flex-wrap items-center gap-2">
        <Button
          variant="outline"
          size="sm"
          onClick={() => {
            setAssignEmail('');
            setAssignment(initialAssignment(plansQuery.data));
            setAssignOpen(true);
          }}
        >
          <Plus className="h-4 w-4" />
          {t('order.create')}
        </Button>

        <div className="relative w-[180px] sm:w-[200px] shrink-0">
          <Search className="pointer-events-none absolute left-2.5 top-2.5 h-3.5 w-3.5 text-muted-foreground" />
          <Input
            value={searchDraft}
            onChange={(e) => setSearchDraft(e.target.value)}
            placeholder={t('order.searchPlaceholder')}
            className="h-8 pl-8 text-sm"
          />
        </div>

        <Select
          value={typeFilter}
          onValueChange={(v) => {
            setTypeFilter(v);
            setPage(1);
          }}
        >
          <SelectTrigger className="h-8 w-[105px] text-xs">
            <SelectValue />
          </SelectTrigger>
          <SelectContent>
            <SelectItem value="all">{t('order.allTypes')}</SelectItem>
            <SelectItem value="1">{t('order.types.1')}</SelectItem>
            <SelectItem value="2">{t('order.types.2')}</SelectItem>
            <SelectItem value="3">{t('order.types.3')}</SelectItem>
            <SelectItem value="4">{t('order.types.4')}</SelectItem>
          </SelectContent>
        </Select>

        <Select
          value={periodFilter}
          onValueChange={(v) => {
            setPeriodFilter(v);
            setPage(1);
          }}
        >
          <SelectTrigger className="h-8 w-[115px] text-xs">
            <SelectValue />
          </SelectTrigger>
          <SelectContent>
            <SelectItem value="all">{t('order.allPeriods')}</SelectItem>
            <SelectItem value="monthly">{t('order.periods.month_price')}</SelectItem>
            <SelectItem value="quarterly">{t('order.periods.quarter_price')}</SelectItem>
            <SelectItem value="half_yearly">{t('order.periods.half_year_price')}</SelectItem>
            <SelectItem value="yearly">{t('order.periods.year_price')}</SelectItem>
            <SelectItem value="two_yearly">{t('order.periods.two_year_price')}</SelectItem>
            <SelectItem value="three_yearly">{t('order.periods.three_year_price')}</SelectItem>
            <SelectItem value="onetime">{t('order.periods.onetime_price')}</SelectItem>
            <SelectItem value="reset_traffic">{t('order.periods.reset_price')}</SelectItem>
          </SelectContent>
        </Select>

        <Select
          value={statusFilter}
          onValueChange={(v) => {
            setStatusFilter(v);
            setPage(1);
          }}
        >
          <SelectTrigger className="h-8 w-[110px] text-xs">
            <SelectValue />
          </SelectTrigger>
          <SelectContent>
            <SelectItem value="all">{t('order.allStatuses')}</SelectItem>
            <SelectItem value="0">{t('order.statuses.0')}</SelectItem>
            <SelectItem value="1">{t('order.statuses.1')}</SelectItem>
            <SelectItem value="2">{t('order.statuses.2')}</SelectItem>
            <SelectItem value="3">{t('order.statuses.3')}</SelectItem>
            <SelectItem value="4">{t('order.statuses.4')}</SelectItem>
          </SelectContent>
        </Select>

        <Select
          value={commissionFilter}
          onValueChange={(v) => {
            setCommissionFilter(v);
            setPage(1);
          }}
        >
          <SelectTrigger className="h-8 w-[132px] text-xs">
            <SelectValue />
          </SelectTrigger>
          <SelectContent>
            <SelectItem value="all">{t('order.allCommissions')}</SelectItem>
            <SelectItem value="0">{t('order.commissions.0')}</SelectItem>
            <SelectItem value="1">{t('order.commissions.1')}</SelectItem>
            <SelectItem value="2">{t('order.commissions.2')}</SelectItem>
            <SelectItem value="3">{t('order.commissions.3')}</SelectItem>
          </SelectContent>
        </Select>

        <Popover>
          <PopoverTrigger asChild>
            <button
              type="button"
              className="flex h-8 w-[128px] shrink-0 items-center justify-between gap-2 rounded-md border border-input bg-[var(--input-bg)] px-3 py-1 text-xs font-normal shadow-xs transition-colors hover:border-ring/60 focus:outline-none focus:border-ring focus:ring-2 focus:ring-ring/25 cursor-pointer"
            >
              <span className="truncate">
                {remarksFilter.length > 0
                  ? `${t('order.userRemarks')} (${remarksFilter.length})`
                  : t('order.userRemarks')}
              </span>
              <ChevronDown className="h-4 w-4 shrink-0 opacity-50" />
            </button>
          </PopoverTrigger>
          <PopoverContent align="start" className="w-60 space-y-2 p-3">
            <div className="flex items-center justify-between text-xs font-medium">
              <span>{t('order.userRemarks')}</span>
              <button
                type="button"
                tabIndex={remarksFilter.length === 0 ? -1 : 0}
                aria-hidden={remarksFilter.length === 0}
                className={`text-[11px] text-muted-foreground hover:text-foreground cursor-pointer ${
                  remarksFilter.length === 0 ? 'invisible pointer-events-none' : ''
                }`}
                onClick={() => {
                  setRemarksFilter([]);
                  setPage(1);
                }}
              >
                {t('common.clear')}
              </button>
            </div>
            <div className="max-h-56 space-y-1.5 overflow-y-auto pr-1">
              <label className="flex items-center gap-2 text-xs cursor-pointer">
                <Checkbox
                  checked={remarksFilter.includes('__EMPTY__')}
                  onCheckedChange={() =>
                    toggleMultiFilter(remarksFilter, '__EMPTY__', setRemarksFilter)
                  }
                />
                <span className="text-muted-foreground">{t('order.remarksEmpty')}</span>
              </label>
              {remarksOptions.map((remark) => (
                <label key={remark} className="flex items-center gap-2 text-xs cursor-pointer">
                  <Checkbox
                    checked={remarksFilter.includes(remark)}
                    onCheckedChange={() =>
                      toggleMultiFilter(remarksFilter, remark, setRemarksFilter)
                    }
                  />
                  <span className="truncate">{remark}</span>
                </label>
              ))}
            </div>
          </PopoverContent>
        </Popover>

        <Popover>
          <PopoverTrigger asChild>
            <button
              type="button"
              className="flex h-8 w-[128px] shrink-0 items-center justify-between gap-2 rounded-md border border-input bg-[var(--input-bg)] px-3 py-1 text-xs font-normal shadow-xs transition-colors hover:border-ring/60 focus:outline-none focus:border-ring focus:ring-2 focus:ring-ring/25 cursor-pointer"
            >
              <span className="truncate">
                {paymentFilter.length > 0
                  ? `${t('order.paymentMethod')} (${paymentFilter.length})`
                  : t('order.paymentMethod')}
              </span>
              <ChevronDown className="h-4 w-4 shrink-0 opacity-50" />
            </button>
          </PopoverTrigger>
          <PopoverContent align="start" className="w-64 space-y-2 p-3">
            <div className="flex items-center justify-between text-xs font-medium">
              <span>{t('order.paymentMethod')}</span>
              <button
                type="button"
                tabIndex={paymentFilter.length === 0 ? -1 : 0}
                aria-hidden={paymentFilter.length === 0}
                className={`text-[11px] text-muted-foreground hover:text-foreground cursor-pointer ${
                  paymentFilter.length === 0 ? 'invisible pointer-events-none' : ''
                }`}
                onClick={() => {
                  setPaymentFilter([]);
                  setPage(1);
                }}
              >
                {t('common.clear')}
              </button>
            </div>
            <div className="max-h-60 space-y-1.5 overflow-y-auto pr-1">
              <label className="flex items-center gap-2 text-xs cursor-pointer">
                <Checkbox
                  checked={paymentFilter.includes('__MANUAL__')}
                  onCheckedChange={() =>
                    toggleMultiFilter(paymentFilter, '__MANUAL__', setPaymentFilter)
                  }
                />
                <span>{t('order.paymentManual')}</span>
              </label>
              <label className="flex items-center gap-2 text-xs cursor-pointer">
                <Checkbox
                  checked={paymentFilter.includes('__FREE__')}
                  onCheckedChange={() =>
                    toggleMultiFilter(paymentFilter, '__FREE__', setPaymentFilter)
                  }
                />
                <span>{t('order.paymentFree')}</span>
              </label>
              <label className="flex items-center gap-2 text-xs cursor-pointer">
                <Checkbox
                  checked={paymentFilter.includes('__EMPTY__')}
                  onCheckedChange={() =>
                    toggleMultiFilter(paymentFilter, '__EMPTY__', setPaymentFilter)
                  }
                />
                <span className="text-muted-foreground">{t('order.paymentEmpty')}</span>
              </label>
              {paymentOptions.map((opt) => {
                const val = String(opt.id);
                return (
                  <label key={opt.id} className="flex items-center gap-2 text-xs cursor-pointer">
                    <Checkbox
                      checked={paymentFilter.includes(val)}
                      onCheckedChange={() =>
                        toggleMultiFilter(paymentFilter, val, setPaymentFilter)
                      }
                    />
                    <span className="truncate">
                      {opt.deleted
                        ? `${opt.name} (${t('order.paymentDeleted')})`
                        : opt.name}
                      {opt.payment ? ` · ${opt.payment}` : ''}
                    </span>
                  </label>
                );
              })}
            </div>
          </PopoverContent>
        </Popover>

        <label className="flex items-center gap-1.5 rounded-md border bg-[var(--input-bg)] px-2.5 py-1 text-xs">
          <Switch
            checked={onlyCommission}
            onCheckedChange={(v) => {
              setOnlyCommission(v);
              setPage(1);
            }}
          />
          <span>{t('order.onlyCommission')}</span>
        </label>

        {userIdFilter && (
          <Badge variant="secondary" className="gap-1 text-xs">
            User #{userIdFilter.replace(/^eq:/, '')}
            <button
              type="button"
              className="ml-1 hover:text-foreground cursor-pointer"
              onClick={() => setUserIdFilter('')}
            >
              ×
            </button>
          </Badge>
        )}

        <Button
          variant="outline"
          size="icon"
          className="ml-auto h-8 w-8"
          onClick={() => void ordersQuery.refetch()}
          disabled={ordersQuery.isFetching}
          title={t('common.refresh')}
        >
          <RefreshCw className={`h-3.5 w-3.5 ${ordersQuery.isFetching ? 'animate-spin' : ''}`} />
        </Button>
      </div>

      {/* Table */}
      <div className="overflow-x-auto rounded-lg border bg-card/60">
        {searchDraft.trim() !== search || ordersQuery.isLoading ? (
          <div className="space-y-2 p-4">
            {Array.from({ length: 5 }).map((_, i) => (
              <Skeleton key={i} className="h-12 w-full" />
            ))}
          </div>
        ) : ordersQuery.isError ? (
          <div className="flex flex-col items-center justify-center gap-3 py-12 text-sm text-muted-foreground">
            <span role="alert" className="text-destructive">
              {ordersQuery.error instanceof Error ? ordersQuery.error.message : String(ordersQuery.error)}
            </span>
            <Button
              type="button"
              variant="outline"
              size="sm"
              onClick={() => void ordersQuery.refetch()}
              disabled={ordersQuery.isFetching}
            >
              <RefreshCw className={`h-3.5 w-3.5 ${ordersQuery.isFetching ? 'animate-spin' : ''}`} />
              {t('userManage.trafficLogs.retry')}
            </Button>
          </div>
        ) : (
          <table className="w-max min-w-full text-sm">
            <thead className="border-b bg-muted/40 text-left text-xs text-muted-foreground">
              <tr>
                <th className="px-4 py-3 font-medium">{t('order.tradeNo')}</th>
                <th className="px-3 py-3 font-medium">{t('order.userRemarks')}</th>
                <th className="px-3 py-3 font-medium">{t('order.type')}</th>
                <th className="px-3 py-3 font-medium">{t('order.plan')}</th>
                <th className="px-3 py-3 font-medium">{t('order.period')}</th>
                <th className="px-3 py-3 font-medium">{t('order.paymentMethod')}</th>
                <th className="px-3 py-3 font-medium">
                  <button
                    type="button"
                    className="inline-flex items-center gap-1 hover:text-foreground cursor-pointer"
                    onClick={() => toggleSort('total_amount')}
                  >
                    {t('order.amount')}
                    <ArrowUpDown className="h-3 w-3" />
                  </button>
                </th>
                <th className="px-3 py-3 font-medium">
                  <button
                    type="button"
                    className="inline-flex items-center gap-1 hover:text-foreground cursor-pointer"
                    onClick={() => toggleSort('status')}
                  >
                    {t('order.status')}
                    <ArrowUpDown className="h-3 w-3" />
                  </button>
                </th>
                <th className="px-3 py-3 font-medium">
                  <button
                    type="button"
                    className="inline-flex items-center gap-1 hover:text-foreground cursor-pointer"
                    onClick={() => toggleSort('commission_balance')}
                  >
                    {t('order.commissionAmount')}
                    <ArrowUpDown className="h-3 w-3" />
                  </button>
                </th>
                <th className="px-3 py-3 font-medium">
                  <button
                    type="button"
                    className="inline-flex items-center gap-1 hover:text-foreground cursor-pointer"
                    onClick={() => toggleSort('commission_status')}
                  >
                    {t('order.commissionStatus')}
                    <ArrowUpDown className="h-3 w-3" />
                  </button>
                </th>
                <th className="px-3 py-3 pr-4 font-medium">
                  <button
                    type="button"
                    className="inline-flex items-center gap-1 hover:text-foreground cursor-pointer"
                    onClick={() => toggleSort('created_at')}
                  >
                    {t('order.createdAt')}
                    <ArrowUpDown className="h-3 w-3" />
                  </button>
                </th>
                <th className="sticky right-0 w-20 border-l bg-card px-3 py-3 text-right font-medium shadow-[-6px_0_12px_-6px_rgba(0,0,0,0.08)] dark:shadow-[-6px_0_12px_-6px_rgba(0,0,0,0.35)]">
                  {t('common.actions')}
                </th>
              </tr>
            </thead>
            <tbody className="divide-y">
              {orders.length === 0 ? (
                <tr>
                  <td colSpan={12} className="py-12 text-center text-sm text-muted-foreground">
                    {t('order.empty')}
                  </td>
                </tr>
              ) : (
                orders.map((order) => (
                  <tr key={order.id} className="hover:bg-muted/30">
                    <td className="whitespace-nowrap px-4 py-3.5 font-mono text-xs">
                      <div className="flex items-center gap-1.5">
                        <button
                          type="button"
                          className="max-w-[210px] truncate text-left text-foreground hover:underline cursor-pointer"
                          title={order.trade_no}
                          onClick={() => setDetailOrderId(order.id)}
                        >
                          {order.trade_no}
                        </button>
                        <button
                          type="button"
                          className="shrink-0 text-muted-foreground hover:text-foreground cursor-pointer"
                          onClick={() => void copyText(order.trade_no)}
                          title={t('common.copy')}
                        >
                          <Copy className="h-3 w-3" />
                        </button>
                      </div>
                    </td>
                    <td className="whitespace-nowrap px-3 py-3.5 text-xs">
                      {order.user?.remarks ? (
                        <Badge variant="secondary" className="max-w-[140px] truncate font-normal" title={order.user.remarks}>
                          <span className="truncate">{order.user.remarks}</span>
                        </Badge>
                      ) : (
                        <span className="text-muted-foreground">—</span>
                      )}
                    </td>
                    <td className="whitespace-nowrap px-3 py-3.5 text-xs">{t(`order.types.${order.type}`)}</td>
                    <td className="whitespace-nowrap px-3 py-3.5 text-xs font-medium">
                      {order.plan?.name || `#${order.plan_id}`}
                    </td>
                    <td className="whitespace-nowrap px-3 py-3.5 text-xs">
                      {t(`order.periods.${order.period}`, { defaultValue: order.period })}
                    </td>
                    <td className="whitespace-nowrap px-3 py-3.5 text-xs">
                      {renderPaymentLabel(order)}
                    </td>
                    <td className="whitespace-nowrap px-3 py-3.5 font-mono text-xs">
                      {formatCurrency(order.total_amount)}
                    </td>
                    <td className="whitespace-nowrap px-3 py-3.5">
                      <span className="inline-flex items-center gap-1.5 text-sm text-foreground">
                        {renderOrderStatusIcon(order.status)}
                        <span>{t(`order.statuses.${order.status}`)}</span>
                      </span>
                    </td>
                    <td className="whitespace-nowrap px-3 py-3.5 font-mono text-xs text-muted-foreground">
                      {order.commission_balance
                        ? formatCurrency(order.commission_balance)
                        : '—'}
                    </td>
                    <td className="whitespace-nowrap px-3 py-3.5">
                      {hasEffectiveCommission(order) ? (
                        <span className="inline-flex items-center gap-1.5 text-sm text-foreground">
                          {renderCommissionStatusIcon(order.commission_status)}
                          <span>{t(`order.commissions.${order.commission_status}`)}</span>
                        </span>
                      ) : (
                        <span className="text-xs text-muted-foreground">—</span>
                      )}
                    </td>
                    <td className="whitespace-nowrap px-3 py-3.5 pr-4 text-xs text-muted-foreground">
                      {formatTimestamp(order.created_at)}
                    </td>
                    <td className="sticky right-0 border-l bg-card px-3 py-3.5 text-right shadow-[-6px_0_12px_-6px_rgba(0,0,0,0.08)] dark:shadow-[-6px_0_12px_-6px_rgba(0,0,0,0.35)]">
                      <DropdownMenu>
                        <DropdownMenuTrigger asChild>
                          <Button variant="ghost" size="sm">
                            <MoreHorizontal className="h-4 w-4" />
                          </Button>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="end">
                          <DropdownMenuItem onClick={() => setDetailOrderId(order.id)}>
                            <Eye className="mr-2 h-4 w-4" />
                            {t('order.detail')}
                          </DropdownMenuItem>
                          {order.status === 0 && (
                            <>
                              <DropdownMenuItem
                                onClick={() => setConfirmPaidTradeNo(order.trade_no)}
                              >
                                <CheckCircle2 className="mr-2 h-4 w-4" />
                                {t('order.markPaid')}
                              </DropdownMenuItem>
                              <DropdownMenuItem
                                className="text-destructive focus:text-destructive"
                                onClick={() => setConfirmCancelTradeNo(order.trade_no)}
                              >
                                <XCircle className="mr-2 h-4 w-4" />
                                {t('order.cancelOrder')}
                              </DropdownMenuItem>
                            </>
                          )}
                          {hasEffectiveCommission(order) && order.commission_status !== 2 && (
                            <>
                              <DropdownMenuSeparator />
                              {([3, 4].includes(order.status) ? [0, 1, 3] : [0, 3]).map((st) => (
                                <DropdownMenuItem
                                  key={st}
                                  onClick={() =>
                                    commissionMutation.mutate({
                                      trade_no: order.trade_no,
                                      commission_status: st,
                                    })
                                  }
                                >
                                  {t('order.setCommissionTo')} · {t(`order.commissions.${st}`)}
                                </DropdownMenuItem>
                              ))}
                            </>
                          )}
                        </DropdownMenuContent>
                      </DropdownMenu>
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

      {/* Order Assign Dialog */}
      <Dialog open={assignOpen} onOpenChange={setAssignOpen}>
        <DialogContent className="max-w-xl">
          <DialogHeader>
            <DialogTitle>{t('order.assignTitle')}</DialogTitle>
            <DialogDescription>{t('order.assignDesc')}</DialogDescription>
          </DialogHeader>
          <form onSubmit={handleAssignSubmit} className="space-y-4">
            <div className="space-y-1.5">
              <Label className="text-sm">{t('order.userEmail')}</Label>
              <Input
                type="email"
                value={assignEmail}
                onChange={(e) => setAssignEmail(e.target.value)}
                placeholder="user@example.com"
              />
            </div>

            <AssignOrderFields
              plans={plansQuery.data ?? []}
              value={assignment}
              onChange={setAssignment}
              amountPlaceholder="0.00"
            />

            <div className="flex justify-end gap-2 pt-2">
              <Button
                type="button"
                variant="ghost"
                onClick={() => setAssignOpen(false)}
                disabled={assignMutation.isPending}
              >
                {t('common.cancel')}
              </Button>
              <Button type="submit" disabled={assignMutation.isPending}>
                {assignMutation.isPending && <Loader2 className="h-4 w-4 animate-spin" />}
                {t('common.confirm')}
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>

      {/* Order Detail Dialog */}
      <Dialog open={Boolean(detailOrderId)} onOpenChange={(o) => !o && setDetailOrderId(null)}>
        <DialogContent className="max-w-2xl">
          <DialogHeader>
            <DialogTitle className="text-xl">{t('order.detailTitle')}</DialogTitle>
            <DialogDescription className="font-mono text-sm">
              {detailQuery.data?.trade_no}
            </DialogDescription>
          </DialogHeader>
          {detailQuery.isLoading ? (
            <Skeleton className="h-40 w-full" />
          ) : detailQuery.isError ? (
            <div className="flex flex-col items-start gap-2.5 py-2">
              <p role="alert" className="text-sm text-destructive">
                {detailQuery.error instanceof Error ? detailQuery.error.message : String(detailQuery.error)}
              </p>
              <Button
                type="button"
                variant="outline"
                size="sm"
                onClick={() => void detailQuery.refetch()}
                disabled={detailQuery.isFetching}
              >
                <RefreshCw className={`h-3.5 w-3.5 ${detailQuery.isFetching ? 'animate-spin' : ''}`} />
                {t('userManage.trafficLogs.retry')}
              </Button>
            </div>
          ) : detailQuery.data ? (
            <div className="grid grid-cols-2 gap-x-6 gap-y-4 text-sm">
              <div>
                <span className="text-sm text-muted-foreground">{t('order.userEmail')}</span>
                <div className="mt-1">
                  <button
                    type="button"
                    onClick={() => {
                      const targetEmail = detailQuery.data.user?.email;
                      const targetUserId = detailQuery.data.user_id;
                      setDetailOrderId(null);
                      navigate(
                        targetEmail
                          ? `/user/manage?email=${encodeURIComponent(targetEmail)}`
                          : `/user/manage?user_id=${encodeURIComponent(String(targetUserId))}`,
                      );
                    }}
                    className="inline-flex items-center gap-1.5 text-left text-base font-medium text-primary hover:underline cursor-pointer"
                  >
                    <span>{detailQuery.data.user?.email || `#${detailQuery.data.user_id}`}</span>
                    <ExternalLink className="h-3.5 w-3.5 shrink-0 opacity-70" />
                  </button>
                </div>
              </div>
              <div>
                <span className="text-sm text-muted-foreground">{t('order.userRemarks')}</span>
                <p className="mt-1 text-base font-medium">{detailQuery.data.user?.remarks || '—'}</p>
              </div>
              <div className="col-span-2">
                <span className="text-sm text-muted-foreground">{t('userManage.inviteUserEmail')}</span>
                <div className="mt-1">
                  {detailQuery.data.invite_user?.email || detailQuery.data.invite_user_id ? (
                    <button
                      type="button"
                      onClick={() => {
                        const targetEmail = detailQuery.data.invite_user?.email;
                        const targetUserId = detailQuery.data.invite_user_id;
                        setDetailOrderId(null);
                        navigate(
                          targetEmail
                            ? `/user/manage?email=${encodeURIComponent(targetEmail)}`
                            : `/user/manage?user_id=${encodeURIComponent(String(targetUserId))}`,
                        );
                      }}
                      className="inline-flex items-center gap-1.5 text-left text-base font-medium text-primary hover:underline cursor-pointer"
                    >
                      <span>{detailQuery.data.invite_user?.email || `#${detailQuery.data.invite_user_id}`}</span>
                      <ExternalLink className="h-3.5 w-3.5 shrink-0 opacity-70" />
                    </button>
                  ) : (
                    <p className="text-base font-medium">—</p>
                  )}
                </div>
              </div>
              <div>
                <span className="text-sm text-muted-foreground">{t('order.plan')}</span>
                <p className="mt-1 text-base font-medium">{detailQuery.data.plan?.name || `#${detailQuery.data.plan_id}`}</p>
              </div>
              <div>
                <span className="text-sm text-muted-foreground">{t('order.paymentMethod')}</span>
                <div className="mt-1 text-base font-medium">{renderPaymentLabel(detailQuery.data, 'detail')}</div>
              </div>
              <div>
                <span className="text-sm text-muted-foreground">{t('order.amount')}</span>
                <p className="mt-1 font-mono text-base font-medium">
                  {formatCurrency(detailQuery.data.total_amount)}
                </p>
              </div>
              <div>
                <span className="text-sm text-muted-foreground">{t('order.discountAmount')}</span>
                <p className="mt-1 font-mono text-base font-medium">
                  {formatCurrency(detailQuery.data.discount_amount)}
                </p>
              </div>
              <div>
                <span className="text-sm text-muted-foreground">{t('order.balanceAmount')}</span>
                <p className="mt-1 font-mono text-base font-medium">
                  {formatCurrency(detailQuery.data.balance_amount)}
                </p>
              </div>
              <div>
                <span className="text-sm text-muted-foreground">{t('order.paidAt')}</span>
                <p className="mt-1 text-base font-medium">{formatTimestamp(detailQuery.data.paid_at)}</p>
              </div>
              <div className="col-span-2">
                <span className="text-sm text-muted-foreground">{t('order.callbackNo')}</span>
                <p className="mt-1 font-mono text-base font-medium">{detailQuery.data.callback_no || '—'}</p>
              </div>
              <div>
                <span className="text-sm text-muted-foreground">{t('order.sourceIp')}</span>
                {(() => {
                  const sourceIp = detailQuery.data.source_ip;
                  if (!sourceIp?.ip) {
                    return <p className="mt-1 text-base font-medium">—</p>;
                  }
                  const location = formatIpLocation(sourceIp.ip_location, i18n.language);
                  const tooltip = [
                    sourceIp.ip_subnet ? `${t('order.sourceIpSubnet')}: ${sourceIp.ip_subnet}` : null,
                    sourceIp.created_at ? `${t('order.sourceIpTime')}: ${formatTimestamp(sourceIp.created_at)}` : null,
                    t('order.copySourceIp'),
                  ]
                    .filter(Boolean)
                    .join(' · ');
                  return (
                    <div className="mt-1 flex flex-wrap items-center gap-1.5 text-base font-medium text-foreground">
                      {location && <span>{location}</span>}
                      <span className="font-mono" title={tooltip}>
                        {sourceIp.ip}
                      </span>
                      <button
                        type="button"
                        onClick={() => void copyText(sourceIp.ip)}
                        title={tooltip}
                        aria-label={t('order.copySourceIp')}
                        className="inline-flex shrink-0 items-center text-muted-foreground transition-colors hover:text-foreground cursor-pointer"
                      >
                        <Copy className="h-3.5 w-3.5" />
                      </button>
                    </div>
                  );
                })()}
              </div>
              <div>
                <span className="text-sm text-muted-foreground">{t('order.sourceIpDevice')}</span>
                <p className="mt-1 text-base font-medium">
                  {detailQuery.data.source_ip?.device_summary || '—'}
                </p>
              </div>
            </div>
          ) : null}
        </DialogContent>
      </Dialog>

      <ConfirmDialog
        open={Boolean(confirmPaidTradeNo)}
        onOpenChange={(o) => !o && setConfirmPaidTradeNo(null)}
        title={t('order.markPaid')}
        description={t('order.markPaidConfirm', { tradeNo: confirmPaidTradeNo ?? '' })}
        destructive={false}
        loading={paidMutation.isPending}
        onConfirm={() => confirmPaidTradeNo && paidMutation.mutate(confirmPaidTradeNo)}
      />

      <ConfirmDialog
        open={Boolean(confirmCancelTradeNo)}
        onOpenChange={(o) => !o && setConfirmCancelTradeNo(null)}
        title={t('order.cancelOrder')}
        description={t('order.cancelOrderConfirm', { tradeNo: confirmCancelTradeNo ?? '' })}
        loading={cancelMutation.isPending}
        onConfirm={() => confirmCancelTradeNo && cancelMutation.mutate(confirmCancelTradeNo)}
      />
    </div>
  );
}
