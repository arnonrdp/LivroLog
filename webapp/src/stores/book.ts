import { i18n } from '@/locales'
import type { Book, MomentSection } from '@/models'
import api from '@/utils/axios'
import { defineStore } from 'pinia'
import { Notify } from 'quasar'

export const useBookStore = defineStore('book', {
  state: () => ({
    _book: null as Book | null,
    _books: [] as Book[],
    _isLoading: false,
    _momentSections: [] as MomentSection[]
  }),

  getters: {
    book: (state) => state._book,
    books: (state) => state._books,
    isLoading: (state) => state._isLoading,
    momentSections: (state) => state._momentSections
  },

  actions: {
    async getBooks(params: { search?: string; all?: boolean; sort_by?: string } = {}) {
      this._isLoading = true
      return await api
        .get('/books', { params })
        .then((response) => {
          const books = response.data.books || response.data.data || response.data || []

          if (params.search) {
            return books
          }

          books.sort((a: Book, b: Book) => {
            const aDate = a.readIn
            const bDate = b.readIn
            if (!aDate || !bDate) return 0
            return new Date(bDate).getTime() - new Date(aDate).getTime()
          })

          this.$patch({ _books: books })
          return books
        })
        .catch((error) => Notify.create({ message: error.response.data.message, type: 'negative' }))
        .finally(() => (this._isLoading = false))
    },

    async getBooksMoment() {
      this._isLoading = true
      return await api
        .get('/books/moment')
        .then((response) => (this._momentSections = response.data.data))
        .finally(() => (this._isLoading = false))
    },

    async getBook(bookId: Book['id'], options: { with?: string[]; user_id?: string } = {}) {
      this._isLoading = true

      const params: Record<string, string | string[]> = {}

      if (options.with && options.with.length > 0) {
        params['with[]'] = options.with
      }

      if (options.user_id) {
        params.user_id = options.user_id
      }

      return await api
        .get(`/books/${bookId}`, { params })
        .then((response) => {
          this._book = response.data
          return response.data
        })
        .catch((error) => {
          Notify.create({ message: error.response?.data?.message || i18n.global.t('error-occurred'), type: 'negative' })
          throw error
        })
        .finally(() => (this._isLoading = false))
    },

    async postBook(payload: object) {
      this._isLoading = true
      return await api
        .post('/books', payload)
        .then((response) => {
          return response.data
        })
        .catch((error) => {
          Notify.create({ message: error.response?.data?.message || i18n.global.t('error-occurred'), type: 'negative' })
          throw error
        })
        .finally(() => (this._isLoading = false))
    },

    /** A book that only the book APIs know gets an id, so that it can go on a shelf or have a page */
    async postExternalBook(book: Book): Promise<Book> {
      if (book.id?.startsWith('B-')) return book

      return this.postBook({
        title: book.title,
        authors: book.authors,
        isbn: book.isbn || book.ISBN,
        thumbnail: book.thumbnail,
        description: book.description,
        publisher: book.publisher,
        published_date: book.published_date,
        format: book.format,
        language: book.language,
        page_count: book.page_count,
        google_id: book.google_id,
        amazon_asin: book.amazon_asin,
        amazon_rating: book.amazon_rating,
        amazon_rating_count: book.amazon_rating_count
      }).then((response) => response.book)
    },

    /** Rejects without a message: 422 is not an ISBN, 404 is one that nobody knows */
    async getBookByIsbn(isbn: string): Promise<Book> {
      return api.get(`/books/isbn/${encodeURIComponent(isbn)}`).then((response) => response.data)
    },

    async putBook(bookId: Book['id'], payload: object) {
      this._isLoading = true
      return api
        .put(`/books/${bookId}`, payload)
        .then((response) => {
          this._books = this._books.map((book) => (book.id === bookId ? { ...book, ...payload } : book))
          return response.data
        })
        .catch((error) => Notify.create({ message: error.response?.data?.message, type: 'negative' }))
        .finally(() => (this._isLoading = false))
    },

    async deleteBook(bookId: Book['id']) {
      this._isLoading = true
      await api
        .delete(`/books/${bookId}`)
        .then(() => {
          this._books = this._books.filter((book) => book.id !== bookId)
          Notify.create({ message: i18n.global.t('deleted-successfully'), type: 'positive' })
        })
        .catch(() => Notify.create({ message: i18n.global.t('removed-error'), type: 'negative' }))
        .finally(() => (this._isLoading = false))
    },

    async getBookEditions(bookId: Book['id']) {
      this._isLoading = true
      return api
        .get(`/books/${bookId}/editions`)
        .then((response) => response.data)
        .catch((error) => {
          Notify.create({ message: error.response?.data?.message || i18n.global.t('error-occurred'), type: 'negative' })
          throw error
        })
        .finally(() => (this._isLoading = false))
    }
  }
})
