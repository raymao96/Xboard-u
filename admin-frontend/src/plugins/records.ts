import { hasEditValues, isObject, type FieldMap, type Values } from './fields.ts';
import type { CrudPage } from './registry.ts';

export type ListParams = {
  current: number;
  pageSize: number;
  search?: string;
  sort_field?: string;
  sort_order?: 'asc' | 'desc';
};

export function readList(value: unknown) {
  if (!isObject(value) || !Array.isArray(value.data) || !value.data.every(isObject)
    || typeof value.total !== 'number' || !Number.isSafeInteger(value.total)
    || value.total < value.data.length) return;
  return { rows: value.data, total: value.total };
}

export function pluginDate(value: unknown): string {
  let date: Date;
  const raw = typeof value === 'string' ? value.trim() : value;
  if (typeof raw === 'number' || (typeof raw === 'string' && /^\d+$/.test(raw))) {
    const n = Number(raw);
    date = new Date(n < 1e12 ? n * 1000 : n);
  } else if (typeof raw === 'string') {
    const iso = /^(\d{4})-(\d{2})-(\d{2})T\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?(?:Z|[+-]\d{2}:?\d{2})?$/i.exec(raw);
    if (!iso || Number(iso[3]) > new Date(Date.UTC(+iso[1], +iso[2], 0)).getUTCDate()) return '—';
    date = new Date(raw);
  } else return '—';
  return Number.isFinite(date.getTime()) ? date.toLocaleString() : '—';
}

function validId(value: unknown) {
  return typeof value === 'string' ? value.trim() !== '' : Number.isSafeInteger(value);
}

export function rowPermissions(page: CrudPage, rows: Values[]) {
  const ids = rows.map((row) => page.id && Object.hasOwn(row, page.id) ? row[page.id] : undefined);
  const counts = new Map<unknown, number>();
  for (const id of ids) counts.set(id, (counts.get(id) ?? 0) + 1);
  return rows.map((row, index) => {
    const id = ids[index];
    const unique = validId(id) && counts.get(id) === 1;
    return {
      edit: page.edit && unique && hasEditValues(page.form, row),
      remove: Boolean(page.remove && unique),
    };
  });
}

export type RecordAction = { kind: 'create' } | { kind: 'edit' | 'delete'; row: Values };

export function recordBody(action: RecordAction, id: string | undefined, form: FieldMap, values: Values) {
  const body: Values = action.kind === 'delete' ? {} : Object.fromEntries(
    Object.keys(form).filter((key) => key !== id && Object.hasOwn(values, key)).map((key) => [key, values[key]]),
  );
  if (action.kind === 'create') return body;
  if (!id || !Object.hasOwn(action.row, id) || !validId(action.row[id])) return;
  if (action.kind === 'edit' && !hasEditValues(form, action.row)) return;
  return { [id]: action.row[id], ...body };
}

export function writeResult(payload: unknown, status = 200, businessFailure = false) {
  if (status === 403 || status === 422) return 'rejected';
  if (status < 200 || status >= 300) return 'unknown';
  if (businessFailure || (isObject(payload) && payload.status === 'fail')) return 'rejected';
  if (!isObject(payload) || payload.error != null) return 'unknown';
  if (payload.status === 'success' || (!Object.hasOwn(payload, 'status') && payload.data === true)) return 'success';
  return 'unknown';
}
