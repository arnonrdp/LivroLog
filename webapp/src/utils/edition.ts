import { i18n } from '@/locales'
import type { Book, ReviewEdition } from '@/models'

type Edition = Pick<Partial<Book>, 'format' | 'language' | 'published_date'> & Pick<Partial<ReviewEdition>, 'publisher' | 'year'>

/** "Capa dura · Arqueiro · 2023", with whatever is known */
export function describeEdition(edition: Edition): string {
  const { t } = i18n.global
  const language = edition.language?.toLowerCase() || ''
  const key = `language-${language.replace('-', '_')}`
  const name = language && !language.startsWith('pt') ? t(key) : ''

  return [
    edition.format ? t(`editions.${edition.format}`) : '',
    edition.publisher,
    edition.year || edition.published_date?.slice(0, 4),
    name === key ? language : name
  ]
    .filter(Boolean)
    .join(' · ')
}
