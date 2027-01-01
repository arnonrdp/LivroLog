import AdminUsers from '@/components/admin/AdminUsers.vue'
import { i18n } from '@/locales'
import { flushPromises, shallowMount } from '@vue/test-utils'
import { Notify, Quasar } from 'quasar'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const api = vi.hoisted(() => ({ get: vi.fn(), put: vi.fn() }))
vi.mock('@/utils/axios', () => ({ default: api }))

async function save(password: string, password_confirmation = password) {
  const { vm } = shallowMount(AdminUsers, { global: { plugins: [i18n, Quasar] } })
  const screen = vm as unknown as { editForm: Record<string, string>; saveUser: () => void }
  Object.assign(screen.editForm, { id: 'U-1', password, password_confirmation })
  screen.saveUser()
  await flushPromises()
}

describe('AdminUsers: new password', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    api.get.mockResolvedValue({ data: { data: [], meta: {} } })
    api.put.mockResolvedValue({ data: {} })
  })

  it.each(['correct-horse-battery', 'abcdef', '123456789012345678'])('accepts %s', async (password) => {
    await save(password)

    expect(api.put).toHaveBeenCalledWith('/users/U-1', expect.objectContaining({ password }))
  })

  it.each([
    ['abcde', 'abcde', 'admin.password-requirements'],
    ['abcdef', 'abcdeg', 'admin.passwords-dont-match'],
    ['', 'abcdef', 'admin.passwords-dont-match']
  ])('refuses %s with %s', async (password, confirmation, message) => {
    await save(password, confirmation)

    expect(api.put).not.toHaveBeenCalled()
    expect(Notify.create).toHaveBeenCalledWith({ message: i18n.global.t(message), type: 'negative' })
  })
})
