import IsbnScanner from '@/components/common/IsbnScanner.vue'
import { i18n } from '@/locales'
import { useUserStore } from '@/stores'
import { loadIsbnReader } from '@/utils/barcode'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { ClosePopup, LocalStorage, Notify, QBtn, QCard, QCardSection, QDialog, QIcon, QInnerLoading, QInput, Quasar } from 'quasar'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const api = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn() }))
const readBarcodes = vi.hoisted(() => vi.fn())
vi.mock('@/utils/axios', () => ({ default: api }))
vi.mock('zxing-wasm/reader', () => ({ prepareZXingModule: vi.fn(), readBarcodes }))
vi.mock('zxing-wasm/reader/zxing_reader.wasm?url', () => ({ default: '/reader.wasm' }))

const find = (testId: string) => document.querySelector<HTMLElement>(`[data-testid="${testId}"]`)
const click = (testId: string) => {
  find(testId)!.click()
  return flushPromises()
}

async function open() {
  const components = { QBtn, QCard, QCardSection, QDialog, QIcon, QInnerLoading, QInput }
  const scanner = mount(IsbnScanner, {
    attachTo: document.body,
    props: { modelValue: true, 'onUpdate:modelValue': (modelValue: boolean | undefined) => scanner.setProps({ modelValue }) },
    global: { plugins: [i18n, [Quasar, { components, directives: { ClosePopup }, plugins: { Notify } }]] }
  })
  await flushPromises()
  return scanner
}

async function type(isbn: string) {
  const input = document.querySelector<HTMLInputElement>('[data-testid="isbn-scanner"] input')!
  input.value = isbn
  input.dispatchEvent(new Event('input'))
  await flushPromises()
  document.querySelector('form')!.dispatchEvent(new Event('submit'))
  await flushPromises()
}

describe('IsbnScanner', () => {
  beforeEach(() => {
    document.body.innerHTML = ''
    vi.clearAllMocks()
    vi.mocked(LocalStorage.getItem).mockReturnValue('x')
    setActivePinia(createPinia())
    useUserStore()._me = { id: 'U-1', books: [] } as never
  })

  it('takes the ISBN and not the other barcodes of a book', async () => {
    const read = await loadIsbnReader()

    readBarcodes.mockResolvedValueOnce([{ text: '7891234567895' }, { text: '9788501117847' }])
    expect(await read({} as ImageData)).toBe('9788501117847')

    readBarcodes.mockResolvedValueOnce([{ text: '7891234567895' }])
    expect(await read({} as ImageData)).toBeNull()
  })

  it('puts the edition on the shelf and goes back to read the next one', async () => {
    const book = { id: 'B-1', title: 'Verity', work_id: 7 }
    api.get.mockResolvedValue({ data: book })
    api.post.mockResolvedValue({ data: { book, books_count: 1 } })
    await open()
    await type('8501117846')

    expect(api.get).toHaveBeenCalledWith('/books/isbn/8501117846')
    await click('scanner-put-next')

    expect(api.post).toHaveBeenCalledWith('/user/books', expect.objectContaining({ book_id: 'B-1' }))
    expect(find('scanned-book')).toBeNull()
    expect(find('isbn-scanner')).not.toBeNull()
  })

  it('changes the cover when the shelf has another edition, instead of adding the book again', async () => {
    useUserStore()._me = { id: 'U-1', books: [{ id: 'B-0', title: 'Verity', work_id: 7 }] } as never
    api.get.mockResolvedValue({ data: { id: 'B-1', title: 'Verity', work_id: 7 } })
    api.put.mockResolvedValue({ data: { book: { id: 'B-1', title: 'Verity', work_id: 7 } } })
    await open()
    await type('8501117846')
    await click('scanner-put')

    expect(api.put).toHaveBeenCalledWith('/user/books/B-0/replace', { new_book_id: 'B-1' })
    expect(api.post).not.toHaveBeenCalled()
  })

  it('opens the search by title for an ISBN that nobody knows', async () => {
    api.get.mockRejectedValue({ response: { status: 404 } })
    const scanner = await open()
    await type('9788599999998')

    await vi.waitFor(() => expect(scanner.emitted('not-found')).toEqual([['9788599999998']]))
  })
})
