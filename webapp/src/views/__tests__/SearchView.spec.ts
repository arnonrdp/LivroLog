import { useBookStore } from '@/stores'
import { flushPromises, mount } from '@vue/test-utils'
import { QInput, Quasar } from 'quasar'
import { expect, it, vi } from 'vitest'

const mockAxios = vi.hoisted(() => ({ delete: vi.fn(), get: vi.fn(), post: vi.fn(), put: vi.fn() }))
vi.mock('@/utils/axios', () => ({ default: mockAxios }))
vi.mock('@/router', () => ({ default: { push: vi.fn() } }))
vi.mock('vue-i18n', async (original) => ({ ...(await original<object>()), useI18n: () => ({ t: (key: string) => key }) }))
vi.mock('quasar', async (original) => ({ ...(await original<object>()), useMeta: vi.fn() }))

import SearchView from '../SearchView.vue'

it('names the field after what it searches, and tells two books of the same title apart', async () => {
  mockAxios.get.mockResolvedValue({ data: { data: [] } })
  const wrapper = mount(SearchView, {
    global: {
      components: { QInput },
      directives: { ClosePopup: {} },
      mocks: { $t: (key: string) => key },
      plugins: [Quasar],
      stubs: {
        EditionPicker: true,
        IsbnScanner: true,
        QBtn: true,
        QDialog: true,
        QIcon: true,
        QPage: { template: '<div><slot /></div>' },
        QSkeleton: true
      }
    }
  })
  await flushPromises()
  expect(wrapper.find('input').attributes('aria-label')).toBe('search.placeholder')

  const book = { title: 'Dom Casmurro', authors: 'Machado de Assis' }
  vi.spyOn(useBookStore(), 'getBooks').mockResolvedValue([
    { ...book, id: 'B-1' },
    { ...book, google_id: 'g', subtitle: 'em quadrinhos' }
  ])
  await wrapper.find('input').setValue('dom casmurro')
  await wrapper.find('input').trigger('keydown.enter')
  await flushPromises()
  expect(wrapper.findAll('[data-testid="book-result"]').map((row) => row.text().includes('em quadrinhos'))).toEqual([false, true])
})
