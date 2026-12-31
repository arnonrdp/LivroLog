<template>
  <q-expansion-item :caption="$t(`reading-statuses.${book.status}`)" :label="book.line" @before-show="searchOnce">
    <div class="q-pa-md">
      <q-form @submit.prevent="search">
        <q-input v-model="query" dense :label="$t('paste-list.search')" outlined>
          <template #append>
            <q-btn :aria-label="$t('paste-list.search')" dense flat icon="search" round type="submit" />
          </template>
        </q-input>
      </q-form>

      <div v-if="isSearching" class="q-pa-md text-center"><q-spinner color="primary" size="2em" /></div>
      <p v-else-if="candidates?.length === 0" class="q-mb-none q-mt-md">{{ $t('paste-list.none') }}</p>
      <q-list v-else>
        <q-item v-for="candidate in candidates" :key="candidate.google_id || candidate.id" class="q-px-none">
          <q-item-section avatar>
            <img v-if="candidate.thumbnail" alt="" :src="candidate.thumbnail" width="40" />
            <q-icon v-else name="menu_book" size="40px" />
          </q-item-section>
          <q-item-section>
            <q-item-label>{{ candidate.title }}</q-item-label>
            <q-item-label caption>{{ candidate.authors || $t('unknown-author') }}</q-item-label>
          </q-item-section>
          <q-item-section side>
            <q-btn color="primary" :disable="isAdding" :label="$t('paste-list.choose')" no-caps outline @click="choose(candidate)" />
          </q-item-section>
        </q-item>
      </q-list>

      <q-btn class="q-mt-sm" color="grey-8" flat icon="close" :label="$t('paste-list.remove')" no-caps @click="emit('done')" />
    </div>
  </q-expansion-item>
</template>

<script setup lang="ts">
import type { Book } from '@/models'
import { useBookStore, useUserBookStore } from '@/stores'
import type { UnresolvedBook } from '@/stores/goodreadsimport'
import { Notify } from 'quasar'
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'

const MAX_CANDIDATES = 6

const props = defineProps<{ book: UnresolvedBook }>()

const emit = defineEmits<{ done: [] }>()

const bookStore = useBookStore()
const userBookStore = useUserBookStore()
const { t } = useI18n()

const candidates = ref<Book[]>()
const isAdding = ref(false)
const isSearching = ref(false)
const query = ref(props.book.line.replace(/\s+[-–—]\s+|\t/g, ' '))

function choose(book: Book) {
  isAdding.value = true
  userBookStore
    .postUserBooks(book, false, props.book.status)
    .then((added) => {
      if (!added) Notify.create({ message: t('import-result.skipped', 1), type: 'info' })
      emit('done')
    })
    .catch(() => {}) // The store has already told the reader
    .finally(() => (isAdding.value = false))
}

function search() {
  isSearching.value = true
  bookStore
    .getBooks({ search: query.value })
    .then((books) => (candidates.value = (Array.isArray(books) ? books : []).slice(0, MAX_CANDIDATES)))
    .finally(() => (isSearching.value = false))
}

// Only when it is opened: each search spends the daily quota of the book APIs
function searchOnce() {
  if (!candidates.value) search()
}
</script>
