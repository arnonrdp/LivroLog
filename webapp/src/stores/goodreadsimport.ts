import { i18n } from '@/locales'
import type { GoodReadsImport } from '@/models'
import api from '@/utils/axios'
import { trackShelfSize } from '@/utils/trackShelfSize'
import { defineStore } from 'pinia'
import { LocalStorage, Notify } from 'quasar'
import { useUserBookStore } from './userbook'

const POLL_INTERVAL = 3000
// Survives reloads, so an import that ends while the tab is closed is still announced once
const PENDING_KEY = 'goodreadsImportId'

let pollTimer: ReturnType<typeof setTimeout> | undefined

export const useGoodReadsImportStore = defineStore('goodreadsimport', {
  state: () => ({
    _import: null as GoodReadsImport | null,
    _isLoading: false
  }),

  getters: {
    // Running, or finished and not dismissed yet
    current: (state) => state._import,
    isLoading: (state) => state._isLoading
  },

  actions: {
    postGoodReadsImports(file: File) {
      this._isLoading = true
      const formData = new FormData()
      formData.append('file', file)

      return api
        .post('/user/goodreads-imports', formData)
        .then((response) => {
          LocalStorage.set(PENDING_KEY, response.data.import.id)
          this.receive(response.data.import)
        })
        .catch((error) => {
          // Already running, e.g. started on another device: just follow it
          if (error.response?.status === 409) return this.receive(error.response.data.import)

          Notify.create({
            message: error.response?.data?.error || error.response?.data?.message || i18n.global.t('import-error'),
            type: 'negative'
          })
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

    resume() {
      if (LocalStorage.getItem(PENDING_KEY)) return this.getGoodReadsImportsLatest()
    },

    dismiss() {
      if (!this._import?.active) this._import = null
    },

    poll() {
      clearTimeout(pollTimer)
      pollTimer = setTimeout(() => this.getGoodReadsImportsLatest(), POLL_INTERVAL)
    },

    receive(latest: GoodReadsImport | null) {
      if (latest?.active) {
        LocalStorage.set(PENDING_KEY, latest.id)
        this._import = latest
        this.poll()
      } else if (latest && latest.id === LocalStorage.getItem(PENDING_KEY)) {
        LocalStorage.remove(PENDING_KEY)
        this._import = latest
        Notify.create({ message: i18n.global.t('import-completed'), type: 'positive' })
        const { total, imported, skipped, failed } = latest
        window.gtag?.('event', 'import_completed', { total, imported, skipped, failed })
        useUserBookStore()
          .getUserBooks()
          .then((books) => trackShelfSize(books.length, imported))
      }
    }
  }
})
