import type { PluginItem } from '@/api/plugin';
import { readChart, type PluginChartSpec } from './chart.ts';
import { isObject, validFields, type FieldMap, type Values } from './fields.ts';

export interface PluginMenu {
  id: string;
  title: string;
  name: string;
  href: string;
  icon?: string;
  label?: string;
  description?: string;
}

export interface PluginColumn {
  key: string;
  title: string;
  type: 'string' | 'number' | 'boolean' | 'datetime' | 'tag';
  width?: string | number;
  searchable: boolean;
  sortable: boolean;
  options?: { value: unknown; label: string; variant?: string }[];
}

export interface CrudPage {
  chart?: PluginChartSpec;
  title: string;
  description?: string;
  columns: PluginColumn[];
  form: FieldMap;
  id?: string;
  list?: string;
  save?: string;
  remove?: string;
  create: boolean;
  edit: boolean;
  issues: ('list' | 'save' | 'delete' | 'id' | 'form')[];
}

const string = (value: unknown) => typeof value === 'string' && value.trim() ? value : undefined;
const validCode = (code: unknown): code is string => typeof code === 'string' && /^[a-z0-9_]+$/.test(code);
const enabled = (plugin: PluginItem) => plugin.is_installed === true && plugin.is_enabled === true && !plugin.refreshing;
const segments = /^[\p{L}\p{N}_.~-]+$/u;

function validPath(path: string) {
  return path.split('/').every((part) => part !== '.' && part !== '..' && segments.test(part));
}

export function pagePath(value: unknown) {
  const raw = string(value)?.trim();
  if (!raw || raw.startsWith('//')) return;
  const path = raw.replace(/^\/+|\/+$/g, '').trim();
  if (validPath(path)) return path;
}

function endpoint(value: unknown, available: unknown) {
  if (available !== true || typeof value !== 'string') return;
  if (validPath(value.replace(/^\//, '').replace(/\/$/, ''))) return value;
}

export function pluginMenus(items: PluginItem[]): PluginMenu[] {
  const result: PluginMenu[] = [];
  const ids = new Set<string>();
  const paths = new Set<string>();
  for (const item of items) {
    if (!validCode(item?.code) || !enabled(item) || !Array.isArray(item.admin_menus)) continue;
    for (const entry of item.admin_menus) {
      if (!isObject(entry)) continue;
      const path = pagePath(entry.path);
      const title = string(entry.title);
      if (!path || !title || !string(entry.id)) continue;
      const id = item.code + ':' + entry.id;
      const href = '/plugins/' + item.code + '/' + path;
      if (ids.has(id) || paths.has(href)) continue;
      ids.add(id);
      paths.add(href);
      result.push({
        id, title, href, name: string(item.name) ?? item.code, icon: string(entry.icon),
        label: string(entry.label), description: string(entry.description),
      });
    }
  }
  return result;
}

function readColumn(value: unknown): PluginColumn | undefined {
  if (!isObject(value)) return;
  const key = string(value.key);
  const title = string(value.title);
  const type = value.type ?? 'string';
  if (!key || !title || typeof type !== 'string'
    || !['string', 'number', 'boolean', 'datetime', 'tag'].includes(type)) return;
  const width = value.width;
  return {
    key, title, type: type as PluginColumn['type'],
    width: typeof width === 'number' || typeof width === 'string' ? width : undefined,
    searchable: value.searchable === true,
    sortable: value.sortable === true,
    options: Array.isArray(value.options) ? value.options.flatMap((o) =>
      isObject(o) && Object.hasOwn(o, 'value') && typeof o.label === 'string'
        ? [{ value: o.value, label: o.label, variant: string(o.variant) }] : []) : undefined,
  };
}

export function crudPage(value: unknown, availability: unknown): CrudPage | undefined {
  if (!isObject(value) || !Array.isArray(value.columns) || !value.columns.length) return;
  const title = string(value.title);
  if (!title) return;
  const columns: PluginColumn[] = [];
  for (const col of value.columns) {
    const column = readColumn(col);
    if (!column || columns.some((c) => c.key === column.key)) return;
    columns.push(column);
  }

  const api = isObject(value.api) ? value.api : {};
  const allowed = isObject(availability) ? availability : {};
  const actions = isObject(value.actions) ? value.actions : {};
  const create = actions.create === true;
  const edit = actions.edit === true;
  const remove = actions.delete === true;
  let chart: PluginChartSpec | undefined;
  if (Object.hasOwn(value, 'chart')) {
    // Check original flags before missing routes or form fields can hide a write.
    if (create || edit || remove) return;
    chart = readChart(value.chart, columns);
    if (!chart) return;
  }
  const id = string(value.id_field);
  const list = endpoint(api.list, allowed.list);
  const save = (create || edit) ? endpoint(api.save, allowed.save) : undefined;
  const deletion = remove ? endpoint(api.delete, allowed.delete) : undefined;
  const form = (create || edit) && validFields(value.form) ? value.form : undefined;
  const issues: CrudPage['issues'] = [];
  if (!list) issues.push('list');
  if ((create || edit) && !save) issues.push('save');
  if ((create || edit) && (!form || (id && Object.hasOwn(form, id)))) issues.push('form');
  if ((edit || remove) && !id) issues.push('id');
  if (remove && !deletion) issues.push('delete');
  const writable = Boolean(list && save && form && !issues.includes('form'));

  return {
    ...(chart && { chart }),
    title, description: string(value.description), columns, form: form ?? {}, id, list,
    save: writable ? save : undefined, remove: list && id ? deletion : undefined,
    create: writable && create, edit: writable && edit && Boolean(id), issues,
  };
}

export interface PluginLocation {
  menu?: PluginMenu;
  page?: CrudPage;
  code?: string;
  path?: string;
  error?: 'unavailable' | 'notFound' | 'conflict' | 'declaration' | 'refreshing';
}

export function pluginLocation(
  pathname: string, items: PluginItem[], menus: PluginMenu[],
): PluginLocation {
  if (!pathname.startsWith('/plugins/')) return {};
  let path: string | undefined;
  const [, , code, ...parts] = pathname.split('/');
  try {
    path = pagePath(decodeURI(parts.join('/')));
  } catch {
    return { error: 'notFound' };
  }
  if (!validCode(code) || !path) return { error: 'notFound' };
  const plugin = items.find((item) => item?.code === code);
  if (plugin?.refreshing) return { error: 'refreshing' };
  if (!plugin || !enabled(plugin)) return { error: 'unavailable' };
  const menu = menus.find((item) => item.href === '/plugins/' + code + '/' + path);
  const crud = plugin.admin_crud;
  const pages: Values = isObject(crud) ? crud : {};
  const matches = Object.keys(pages).filter((key) => pagePath(key) === path);
  if (matches.length > 1) return { menu, error: 'conflict' };
  if (!matches.length) {
    if (menu) return { code, path, menu };
    return { error: crud != null && !isObject(crud) && !(Array.isArray(crud) && !crud.length)
      ? 'declaration' : 'notFound' };
  }
  const key = matches[0];
  const page = crudPage(pages[key], plugin.admin_crud_availability?.[key]);
  return page ? { code, path, menu, page } : { menu, error: 'declaration' };
}
