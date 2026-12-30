import { adminApiRequest } from '@/lib/api';

export const TICKET_STATUS_OPEN = 0;
export const TICKET_STATUS_CLOSED = 1;

export const TICKET_REPLY_REPLIED = 1;

export interface TicketAttachment {
  id: number;
  ticket_id?: number;
  ticket_message_id?: number;
  original_name: string;
  mime_type?: string;
  size?: number;
  url: string;
}

export interface TicketUserInfo {
  id: number;
  email: string;
  balance?: number;
  commission_balance?: number;
  plan_id?: number | null;
  transfer_enable?: number;
  u?: number;
  d?: number;
  expired_at?: number | null;
  banned?: number | boolean;
}

export interface TicketMessageItem {
  id: number;
  ticket_id: number;
  user_id: number;
  message: string;
  is_from_user: boolean;
  is_from_admin: boolean;
  created_at: number;
  updated_at: number;
  attachments?: TicketAttachment[];
}

export interface TicketLatestLogin {
  ip: string;
  ip_subnet: string | null;
  ip_location: string | null;
  device_summary: string | null;
  created_at: number;
}

export interface TicketRecord {
  id: number;
  user_id: number;
  subject: string;
  level: number;
  status: number;
  reply_status: number;
  is_hidden?: boolean;
  last_reply_user_id?: number | null;
  created_at: number;
  updated_at: number;
  user?: TicketUserInfo | null;
  latest_login?: TicketLatestLogin | null;
  messages?: TicketMessageItem[];
}

export type TicketVisibilityFilter = 'normal' | 'hidden' | 'all';

export async function fetchTickets(payload: {
  current: number;
  pageSize: number;
  filter?: Array<{ id: string; value: unknown }>;
  sort?: Array<{ id: string; desc: boolean }>;
  email?: string;
  visibility?: TicketVisibilityFilter;
}): Promise<{ data: TicketRecord[]; total: number }> {
  const res = await adminApiRequest<TicketRecord[]>('/ticket/fetch', {
    method: 'POST',
    body: payload,
  });
  return {
    data: res.data || [],
    total: res.total ?? 0,
  };
}

export async function fetchTicketDetail(id: number, lang?: string): Promise<TicketRecord> {
  const res = await adminApiRequest<TicketRecord>('/ticket/fetch', {
    method: 'GET',
    params: lang ? { id, lang } : { id },
  });
  return res.data;
}

export async function replyTicket(payload: {
  id: number;
  message: string;
  attachments?: File[];
}): Promise<boolean> {
  if (payload.attachments && payload.attachments.length > 0) {
    const formData = new FormData();
    formData.append('id', String(payload.id));
    formData.append('message', payload.message);
    for (const file of payload.attachments) {
      formData.append('attachments[]', file);
    }
    const res = await adminApiRequest<boolean>('/ticket/reply', {
      method: 'POST',
      body: formData,
    });
    return Boolean(res.data);
  }
  const res = await adminApiRequest<boolean>('/ticket/reply', {
    method: 'POST',
    body: { id: payload.id, message: payload.message },
  });
  return Boolean(res.data);
}

export async function closeTicket(id: number): Promise<boolean> {
  const res = await adminApiRequest<boolean>('/ticket/close', {
    method: 'POST',
    body: { id },
  });
  return Boolean(res.data);
}

export async function openTicket(id: number): Promise<boolean> {
  const res = await adminApiRequest<boolean>('/ticket/open', {
    method: 'POST',
    body: { id },
  });
  return Boolean(res.data);
}

export async function setTicketVisibility(payload: {
  user_id: number;
  hidden: boolean;
}): Promise<boolean> {
  const res = await adminApiRequest<boolean>('/ticket/visibility', {
    method: 'POST',
    body: payload,
  });
  return Boolean(res.data);
}
