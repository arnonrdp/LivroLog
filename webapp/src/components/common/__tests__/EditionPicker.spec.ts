import EditionPicker from '@/components/common/EditionPicker.vue'
import { i18n } from '@/locales'
import type { Book } from '@/models'
import { useUserStore } from '@/stores'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import {
  ClosePopup,
  LocalStorage,
  Notify,
  QBtn,
  QCard,
  QCardActions,
  QCardSection,
  QDialog,
  QIcon,
  QInput,
  QSeparator,
  QSkeleton,
  Quasar
} from 'quasar'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const api = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn() }))
vi.mock('@/utils/axios', () => ({ default: api }))
vi.mock('vue-router', async (original) => ({ ...(await original<typeof import('vue-router')>()), useRouter: () => ({ push: vi.fn() }) }))

const edition = (id: string, more: Partial<Book> = {}): Book => ({ id, title: 'A empregada', language: 'pt-BR', work_id: 7, ...more })
const editions = [
  edition('B-SOFT', { format: 'paperback', publisher: 'Arqueiro', published_date: '2023-01-01T00:00:00Z' }),
  edition('B-HARD', { format: 'hardcover' }),
  edition('B-GUESS'),
  edition('B-EN', { language: 'en', format: 'hardcover' })
]

const components = { QBtn, QCard, QCardActions, QCardSection, QDialog, QIcon, QInput, QSeparator, QSkeleton }

const all = (testId: string) => [...document.querySelectorAll<HTMLElement>(`[data-testid="${testId}"]`)]
const click = (element?: HTMLElement) => {
  element!.click()
  return flushPromises()
}

async function open(book: Book, shelf: Book[] = []) {
  vi.mocked(LocalStorage.getItem).mockReturnValue('x')
  useUserStore()._me = { id: 'U-1', books: shelf } as never
  mount(EditionPicker, {
    attachTo: document.body,
    props: { book, modelValue: true },
    global: { plugins: [i18n, [Quasar, { components, directives: { ClosePopup }, plugins: { Notify } }]] }
  })
  await flushPromises()
}

describe('EditionPicker', () => {
  beforeEach(() => {
    document.body.innerHTML = ''
    vi.clearAllMocks()
    setActivePinia(createPinia())
    api.get.mockResolvedValue({ data: { default_book_id: 'B-SOFT', editions } })
    api.put.mockResolvedValue({ data: { book: editions[1] } })
  })

  it('shows the covers in Portuguese first, the ones from outside included, with what is known of each', async () => {
    const outside = edition('', { isbn: '9786555651676', publisher: 'Outra' })
    await open({ ...editions[0]!, other_editions: [outside] })

    expect(all('edition').map((element) => element.textContent)).toEqual([
      expect.stringMatching(/·.*Arqueiro.*· 2023/),
      expect.anything(),
      expect.anything(),
      expect.stringContaining('Outra'),
      expect.anything()
    ])
  })

  it('filters by format', async () => {
    await open(editions[0]!)
    await click(all('filter-hardcover')[0])

    expect(all('edition')).toHaveLength(2)
    expect(all('filter-pocket')[0]!.getAttribute('aria-disabled')).toBe('true')
  })

  it('hides the filters when no edition has a format', async () => {
    api.get.mockResolvedValue({ data: { default_book_id: 'B-GUESS', editions: [editions[2]] } })
    await open(editions[2]!)

    expect(all('edition')).toHaveLength(1)
    expect(all('filter-all')).toHaveLength(0)
  })

  it('changes the edition on the shelf without asking', async () => {
    await open(editions[0]!, [editions[0]!])
    await click(all('edition')[1])

    expect(api.put).toHaveBeenCalledWith('/user/books/B-SOFT/replace', { new_book_id: 'B-HARD' })
    expect(api.post).not.toHaveBeenCalled()
  })

  it('takes the default cover of who does not know', async () => {
    await open(editions[3]!, [editions[3]!])
    await click(all('edition-dont-know')[0])

    expect(api.put).toHaveBeenCalledWith('/user/books/B-EN/replace', { new_book_id: 'B-SOFT' })
  })
})
