import { i18n } from '@/locales'
import type { Book, ReadingStatus } from '@/models'
import api from '@/utils/axios'
import { trackShelfSize } from '@/utils/trackShelfSize'
import { defineStore } from 'pinia'
import { Notify } from 'quasar'
import { useUserStore } from './user'

export const useUserBookStore = defineStore('userbook', {
  state: () => ({
    _book: {} as Book,
    _isLoading: false
  }),

  persist: true,

  getters: {
    book: (state) => state._book,
    isLoading: (state) => state._isLoading
  },

  actions: {
    async getUserBooks() {
      this._isLoading = true
      const userStore = useUserStore()
      return await api
        .get('/user/books')
        .then((response) => {
          const books = Array.isArray(response.data) ? response.data : []

          userStore.updateMe({ books: books })
          return books
        })
        .catch((error) => {
          // Clear books on error
          userStore.updateMe({ books: [] })
          Notify.create({ message: error.response?.data?.message, type: 'negative' })
          return []
        })
        .finally(() => (this._isLoading = false))
    },

    async getUserBook(bookId: string) {
      this._isLoading = true
      return api
        .get(`/user/books/${bookId}`)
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

    async getUserBookFromUser(userIdentifier: string, bookId: string) {
      this._isLoading = true
      return api
        .get(`/users/${userIdentifier}/books/${bookId}`)
        .then((response) => {
          return response.data
        })
        .catch((error) => {
          Notify.create({ message: error.response?.data?.message || i18n.global.t('error-occurred'), type: 'negative' })
          throw error
        })
        .finally(() => (this._isLoading = false))
    },

    async postUserBooks(book: Book, isPrivate: boolean = false, readingStatus: ReadingStatus = 'read') {
      this._isLoading = true
      const userStore = useUserStore()

      // Check if book is already in user's library BEFORE making API call
      const userBooks = userStore.me.books || []
      const isAlreadyInLibrary = userBooks.some((userBook) => {
        // Check by internal ID (if book.id exists and is internal)
        if (book.id && book.id.startsWith('B-') && userBook.id === book.id) {
          return true
        }
        // Check by google_id (most reliable for external books)
        if (book.google_id && userBook.google_id === book.google_id) {
          return true
        }
        // Check by amazon_asin (for Amazon books)
        if (book.amazon_asin && userBook.amazon_asin === book.amazon_asin) {
          return true
        }
        // Legacy check: if book.id is actually a google_id (shouldn't happen now but keep for safety)
        if (book.id && !book.id.startsWith('B-') && userBook.google_id === book.id) {
          return true
        }
        return false
      })

      if (isAlreadyInLibrary) {
        this._isLoading = false
        return false
      }

      // Send identifiers and book data - backend handles the rest
      const bookData: {
        book_id?: string
        isbn?: string
        google_id?: string
        amazon_asin?: string
        title?: string
        authors?: string
        thumbnail?: string
        description?: string
        publisher?: string
        is_private?: boolean
        reading_status?: ReadingStatus
      } = {
        is_private: isPrivate,
        reading_status: readingStatus
      }

      // Always send amazon_asin if available (regardless of other identifiers)
      if (book.amazon_asin) {
        bookData.amazon_asin = book.amazon_asin
      }

      // Check if book.id is an internal book ID (starts with 'B-') or external (Google ID)
      if (book.id && book.id.startsWith('B-')) {
        // Internal book - use book_id
        bookData.book_id = book.id
      } else if (book.id && !book.id.startsWith('B-')) {
        // External book - book.id is actually a google_id
        bookData.google_id = book.id
      } else if (book.isbn) {
        bookData.isbn = book.isbn
        if (book.google_id) {
          bookData.google_id = book.google_id
        }
      } else if (book.google_id) {
        bookData.google_id = book.google_id
      }

      // Always send book data when not using an internal book_id, so the backend
      // can create the book even if external API enrichment fails
      if (!bookData.book_id) {
        if (book.title) bookData.title = book.title
        if (book.authors && book.authors !== '') bookData.authors = book.authors
        if (book.thumbnail && book.thumbnail !== '') bookData.thumbnail = book.thumbnail
        if (book.description && book.description !== '') bookData.description = book.description
        if (book.publisher && book.publisher !== '') bookData.publisher = book.publisher
      }

      return await api
        .post('/user/books', bookData)
        .then((response) => {
          // Use the book data from the response instead of making another GET request
          const addedBook = response.data.book
          trackShelfSize(response.data.books_count)
          if (addedBook) {
            const currentBooks = userStore.me.books || []
            const updatedBooks = [addedBook, ...currentBooks]
            userStore.updateMe({ books: updatedBooks })

            // Also update currentUser if it's the same user
            if (userStore.user.id === userStore.me.id) {
              userStore.$patch((state) => {
                state._user.books = updatedBooks
              })
            }
          }
          Notify.create({ message: i18n.global.t('book-added-to-library'), type: 'positive' })
          return true
        })
        .catch((error) => {
          Notify.create({ message: error.response?.data?.message || i18n.global.t('error-occurred'), type: 'negative' })
          throw error
        })
        .finally(() => (this._isLoading = false))
    },

    async patchUserBook(bookId: Book['id'], payload: { read_at?: string; is_private?: boolean; reading_status?: ReadingStatus }) {
      this._isLoading = true
      const userStore = useUserStore()
      return api
        .patch(`/user/books/${bookId}`, payload)
        .then((response) => {
          const currentBooks = userStore.me.books || []
          const updatedBooks = currentBooks.map((book) => {
            if (book.id === bookId && book.pivot) {
              const updatedPivot = { ...book.pivot }
              if (payload.read_at !== undefined) updatedPivot.read_at = payload.read_at
              if (payload.is_private !== undefined) updatedPivot.is_private = payload.is_private
              if (payload.reading_status !== undefined) updatedPivot.reading_status = payload.reading_status
              return { ...book, pivot: updatedPivot }
            }
            return book
          })
          userStore.updateMe({ books: updatedBooks })

          // Show appropriate success message
          if (Object.keys(payload).length > 1) {
            Notify.create({ message: i18n.global.t('book-updated'), type: 'positive' })
          } else if (payload.read_at !== undefined) {
            Notify.create({ message: i18n.global.t('read-date-saved'), type: 'positive' })
          } else if (payload.is_private !== undefined) {
            Notify.create({ message: i18n.global.t('privacy-updated'), type: 'positive' })
          } else if (payload.reading_status !== undefined) {
            Notify.create({ message: i18n.global.t('reading-status-updated'), type: 'positive' })
          }

          return response.data
        })
        .catch((error) => {
          Notify.create({ message: error.response?.data?.message || i18n.global.t('error-occurred'), type: 'negative' })
          throw error
        })
        .finally(() => (this._isLoading = false))
    },

    // Optimistic: the shelf reorders on drop; on failure we reload the saved order
    putUserBooksOrder(bookIds: Book['id'][]) {
      const userStore = useUserStore()
      const positions = new Map(bookIds.map((id, index) => [id, index]))
      const updatedBooks = (userStore.me.books || []).map((book) =>
        book.pivot ? { ...book, pivot: { ...book.pivot, position: positions.get(book.id) ?? null } } : book
      )
      userStore.updateMe({ books: updatedBooks })

      return api.put('/user/books/order', { book_ids: bookIds }).catch((error) => {
        Notify.create({ message: error.response?.data?.message || i18n.global.t('error-occurred'), type: 'negative' })
        return this.getUserBooks()
      })
    },

    async deleteUserBook(bookId: Book['id']) {
      this._isLoading = true
      const userStore = useUserStore()
      return await api
        .delete(`/user/books/${bookId}`)
        .then(() => {
          const currentBooks = userStore.me.books || []
          const updatedBooks = currentBooks.filter((book) => book.id !== bookId)
          userStore.updateMe({ books: updatedBooks })

          // Also update currentUser if it's the same user
          if (userStore.user.id === userStore.me.id) {
            userStore.$patch((state) => {
              state._user.books = updatedBooks
            })
          }

          Notify.create({ message: i18n.global.t('book-removed-from-library'), type: 'positive' })
          return true
        })
        .catch((error) => {
          Notify.create({ message: error.response?.data?.message || i18n.global.t('removed-error'), type: 'negative' })
          throw error
        })
        .finally(() => (this._isLoading = false))
    },

    // Replace user book with another edition (v3 - supports Amazon editions)
    async replaceUserBook(oldBookId: Book['id'], newBook: Book | string) {
      this._isLoading = true
      const userStore = useUserStore()

      // Build payload based on whether newBook is an ID or a Book object
      let payload: {
        new_book_id?: string
        amazon_asin?: string
        title?: string
        authors?: string
        thumbnail?: string
        description?: string
        publisher?: string
      }
      if (typeof newBook === 'string') {
        // It's a book ID
        payload = { new_book_id: newBook }
      } else {
        // It's a Book object (from Amazon) - send relevant fields
        payload = {
          new_book_id: newBook.id || undefined,
          amazon_asin: newBook.amazon_asin || undefined,
          title: newBook.title,
          authors: newBook.authors || undefined,
          thumbnail: newBook.thumbnail || undefined,
          description: newBook.description || undefined,
          publisher: newBook.publisher || undefined
        }
      }

      return api
        .put(`/user/books/${oldBookId}/replace`, payload)
        .then((response) => {
          const newBook = response.data.book

          // Update user's book list: replace old book with new book
          const currentBooks = userStore.me.books || []
          const updatedBooks = currentBooks.map((book) => (book.id === oldBookId ? newBook : book))

          userStore.updateMe({ books: updatedBooks })

          // Also update currentUser if it's the same user
          if (userStore.user.id === userStore.me.id) {
            userStore.$patch((state) => {
              state._user.books = [...updatedBooks]
            })
          }

          // Update _book if it's the current book being viewed
          if (this._book.id === oldBookId) {
            this._book = newBook
          }

          return newBook
        })
        .catch((error) => {
          Notify.create({ message: error.response?.data?.message || i18n.global.t('error-occurred'), type: 'negative' })
          throw error
        })
        .finally(() => (this._isLoading = false))
    }
  }
})
