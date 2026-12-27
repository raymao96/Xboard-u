import { adminApiRequest, ApiError } from '@/lib/api';
import type { Values } from '@/plugins/fields';
import { readList, writeResult, type ListParams } from '@/plugins/records';

export async function fetchPluginRecords(url: string, params: ListParams, signal: AbortSignal) {
  const response = await adminApiRequest(url, { params, signal, silentError: true });
  const list = readList(response);
  if (!list) throw new Error('Invalid plugin list response');
  return list;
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
