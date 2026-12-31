import { afterEach, describe, expect, it, vi } from 'vitest'
import { browserLocale, htmlLang } from '../index'

describe('browserLocale', () => {
  afterEach(() => vi.unstubAllGlobals())

  it.each([
    ['Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', 'en-US', 'pt'],
    ['Mozilla/5.0 (Macintosh) Chrome/143.0', 'en-US', 'en-US'],
    ['Mozilla/5.0 (Macintosh) Chrome/143.0', 'pt-BR', 'pt-BR'],
    ['Mozilla/5.0 (Macintosh) Chrome/143.0', 'ja', 'ja'],
    ['Mozilla/5.0 (Macintosh) Chrome/143.0', '', 'pt']
  ])('%s in "%s" reads %s', (userAgent, language, expected) => {
    vi.stubGlobal('navigator', { userAgent, language })
    expect(browserLocale()).toBe(expected)
  })
})

describe('htmlLang', () => {
  it.each([
    ['pt', 'pt-BR'],
    ['pt-PT', 'pt-BR'],
    ['en-GB', 'en-GB'],
    ['tr', 'tr'],
    // Not translated: the page falls back to English
    ['fr-FR', 'en']
  ])('%s is shown as %s', (locale, expected) => {
    expect(htmlLang(locale)).toBe(expected)
  })
})
