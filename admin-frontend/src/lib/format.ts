import { getPanelSettings } from '@/lib/settings';

export function parseCents(input: string): number | null {
  const value = input.trim();
  if (!/^-?(?:\d+(?:\.\d{1,2})?|\.\d{1,2})$/.test(value)) return null;
  const [whole, fraction = ''] = value.replace(/^-/, '').split('.');
  const cents = Number((whole || '0') + fraction.padEnd(2, '0'));
  return Number.isSafeInteger(cents) ? (value.startsWith('-') ? -cents : cents) : null;
}

export function formatCurrency(cents: number | string | null | undefined, symbol = getPanelSettings().currency_symbol): string {
  const num = Number(cents ?? 0);
  if (!Number.isFinite(num)) return `${symbol}0.00`;
  return `${symbol}${(num / 100).toLocaleString(undefined, {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
  })}`;
}

export function formatBytes(bytes: number | string | null | undefined): string {
  const value = Number(bytes ?? 0);
  if (!Number.isFinite(value) || value <= 0) return '0 B';
  const units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
  const idx = Math.min(units.length - 1, Math.floor(Math.log(value) / Math.log(1024)));
  const scaled = value / 1024 ** idx;
  return `${scaled >= 100 ? scaled.toFixed(1) : scaled.toFixed(2)} ${units[idx]}`;
}

export const PANEL_TIMEZONE = 'Asia/Shanghai';

export function formatPanelIsoDate(date: Date): string {
  return new Intl.DateTimeFormat('en-CA', {
    timeZone: PANEL_TIMEZONE,
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
  }).format(date);
}

export function getPanelDayStartSec(isoYmd: string): number {
  return Math.floor(Date.parse(`${isoYmd}T00:00:00+08:00`) / 1000);
}

export function getPanelTodayStartSec(now = new Date()): number {
  return getPanelDayStartSec(formatPanelIsoDate(now));
}

export function formatTimestamp(ts: number | string | null | undefined): string {
  if (ts === null || ts === undefined || ts === '') return '—';
  const num = Number(ts);
  if (num === 0) return '—';
  const date = Number.isFinite(num)
    ? new Date(num > 1e12 ? num : num * 1000)
    : new Date(String(ts));
  if (Number.isNaN(date.getTime())) return '—';
  return date.toLocaleString(undefined, { timeZone: PANEL_TIMEZONE });
}

export function formatDateYmd(ts: number | string | null | undefined): string {
  if (ts === null || ts === undefined || ts === '') return '—';
  const num = Number(ts);
  if (num === 0) return '—';
  const date = Number.isFinite(num)
    ? new Date(num > 1e12 ? num : num * 1000)
    : new Date(String(ts));
  if (Number.isNaN(date.getTime())) return '—';
  return formatPanelIsoDate(date);
}

export function getExpiryBadgeClass(expiredAt: number | null, now: number): string {
  if (expiredAt && expiredAt <= now) {
    return 'border-red-300 bg-red-50 text-red-600 dark:border-red-500/40 dark:bg-red-950/30 dark:text-red-400';
  }
  return 'border-border/80 bg-muted/30 text-foreground';
}

export function getExpiryTextClass(expiredAt: number | null, now: number): string {
  if (expiredAt) {
    if (expiredAt <= now) return 'text-red-600 dark:text-red-400 font-medium';
    const remaining = expiredAt - now;
    if (remaining <= 3 * 86400) return 'text-foreground font-semibold';
    if (remaining <= 7 * 86400) return 'text-foreground font-medium';
  }
  return 'text-muted-foreground';
}

export function formatPercent(value: number | null | undefined): string {
  const num = Number(value ?? 0);
  if (!Number.isFinite(num)) return '0%';
  const prefix = num > 0 ? '+' : '';
  return `${prefix}${num.toFixed(1)}%`;
}

export interface TrafficUsageTone {
  level: 'normal' | 'warning' | 'danger';
  pct: number;
  barClass: string;
  textClass: string;
}

/** Return progress percentage and warning/danger classes based on traffic usage thresholds (80% / 90%). */
export function getTrafficUsageTone(usedBytes: number, totalBytes: number): TrafficUsageTone {
  if (!Number.isFinite(totalBytes) || totalBytes <= 0 || !Number.isFinite(usedBytes) || usedBytes <= 0) {
    return {
      level: 'normal',
      pct: 0,
      barClass: 'bg-foreground/60',
      textClass: '',
    };
  }

  const rawPct = (usedBytes / totalBytes) * 100;
  const pct = Math.min(100, Math.max(0, rawPct));

  if (rawPct >= 90) {
    return {
      level: 'danger',
      pct,
      barClass: 'bg-red-500',
      textClass: 'text-red-600 dark:text-red-400 font-medium',
    };
  }

  if (rawPct >= 80) {
    return {
      level: 'warning',
      pct,
      barClass: 'bg-foreground/80',
      textClass: 'text-foreground font-medium',
    };
  }

  return {
    level: 'normal',
    pct,
    barClass: 'bg-foreground/60',
    textClass: '',
  };
}
