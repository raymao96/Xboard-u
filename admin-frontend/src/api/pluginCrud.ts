import { adminApiRequest, ApiError } from '@/lib/api';
import { isObject, type Values } from '@/plugins/fields';
import { readList, writeResult, type ListParams } from '@/plugins/records';

export interface PluginFilterOption {
  value: string;
  label: string;
}

export async function fetchPluginRecords(
  url: string,
  params: ListParams & Record<string, string | number | undefined>,
  signal: AbortSignal,
) {
  const response = await adminApiRequest(url, { params, signal, silentError: true });
  const list = readList(response);
  if (!list) throw new Error('Invalid plugin list response');
  return list;
}

export async function fetchPluginFilterOptions(
  url: string,
  signal: AbortSignal,
): Promise<PluginFilterOption[]> {
  const response = await adminApiRequest(url, { signal, silentError: true });
  if (!isObject(response) || !Array.isArray(response.data)) {
    throw new Error('Invalid plugin filter options response');
  }
  const options: PluginFilterOption[] = [];
  for (const item of response.data) {
    if (!isObject(item) || typeof item.value !== 'string' || typeof item.label !== 'string') {
      throw new Error('Invalid plugin filter options response');
    }
    const value = item.value.trim();
    const label = item.label.trim();
    if (!value || !label) {
      throw new Error('Invalid plugin filter options response');
    }
    options.push({ value, label });
  }
  return options;
}

export async function writePluginRecord(url: string, body: Values) {
  const controller = new AbortController();
  const timer = window.setTimeout(() => controller.abort(), 30_000);
  try {
    const response = await adminApiRequest(url, {
      method: 'POST', body, silentError: true, signal: controller.signal,
    });
    return { result: writeResult(response), message: response.message };
  } catch (error) {
    if (error instanceof ApiError) {
      return { result: writeResult(null, error.status, error.businessFailure), message: error.message };
    }
    return { result: 'unknown' as const };
  } finally {
    window.clearTimeout(timer);
  }
}
