<template>
  <div class="book-results">
    <ul>
      <li v-for="(book, index) in books" :key="book.id || book.google_id || index" class="result" data-testid="book-result">
        <button
          :aria-label="[book.title, book.subtitle].filter(Boolean).join(': ')"
          class="result-cover"
          type="button"
          @click="$emit('select', book)"
        >
          <EditionCover :book="book" />
        </button>

        <div class="result-text">
          <button class="result-title" type="button" @click="$emit('select', book)">{{ book.title }}</button>
          <div v-if="book.subtitle" class="result-subtitle">{{ book.subtitle }}</div>
          <div class="result-author">{{ book.authors || $t('unknown-author') }}</div>
          <div v-if="book.found_title" class="result-found">{{ $t('editions.also-known-as', { title: book.found_title }) }}</div>
          <button v-if="(book.editions_count || 0) > 1" class="result-covers" data-testid="see-covers" type="button" @click="openPicker(book)">
            {{ $t('editions.see-covers', { count: book.editions_count }) }}
          </button>
        </div>

        <q-btn
          :aria-label="$t(userBookStore.shelfEdition(book) ? 'editions.on-shelf' : 'book.add-to-shelf')"
          :color="userBookStore.shelfEdition(book) ? 'positive' : 'primary'"
          data-testid="add-book-btn"
          :disable="!!userBookStore.shelfEdition(book) || !!adding"
          :icon="userBookStore.shelfEdition(book) ? 'check' : 'add'"
          :loading="adding === book"
          round
          unelevated
          @click="addBook(book)"
        />
      </li>
    </ul>

    <EditionPicker v-model="showPicker" :book="picked" />
  </div>
</template>

<script setup lang="ts">
import EditionCover from '@/components/common/EditionCover.vue'
import EditionPicker from '@/components/common/EditionPicker.vue'
import type { Book } from '@/models'
import { useAuthStore, useUserBookStore, useUserStore } from '@/stores'
import { ref } from 'vue'

defineProps<{
  books: Book[]
}>()

defineEmits<{
  select: [book: Book]
}>()

const authStore = useAuthStore()
const userBookStore = useUserBookStore()
const userStore = useUserStore()

const adding = ref<Book | null>(null)
const picked = ref<Book | null>(null)
const showPicker = ref(false)

userBookStore.loadShelf()

function openPicker(book: Book) {
  picked.value = book
  showPicker.value = true
}

function addBook(book: Book) {
  if (!authStore.isAuthenticated) {
    authStore.openAuthModal('login')
    return
  }

  adding.value = book
  userBookStore
    // The covers that only the APIs know are in the result, not in the book that was added
    .postUserBooks(book, false, 'read', (added) => openPicker({ ...added, other_editions: book.other_editions }))
    .then((isNew) => {
      // A book from outside has just got its id: without it this row would not know that it is on the shelf
      const added = userStore.me.books?.[0]
      if (isNew && !book.id && added) Object.assign(book, { id: added.id, work_id: added.work_id })
    })
    .catch(() => undefined) // The store tells what went wrong
    .finally(() => (adding.value = null))
}
</script>

<style scoped lang="sass">
.book-results
  margin: 0 auto
  max-width: 720px
  width: 100%
  ul
    list-style: none
    margin: 0
    padding: 0

.result
  align-items: center
  border-bottom: 1px solid rgba(0, 0, 0, 0.08)
  display: flex
  gap: 1rem
  padding: 0.875rem 0
  button:not(.q-btn)
    background: none
    border: 0
    color: inherit
    cursor: pointer
    font: inherit
    padding: 0
    text-align: left
    &:focus-visible
      border-radius: 4px
      outline: 3px solid var(--q-primary)
      outline-offset: 2px

.result-cover
  flex: 0 0 64px

.result-text
  flex: 1 1 auto
  min-width: 0

button.result-title:not(.q-btn)
  color: #1a1a2e
  display: block
  font-size: 1rem
  font-weight: 600
  line-height: 1.3
  overflow-wrap: anywhere

.result-author,
.result-found,
.result-subtitle
  color: #55556f
  font-size: 0.875rem
  overflow-wrap: anywhere

// Shops write whole slogans as subtitles
.result-subtitle
  -webkit-box-orient: vertical
  display: -webkit-box
  -webkit-line-clamp: 2
  overflow: hidden

button.result-covers:not(.q-btn)
  color: #00695c
  font-size: 0.875rem
  font-weight: 500
  min-height: 32px
  &:hover
    text-decoration: underline
</style>
