import type { DynamicFieldSchema } from '@/components/shared/DynamicConfigFields';

export type FieldMap = Record<string, DynamicFieldSchema>;
export type Values = Record<string, unknown>;

export function isObject(value: unknown): value is Values {
  return value !== null && typeof value === 'object' && !Array.isArray(value);
}

export function hasFields(value: unknown): value is Values {
  return isObject(value) && Object.keys(value).length > 0;
}

// Match the original numeric controls on user edits only. An untouched null stays null.
export function numericInput(type: string, raw: string) {
  if (type === 'integer' && raw === '') return '';
  const value = Number(raw);
  return type === 'percentage' ? Math.max(0, Math.min(100, value)) : value;
}

export function switchValue(value: unknown): boolean | undefined {
  if (value === true || value === 1 || value === 'true' || value === '1') return true;
  if (value === false || value === 0 || value === 'false' || value === '0') return false;
}

export function selectOptions(options: DynamicFieldSchema['options']) {
  return Array.isArray(options)
    ? options
    : Object.entries(options ?? {}).map(([value, label]) => ({ value, label }));
}

function validOptions(input: unknown): boolean {
  if (Array.isArray(input)) {
    return input.length > 0 && input.every((option) =>
      isObject(option) && typeof option.label === 'string' && Object.hasOwn(option, 'value') &&
      (option.value === null || ['string', 'number', 'boolean'].includes(typeof option.value))
    );
  }
  return hasFields(input) && Object.values(input).every((label) => typeof label === 'string');
}

const supported = new Set([
  'string', 'number', 'integer', 'percentage', 'boolean', 'switch', 'select',
  'text', 'textarea', 'json', 'yaml',
]);

export function validFields(fields: unknown, requireValues = false): fields is FieldMap {
  return hasFields(fields) && Object.entries(fields).every(([key, field]) => {
    if (!key.trim() || !isObject(field) || typeof field.type !== 'string') return false;
    const type = field.type.toLowerCase();
    if (!supported.has(type) || (requireValues && !Object.hasOwn(field, 'value'))) return false;
    if (['label', 'description', 'placeholder'].some((k) => field[k] != null && typeof field[k] !== 'string')) return false;
    if (field.required != null && typeof field.required !== 'boolean') return false;
    if (type === 'select' && !validOptions(field.options)) return false;
    return validFieldValue(type, field.value);
  });
}

function validFieldValue(type: string, value: unknown) {
  if (value == null || value === '') return true;
  if (type === 'boolean' || type === 'switch') return switchValue(value) !== undefined;
  if (type === 'json' || type === 'yaml') return true;
  if (type === 'number' || type === 'integer' || type === 'percentage') {
    return (typeof value === 'number' || (typeof value === 'string' && value.trim() !== ''))
      && Number.isFinite(Number(value));
  }
  return typeof value !== 'object';
}

export function hasEditValues(fields: FieldMap, row: Values) {
  return Object.entries(fields).every(([key, field]) =>
    Object.hasOwn(row, key) && validFieldValue(field.type.toLowerCase(), row[key]));
}

export function sameKeys(expected: Values, actual: Values) {
  const keys = Object.keys(expected);
  return keys.length === Object.keys(actual).length && keys.every((k) => Object.hasOwn(actual, k));
}

// Config responses always have value. New records use only explicitly declared defaults.
// An edited record must never fall back to a field default when its value is null.
export function fieldValues(fields: FieldMap, row?: Values): Values {
  const source = row ?? fields;
  return Object.fromEntries(Object.entries(fields).flatMap(([key, field]) => {
    if (row ? !Object.hasOwn(source, key) : !Object.hasOwn(field, 'value')) return [];
    const value = row ? row[key] : field.value;
    const type = field.type.toLowerCase();
    if ((type === 'json' || type === 'yaml') && value !== null && typeof value === 'object') {
      return [[key, JSON.stringify(value, null, 2)]];
    }
    if (type === 'percentage' && typeof value === 'string' && value.trim() !== '') {
      return [[key, Number(value)]];
    }
    return [[key, value]];
  }));
}

export function invalidField(fields: FieldMap, values: Values): string | undefined {
  for (const [key, field] of Object.entries(fields)) {
    const value = Object.hasOwn(values, key) ? values[key] : undefined;
    const type = field.type.toLowerCase();
    const selected = type === 'select' && selectOptions(field.options).some((o) => o.value === value);
    const empty = value == null || (typeof value === 'string' && !value.trim());
    if (empty && !selected) {
      if (field.required) return field.label || key;
      continue;
    }
    if (type === 'number' || type === 'integer' || type === 'percentage') {
      const number = Number(value);
      if (!Number.isFinite(number) || (type === 'percentage' && (number < 0 || number > 100))
        || (type === 'integer' && !Number.isInteger(number))) return field.label || key;
    }
    if (type === 'json' && typeof value === 'string') {
      try { JSON.parse(value); } catch { return field.label || key; }
    }
  }
}
