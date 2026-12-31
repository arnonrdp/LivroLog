import { createI18n } from 'vue-i18n'
import en from './en.json'
import ja from './ja.json'
import pt from './pt.json'
import tr from './tr.json'

export const localeOptions = [
  { value: 'en', label: 'English' },
  { value: 'ja', label: '日本語' },
  { value: 'pt', label: 'Português' },
  { value: 'tr', label: 'Türkçe' }
] as const

export type SupportedLocale = (typeof localeOptions)[number]['value']

/**
 * Language before anyone signs in: the browser's. Crawlers run in English whatever the page is, so
 * following them made Google list a Brazilian site in English; they get Portuguese.
 */
export function browserLocale(): SupportedLocale {
  const isCrawler = /bot|crawl|spider|google-inspectiontool|lighthouse/i.test(navigator.userAgent)
  // The full tag (pt-BR, en-GB) is fine: vue-i18n falls back to the language, then to fallbackLocale
  return (isCrawler ? 'pt' : navigator.language || 'pt') as SupportedLocale
}

/**
 * Value for <html lang>: the language the page is really shown in
 */
export function htmlLang(locale: string): string {
  const language = locale.split('-')[0]
  if (language === 'pt') return 'pt-BR'
  return localeOptions.some(({ value }) => value === language) ? locale : 'en'
}

export const i18n = createI18n({
  allowComposition: true,
  fallbackLocale: ['en', 'pt', 'ja', 'tr'],
  fallbackWarn: false,
  legacy: false,
  locale: browserLocale(),
  messages: { en, pt, ja, tr },
  missingWarn: false
})
