import type { Book } from '@/models'
import { useAuthStore, useUserStore } from '@/stores'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const mockAxios = vi.hoisted(() => ({ delete: vi.fn(), get: vi.fn(), post: vi.fn(), put: vi.fn() }))
vi.mock('@/utils/axios', () => ({ default: mockAxios }))
vi.mock('@/router', () => ({ default: { push: vi.fn() } }))
vi.mock('vue-i18n', async (original) => ({ ...(await original<object>()), useI18n: () => ({ t: (key: string) => key }) }))
vi.mock('quasar', async (original) => ({
  ...(await original<object>()),
  LocalStorage: { getItem: () => token, set: vi.fn() },
  Notify: { create: vi.fn() },
  useMeta: vi.fn(),
  useQuasar: () => ({ notify: vi.fn() })
}))

let token: string | null = null

import MomentView from '../MomentView.vue'

const book = {
  id: 'B-1',
  title: 'Neuromancer',
  authors: 'William Gibson',
  amazon_buy_link: 'https://www.amazon.com.br/dp/1?tag=livrolog01-20',
  reason: 'Na Apple TV'
}

let wrapper: VueWrapper
function open(me: { id?: string; books?: Book[] }) {
  useUserStore()._me = me as never
  token = me.id ? 'token' : null
  mockAxios.get.mockResolvedValue({ data: { data: [{ title: 'Nas telas', books: [book] }] } })
  const button = { props: ['href', 'label'], template: '<a :href="href">{{ label }}</a>' }
  wrapper = mount(MomentView, {
    global: {
      stubs: {
        EditionCover: true,
        QBtn: button,
        QPage: { template: '<div><slot /></div>' },
        QSkeleton: true,
        RouterLink: { template: '<a><slot /></a>' }
      }
    }
  })
  return flushPromises()
}
const click = (id: string) => wrapper.find(`[data-testid="${id}"]`).trigger('click').then(flushPromises)

describe('MomentView', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    setActivePinia(createPinia())
  })

  it('shows the book with its reason and says where the Amazon click came from', async () => {
    window.gtag = vi.fn()
    await open({})

    expect(wrapper.text()).toContain('Na Apple TV')
    expect(wrapper.find('[data-testid="moment-amazon"]').attributes('href')).toBe(book.amazon_buy_link)
    expect(wrapper.text()).toContain('affiliate-disclosure')

    await click('moment-amazon')
    expect(window.gtag).toHaveBeenCalledWith('event', 'affiliate_click', { book_id: 'B-1', region: 'BR', origin: 'livros_do_momento' })
  })

  it('asks a guest to sign up and brings them back here', async () => {
    await open({})
    await click('moment-want')

    expect(mockAxios.post).not.toHaveBeenCalled()
    expect(useAuthStore()._redirectPath).toBe('/livros-do-momento')
    expect(useAuthStore()._showAuthModal).toBe(true)
  })

  it('puts the book on the shelf as want to read', async () => {
    mockAxios.post.mockResolvedValue({ data: { book, books_count: 1 } })
    await open({ id: 'U-1', books: [] })
    await click('moment-want')

    expect(mockAxios.post).toHaveBeenCalledWith('/user/books', expect.objectContaining({ book_id: 'B-1', reading_status: 'want_to_read' }))
    expect(wrapper.find('[data-testid="moment-on-shelf"]').exists()).toBe(true)
  })
})
