import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { crudPage, pagePath, pluginMenus, pluginLocation } from '../src/plugins/registry.ts';
import {
  fieldValues, invalidField, numericInput, sameKeys, selectOptions, switchValue, validFields,
} from '../src/plugins/fields.ts';
import { pluginDate, readList, recordBody, rowPermissions, writeResult } from '../src/plugins/records.ts';

const manifest = JSON.parse(readFileSync(new URL(
  '../../docs/plugin-examples/NoticeCategory/config.json', import.meta.url,
)));
const enabled = { ...manifest, is_installed: true, is_enabled: true };
const { categories, summary } = manifest.admin_crud;
const allowed = { list: true, save: true, delete: true };
const page = crudPage(categories, allowed);
const record = { name: 'test', enabled: false, notes: null, ratio: 0, rules: '[]', scope: 'all' };

test('T02–03: one declared entry, no inferred parent, static or hidden-page entries', () => {
  for (const item of [
    { is_installed: false }, { is_enabled: false }, { refreshing: true },
    { admin_menus: null }, { admin_menus: [] }, { admin_menus: [null, { title: 'bad' }] },
  ]) assert.deepEqual(pluginMenus([{ ...enabled, ...item }]), []);
  const menus = pluginMenus([enabled]);
  assert.equal(menus.length, 1);
  assert.equal(menus[0].href, '/plugins/notice_category/categories');
  const current = (path) => pluginLocation('/plugins/notice_category/' + path, [enabled], menus);
  assert.equal(current('categories/').page.title, categories.title);
  assert.equal(current('Categories').error, 'notFound');
  assert.equal(current('summary').page.title, summary.title);
  assert.equal(current('summary').menu, undefined);
  assert.equal(current('settings').error, 'notFound');
  assert.equal(current('').error, 'notFound');
  const duplicate = { ...enabled, admin_crud: { ' categories/': summary, categories } };
  assert.equal(pluginLocation(menus[0].href, [duplicate], menus).error, 'conflict');
  const entries = [menus[0], null, ...manifest.admin_menus,
    { id: 'other', path: ' /categories/ ', title: 'dup' },
    { id: 'categories', path: 'another', title: 'dup' },
    { id: 'sub', path: '/categories/Child/', title: 'child', label: 'raw' }];
  const custom = { ...enabled, admin_menus: entries, admin_crud: null };
  const children = pluginMenus([custom]);
  assert.equal(children.length, 2);
  assert.equal(pluginLocation(children[1].href, [custom], children).menu.label, 'raw');
  assert.equal(pluginLocation(children[1].href, [custom], children).page, undefined);
  assert.equal(pluginMenus([custom, { ...custom, code: 'second' }]).length, 4);
  for (const path of ['', '/ ', 'a//b', 'a/../b', '.', 'https://example.test', '//example.test', 'a\\b', 'x?y'])
    assert.equal(pagePath(path), undefined);
});

for (let i = 0; i < 8; i++) {
  const create = !!(i & 1), edit = !!(i & 2), remove = !!(i & 4);
  test('T04: independent actions ' + JSON.stringify({ create, edit, remove }), () => {
    const actions = { create, edit, delete: remove };
    const value = { ...categories, actions };
    if (!edit && !remove) delete value.id_field;
    if (!remove) value.api = { list: categories.api.list, save: categories.api.save };
    for (const form of [undefined, {}, [], categories.form]) {
      const result = crudPage({ ...value, form }, allowed);
      assert.equal(result.list, categories.api.list);
      assert.equal(result.create, create && form === categories.form);
      assert.equal(result.edit, edit && form === categories.form);
      assert.equal(!!result.remove, remove);
      if (!create && !edit) assert.deepEqual(result.issues, []);
    }
    const noId = crudPage({ ...value, id_field: null }, allowed);
    assert.equal(noId.create, create);
    assert.equal(noId.edit, false);
    assert.equal(noId.remove, undefined);
  });
}

test('T05–06: incomplete and duplicate rows are isolated, request bodies preserve typed keys', () => {
  const keys = [0, '007', '7', 7, '9007199254740993123', 'x', 'x', null, false, ' ', 1e18, undefined];
  const rows = keys.map((category_id) => ({ ...record, category_id }));
  rows.push({ category_id: 9, name: 'missing fields' });
  const flags = rowPermissions(page, rows);
  assert.deepEqual(flags.slice(0, 5), Array(5).fill({ edit: true, remove: true }));
  assert.deepEqual(flags.slice(5, -1), Array(7).fill({ edit: false, remove: false }));
  assert.deepEqual(flags.at(-1), { edit: false, remove: true });
  const values = fieldValues(page.form, rows[0]);
  assert.equal(values.notes, null);
  assert.equal(values.ratio, 0);
  assert.equal(values.enabled, false);
  for (const row of rows.slice(0, 5)) {
    const id = { category_id: row.category_id };
    assert.deepEqual(recordBody({ kind: 'edit', row }, page.id, page.form, row), { ...id, ...values });
    assert.deepEqual(recordBody({ kind: 'delete', row }, page.id, page.form, row), id);
    assert.deepEqual(recordBody({ kind: 'create' }, page.id, page.form, row), values);
  }
  assert.equal(recordBody({ kind: 'edit', row: rows.at(-1) }, page.id, page.form, values), undefined);
  assert.deepEqual(fieldValues(page.form), { enabled: true, ratio: 80, rules: '[]', notes: 'level: 1' });
});

test('T02/T07–08: distinguish missing, unset, false, zero, empty option, null and raw text', () => {
  const fields = {
    ratio: { type: 'percentage', value: 0 },
    rules: { type: 'json', value: { levels: [1, 2] } },
    active: { type: 'boolean', value: false },
    optional: { type: 'string', value: null },
    notes: { type: 'yaml', value: '# note\nlevels:\n  - 1\n' },
    choice: { type: 'select', required: true, value: '', options: [
      { value: '', label: 'empty' }, { value: '0', label: 'zero' }, { value: 0, label: 'number' },
    ] },
  };
  assert.equal(validFields(fields, true), true);
  for (const invalid of [undefined, {}, [], null, { x: null }, { x: {} }, { x: { type: 'switch' } },
    { x: { type: 'select', options: [null], value: 0 } }]) assert.equal(validFields(invalid, true), false);
  assert.equal(validFields({ ratio: { type: 'percentage', value: false } }, true), false);
  assert.equal(fieldValues({ ratio: { type: 'percentage', value: '80' } }).ratio, 80);
  assert.equal(fieldValues({ rules: { type: 'json', value: [1, 2] } }).rules, '[\n  1,\n  2\n]');
  const values = fieldValues(fields);
  assert(sameKeys(fields, values));
  assert(!sameKeys(fields, { ...values, unexpected: null }));
  assert.equal(values.rules, JSON.stringify(fields.rules.value, null, 2));
  for (const raw of ['["abc"]', '  {"a":0} \n', '', null]) {
    assert.equal(fieldValues({ a: { type: 'json', value: raw } }).a, raw);
  }
  assert.equal(values.notes, fields.notes.value);
  for (const value of [0, 80, 100, '', null]) assert.equal(invalidField(fields, { ...values, ratio: value }), undefined);
  for (const value of [-1, 101, 'nan']) assert.equal(invalidField(fields, { ...values, ratio: value }), 'ratio');
  for (const [flag, raw] of [[true, [true, 1, '1', 'true']], [false, [false, 0, '0', 'false']]]) {
    for (const value of raw) {
      assert.equal(switchValue(value), flag);
      assert.equal(fieldValues({ x: { type: 'switch', value } }).x, value);
    }
  }
  assert.equal(selectOptions(fields.choice.options)[1].value, '0');
  assert.equal(selectOptions({ 0: 'zero' })[0].value, '0');
  assert.equal(invalidField(fields, values), undefined);
});

test('T07: numeric edits match the original controls without converting untouched nulls', () => {
  for (const [input, value] of [['', 0], ['-2', 0], ['0', 0], ['0.5', 0.5], ['80', 80], ['100', 100], ['110', 100]]) {
    assert.equal(numericInput('percentage', input), value);
  }
  assert.equal(numericInput('number', ''), 0);
  assert.equal(numericInput('number', '-2'), -2);
  assert.equal(numericInput('integer', ''), '');
  assert.equal(fieldValues({ key: { type: 'percentage', value: null } }).key, null);
  assert.deepEqual(fieldValues({ key: { type: 'percentage' } }), {});
});

test('T09: timestamps use the admin time zone, including epoch and the millisecond boundary', () => {
  for (const value of [1700000000, '1700000000', 1700000000000, '1700000000000',
    '2023-11-14T22:13:20Z', '2023-11-15T06:13:20+08:00'])
    assert.equal(pluginDate(value), new Date(1700000000000).toLocaleString());
  for (const n of [0, 1e12]) {
    assert.equal(pluginDate(n), new Date(n).toLocaleString());
    assert.equal(pluginDate(String(n)), new Date(n).toLocaleString());
  }
  for (const bad of [null, undefined, ' ', '', 'invalid', '2025-02-30T00:00:00Z', Infinity])
    assert.equal(pluginDate(bad), '—');
  assert.deepEqual(readList({ data: [], total: 0 }), { rows: [], total: 0 });
  for (const bad of [{}, { data: [] }, { data: {}, total: 0 }, { data: [null], total: 1 }, { data: [], total: -1 }])
    assert.equal(readList(bad), undefined);
});

test('T11–12: only confirmed CRUD success closes the dialog', () => {
  for (const data of [null, false, true, { id: '007' }])
    assert.equal(writeResult({ status: 'success', data, message: 'ok', error: null }), 'success');
  assert.equal(writeResult({ data: true }), 'success');
  assert.equal(writeResult({ status: 'fail', data: true }), 'rejected');
  for (const status of [403, 422]) assert.equal(writeResult({ data: true }, status), 'rejected');
  assert.equal(writeResult(null, 200, true), 'rejected');
  assert.equal(writeResult({ status: 'fail' }, 500, true), 'unknown');
  for (const data of [null, {}, { message: 'ok' }, { status: 'pending', data: true }, { data: false }, { data: {} }])
    assert.equal(writeResult(data), 'unknown');
});

test('T15: route ownership flags restrict only the matching dependency', () => {
  assert.equal(crudPage({ ...categories, columns: [{ key: 'a', title: 'a', type: ['string'] }] }, allowed), undefined);
  for (const api of [undefined, {}, { list: 'true' }]) {
    const result = crudPage(categories, api);
    assert.equal(result.list, undefined);
    assert.equal(result.save, undefined);
    assert.equal(result.remove, undefined);
  }
  assert.equal(crudPage(categories, { ...allowed, save: false }).remove, categories.api.delete);
  assert.equal(crudPage(categories, { ...allowed, delete: false }).save, categories.api.save);
  for (const path of ['//external', 'a//b', '../other', '/a/../other', 'https://example.test', '/abc?url='])
    assert.equal(crudPage({ ...categories, api: { ...categories.api, list: path } }, allowed).list, undefined);
});
