import type { Book, Review } from '@/models'
import { useUserBookStore, useUserStore } from '@/stores'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const mockAxios = vi.hoisted(() => ({ delete: vi.fn(), get: vi.fn(), post: vi.fn(), put: vi.fn() }))
vi.mock('@/utils/axios', () => ({ default: mockAxios }))
vi.mock('@/router', () => ({ default: { push: vi.fn() } }))
vi.mock('vue-i18n', async (original) => ({ ...(await original<object>()), useI18n: () => ({ t: (key: string) => key }) }))
const notify = vi.hoisted(() => vi.fn())
vi.mock('quasar', async (original) => ({
  ...(await original<object>()),
  LocalStorage: { getItem: () => null, set: vi.fn() },
  Notify: { create: vi.fn() },
  useQuasar: () => ({ notify })
}))

import BookDialog from '../BookDialog.vue'

const review = { id: 'R-1', user_id: 'U-1', book_id: 'B-1', rating: 3, content: '', visibility_level: 'public', created_at: '2027-01-01' } as Review
const withSynopsis = { id: 'B-9', title: 'O outro', formatted_description: [{ type: 'paragraph', text: 'Sinopse do outro' }] } as unknown as Book

let wrapper: VueWrapper
async function open(reviews: Review[]) {
  const book = { id: 'B-1', title: 'Duna', description: 'Sinopse de Duna', reviews }
  mockAxios.get.mockResolvedValue({ data: book })
  useUserStore()._me = { id: 'U-1', books: [{ id: 'B-1', title: 'Duna' }] } as never
  const field = { props: ['modelValue'], emits: ['update:modelValue'], template: '<i :data-value="modelValue" />' }
  wrapper = mount(BookDialog, {
    props: { bookId: 'B-1', modelValue: true },
    global: {
      components: { QDialog: { props: ['modelValue'], template: '<div v-if="modelValue"><slot /></div>' }, QInput: field, QRating: field },
      directives: { ClosePopup: {} },
      mocks: { $t: (key: string) => key },
      stubs: {
        BookDetailsPanel: { name: 'BookDetailsPanel', template: '<div><slot name="reviews" /></div>', emits: ['remove'] },
        EditionPicker: true
      }
    }
  })
  await flushPromises()
}
const click = (id: string) => wrapper.find(`[data-testid="${id}"]`).trigger('click').then(flushPromises)
const fill = (id: string, value: unknown) => (wrapper.findComponent(`[data-testid="${id}"]`) as VueWrapper).vm.$emit('update:modelValue', value)

describe('BookDialog', () => {
  beforeEach(() => {
    Element.prototype.scrollIntoView = vi.fn() // jsdom has none
    vi.clearAllMocks()
    setActivePinia(createPinia())
  })

  it('shows nothing of the book that was open before', async () => {
    useUserBookStore()._book = withSynopsis
    await open([])

    expect(useUserBookStore().book).toMatchObject({ id: 'B-1', description: 'Sinopse de Duna' })
    expect(useUserBookStore().book).not.toHaveProperty('formatted_description')
  })

  it('saves a rating alone, and asks for it when there is none', async () => {
    mockAxios.post.mockResolvedValue({ data: { ...review, rating: 4 } })
    await open([])

    await click('submit-review-btn')
    expect(notify).toHaveBeenCalledWith({ message: 'rating-required', type: 'warning' })
    expect(mockAxios.post).not.toHaveBeenCalled()

    await fill('review-rating', 4)
    await click('submit-review-btn')
    expect(mockAxios.post).toHaveBeenCalledWith('/reviews', expect.objectContaining({ book_id: 'B-1', content: '', rating: 4 }))
    expect(useUserBookStore().book.reviews).toHaveLength(1)
  })

  it('edits the review in its place, and keeps what was written when it fails', async () => {
    await open([review])
    expect(wrapper.find('[data-testid="submit-review-btn"]').exists()).toBe(false)

    await click('edit-review-btn')
    await fill('review-content-input', 'Reli e gostei')
    await fill('review-rating', 5)
    mockAxios.put.mockRejectedValueOnce({})
    await click('submit-review-btn')
    expect(wrapper.find('[data-testid="review-content-input"]').attributes('data-value')).toBe('Reli e gostei')

    mockAxios.put.mockResolvedValue({ data: { id: 'R-1', rating: 5, content: 'Reli e gostei' } })
    await click('submit-review-btn')
    expect(mockAxios.put).toHaveBeenLastCalledWith('/reviews/R-1', expect.objectContaining({ rating: 5, content: 'Reli e gostei' }))
    expect(useUserBookStore().book.reviews).toEqual([expect.objectContaining({ id: 'R-1', user_id: 'U-1', rating: 5, content: 'Reli e gostei' })])
    expect(wrapper.find('[data-testid="submit-review-btn"]').exists()).toBe(false)
  })

  it.each([
    [[review], 'remove-book.with-review'],
    [[], 'remove-book.text']
  ])('asks before taking a book off the shelf', async (reviews, text) => {
    mockAxios.delete.mockResolvedValue({})
    await open(reviews)

    wrapper.findComponent({ name: 'BookDetailsPanel' }).vm.$emit('remove')
    await flushPromises()
    expect(mockAxios.delete).not.toHaveBeenCalled()
    expect(wrapper.text()).toContain(text)

    await click('confirm-remove-btn')
    expect(mockAxios.delete).toHaveBeenCalledWith('/user/books/B-1')
    expect(useUserBookStore().book.reviews).toEqual([])
  })
})
