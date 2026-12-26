import { useQuery } from '@tanstack/react-query';
import { useNavigate } from 'react-router-dom';
import { useTranslation } from 'react-i18next';
import { ExternalLink, MessageSquare, RefreshCw } from 'lucide-react';
import {
  fetchTickets,
  TICKET_REPLY_REPLIED,
  TICKET_STATUS_CLOSED,
  type TicketRecord,
} from '@/api/ticket';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog';
import { Skeleton } from '@/components/ui/skeleton';

interface UserTicketsDialogProps {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  user: { id: number; email: string } | null;
  currentTicketId?: number | null;
  onSelectTicket?: (ticket: TicketRecord) => void;
}

function formatUnixTs(ts?: number | null): string {
  if (!ts) return '—';
  const d = new Date(ts * 1000);
  if (Number.isNaN(d.getTime())) return '—';
  const pad = (n: number) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(d.getHours())}:${pad(d.getMinutes())}`;
}

export function UserTicketsDialog({
  open,
  onOpenChange,
  user,
  currentTicketId = null,
  onSelectTicket,
}: UserTicketsDialogProps) {
  const { t } = useTranslation();
  const navigate = useNavigate();

  const ticketsQuery = useQuery({
    queryKey: ['admin-user-tickets', user?.email],
    queryFn: () =>
      fetchTickets({
        email: user!.email,
        pageSize: 100,
        current: 1,
        filter: [],
        sort: [],
      }),
    enabled: open && Boolean(user?.email),
  });

  const tickets = ticketsQuery.data?.data ?? [];

  const getStatusBadge = (item: Pick<TicketRecord, 'status' | 'reply_status'>) => {
    if (item.status === TICKET_STATUS_CLOSED) {
      return (
        <Badge variant="outline" className="shrink-0">
          {t('ticket.statuses.closed')}
        </Badge>
      );
    }
    if (item.reply_status === TICKET_REPLY_REPLIED) {
      return (
        <Badge variant="secondary" className="shrink-0">
          {t('ticket.statuses.replied')}
        </Badge>
      );
    }
    return (
      <Badge variant="default" className="shrink-0">
        {t('ticket.statuses.pending')}
      </Badge>
    );
  };

  const handleOpenTicket = (ticket: TicketRecord) => {
    if (onSelectTicket) {
      onSelectTicket(ticket);
      onOpenChange(false);
    } else {
      onOpenChange(false);
      navigate(`/user/ticket?id=${ticket.id}`);
    }
  };

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent className="flex max-h-[82vh] max-w-2xl flex-col gap-4 overflow-hidden">
        <DialogHeader className="pr-8">
          <div className="flex items-start justify-between gap-3">
            <div className="min-w-0 space-y-1">
              <DialogTitle>{t('ticket.userTicketsTitle')}</DialogTitle>
              {user && (
                <DialogDescription className="truncate font-mono text-xs">
                  {t('ticket.userTicketsSubtitle', {
                    id: user.id,
                    email: user.email,
                  })}
                </DialogDescription>
              )}
            </div>
            <Button
              variant="outline"
              size="icon"
              className="h-8 w-8 shrink-0"
              onClick={() => void ticketsQuery.refetch()}
              disabled={ticketsQuery.isFetching}
              title={t('common.refresh')}
            >
              <RefreshCw
                className={`h-3.5 w-3.5 ${ticketsQuery.isFetching ? 'animate-spin' : ''}`}
              />
            </Button>
          </div>
        </DialogHeader>

        <div className="min-h-0 flex-1 overflow-y-auto rounded-lg border bg-card/60">
          {ticketsQuery.isLoading ? (
            <div className="space-y-2 p-4">
              {Array.from({ length: 4 }).map((_, i) => (
                <Skeleton key={i} className="h-14 w-full" />
              ))}
            </div>
          ) : ticketsQuery.isError ? (
            <div className="flex flex-col items-center justify-center gap-2 py-14 text-xs text-muted-foreground">
              <span>{t('ticket.userTicketsLoadError')}</span>
              <Button
                type="button"
                variant="outline"
                size="sm"
                className="h-7 gap-1.5 text-xs"
                onClick={() => void ticketsQuery.refetch()}
                disabled={ticketsQuery.isFetching}
              >
                <RefreshCw
                  className={`h-3 w-3 ${ticketsQuery.isFetching ? 'animate-spin' : ''}`}
                />
                {t('userManage.trafficLogs.retry')}
              </Button>
            </div>
          ) : tickets.length === 0 ? (
            <div className="flex flex-col items-center justify-center gap-2 py-14 text-muted-foreground">
              <MessageSquare className="h-8 w-8 opacity-40" />
              <p className="text-sm">{t('ticket.empty')}</p>
            </div>
          ) : (
            <div className="divide-y">
              {tickets.map((ticket) => {
                const isCurrent = currentTicketId !== null && ticket.id === currentTicketId;
                return (
                  <button
                    key={ticket.id}
                    type="button"
                    onClick={() => handleOpenTicket(ticket)}
                    className={`flex w-full items-center justify-between gap-3 px-4 py-3 text-left transition-colors cursor-pointer ${
                      isCurrent
                        ? 'bg-primary/10 hover:bg-primary/15'
                        : 'hover:bg-muted/40'
                    }`}
                  >
                    <div className="min-w-0 flex-1 space-y-1">
                      <div className="flex flex-wrap items-center gap-2">
                        <span className="shrink-0 font-mono text-xs text-muted-foreground">
                          #{ticket.id}
                        </span>
                        <span className="min-w-0 break-words text-sm font-medium">
                          {ticket.subject}
                        </span>
                        {isCurrent && (
                          <Badge variant="default" className="shrink-0 text-[10px]">
                            {t('ticket.currentTicketBadge')}
                          </Badge>
                        )}
                      </div>
                      <div className="text-xs font-mono text-muted-foreground">
                        {t('ticket.updatedAt')}: {formatUnixTs(ticket.updated_at)}
                      </div>
                    </div>
                    <div className="flex shrink-0 items-center gap-2">
                      {getStatusBadge(ticket)}
                      <ExternalLink className="h-3.5 w-3.5 text-muted-foreground" />
                    </div>
                  </button>
                );
              })}
            </div>
          )}
        </div>
      </DialogContent>
    </Dialog>
  );
}
