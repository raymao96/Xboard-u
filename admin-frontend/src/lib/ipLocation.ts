type OpenCcVariant = 'twp' | 'hk';
type OpenCcConvertFn = (text: string) => string;

/**
 * Small set of common terms normalized after OpenCC for both `zh-TW` and `zh-HK`.
 */
const ZH_COMMON_POST_OVERRIDES: ReadonlyArray<readonly [string, string]> = [
  ['内网IP', '內網 IP'],
  ['內網IP', '內網 IP'],
];

/**
 * Small set of Taiwanese customary geographic terms applied after OpenCC `twp`
 * so ambiguous characters (e.g. `里`/`裡`, `臺灣`/`台灣`) are never rewritten.
 */
const ZH_TW_POST_OVERRIDES: ReadonlyArray<readonly [string, string]> = [
  ['臺灣', '台灣'],
  ['澳大利亞', '澳洲'],
  ['悉尼', '雪梨'],
  ['聖何塞', '聖荷西'],
  ['加利福尼亞', '加州'],
  ['得克薩斯', '德州'],
  ['德克薩斯', '德州'],
  ['新澤西', '紐澤西'],
  ['佛羅裡達', '佛羅里達'],
  ['阿聯酋', '阿聯'],
  ['朝鮮', '北韓'],
];

const converterCache = new Map<OpenCcVariant, OpenCcConvertFn>();
const converterPromises = new Map<OpenCcVariant, Promise<OpenCcConvertFn>>();
const readyListeners = new Set<() => void>();
let converterVersion = 0;

function notifyReady(): void {
  converterVersion += 1;
  for (const listener of readyListeners) {
    listener();
  }
}

const TAIWAN_LABEL_PATTERN = /(?:[中][国國]\s*[台臺][湾灣]省?|[台臺][湾灣]省)/g;
const HONG_KONG_LABEL_PATTERN = /(?:[中][国國]\s*香港(?:特[别別]行政[区區])?|香港特[别別]行政[区區])/g;
const MACAU_LABEL_PATTERN = /(?:[中][国國]\s*澳[门門](?:特[别別]行政[区區])?|澳[门門]特[别別]行政[区區])/g;

function isChineseLocale(locale: string): boolean {
  const normalized = locale.toLowerCase().replace('_', '-');
  return normalized === 'zh' || normalized.startsWith('zh-');
}

function getOpenCcVariant(locale: string): OpenCcVariant | null {
  const normalized = locale.toLowerCase().replace('_', '-');
  if (normalized.startsWith('zh-hk')) {
    return 'hk';
  }
  if (normalized.startsWith('zh-tw')) {
    return 'twp';
  }
  return null;
}

function normalizeTaiwanLabel(source: string, traditional: boolean): string {
  return source
    .replace(TAIWAN_LABEL_PATTERN, traditional ? '台灣' : '台湾')
    .replace(HONG_KONG_LABEL_PATTERN, '香港')
    .replace(MACAU_LABEL_PATTERN, traditional ? '澳門' : '澳门')
    .replace(/\s{2,}/g, ' ')
    .trim();
}

function applyPostOverrides(source: string, variant: OpenCcVariant): string {
  let result = normalizeTaiwanLabel(source, true);
  const overrides =
    variant === 'twp'
      ? [...ZH_COMMON_POST_OVERRIDES, ...ZH_TW_POST_OVERRIDES]
      : ZH_COMMON_POST_OVERRIDES;
  for (const [from, to] of overrides) {
    if (result.includes(from)) {
      result = result.split(from).join(to);
    }
  }
  return result.replace(/\s{2,}/g, ' ').trim();
}

function loadOpenCcConverter(variant: OpenCcVariant): Promise<OpenCcConvertFn> {
  const cached = converterCache.get(variant);
  if (cached) {
    return Promise.resolve(cached);
  }

  const inflight = converterPromises.get(variant);
  if (inflight) {
    return inflight;
  }

  const promise = import('opencc-js/cn2t')
    .then((mod) => {
      const converter = mod.Converter({ from: 'cn', to: variant });
      converterCache.set(variant, converter);
      converterPromises.delete(variant);
      notifyReady();
      return converter;
    })
    .catch((err) => {
      converterPromises.delete(variant);
      throw err;
    });

  converterPromises.set(variant, promise);
  return promise;
}

/**
 * Subscribe to lazy OpenCC dictionary readiness notifications (for React `useSyncExternalStore`).
 */
export function subscribeIpLocationReady(listener: () => void): () => void {
  readyListeners.add(listener);
  return () => {
    readyListeners.delete(listener);
  };
}

/**
 * Monotonic version counter bumped whenever a lazy OpenCC converter finishes loading.
 */
export function getIpLocationVersion(): number {
  return converterVersion;
}

/**
 * Preload the OpenCC converter for the given locale (`zh-TW` -> `twp`, `zh-HK` -> `hk`).
 * No-op for non-Traditional-Chinese locales.
 */
export async function preloadIpLocationConverter(locale: string): Promise<void> {
  const variant = getOpenCcVariant(locale);
  if (!variant) {
    return;
  }
  await loadOpenCcConverter(variant);
}

/**
 * Format IP region/ISP labels by locale:
 * - `zh-CN` / `zh`: normalize Taiwan region labels (`中国台湾省`/`中国台湾`/`台湾省` -> `台湾`)
 *   synchronously without loading OpenCC.
 * - `zh-TW` / `zh-HK`: normalize Taiwan labels immediately (even before lazy OpenCC finishes loading),
 *   then apply lazy-loaded OpenCC (`cn -> twp` / `hk`) and customary overrides.
 * - Non-Chinese (`en-US`, `ru-RU`, etc.): pass through native GeoLite2 string from backend.
 */
export function formatIpLocation(rawLocation: string | null | undefined, locale: string): string {
  const source = typeof rawLocation === 'string' ? rawLocation.trim() : '';
  if (!source) {
    return '';
  }

  const variant = getOpenCcVariant(locale);
  if (!variant) {
    return isChineseLocale(locale) ? normalizeTaiwanLabel(source, false) : source;
  }

  const converter = converterCache.get(variant);
  if (!converter) {
    void loadOpenCcConverter(variant).catch(() => {
      // Keep Taiwan-normalized text if dynamic chunk fails to load.
    });
    return normalizeTaiwanLabel(source, true);
  }

  return applyPostOverrides(converter(source), variant);
}
