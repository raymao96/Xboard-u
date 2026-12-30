import type { TicketRecord } from '@/api/ticket';
import type { UserLoginLogItem, UserRecord } from '@/api/user';
import { getStoredToken, setStoredToken } from '@/lib/storage';

function hoursAgo(hours: number): number {
  return Math.floor(Date.now() / 1000) - hours * 3600;
}

const MOCK_USERS: UserRecord[] = [
  {
    id: 1,
    email: 'normal-demo@example.com',
    balance: 120,
    commission_balance: 0,
    u: 1024 * 1024 * 850,
    d: 1024 * 1024 * 1024 * 4.2,
    transfer_enable: 1024 * 1024 * 1024 * 100,
    expired_at: hoursAgo(-24 * 30),
    banned: 0,
    is_admin: 0,
    is_staff: 0,
    token: 'mock-token-normal',
    uuid: '00000000-0000-4000-8000-000000000001',
    remarks: 'Mock: 正常用戶（含 IPv4 歸屬地/ISP 與 IPv6 無歸屬地）',
    created_at: hoursAgo(24 * 14),
    updated_at: hoursAgo(2),
  },
  {
    id: 2,
    email: 'multi-region-demo@example.com',
    balance: 60,
    commission_balance: 15,
    u: 1024 * 1024 * 1024 * 3,
    d: 1024 * 1024 * 1024 * 18,
    transfer_enable: 1024 * 1024 * 1024 * 200,
    expired_at: hoursAgo(-24 * 60),
    banned: 0,
    is_admin: 0,
    is_staff: 0,
    token: 'mock-token-multi',
    uuid: '00000000-0000-4000-8000-000000000002',
    remarks: 'Mock: 多地頻繁登入用戶（12 筆，含分頁與多 ISP）',
    created_at: hoursAgo(24 * 30),
    updated_at: hoursAgo(1),
  },
  {
    id: 3,
    email: 'empty-logs-demo@example.com',
    balance: 0,
    commission_balance: 0,
    u: 0,
    d: 0,
    transfer_enable: 1024 * 1024 * 1024 * 50,
    expired_at: hoursAgo(-24 * 15),
    banned: 0,
    is_admin: 0,
    is_staff: 0,
    token: 'mock-token-empty',
    uuid: '00000000-0000-4000-8000-000000000003',
    remarks: 'Mock: 無登入記錄的空狀態用戶',
    created_at: hoursAgo(24 * 2),
    updated_at: hoursAgo(24 * 2),
  },
  {
    id: 4,
    email: 'error-retry-demo@example.com',
    balance: 0,
    commission_balance: 0,
    u: 1024 * 1024 * 200,
    d: 1024 * 1024 * 500,
    transfer_enable: 1024 * 1024 * 1024 * 100,
    expired_at: hoursAgo(-24 * 7),
    banned: 0,
    is_admin: 0,
    is_staff: 0,
    token: 'mock-token-error',
    uuid: '00000000-0000-4000-8000-000000000004',
    remarks: 'Mock: 查詢異常（isError 重試畫面）',
    created_at: hoursAgo(24 * 5),
    updated_at: hoursAgo(3),
  },
];

const NORMAL_LOGS: UserLoginLogItem[] = [
  {
    id: 105,
    ip: '115.60.12.34',
    ip_subnet: '115.60.12.0/24',
    ip_location: '河南电信',
    device_summary: 'iOS / Safari',
    user_agent:
      'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 Version/18.1 Mobile/15E148 Safari/604.1',
    login_type: 'password',
    created_at: hoursAgo(2),
  },
  {
    id: 104,
    ip: '218.19.88.45',
    ip_subnet: '218.19.88.0/24',
    ip_location: '广东联通',
    device_summary: 'macOS / Chrome',
    user_agent:
      'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
    login_type: 'quick_login',
    created_at: hoursAgo(18),
  },
  {
    id: 103,
    ip: '2001:db8:abcd:1234::56',
    ip_subnet: '2001:db8:abcd:1234::/64',
    ip_location: null,
    device_summary: 'Windows / Edge',
    user_agent:
      'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 Edg/131.0.0.0',
    login_type: 'password',
    created_at: hoursAgo(42),
  },
  {
    id: 102,
    ip: '61.220.44.18',
    ip_subnet: '61.220.44.0/24',
    ip_location: '台湾中华电信',
    device_summary: 'Android / Chrome',
    user_agent:
      'Mozilla/5.0 (Linux; Android 15; Pixel 9) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36',
    login_type: 'password',
    created_at: hoursAgo(96),
  },
  {
    id: 101,
    ip: '104.16.132.229',
    ip_subnet: '104.16.132.0/24',
    ip_location: '美国 Cloudflare',
    device_summary: 'Linux / Firefox',
    user_agent:
      'Mozilla/5.0 (X11; Linux x86_64; rv:133.0) Gecko/20100101 Firefox/133.0',
    login_type: 'register',
    created_at: hoursAgo(144),
  },
];

const MULTI_REGION_LOGS: UserLoginLogItem[] = [
  { id: 212, ip: '115.60.12.34', ip_subnet: '115.60.12.0/24', ip_location: '河南电信', device_summary: 'iOS / Safari', user_agent: 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1) Safari/604.1', login_type: 'password', created_at: hoursAgo(1) },
  { id: 211, ip: '218.19.88.12', ip_subnet: '218.19.88.0/24', ip_location: '广东联通', device_summary: 'Android / Chrome', user_agent: 'Mozilla/5.0 (Linux; Android 14) Chrome/131.0.0.0', login_type: 'password', created_at: hoursAgo(2) },
  { id: 210, ip: '221.176.22.9', ip_subnet: '221.176.22.0/24', ip_location: '江苏移动', device_summary: 'Windows / Chrome', user_agent: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/131.0.0.0', login_type: 'quick_login', created_at: hoursAgo(5) },
  { id: 209, ip: '112.90.15.77', ip_subnet: '112.90.15.0/24', ip_location: '山东联通', device_summary: 'macOS / Safari', user_agent: 'Mozilla/5.0 (Macintosh; Intel Mac OS X 15_1) Safari/605.1.15', login_type: 'password', created_at: hoursAgo(9) },
  { id: 208, ip: '61.220.44.88', ip_subnet: '61.220.44.0/24', ip_location: '台湾中华电信', device_summary: 'macOS / Chrome', user_agent: 'Mozilla/5.0 (Macintosh; Intel Mac OS X 15_1) Chrome/131.0.0.0', login_type: 'password', created_at: hoursAgo(14) },
  { id: 207, ip: '183.128.45.21', ip_subnet: '183.128.45.0/24', ip_location: '浙江电信', device_summary: 'iOS / Telegram', user_agent: 'TelegramBot (like TwitterBot)', login_type: 'quick_login', created_at: hoursAgo(20) },
  { id: 206, ip: '117.136.8.19', ip_subnet: '117.136.8.0/24', ip_location: '陕西移动', device_summary: 'Android / WeChat', user_agent: 'Mozilla/5.0 (Linux; Android 14) MicroMessenger/8.0.50', login_type: 'password', created_at: hoursAgo(28) },
  { id: 205, ip: '104.244.42.12', ip_subnet: '104.244.42.0/24', ip_location: '美国 Cloudflare', device_summary: 'Windows / Edge', user_agent: 'Mozilla/5.0 (Windows NT 10.0) Edg/131.0.0.0', login_type: 'password', created_at: hoursAgo(36) },
  { id: 204, ip: '195.12.55.90', ip_subnet: '195.12.55.0/24', ip_location: '德国', device_summary: 'Linux / Firefox', user_agent: 'Mozilla/5.0 (X11; Linux x86_64) Firefox/133.0', login_type: 'password', created_at: hoursAgo(48) },
  { id: 203, ip: '211.20.4.33', ip_subnet: '211.20.4.0/24', ip_location: '韩国', device_summary: 'iOS / Chrome', user_agent: 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0) CriOS/131.0.0.0', login_type: 'password', created_at: hoursAgo(62) },
  { id: 202, ip: '2001:db8:22::100', ip_subnet: '2001:db8:22::/64', ip_location: null, device_summary: 'macOS / Firefox', user_agent: 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_7) Firefox/132.0', login_type: 'password', created_at: hoursAgo(78) },
  { id: 201, ip: '115.60.12.34', ip_subnet: '115.60.12.0/24', ip_location: '河南电信', device_summary: 'Windows / Chrome', user_agent: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/130.0.0.0', login_type: 'register', created_at: hoursAgo(120) },
];

const MOCK_TICKETS: TicketRecord[] = [
  {
    id: 1,
    user_id: 1,
    subject: '無法連線香港節點',
    level: 2,
    status: 0,
    reply_status: 0,
    is_hidden: false,
    created_at: hoursAgo(3),
    updated_at: hoursAgo(1),
    user: {
      id: 1,
      email: 'normal-demo@example.com',
      balance: 120,
      u: 1024 * 1024 * 850,
      d: 1024 * 1024 * 1024 * 4.2,
      transfer_enable: 1024 * 1024 * 1024 * 100,
    },
    latest_login: {
      ip: '115.60.12.34',
      ip_subnet: '115.60.12.0/24',
      ip_location: '河南电信',
      device_summary: 'iOS / Safari',
      created_at: hoursAgo(2),
    },
    messages: [
      {
        id: 1,
        ticket_id: 1,
        user_id: 1,
        message: '從下午開始香港節點一直逾時，想確認目前是否正常。',
        is_from_user: true,
        is_from_admin: false,
        created_at: hoursAgo(3),
        updated_at: hoursAgo(3),
        attachments: [],
      },
    ],
  },
  {
    id: 2,
    user_id: 2,
    subject: '訂閱連結匯入失敗',
    level: 1,
    status: 0,
    reply_status: 0,
    is_hidden: false,
    created_at: hoursAgo(6),
    updated_at: hoursAgo(2),
    user: {
      id: 2,
      email: 'multi-region-demo@example.com',
      balance: 60,
      u: 1024 * 1024 * 1024 * 3,
      d: 1024 * 1024 * 1024 * 18,
      transfer_enable: 1024 * 1024 * 1024 * 200,
    },
    latest_login: {
      ip: '218.19.88.12',
      ip_subnet: '218.19.88.0/24',
      ip_location: '广东联通',
      device_summary: 'Android / Chrome',
      created_at: hoursAgo(2),
    },
    messages: [
      {
        id: 2,
        ticket_id: 2,
        user_id: 2,
        message: '使用新手機匯入訂閱連結時跳出格式錯誤。',
        is_from_user: true,
        is_from_admin: false,
        created_at: hoursAgo(6),
        updated_at: hoursAgo(6),
        attachments: [],
      },
    ],
  },
  {
    id: 3,
    user_id: 3,
    subject: '詢問續訂折扣',
    level: 0,
    status: 0,
    reply_status: 0,
    is_hidden: false,
    created_at: hoursAgo(12),
    updated_at: hoursAgo(12),
    user: {
      id: 3,
      email: 'empty-logs-demo@example.com',
      balance: 0,
      u: 0,
      d: 0,
      transfer_enable: 1024 * 1024 * 1024 * 50,
    },
    latest_login: null,
    messages: [
      {
        id: 3,
        ticket_id: 3,
        user_id: 3,
        message: '請問季繳是否有額外折扣？',
        is_from_user: true,
        is_from_admin: false,
        created_at: hoursAgo(12),
        updated_at: hoursAgo(12),
        attachments: [],
      },
    ],
  },
];

function jsonResponse(body: unknown, status = 200): Response {
  return new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json' },
  });
}

/**
 * Install dev-only fetch mocks when VITE_MOCK=1 is explicitly enabled.
 * Strictly guarded by import.meta.env.DEV so production builds include zero mock code.
 */
export function installLoginLogsMock(): void {
  if (!(import.meta.env.DEV && import.meta.env.VITE_MOCK === '1')) {
    return;
  }

  // Ensure direct navigation into UserManagePage works without a running backend.
  if (!getStoredToken()) {
    setStoredToken('dev-mock-token');
  }

  const originalFetch = window.fetch.bind(window);
  window.fetch = async (input: RequestInfo | URL, init?: RequestInit): Promise<Response> => {
    const rawUrl = typeof input === 'string' ? input : input instanceof URL ? input.href : input.url;
    const url = new URL(rawUrl, window.location.origin);

    if (url.pathname.endsWith('/passport/auth/login')) {
      return jsonResponse({
        status: 'success',
        data: {
          token: 'dev-mock-token',
          auth_data: 'dev-mock-token',
          is_admin: true,
        },
      });
    }

    if (url.pathname.endsWith('/user/loginLogs')) {
      const userId = Number(url.searchParams.get('user_id') ?? 1);
      const page = Math.max(1, Number(url.searchParams.get('page') ?? 1));
      const pageSize = Math.max(1, Number(url.searchParams.get('pageSize') ?? 10));
      const ipFilter = (url.searchParams.get('ip') ?? '').trim().toLowerCase();

      await new Promise((r) => setTimeout(r, 200));

      if (userId === 4) {
        return jsonResponse({ message: 'Mock: 查詢登入記錄發生異常' }, 500);
      }

      const source =
        userId === 2 ? MULTI_REGION_LOGS : userId === 3 ? [] : NORMAL_LOGS;
      const filtered = ipFilter
        ? source.filter(
            (item) =>
              item.ip.toLowerCase().includes(ipFilter) ||
              (item.ip_subnet ?? '').toLowerCase().includes(ipFilter),
          )
        : source;
      const start = (page - 1) * pageSize;
      return jsonResponse({
        data: filtered.slice(start, start + pageSize),
        total: filtered.length,
      });
    }

    if (url.pathname.endsWith('/ticket/fetch')) {
      const idParam = url.searchParams.get('id');
      if (idParam) {
        const ticket = MOCK_TICKETS.find((item) => item.id === Number(idParam));
        if (!ticket) {
          return jsonResponse({ message: '工单不存在' }, 404);
        }
        return jsonResponse({ status: 'success', data: ticket });
      }
      const list = MOCK_TICKETS.map(({ latest_login: _latestLogin, messages: _messages, ...rest }) => rest);
      return jsonResponse({ data: list, total: list.length });
    }

    if (url.pathname.endsWith('/user/fetch')) {
      return jsonResponse({ data: MOCK_USERS, total: MOCK_USERS.length });
    }

    if (url.pathname.endsWith('/plan/fetch') || url.pathname.endsWith('/server/group/fetch')) {
      return jsonResponse({ data: [], total: 0 });
    }

    return originalFetch(input, init);
  };
}
