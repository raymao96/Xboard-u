import { useMemo, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import {
  ArrowDown,
  ArrowUp,
  ArrowUpDown,
  BellRing,
  GripVertical,
  Image as ImageIcon,
  Loader2,
  Pencil,
  Pin,
  Plus,
  RefreshCw,
  Search,
  Trash2,
  X,
} from 'lucide-react';
import { toast } from 'sonner';
import {
  dropNotice,
  fetchNotices,
  saveNotice,
  sortNotices,
  toggleNoticeShow,
  type NoticeRecord,
} from '@/api/notice';
import { ConfirmDialog } from '@/components/shared/ConfirmDialog';
import { DataTablePagination } from '@/components/shared/DataTablePagination';
import { DatePicker } from '@/components/shared/DateTimePicker';
import { MarkdownEditor } from '@/components/shared/MarkdownEditor';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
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
import { useDragSort } from '@/hooks/useDragSort';
import { formatPanelIsoDate } from '@/lib/format';

type NoticeAudience = 'all' | 'tw' | 'cn' | 'mismatch';
type AudienceFilter = 'any' | NoticeAudience;

const CONTROL_TAG_SET = new Set(['tw', 'cn', 'mismatch', 'pin', 'popup']);

function isNoticeAudience(value: string): value is NoticeAudience {
  return value === 'all' || value === 'tw' || value === 'cn' || value === 'mismatch';
}

function isAudienceFilter(value: string): value is AudienceFilter {
  return value === 'any' || isNoticeAudience(value);
}

function formatTimestampToYmd(timestamp?: number | null): string {
  if (!timestamp || !Number.isFinite(timestamp) || timestamp <= 0) {
    return '';
  }
  const d = new Date(timestamp * 1000);
  if (Number.isNaN(d.getTime())) {
    return '';
  }
  return formatPanelIsoDate(d);
}

function ymdToUnixTimestamp(ymd: string): number | null {
  const parts = ymd.trim().split('-');
  if (parts.length !== 3) {
    return null;
  }
  const [year, month, day] = parts.map((item) => Number(item));
  if (!Number.isInteger(year) || !Number.isInteger(month) || !Number.isInteger(day)) {
    return null;
  }
  const ms = Date.UTC(year, month - 1, day, 12, 0, 0);
  if (Number.isNaN(ms) || ms <= 0) {
    return null;
  }
  return Math.floor(ms / 1000);
}

function parseNoticeTags(rawTags?: string[] | null): {
  audience: NoticeAudience;
  pinned: boolean;
  popup: boolean;
  displayTags: string[];
} {
  const normalized = (Array.isArray(rawTags) ? rawTags : [])
    .map((item) => (typeof item === 'string' ? item.trim() : ''))
    .filter((item) => item.length > 0);

  let hasTw = false;
  let hasCn = false;
  let hasMismatch = false;
  let pinned = false;
  let popup = false;
  const displayTags: string[] = [];

  for (const tag of normalized) {
    const lower = tag.toLowerCase();
    if (lower === 'tw') {
      hasTw = true;
    } else if (lower === 'cn') {
      hasCn = true;
    } else if (lower === 'mismatch') {
      hasMismatch = true;
    } else if (lower === 'pin') {
      pinned = true;
    } else if (lower === 'popup') {
      popup = true;
    } else if (!displayTags.includes(tag)) {
      displayTags.push(tag);
    }
  }

  let audience: NoticeAudience = 'all';
  if (hasMismatch) {
    audience = 'mismatch';
  } else if (hasTw && !hasCn) {
    audience = 'tw';
  } else if (hasCn && !hasTw) {
    audience = 'cn';
  }

  return { audience, pinned, popup, displayTags };
}

function buildNoticeTags(
  audience: NoticeAudience,
  pinned: boolean,
  popup: boolean,
  displayTags: string[],
): string[] {
  const result: string[] = [];
  if (audience === 'tw') {
    result.push('TW');
  } else if (audience === 'cn') {
    result.push('CN');
  } else if (audience === 'mismatch') {
    result.push('MISMATCH');
  }
  if (pinned) {
    result.push('pin');
  }
  if (popup) {
    result.push('popup');
  }
  for (const raw of displayTags) {
    const tag = raw.trim();
    if (!tag || CONTROL_TAG_SET.has(tag.toLowerCase())) {
      continue;
    }
    if (!result.includes(tag)) {
      result.push(tag);
    }
  }
  return result;
}

export default function NoticeManagePage() {
  const { t } = useTranslation();
  const queryClient = useQueryClient();

  const [search, setSearch] = useState('');
  const [audienceFilter, setAudienceFilter] = useState<AudienceFilter>('any');
  const [sortAsc, setSortAsc] = useState<boolean | null>(null);
  const [page, setPage] = useState(1);
  const [pageSize, setPageSize] = useState(50);
  const dragSort = useDragSort<NoticeRecord>();

  const [dialogOpen, setDialogOpen] = useState(false);
  const [discardConfirmOpen, setDiscardConfirmOpen] = useState(false);
  const [initialSnapshot, setInitialSnapshot] = useState('');
  const [editing, setEditing] = useState<NoticeRecord | null>(null);
  const [deleting, setDeleting] = useState<NoticeRecord | null>(null);

  const [title, setTitle] = useState('');
  const [content, setContent] = useState('');
  const [imgUrl, setImgUrl] = useState('');
  const [publishedDate, setPublishedDate] = useState('');
  const [audience, setAudience] = useState<NoticeAudience>('all');
  const [pinned, setPinned] = useState(false);
  const [popup, setPopup] = useState(false);
  const [tags, setTags] = useState<string[]>([]);
  const [tagInput, setTagInput] = useState('');
  const [show, setShow] = useState(false);

  const quickTagPresets = useMemo(
    () => [
      t('notice.quickTagImportant'),
      t('notice.quickTagMaintenance'),
      t('notice.quickTagEvent'),
      t('notice.quickTagUpdate'),
    ],
    [t],
  );

  const serializeNoticeSnapshot = (data: {
    title: string;
    content: string;
    imgUrl: string;
    publishedDate: string;
    audience: NoticeAudience;
    pinned: boolean;
    popup: boolean;
    tags: string[];
    tagInput: string;
    show: boolean;
  }) => JSON.stringify(data);

  const isDirty =
    dialogOpen &&
    initialSnapshot !== '' &&
    serializeNoticeSnapshot({
      title,
      content,
      imgUrl,
      publishedDate,
      audience,
      pinned,
      popup,
      tags,
      tagInput,
      show,
    }) !== initialSnapshot;

  const requestCloseDialog = () => {
    if (isDirty) {
      setDiscardConfirmOpen(true);
    } else {
      setDialogOpen(false);
    }
  };

  const noticesQuery = useQuery({
    queryKey: ['admin-notices'],
    queryFn: fetchNotices,
  });

  const filteredNotices = useMemo(() => {
    const list = [...(noticesQuery.data ?? [])];
    const q = search.trim().toLowerCase();
    const filtered = list.filter((n) => {
      const parsed = parseNoticeTags(n.tags);
      if (audienceFilter !== 'any' && parsed.audience !== audienceFilter) {
        return false;
      }
      if (!q) {
        return true;
      }
      return (
        n.title.toLowerCase().includes(q) ||
        String(n.id).includes(q) ||
        (n.tags ?? []).some((tag) => tag.toLowerCase().includes(q))
      );
    });

    if (sortAsc !== null) {
      filtered.sort((a, b) => (sortAsc ? a.id - b.id : b.id - a.id));
    }
    return filtered;
  }, [noticesQuery.data, search, audienceFilter, sortAsc]);

  const pagedNotices = useMemo(() => {
    const start = (page - 1) * pageSize;
    return filteredNotices.slice(start, start + pageSize);
  }, [filteredNotices, page, pageSize]);

  const invalidate = () => void queryClient.invalidateQueries({ queryKey: ['admin-notices'] });

  const saveMutation = useMutation({
    mutationFn: saveNotice,
    onSuccess: () => {
      toast.success(t('common.saveSuccess'));
      setDialogOpen(false);
      invalidate();
    },
  });

  const toggleMutation = useMutation({
    mutationFn: toggleNoticeShow,
    onSuccess: () => {
      toast.success(t('common.operationSuccess'));
      invalidate();
    },
  });

  const dropMutation = useMutation({
    mutationFn: dropNotice,
    onSuccess: () => {
      toast.success(t('common.deleteSuccess'));
      setDeleting(null);
      invalidate();
    },
  });

  const sortMutation = useMutation({
    mutationFn: sortNotices,
    onSuccess: () => {
      toast.success(t('common.sortSaved'));
      dragSort.exitSortMode();
      invalidate();
    },
  });

  const openCreate = () => {
    const todayYmd = formatTimestampToYmd(Math.floor(Date.now() / 1000));
    setEditing(null);
    setTitle('');
    setContent('');
    setImgUrl('');
    setPublishedDate(todayYmd);
    setAudience('all');
    setPinned(false);
    setPopup(false);
    setTags([]);
    setTagInput('');
    setShow(false);
    setInitialSnapshot(
      serializeNoticeSnapshot({
        title: '',
        content: '',
        imgUrl: '',
        publishedDate: todayYmd,
        audience: 'all',
        pinned: false,
        popup: false,
        tags: [],
        tagInput: '',
        show: false,
      }),
    );
    setDiscardConfirmOpen(false);
    setDialogOpen(true);
  };

  const openEdit = (notice: NoticeRecord) => {
    const nextTitle = notice.title;
    const nextContent = notice.content;
    const nextImgUrl = notice.img_url ?? '';
    const nextPublishedDate = formatTimestampToYmd(notice.created_at);
    const parsed = parseNoticeTags(notice.tags);
    const nextShow = Boolean(notice.show);
    setEditing(notice);
    setTitle(nextTitle);
    setContent(nextContent);
    setImgUrl(nextImgUrl);
    setPublishedDate(nextPublishedDate);
    setAudience(parsed.audience);
    setPinned(parsed.pinned);
    setPopup(parsed.popup);
    setTags(parsed.displayTags);
    setTagInput('');
    setShow(nextShow);
    setInitialSnapshot(
      serializeNoticeSnapshot({
        title: nextTitle,
        content: nextContent,
        imgUrl: nextImgUrl,
        publishedDate: nextPublishedDate,
        audience: parsed.audience,
        pinned: parsed.pinned,
        popup: parsed.popup,
        tags: parsed.displayTags,
        tagInput: '',
        show: nextShow,
      }),
    );
    setDiscardConfirmOpen(false);
    setDialogOpen(true);
  };

  const addTag = (raw?: string) => {
    const val = (raw ?? tagInput).trim();
    if (!val || CONTROL_TAG_SET.has(val.toLowerCase())) {
      if (raw === undefined) setTagInput('');
      return;
    }
    if (!tags.includes(val)) {
      setTags([...tags, val]);
    }
    if (raw === undefined) {
      setTagInput('');
    }
  };

  const toggleQuickTag = (preset: string) => {
    if (tags.includes(preset)) {
      setTags(tags.filter((item) => item !== preset));
    } else {
      setTags([...tags, preset]);
    }
  };

  const handleSubmit = (e: React.FormEvent) => {
    e.preventDefault();
    const trimmedTitle = title.trim();
    const trimmedContent = content.trim();
    if (!trimmedTitle) {
      toast.error(t('notice.titleRequired'));
      return;
    }
    if (!trimmedContent) {
      toast.error(t('notice.contentRequired'));
      return;
    }

    const originalPublishedDate = editing ? formatTimestampToYmd(editing.created_at) : '';
    let createdAtPayload: number | undefined;
    if (publishedDate.trim()) {
      if (editing && publishedDate === originalPublishedDate) {
        createdAtPayload = editing.created_at;
      } else {
        const parsedTs = ymdToUnixTimestamp(publishedDate);
        if (parsedTs !== null) {
          createdAtPayload = parsedTs;
        }
      }
    }

    saveMutation.mutate({
      ...(editing ? { id: editing.id } : {}),
      title: trimmedTitle,
      content: content,
      img_url: imgUrl.trim() ? imgUrl.trim() : null,
      tags: buildNoticeTags(audience, pinned, popup, tags),
      show,
      ...(createdAtPayload !== undefined ? { created_at: createdAtPayload } : {}),
    });
  };

  const displayedNotices = dragSort.isSortMode ? dragSort.draftItems : pagedNotices;

  return (
    <div className="space-y-4">
      <div>
        <h2 className="text-2xl font-bold tracking-tight">{t('nav.noticeManagement')}</h2>
        <p className="mt-1 text-sm text-muted-foreground">{t('notice.pageSubtitle')}</p>
      </div>

      <div className="flex flex-wrap items-center gap-2.5">
        {dragSort.isSortMode ? (
          <>
            <p className="text-sm text-muted-foreground">{t('common.sortHintNotice')}</p>
            <div className="ml-auto flex items-center gap-2">
              <Button
                variant="outline"
                size="sm"
                className="h-8"
                onClick={dragSort.exitSortMode}
                disabled={sortMutation.isPending}
              >
                {t('common.cancel')}
              </Button>
              <Button
                variant="default"
                size="sm"
                className="h-8"
                onClick={() => sortMutation.mutate(dragSort.draftItems.map((n) => n.id))}
                disabled={sortMutation.isPending}
              >
                {sortMutation.isPending && <Loader2 className="h-3.5 w-3.5 animate-spin" />}
                {t('common.saveSort')}
              </Button>
            </div>
          </>
        ) : (
          <>
            <Button variant="outline" size="sm" onClick={openCreate}>
              <Plus className="h-4 w-4" />
              {t('notice.create')}
            </Button>

            <div className="relative min-w-[200px] flex-1 max-w-xs">
              <Search className="pointer-events-none absolute left-3 top-2.5 h-4 w-4 text-muted-foreground" />
              <Input
                value={search}
                onChange={(e) => {
                  setSearch(e.target.value);
                  setPage(1);
                }}
                placeholder={t('notice.searchPlaceholder')}
                className="h-8 pl-9 text-sm"
              />
            </div>

            <Select
              value={audienceFilter}
              onValueChange={(value) => {
                if (isAudienceFilter(value)) {
                  setAudienceFilter(value);
                  setPage(1);
                }
              }}
            >
              <SelectTrigger className="h-8 w-[140px] text-sm">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value="any">{t('notice.audienceFilterAll')}</SelectItem>
                <SelectItem value="all">{t('notice.audienceAll')}</SelectItem>
                <SelectItem value="tw">{t('notice.audienceTw')}</SelectItem>
                <SelectItem value="cn">{t('notice.audienceCn')}</SelectItem>
                <SelectItem value="mismatch">{t('notice.audienceMismatch')}</SelectItem>
              </SelectContent>
            </Select>

            <div className="ml-auto flex items-center gap-2">
              {(noticesQuery.data?.length ?? 0) > 0 && (
                <Button
                  variant="outline"
                  size="sm"
                  className="h-8"
                  onClick={() => {
                    setSortAsc(null);
                    dragSort.enterSortMode(noticesQuery.data ?? []);
                  }}
                >
                  {t('common.editSort')}
                </Button>
              )}
              <Button
                variant="outline"
                size="icon"
                className="h-8 w-8"
                onClick={() => void noticesQuery.refetch()}
                disabled={noticesQuery.isFetching}
                title={t('common.refresh')}
              >
                <RefreshCw
                  className={`h-3.5 w-3.5 ${noticesQuery.isFetching ? 'animate-spin' : ''}`}
                />
              </Button>
            </div>
          </>
        )}
      </div>

      <div className="overflow-x-auto rounded-lg border bg-card/60">
        {noticesQuery.isLoading ? (
          <div className="space-y-2 p-4">
            {Array.from({ length: 4 }).map((_, i) => (
              <Skeleton key={i} className="h-12 w-full" />
            ))}
          </div>
        ) : noticesQuery.isError ? (
          <div role="alert" className="flex flex-col items-center justify-center gap-3 px-4 py-12 text-center">
            <p className="text-sm text-destructive">
              {noticesQuery.error instanceof Error
                ? noticesQuery.error.message
                : t('error.500.description')}
            </p>
            <Button
              variant="outline"
              size="sm"
              onClick={() => void noticesQuery.refetch()}
              disabled={noticesQuery.isFetching}
            >
              <RefreshCw
                className={`h-3.5 w-3.5 ${noticesQuery.isFetching ? 'animate-spin' : ''}`}
              />
              {t('common.refresh')}
            </Button>
          </div>
        ) : (
          <table className="w-full text-sm">
            <thead className="border-b bg-muted/40 text-left text-xs text-muted-foreground">
              <tr>
                {dragSort.isSortMode && <th className="w-10 px-2 py-3" />}
                <th className="w-24 px-4 py-3 font-medium">
                  <button
                    type="button"
                    className="inline-flex items-center gap-1 hover:text-foreground cursor-pointer"
                    onClick={() => {
                      if (dragSort.isSortMode) return;
                      setSortAsc((prev) => (prev === null ? true : prev ? false : null));
                    }}
                  >
                    ID
                    {sortAsc === true ? (
                      <ArrowUp className="h-3 w-3" />
                    ) : sortAsc === false ? (
                      <ArrowDown className="h-3 w-3" />
                    ) : (
                      <ArrowUpDown className="h-3 w-3" />
                    )}
                  </button>
                </th>
                <th className="w-28 px-3 py-3 font-medium">{t('notice.show')}</th>
                <th className="px-3 py-3 pr-4 font-medium">{t('notice.title')}</th>
                <th className="w-32 px-3 py-3 font-medium">{t('notice.publishedDate')}</th>
                {!dragSort.isSortMode && (
                  <th className="sticky right-0 w-28 border-l bg-card px-4 py-3 text-right font-medium shadow-[-6px_0_12px_-6px_rgba(0,0,0,0.08)] dark:shadow-[-6px_0_12px_-6px_rgba(0,0,0,0.35)]">
                    {t('common.actions')}
                  </th>
                )}
              </tr>
            </thead>
            <tbody className="divide-y">
              {displayedNotices.length === 0 ? (
                <tr>
                  <td colSpan={5} className="py-12 text-center text-sm text-muted-foreground">
                    {t('notice.empty')}
                  </td>
                </tr>
              ) : (
                displayedNotices.map((notice, idx) => {
                  const { className: dragRowClass, ...rowDragProps } = dragSort.getRowProps(idx);
                  const parsed = parseNoticeTags(notice.tags);
                  return (
                    <tr
                      key={notice.id}
                      {...rowDragProps}
                      className={`hover:bg-muted/30${dragRowClass ? ` ${dragRowClass}` : ''}`}
                    >
                      {dragSort.isSortMode && (
                        <td className="px-2 py-3">
                          <div className="flex items-center justify-center">
                            <GripVertical className="h-4 w-4 cursor-move text-muted-foreground" />
                          </div>
                        </td>
                      )}
                      <td className="whitespace-nowrap px-4 py-3 font-mono text-xs text-muted-foreground">
                        #{notice.id}
                      </td>
                      <td className="px-3 py-3">
                        <Switch
                          checked={Boolean(notice.show)}
                          disabled={dragSort.isSortMode}
                          onCheckedChange={() => toggleMutation.mutate(notice.id)}
                        />
                      </td>
                      <td className="max-w-[520px] px-3 py-3 pr-4">
                        <div className="flex flex-wrap items-center gap-1.5">
                          <Badge
                            variant="outline"
                            className={
                              parsed.audience === 'tw'
                                ? 'border-sky-300 bg-sky-50 text-sky-700 dark:border-sky-700 dark:bg-sky-950/50 dark:text-sky-300 px-1.5 py-0 text-[10px]'
                                : parsed.audience === 'cn'
                                  ? 'border-amber-300 bg-amber-50 text-amber-700 dark:border-amber-700 dark:bg-amber-950/50 dark:text-amber-300 px-1.5 py-0 text-[10px]'
                                  : parsed.audience === 'mismatch'
                                    ? 'border-rose-300 bg-rose-50 text-rose-700 dark:border-rose-700 dark:bg-rose-950/50 dark:text-rose-300 px-1.5 py-0 text-[10px]'
                                    : 'px-1.5 py-0 text-[10px] text-muted-foreground'
                            }
                          >
                            {parsed.audience === 'tw'
                              ? 'TW'
                              : parsed.audience === 'cn'
                                ? 'CN'
                                : parsed.audience === 'mismatch'
                                  ? t('notice.audienceBadgeMismatch')
                                  : t('notice.audienceBadgeAll')}
                          </Badge>
                          {parsed.pinned && (
                            <Badge
                              variant="outline"
                              className="gap-0.5 border-indigo-300 bg-indigo-50 text-indigo-700 dark:border-indigo-700 dark:bg-indigo-950/50 dark:text-indigo-300 px-1.5 py-0 text-[10px]"
                            >
                              <Pin className="h-2.5 w-2.5" />
                              {t('notice.pinnedBadge')}
                            </Badge>
                          )}
                          {parsed.popup && (
                            <Badge
                              variant="outline"
                              className="gap-0.5 border-emerald-300 bg-emerald-50 text-emerald-700 dark:border-emerald-700 dark:bg-emerald-950/50 dark:text-emerald-300 px-1.5 py-0 text-[10px]"
                            >
                              <BellRing className="h-2.5 w-2.5" />
                              {t('notice.popupBadge')}
                            </Badge>
                          )}
                          <span className="max-w-[320px] truncate font-medium" title={notice.title}>
                            {notice.title}
                          </span>
                          {notice.img_url && (
                            <Badge variant="outline" className="gap-1 text-[10px]">
                              <ImageIcon className="h-3 w-3" />
                              {t('notice.hasImage')}
                            </Badge>
                          )}
                          {parsed.displayTags.map((tag) => (
                            <Badge key={tag} variant="secondary" className="px-1.5 py-0 text-[10px]">
                              {tag}
                            </Badge>
                          ))}
                        </div>
                      </td>
                      <td className="whitespace-nowrap px-3 py-3 font-mono text-xs text-muted-foreground">
                        {formatTimestampToYmd(notice.created_at) || '-'}
                      </td>
                      {!dragSort.isSortMode && (
                        <td className="sticky right-0 border-l bg-card px-4 py-3 text-right shadow-[-6px_0_12px_-6px_rgba(0,0,0,0.08)] dark:shadow-[-6px_0_12px_-6px_rgba(0,0,0,0.35)]">
                          <div className="inline-flex items-center gap-1">
                            <Button
                              variant="ghost"
                              size="sm"
                              onClick={() => openEdit(notice)}
                              title={t('common.edit')}
                            >
                              <Pencil className="h-4 w-4" />
                            </Button>
                            <Button
                              variant="ghost"
                              size="sm"
                              className="text-destructive hover:text-destructive"
                              onClick={() => setDeleting(notice)}
                              title={t('common.delete')}
                            >
                              <Trash2 className="h-4 w-4" />
                            </Button>
                          </div>
                        </td>
                      )}
                    </tr>
                  );
                })
              )}
            </tbody>
          </table>
        )}
      </div>

      {!dragSort.isSortMode && (
        <DataTablePagination
          total={filteredNotices.length}
          page={page}
          pageSize={pageSize}
          pageSizeOptions={[10, 20, 50, 100]}
          onPageChange={setPage}
          onPageSizeChange={setPageSize}
        />
      )}

      <Dialog
        open={dialogOpen}
        onOpenChange={(next) => {
          if (next) setDialogOpen(true);
          else requestCloseDialog();
        }}
      >
        <DialogContent
          className="flex max-h-[90vh] max-w-4xl flex-col gap-0 overflow-hidden p-0"
          onInteractOutside={(e) => e.preventDefault()}
          onPointerDownOutside={(e) => e.preventDefault()}
          onEscapeKeyDown={(e) => {
            e.preventDefault();
            requestCloseDialog();
          }}
        >
          <DialogHeader className="shrink-0 border-b bg-[var(--xb-heading)] px-6 py-4">
            <DialogTitle>{editing ? t('notice.editTitle') : t('notice.createTitle')}</DialogTitle>
            <DialogDescription>{t('notice.dialogDescription')}</DialogDescription>
          </DialogHeader>

          <form onSubmit={handleSubmit} className="flex min-h-0 flex-1 flex-col">
            <div className="flex-1 space-y-4 overflow-y-auto px-6 py-5">
              <div className="grid gap-4 sm:grid-cols-3">
                <div className="space-y-1.5 sm:col-span-2">
                  <Label className="text-sm">{t('notice.title')}</Label>
                  <Input
                    value={title}
                    onChange={(e) => setTitle(e.target.value)}
                    placeholder={t('notice.titlePlaceholder')}
                  />
                </div>

                <div className="space-y-1.5">
                  <Label className="text-sm">{t('notice.audience')}</Label>
                  <Select
                    value={audience}
                    onValueChange={(value) => {
                      if (isNoticeAudience(value)) {
                        setAudience(value);
                      }
                    }}
                  >
                    <SelectTrigger>
                      <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                      <SelectItem value="all">{t('notice.audienceAll')}</SelectItem>
                      <SelectItem value="tw">{t('notice.audienceTw')}</SelectItem>
                      <SelectItem value="cn">{t('notice.audienceCn')}</SelectItem>
                      <SelectItem value="mismatch">{t('notice.audienceMismatch')}</SelectItem>
                    </SelectContent>
                  </Select>
                </div>
              </div>

              <div className="space-y-1.5">
                <Label className="text-sm">{t('notice.content')}</Label>
                <MarkdownEditor
                  value={content}
                  onChange={setContent}
                  placeholder={t('notice.contentPlaceholder')}
                />
              </div>

              <div className="grid gap-4 sm:grid-cols-3">
                <div className="space-y-1.5 sm:col-span-2">
                  <Label className="text-sm">{t('notice.imgUrl')}</Label>
                  <Input
                    value={imgUrl}
                    onChange={(e) => setImgUrl(e.target.value)}
                    placeholder={t('notice.imgUrlPlaceholder')}
                  />
                </div>

                <div className="space-y-1.5">
                  <Label className="text-sm">{t('notice.publishedDate')}</Label>
                  <DatePicker
                    value={publishedDate}
                    onChange={setPublishedDate}
                    placeholder={t('notice.publishedDatePlaceholder')}
                    allowClear
                  />
                  <p className="text-[11px] text-muted-foreground">{t('notice.publishedDateHint')}</p>
                </div>
              </div>

              <div className="grid gap-3 sm:grid-cols-3">
                <div className="flex items-center justify-between gap-3 rounded-lg border px-4 py-3">
                  <div>
                    <div className="text-sm font-medium">{t('notice.show')}</div>
                    <p className="text-xs text-muted-foreground">{t('notice.showHint')}</p>
                  </div>
                  <Switch checked={show} onCheckedChange={setShow} />
                </div>

                <div className="flex items-center justify-between gap-3 rounded-lg border px-4 py-3">
                  <div>
                    <div className="text-sm font-medium">{t('notice.pin')}</div>
                    <p className="text-xs text-muted-foreground">{t('notice.pinHint')}</p>
                  </div>
                  <Switch checked={pinned} onCheckedChange={setPinned} />
                </div>

                <div className="flex items-center justify-between gap-3 rounded-lg border px-4 py-3">
                  <div>
                    <div className="text-sm font-medium">{t('notice.popup')}</div>
                    <p className="text-xs text-muted-foreground">{t('notice.popupHint')}</p>
                  </div>
                  <Switch checked={popup} onCheckedChange={setPopup} />
                </div>
              </div>

              <div className="space-y-2">
                <Label className="text-sm">{t('notice.tags')}</Label>
                <div className="flex flex-wrap items-center gap-1.5">
                  {tags.map((tag) => (
                    <Badge key={tag} variant="secondary" className="gap-1">
                      {tag}
                      <button
                        type="button"
                        onClick={() => setTags(tags.filter((item) => item !== tag))}
                      >
                        <X className="h-3 w-3" />
                      </button>
                    </Badge>
                  ))}
                </div>
                <Input
                  value={tagInput}
                  onChange={(e) => setTagInput(e.target.value)}
                  onKeyDown={(e) => {
                    if (e.key === 'Enter') {
                      e.preventDefault();
                      addTag();
                    }
                  }}
                  placeholder={t('notice.tagsPlaceholder')}
                  className="h-8 text-sm"
                />
                <div className="flex flex-wrap items-center gap-1.5 pt-0.5">
                  <span className="text-xs text-muted-foreground">{t('notice.quickTags')}：</span>
                  {quickTagPresets.map((preset) => {
                    const active = tags.includes(preset);
                    return (
                      <Button
                        key={preset}
                        type="button"
                        variant={active ? 'default' : 'outline'}
                        size="sm"
                        className="h-6 px-2 text-xs"
                        onClick={() => toggleQuickTag(preset)}
                      >
                        {active ? '✓ ' : '+ '}
                        {preset}
                      </Button>
                    );
                  })}
                </div>
              </div>
            </div>

            <div className="flex shrink-0 items-center justify-end gap-2 border-t bg-[var(--xb-heading)] px-6 py-3">
              <Button
                type="button"
                variant="outline"
                onClick={requestCloseDialog}
                disabled={saveMutation.isPending}
              >
                {t('common.cancel')}
              </Button>
              <Button type="submit" disabled={saveMutation.isPending}>
                {saveMutation.isPending && <Loader2 className="h-4 w-4 animate-spin" />}
                {t('common.submit')}
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>

      <ConfirmDialog
        open={Boolean(deleting)}
        onOpenChange={(open) => {
          if (!open) setDeleting(null);
        }}
        title={t('notice.deleteTitle')}
        description={t('notice.deleteDescription', { title: deleting?.title ?? '' })}
        destructive
        loading={dropMutation.isPending}
        onConfirm={() => {
          if (deleting) dropMutation.mutate(deleting.id);
        }}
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
