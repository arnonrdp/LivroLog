<template>
  <q-page padding>
    <q-form @submit.prevent="search">
      <q-input
        ref="searchInput"
        v-model="seek"
        class="q-mx-auto"
        clearable
        data-testid="book-search-input"
        dense
        :label="$t('addlabel')"
        style="max-width: 32rem"
        @clear="clearSearch"
        @keyup.enter="search"
      >
        <template v-slot:prepend>
          <q-icon name="search" />
        </template>
        <template v-slot:append>
          <q-btn color="primary" data-testid="book-search-button" dense flat icon="search" round type="submit" @click="search" />
          <q-btn
            :aria-label="$t('scanner.open')"
            color="teal-9"
            data-testid="scan-btn"
            dense
            flat
            :icon="symOutlinedBarcodeScanner"
            round
            @click="showScanner = true"
          />
        </template>
      </q-input>
    </q-form>

    <IsbnScanner v-model="showScanner" @not-found="searchByTitle" />

    <q-expansion-item
      class="paste-list q-mt-md q-mx-auto"
      data-testid="paste-list"
      :default-opened="importStore.unresolved.length > 0"
      icon="playlist_add"
      :label="$t('paste-list.title')"
    >
      <PasteBookList class="q-pa-md" />
    </q-expansion-item>

    <TheLoading v-show="isSearching" />

    <BookResults :books="books" class="q-mt-md" @select="showBookReviews" />

    <!-- Add Your Own Book Section -->
    <div v-if="hasSearched && !isSearching" class="add-own-book-section" data-testid="add-own-book-section">
      <q-separator class="q-my-lg" />
      <div class="add-own-book-content">
        <p class="add-own-book-text">{{ $t('search.not-found-add-own') }}</p>
        <q-btn color="primary" data-testid="add-own-book-btn" no-caps outline @click="showAddBookDialog = true">
          {{ $t('search.add-book-button') }}
        </q-btn>
      </div>
    </div>

    <!-- Add Book from Amazon Dialog -->
    <q-dialog v-model="showAddBookDialog">
      <q-card class="add-book-dialog" data-testid="add-book-amazon-dialog">
        <q-card-section>
          <div class="text-h6">{{ $t('search.add-book-title') }}</div>
        </q-card-section>

        <q-card-section class="q-pt-none">
          <p class="text-body2 q-mb-md">{{ $t('search.add-book-description') }}</p>
          <q-input
            v-model="amazonUrl"
            autofocus
            clearable
            data-testid="amazon-url-input"
            dense
            :error="!!amazonUrlError"
            :error-message="amazonUrlError"
            :label="$t('search.amazon-url-label')"
            outlined
            :placeholder="$t('search.amazon-url-placeholder')"
            @keydown.enter="submitAmazonUrl"
          />
        </q-card-section>

        <q-card-actions align="right">
          <q-btn v-close-popup color="grey" data-testid="cancel-add-book-btn" flat :label="$t('cancel')" no-caps />
          <q-btn
            color="primary"
            data-testid="submit-amazon-url-btn"
            :disable="!amazonUrl || isAddingBook"
            :label="$t('add-book')"
            :loading="isAddingBook"
            no-caps
            @click="submitAmazonUrl"
          />
        </q-card-actions>
      </q-card>
    </q-dialog>

    <BookDialog v-model="showBookDialog" :book-data="selectedBook" :book-id="selectedBookId" />
  </q-page>
</template>

<script setup lang="ts">
import PasteBookList from '@/components/add/PasteBookList.vue'
import TheLoading from '@/components/add/TheLoading.vue'
import BookResults from '@/components/common/BookResults.vue'
import IsbnScanner from '@/components/common/IsbnScanner.vue'
import BookDialog from '@/components/home/BookDialog.vue'
import type { Book } from '@/models'
import { useBookStore, useGoodReadsImportStore, useUserBookStore } from '@/stores'
import api from '@/utils/axios'
import { trackShelfSize } from '@/utils/trackShelfSize'
import { symOutlinedBarcodeScanner } from '@quasar/extras/material-symbols-outlined'
import { Notify, type QInput } from 'quasar'
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'

const { t } = useI18n()
const router = useRouter()

const bookStore = useBookStore()
const importStore = useGoodReadsImportStore()
const userBookStore = useUserBookStore()

const books = ref<Book[]>([])
const searchInput = ref<QInput>()
const seek = ref('')
const showScanner = ref(false)
const showBookDialog = ref(false)
const isSearching = ref(false)
const selectedBookId = ref<string | undefined>()
const selectedBook = ref<Book | undefined>()
const hasSearched = ref(false)

// Add book from Amazon dialog state
const showAddBookDialog = ref(false)
const amazonUrl = ref('')
const amazonUrlError = ref('')
const isAddingBook = ref(false)

document.title = `LivroLog | ${t('add')}`

async function search() {
  books.value = []
  isSearching.value = true
  hasSearched.value = true
  books.value = (await bookStore.getBooks({ search: seek.value }).finally(() => (isSearching.value = false))) || []
}

function clearSearch() {
  seek.value = ''
  books.value = []
  hasSearched.value = false
}

function searchByTitle(isbn: string) {
  clearSearch()
  Notify.create({ message: t('scanner.not-found', { isbn }), type: 'info' })
  searchInput.value?.focus()
}

function submitAmazonUrl() {
  if (!amazonUrl.value.trim()) return

  amazonUrlError.value = ''
  isAddingBook.value = true

  api
    .post('/user/books/from-amazon', {
      amazon_url: amazonUrl.value.trim(),
      reading_status: 'read'
    })
    .then((response) => {
      const data = response.data
      if (data.success) {
        trackShelfSize(data.books_count)
        showAddBookDialog.value = false
        amazonUrl.value = ''
        const messageKey = data.message_key ? `search.${data.message_key}` : 'search.book-added-success'
        if (!data.book || !userBookStore.warnOtherEdition(data.book)) Notify.create({ message: t(messageKey), type: 'positive' })
        // Navigate to the book page
        if (data.book?.id) {
          router.push(`/books/${data.book.id}`)
        }
      } else {
        const messageKey = data.message_key ? `search.${data.message_key}` : ''
        amazonUrlError.value = messageKey ? t(messageKey) : t('error-occurred')
      }
    })
    .catch((error) => {
      const messageKey = error.response?.data?.message_key
      amazonUrlError.value = messageKey ? t(`search.${messageKey}`) : t('error-occurred')
    })
    .finally(() => {
      isAddingBook.value = false
    })
}

function showBookReviews(book: Book) {
  // If the book has an ID (it's in our database), pass the ID
  // Otherwise, pass the entire book data for display
  if (book.id) {
    selectedBookId.value = book.id
    selectedBook.value = undefined
  } else {
    selectedBookId.value = undefined
    selectedBook.value = book
  }
  showBookDialog.value = true
}
</script>

<style scoped lang="sass">
.paste-list
  max-width: 32rem

.add-own-book-section
  margin-top: 2rem
  max-width: 600px
  margin-left: auto
  margin-right: auto

.add-own-book-content
  text-align: center
  padding: 1.5rem 1rem

  .add-own-book-text
    color: #6b6b8d
    font-size: 1rem
    margin: 0 0 1rem

.add-book-dialog
  min-width: 320px
  max-width: 450px
  width: 100%
</style>
