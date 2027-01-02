import { i18n } from '@/locales'
import type { GoodReadsImport, ReadingStatus } from '@/models'
import router from '@/router'
import api from '@/utils/axios'
import { trackShelfSize } from '@/utils/trackShelfSize'
import { defineStore } from 'pinia'
import { LocalStorage, Notify } from 'quasar'
import { useUserBookStore } from './userbook'

const POLL_INTERVAL = 3000
// Lines of a pasted list the reader still has to choose a book for
const UNRESOLVED_KEY = 'unresolvedBooks'

export interface UnresolvedBook {
  line: string
  status: ReadingStatus
}

let pollTimer: ReturnType<typeof setTimeout> | undefined

export const useGoodReadsImportStore = defineStore('goodreadsimport', {
  state: () => ({
    _import: null as GoodReadsImport | null,
    _isLoading: false,
    _isWatched: false, // The window that shows the progress and the result is open
    _unresolved: (LocalStorage.getItem(UNRESOLVED_KEY) ?? []) as UnresolvedBook[]
  }),

  getters: {
    // Running, or finished and not dismissed yet
    current: (state) => state._import,
    isLoading: (state) => state._isLoading,
    unresolved: (state) => state._unresolved
  },

  actions: {
    // A CSV file, or a pasted list with one book per line. Answers whether the import started.
    postGoodReadsImports(source: File | { list: string; reading_status: ReadingStatus }): Promise<boolean> {
      this._isLoading = true
      let body: FormData | typeof source = source
      if (source instanceof File) {
        body = new FormData()
        body.append('file', source)
      }

      return api
        .post('/user/goodreads-imports', body)
        .then((response) => {
          this.receive(response.data.import)
          return true
        })
        .catch((error) => {
          // Already running, e.g. started on another device: just follow it
          if (error.response?.status === 409) {
            this.receive(error.response.data.import)
            return false
          }

          Notify.create({
            message: error.response?.data?.error || error.response?.data?.message || i18n.global.t('import-error'),
            type: 'negative'
          })
          return false
        })
        .finally(() => (this._isLoading = false))
    },

    getGoodReadsImportsLatest() {
      return api
        .get('/user/goodreads-imports/latest')
        .then((response) => this.receive(response.data.import))
        .catch((error) => {
          // Offline for a moment is fine, signed out is not
          if (this._import?.active && error.response?.status !== 401) this.poll()
        })
    },

    // The API gives an import that ended until it is marked as seen, in whatever browser that happens
    postGoodReadsImportsSeen(id: number) {
      return api.post(`/user/goodreads-imports/${id}/seen`).catch((error) => console.error(error))
    },

    dismiss() {
      if (!this._import?.active) this._import = null
    },

    setWatched(isWatched: boolean) {
      this._isWatched = isWatched
    },

    setUnresolved(books: UnresolvedBook[]) {
      this._unresolved = books
      LocalStorage.set(UNRESOLVED_KEY, books)
    },

    poll() {
      clearTimeout(pollTimer)
      pollTimer = setTimeout(() => this.getGoodReadsImportsLatest(), POLL_INTERVAL)
    },

    /** For who left the window: how it ended stays on the screen until they close it */
    announce({ failed, imported, other_editions, reading_status, skipped }: GoodReadsImport) {
      const t = i18n.global.t
      const results = [t('import-result.imported', imported)]
      if (other_editions?.length) results.push(t('import-result.other-editions', other_editions.length))
      if (skipped > 0) results.push(t('import-result.skipped', skipped))
      if (failed > 0) results.push(t(reading_status ? 'paste-list.unresolved' : 'import-result.failed', failed))
      const toChoose = failed > 0 && !!reading_status

      Notify.create({
        message: t('import-completed'),
        caption: results.join(' · '),
        multiLine: true,
        timeout: 0,
        type: failed > 0 ? 'warning' : 'positive',
        actions: [
          {
            label: t(toChoose ? 'paste-list.resolve' : 'paste-list.see-shelf'),
            color: failed > 0 ? 'dark' : 'white',
            noCaps: true,
            handler: () => void router.push(toChoose ? '/add' : '/home')
          },
          { label: t('close'), color: failed > 0 ? 'dark' : 'white', noCaps: true }
        ],
        onDismiss: () => this.dismiss()
      })
    },

    receive(latest: GoodReadsImport | null) {
      const previous = this._import

      if (latest?.active) {
        this._import = latest
        if (!latest.paused) {
          this.poll()
        } else if (previous?.id === latest.id && !previous.paused) {
          // Nothing else will happen today, so what came in goes to the shelf now
          useUserBookStore().getUserBooks()
        }
      } else if (latest && (previous?.id !== latest.id || previous.active)) {
        // In a tab that nobody is looking at, the result waits: until it is shown, the API keeps it as not seen
        if (document.hidden) {
          document.addEventListener('visibilitychange', () => this.getGoodReadsImportsLatest(), { once: true })
          return
        }

        this._import = latest
        this.postGoodReadsImportsSeen(latest.id)
        const status = latest.reading_status
        if (status) {
          const lines = (latest.failed_titles ?? []).map((line) => ({ line, status }))
          this.setUnresolved([...this._unresolved.filter(({ line }) => !latest.failed_titles?.includes(line)), ...lines])
        }
        if (!this._isWatched) this.announce(latest)
        const { total, imported, skipped, failed } = latest
        window.gtag?.('event', 'import_completed', { total, imported, skipped, failed })
        useUserBookStore()
          .getUserBooks()
          .then((books) => trackShelfSize(books.length, imported))
      }
    }
  }
})
