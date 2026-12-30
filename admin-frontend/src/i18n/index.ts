import i18n from 'i18next';
import { initReactI18next } from 'react-i18next';
import zhTW from '@/i18n/locales/zh-TW.json';
import { preloadIpLocationConverter } from '@/lib/ipLocation';

export const SUPPORTED_LANGUAGES = ['zh-TW', 'zh-CN', 'en-US', 'ru-RU'] as const;
export type SupportedLanguage = (typeof SUPPORTED_LANGUAGES)[number];

const STORAGE_KEY = 'i18nextLng';

function isSupportedLanguage(lang: string | null): lang is SupportedLanguage {
  return lang !== null && SUPPORTED_LANGUAGES.some((item) => item === lang);
}

function detectInitialLanguage(): SupportedLanguage {
  try {
    const saved = localStorage.getItem(STORAGE_KEY);
    if (isSupportedLanguage(saved)) {
      return saved;
    }
  } catch {
    // localStorage 不可用時回退預設語系
  }
  return 'zh-TW';
}

const localeLoaders: Record<SupportedLanguage, () => Promise<{ default: Record<string, unknown> }>> = {
  'zh-TW': async () => ({ default: zhTW }),
  'zh-CN': () => import('@/i18n/locales/zh-CN.json'),
  'en-US': () => import('@/i18n/locales/en-US.json'),
  'ru-RU': () => import('@/i18n/locales/ru-RU.json'),
};

const initialLanguage = detectInitialLanguage();
document.documentElement.lang = 'zh-TW';

void i18n.use(initReactI18next).init({
  resources: {
    'zh-TW': { translation: zhTW },
  },
  lng: 'zh-TW',
  fallbackLng: 'zh-CN',
  react: {
    bindI18n: 'languageChanged loaded',
    bindI18nStore: 'added removed',
  },
  interpolation: {
    escapeValue: false,
  },
});

if (initialLanguage !== 'zh-TW') {
  void changeAppLanguage(initialLanguage);
}

void preloadIpLocationConverter(initialLanguage).catch(() => {});

i18n.on('languageChanged', (lng) => {
  void preloadIpLocationConverter(lng).catch(() => {});
});

export async function changeAppLanguage(lang: SupportedLanguage): Promise<void> {
  try {
    if (!i18n.hasResourceBundle(lang, 'translation')) {
      const mod = await localeLoaders[lang]();
      i18n.addResourceBundle(lang, 'translation', mod.default, true, true);
    }
    try {
      localStorage.setItem(STORAGE_KEY, lang);
    } catch {
      // ignore storage errors
    }
    document.documentElement.lang = lang;
    await i18n.changeLanguage(lang);
  } catch (err) {
    console.error(`Failed to switch language to ${lang}:`, err);
    document.documentElement.lang = 'zh-TW';
    if (i18n.language !== 'zh-TW') {
      await i18n.changeLanguage('zh-TW');
    }
  }
}

export default i18n;
