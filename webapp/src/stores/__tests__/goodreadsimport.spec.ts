import type { GoodReadsImport } from '@/models'
import { createPinia, setActivePinia } from 'pinia'
import { Notify } from 'quasar'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

const mockAxios = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }))
vi.mock('@/utils/axios', () => ({ default: mockAxios }))
vi.mock('@/locales', () => ({ i18n: { global: { t: (key: string) => key } } }))

const saved = vi.hoisted(() => new Map<string, unknown>())
vi.mock('quasar', () => ({
  Notify: { create: vi.fn() },
  LocalStorage: {
    getItem: (key: string) => saved.get(key) ?? null,
    set: (key: string, value: unknown) => saved.set(key, value),
    remove: (key: string) => saved.delete(key)
  }
}))

const getUserBooks = vi.hoisted(() => vi.fn(() => Promise.resolve(Array(40))))
const push = vi.hoisted(() => vi.fn())
vi.mock('@/router', () => ({ default: { push } }))
vi.mock('../userbook', () => ({ useUserBookStore: () => ({ getUserBooks }) }))

import { useGoodReadsImportStore } from '../goodreadsimport'

function progress(processed: number, id = 7): GoodReadsImport {
  return {
    id,
    total: 40,
    processed,
    imported: processed,
    skipped: 0,
    failed: 0,
    failed_titles: null,
    waiting: 0,
    paused: false,
    reading_status: null,
    active: processed < 40
  }
}

describe('GoodReads import store', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    saved.clear()
    vi.clearAllMocks()
    window.gtag = vi.fn()
    setActivePinia(createPinia())
  })
  afterEach(() => vi.useRealTimers())

  it('polls until the import ends, then reloads the shelf once', async () => {
    mockAxios.post.mockResolvedValue({ data: { import: progress(0) } })
    mockAxios.get.mockResolvedValueOnce({ data: { import: progress(20) } }).mockResolvedValue({ data: { import: progress(40) } })
    const store = useGoodReadsImportStore()

    await store.postGoodReadsImports(new File([''], 'a.csv'))
    await vi.advanceTimersByTimeAsync(3000)
    expect(store.current?.processed).toBe(20)
    expect(getUserBooks).not.toHaveBeenCalled()

    await vi.advanceTimersByTimeAsync(30000)
    expect(store.current?.active).toBe(false)
    expect(mockAxios.get).toHaveBeenCalledTimes(2)
    expect(getUserBooks).toHaveBeenCalledTimes(1)
    expect(window.gtag).toHaveBeenCalledWith('event', 'import_completed', { total: 40, imported: 40, skipped: 0, failed: 0 })
    expect(window.gtag).toHaveBeenCalledWith('event', 'shelf_5_books')
  })

  it('follows the import already running when the API answers 409', async () => {
    mockAxios.post.mockRejectedValue({ response: { status: 409, data: { import: progress(10, 3) } } })
    const store = useGoodReadsImportStore()

    await store.postGoodReadsImports(new File([''], 'a.csv'))

    expect(store.current?.id).toBe(3)
  })

  it('announces an import that ended while the tab was closed, and marks it as seen', async () => {
    mockAxios.get.mockResolvedValueOnce({ data: { import: progress(40) } }).mockResolvedValue({ data: { import: null } })
    mockAxios.post.mockResolvedValue({})
    const store = useGoodReadsImportStore()

    await store.getGoodReadsImportsLatest()
    await store.getGoodReadsImportsLatest()

    expect(store.current?.imported).toBe(40)
    expect(mockAxios.post.mock.calls).toEqual([['/user/goodreads-imports/7/seen']])
    expect(getUserBooks).toHaveBeenCalledTimes(1)
  })

  it('tells who left the window how it ended, and says nothing to who is looking at it', async () => {
    const ended = {
      ...progress(40),
      imported: 37,
      skipped: 1,
      failed: 2,
      failed_titles: ['Verity', 'Emma'],
      other_editions: ['O Pequeno Príncipe'],
      reading_status: 'read' as const
    }
    mockAxios.get.mockResolvedValue({ data: { import: ended } })
    mockAxios.post.mockResolvedValue({})
    const store = useGoodReadsImportStore()

    await store.getGoodReadsImportsLatest()
    const notice = vi.mocked(Notify.create).mock.lastCall![0] as {
      caption: string
      timeout: number
      actions: { handler: () => void }[]
      onDismiss: () => void
    }
    expect(notice).toMatchObject({
      caption: 'import-result.imported · import-result.other-editions · import-result.skipped · paste-list.unresolved',
      timeout: 0
    })
    notice.actions[0]!.handler()
    expect(push).toHaveBeenCalledWith('/add')
    notice.onDismiss()
    expect(store.current).toBeNull()

    vi.mocked(Notify.create).mockClear()
    store.setWatched(true)
    await store.getGoodReadsImportsLatest()
    expect(store.current?.imported).toBe(37)
    expect(Notify.create).not.toHaveBeenCalled()
  })

  it('keeps the result for when the tab is looked at again', async () => {
    mockAxios.get.mockResolvedValue({ data: { import: progress(40) } })
    mockAxios.post.mockResolvedValue({})
    const hidden = vi.spyOn(document, 'hidden', 'get').mockReturnValue(true)
    const store = useGoodReadsImportStore()

    await store.getGoodReadsImportsLatest()
    expect([store.current, mockAxios.post.mock.calls.length]).toEqual([null, 0])

    hidden.mockReturnValue(false)
    document.dispatchEvent(new Event('visibilitychange'))
    await vi.advanceTimersByTimeAsync(0)
    expect(store.current?.imported).toBe(40)
    expect(mockAxios.post).toHaveBeenCalledWith('/user/goodreads-imports/7/seen')
    hidden.mockRestore()
  })

  it('shows the books that came in and stops polling when the rest waits for tomorrow', async () => {
    const paused = { ...progress(30), waiting: 10, paused: true }
    mockAxios.post.mockResolvedValue({ data: { import: progress(0) } })
    mockAxios.get.mockResolvedValue({ data: { import: paused } })
    const store = useGoodReadsImportStore()

    await store.postGoodReadsImports(new File([''], 'a.csv'))
    await vi.advanceTimersByTimeAsync(60000)

    expect(mockAxios.get).toHaveBeenCalledTimes(1)
    expect(getUserBooks).toHaveBeenCalledTimes(1)
    store.dismiss()
    expect(store.current?.waiting).toBe(10)

    // Tomorrow, in another browser
    setActivePinia(createPinia())
    mockAxios.get.mockResolvedValue({ data: { import: { ...progress(40), failed: 1, failed_titles: ['Verity'], reading_status: 'reading' } } })
    await useGoodReadsImportStore().getGoodReadsImportsLatest()
    expect(useGoodReadsImportStore().unresolved).toEqual([{ line: 'Verity', status: 'reading' }])
  })

  it('keeps the lines of a pasted list that the reader has to choose, with their status', async () => {
    mockAxios.post.mockResolvedValue({ data: { import: progress(0) } })
    mockAxios.get.mockResolvedValueOnce({
      data: { import: { ...progress(40), failed: 1, failed_titles: ['Verity'], reading_status: 'want_to_read' } }
    })
    mockAxios.get.mockResolvedValue({ data: { import: progress(40) } })
    const store = useGoodReadsImportStore()

    expect(await store.postGoodReadsImports({ list: 'Verity', reading_status: 'want_to_read' })).toBe(true)
    await vi.advanceTimersByTimeAsync(3000)

    expect(mockAxios.post).toHaveBeenCalledWith('/user/goodreads-imports', { list: 'Verity', reading_status: 'want_to_read' })
    expect(store.unresolved).toEqual([{ line: 'Verity', status: 'want_to_read' }])

    // Still there after a reload, and a CSV file has nothing to choose
    setActivePinia(createPinia())
    const reloaded = useGoodReadsImportStore()
    await reloaded.postGoodReadsImports(new File([''], 'a.csv'))
    await vi.advanceTimersByTimeAsync(3000)
    expect(reloaded.unresolved).toEqual([{ line: 'Verity', status: 'want_to_read' }])
  })

  it('keeps polling after a network error and stops when signed out', async () => {
    mockAxios.post.mockResolvedValue({ data: { import: progress(0) } })
    mockAxios.get.mockRejectedValueOnce(new Error('offline')).mockRejectedValue({ response: { status: 401 } })
    const store = useGoodReadsImportStore()

    await store.postGoodReadsImports(new File([''], 'a.csv'))
    await vi.advanceTimersByTimeAsync(30000)

    expect(mockAxios.get).toHaveBeenCalledTimes(2)
  })
})
