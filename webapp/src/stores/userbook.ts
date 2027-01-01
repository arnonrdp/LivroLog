import { i18n } from '@/locales'
import type { Book, BookFormat, ReadingStatus } from '@/models'
import api from '@/utils/axios'
import { trackShelfSize } from '@/utils/trackShelfSize'
import { defineStore } from 'pinia'
import { Notify } from 'quasar'
import { useUserStore } from './user'

function isSameEdition(mine: Book, book: Partial<Book>): boolean {
  return (
    (!!book.id && mine.id === book.id) ||
    (!!book.google_id && mine.google_id === book.google_id) ||
    (!!book.amazon_asin && mine.amazon_asin === book.amazon_asin) ||
    // Older data: the id of a book from outside is its google_id
    (!!book.id && !book.id.startsWith('B-') && mine.google_id === book.id)
  )
}

export const useUserBookStore = defineStore('userbook', {
  state: () => ({
    _book: {} as Book,
    _isLoading: false
  }),

  getters: {
    book: (state) => state._book,
    isLoading: (state) => state._isLoading,

    /** This very edition on the reader's shelf or, if there is none, another one of the same work */
    shelfEdition: () => {
      const userStore = useUserStore()
      return (book?: Partial<Book> | null): Book | undefined => {
        if (!book) return undefined
        const books = userStore.me?.books || []
        return books.find((mine) => isSameEdition(mine, book)) ?? books.find((mine) => !!book.work_id && mine.work_id === book.work_id)
      }
    }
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

    /** The session comes without the books: whoever shows what is on the shelf asks for them first */
    loadShelf() {
      const { me } = useUserStore()
      if (me?.id && !me.books) this.getUserBooks()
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

    /** @param chooseCover Called with the added book when the reader wants another cover than the one it came with */
    async postUserBooks(book: Book, isPrivate: boolean = false, readingStatus: ReadingStatus = 'read', chooseCover?: (added: Book) => void) {
      this._isLoading = true
      const userStore = useUserStore()

      // Another edition of the same work does not count: some readers have both, and get a notice below
      if (userStore.me.books?.some((mine) => isSameEdition(mine, book))) {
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
        published_date?: string
        language?: string
        format?: Book['format']
        page_count?: number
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
        if (book.published_date) bookData.published_date = book.published_date
        if (book.language) bookData.language = book.language
        if (book.format) bookData.format = book.format
        if (book.page_count) bookData.page_count = book.page_count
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

          if (addedBook && this.warnOtherEdition(addedBook)) return true

          Notify.create({
            message: i18n.global.t('book-added-to-library'),
            type: 'positive',
            ...(chooseCover && addedBook
              ? {
                  timeout: 8000,
                  actions: [{ label: i18n.global.t('editions.choose-mine'), color: 'white', noCaps: true, handler: () => chooseCover(addedBook) }]
                }
              : {})
          })
          return true
        })
        .catch((error) => {
          Notify.create({ message: error.response?.data?.message || i18n.global.t('error-occurred'), type: 'negative' })
          throw error
        })
        .finally(() => (this._isLoading = false))
    },

    /** Only after it is added, since a book from outside has no work until then. Some readers do have two editions */
    warnOtherEdition(added: Book): boolean {
      const other = useUserStore().me.books?.find((mine) => !!added.work_id && mine.work_id === added.work_id && mine.id !== added.id)
      if (!other) return false

      Notify.create({
        message: i18n.global.t('editions.added-another', { title: other.title }),
        timeout: 12000,
        type: 'warning',
        actions: [
          {
            label: i18n.global.t('editions.take-this-off'),
            color: 'dark',
            noCaps: true,
            handler: () => void this.deleteUserBook(added.id).catch(() => undefined)
          }
        ]
      })
      return true
    },

    async patchUserBook(
      bookId: Book['id'],
      payload: { read_at?: string; is_private?: boolean; reading_status?: ReadingStatus; own_format?: BookFormat | null }
    ) {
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
              if (payload.own_format !== undefined) updatedPivot.own_format = payload.own_format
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
          } else if (payload.own_format !== undefined) {
            Notify.create({ message: i18n.global.t('book-updated'), type: 'positive' })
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

    /** Another edition in the place of this one: everything else stays, so instead of asking first it can be undone */
    async replaceUserBook(oldBookId: Book['id'], newBookId: Book['id'], undo?: { own_format: BookFormat | null }): Promise<Book> {
      this._isLoading = true
      const userStore = useUserStore()
      const old = (userStore.me.books || []).find((book) => book.id === oldBookId)
      const ownFormat = (this._book?.id === oldBookId ? this._book.pivot?.own_format : old?.pivot?.own_format) ?? null

      return api
        .put(`/user/books/${oldBookId}/replace`, { new_book_id: newBookId, ...undo })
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
          if (this._book?.id === oldBookId) {
            this._book = newBook
          }

          Notify.create(
            undo
              ? { message: i18n.global.t('editions.restored'), type: 'positive' }
              : {
                  message: i18n.global.t('editions.changed'),
                  type: 'positive',
                  timeout: 8000,
                  actions: [
                    {
                      label: i18n.global.t('editions.undo'),
                      color: 'white',
                      noCaps: true,
                      handler: () => void this.replaceUserBook(newBookId, oldBookId, { own_format: ownFormat }).catch(() => undefined)
                    }
                  ]
                }
          )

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
