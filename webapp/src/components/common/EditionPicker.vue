<template>
  <q-dialog v-model="showDialog" :position="$q.screen.lt.sm ? 'bottom' : 'standard'">
    <q-card class="edition-picker column no-wrap" data-testid="edition-picker">
      <q-card-section class="row items-center no-wrap q-pb-sm">
        <h2 class="picker-title col">{{ $t('editions.title') }}</h2>
        <q-btn v-close-popup :aria-label="$t('close')" flat icon="close" round />
      </q-card-section>

      <q-card-section v-if="!isbnOpen && hasFormats" class="filters row no-wrap q-gutter-x-sm q-pt-none q-pb-sm">
        <q-btn
          v-for="option in filters"
          :key="option"
          :aria-pressed="filter === option"
          :color="filter === option ? 'primary' : 'grey-3'"
          :data-testid="`filter-${option}`"
          :disable="option !== 'all' && !editions.some((edition) => edition.format === option)"
          :label="$t(`editions.${option}`)"
          no-caps
          rounded
          :text-color="filter === option ? 'white' : 'grey-9'"
          unelevated
          @click="filter = option"
        />
      </q-card-section>

      <q-separator />

      <q-card-section class="col scroll">
        <form v-if="isbnOpen" class="isbn-form" @submit.prevent="searchIsbn">
          <q-input
            v-model="isbn"
            autofocus
            data-testid="edition-isbn"
            :error="!!isbnError"
            :error-message="isbnError"
            :hint="$t('editions.isbn-hint')"
            inputmode="text"
            :label="$t('editions.isbn-label')"
            outlined
            @update:model-value="clearIsbnResult"
          />
          <q-btn
            class="full-width q-mt-md"
            color="primary"
            data-testid="edition-isbn-search"
            :disable="!isbn.trim()"
            :label="$t('search.button')"
            :loading="isSearching"
            no-caps
            type="submit"
            unelevated
          />
          <div v-if="isbnBook" class="isbn-book row no-wrap q-mt-lg" data-testid="edition-isbn-book">
            <div class="isbn-cover"><EditionCover :book="isbnBook" /></div>
            <div class="col q-pl-md">
              <div class="text-weight-medium">{{ isbnBook.title }}</div>
              <div class="text-body2 text-grey-8">{{ isbnBook.authors }}</div>
              <div class="text-caption text-grey-8">{{ describeEdition(isbnBook) }}</div>
              <q-btn
                class="q-mt-sm"
                color="primary"
                data-testid="edition-isbn-choose"
                :label="$t('editions.this-one')"
                :loading="isChoosing"
                no-caps
                unelevated
                @click="choose(isbnBook)"
              />
            </div>
          </div>
        </form>

        <div v-else-if="isLoading" class="covers">
          <q-skeleton v-for="n in 6" :key="n" class="cover-skeleton" />
        </div>

        <template v-else>
          <div class="covers">
            <button
              v-for="edition in shown"
              :key="edition.id || edition.isbn"
              :aria-label="`${edition.title}. ${describeEdition(edition)}`"
              class="edition"
              :class="{ 'edition--current': isCurrent(edition) }"
              data-testid="edition"
              :disabled="isChoosing"
              type="button"
              @click="choose(edition)"
            >
              <EditionCover :book="edition" />
              <span v-if="isCurrent(edition)" class="edition-badge">{{ $t('editions.on-shelf') }}</span>
              <span class="edition-caption">{{ describeEdition(edition) }}</span>
            </button>
          </div>
          <p v-if="shown.length === 0" class="text-body2 text-grey-8 text-center q-my-lg">{{ $t('editions.none') }}</p>
          <q-btn
            v-if="filter !== 'all' && withoutFormat > 0"
            class="full-width q-mt-sm"
            color="teal-9"
            flat
            :label="$t('editions.without-format', { count: withoutFormat })"
            no-caps
            @click="filter = 'all'"
          />
        </template>
      </q-card-section>

      <q-separator />

      <q-card-actions align="between" class="picker-actions">
        <q-btn v-if="isbnOpen" color="teal-9" flat icon="arrow_back" :label="$t('book.back')" no-caps @click="closeIsbn" />
        <template v-else>
          <q-btn
            color="teal-9"
            data-testid="edition-dont-know"
            :disable="isLoading || isChoosing"
            flat
            :label="$t('editions.dont-know')"
            no-caps
            @click="chooseDefault"
          />
          <q-btn color="teal-9" data-testid="edition-not-here" flat :label="$t('editions.not-here')" no-caps @click="isbnOpen = true" />
        </template>
      </q-card-actions>
    </q-card>
  </q-dialog>
</template>

<script setup lang="ts">
import EditionCover from '@/components/common/EditionCover.vue'
import type { Book } from '@/models'
import { useAuthStore, useBookStore, useUserBookStore } from '@/stores'
import { describeEdition } from '@/utils/edition'
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'

const props = defineProps<{
  book?: Book | null
}>()

const emit = defineEmits<{
  chosen: [book: Book]
}>()

const showDialog = defineModel<boolean>({ default: false })

const { t } = useI18n()
const router = useRouter()
const authStore = useAuthStore()
const bookStore = useBookStore()
const userBookStore = useUserBookStore()

const filters = ['all', 'paperback', 'hardcover', 'pocket'] as const

const defaultId = ref('')
const editions = ref<Book[]>([])
const filter = ref<(typeof filters)[number]>('all')
const isbn = ref('')
const isbnBook = ref<Book | null>(null)
const isbnError = ref('')
const isbnOpen = ref(false)
const isChoosing = ref(false)
const isLoading = ref(false)
const isSearching = ref(false)

const mine = computed(() => userBookStore.shelfEdition(props.book))
const shown = computed(() => (filter.value === 'all' ? editions.value : editions.value.filter((edition) => edition.format === filter.value)))
const hasFormats = computed(() => editions.value.some((edition) => filters.some((option) => option === edition.format)))
const withoutFormat = computed(() => editions.value.filter((edition) => !edition.format).length)

watch(showDialog, (open) => open && loadEditions(), { immediate: true })

function loadEditions() {
  userBookStore.loadShelf()
  filter.value = 'all'
  closeIsbn()

  const book = props.book
  if (!book) return

  const isPortuguese = (edition: Book) => !!edition.language?.toLowerCase().startsWith('pt')
  // The ones from outside come after ours, and in each half the ones in Portuguese come first
  const outside = (book.other_editions || []).filter((edition) => !edition.id)
  const merge = (ours: Book[]) => [...ours, ...outside].sort((a, b) => Number(isPortuguese(b)) - Number(isPortuguese(a)))

  editions.value = []
  defaultId.value = ''

  if (!book.id) {
    editions.value = merge([book])
    return
  }

  isLoading.value = true
  bookStore
    .getBookEditions(book.id)
    .then((response) => {
      defaultId.value = response.default_book_id
      editions.value = merge(response.editions)
    })
    .catch(() => (showDialog.value = false))
    .finally(() => (isLoading.value = false))
}

function isCurrent(edition: Book) {
  return !!edition.id && edition.id === mine.value?.id
}

function chooseDefault() {
  const edition = editions.value.find((edition) => edition.id === defaultId.value) || editions.value[0]
  if (edition) choose(edition)
}

function choose(edition: Book) {
  if (isCurrent(edition)) {
    showDialog.value = false
    return
  }

  isChoosing.value = true
  bookStore
    .postExternalBook(edition)
    .then((book) => {
      if (!authStore.isAuthenticated) {
        return router.push(`/books/${book.id}`).then(() => book)
      }
      return mine.value ? userBookStore.replaceUserBook(mine.value.id, book.id) : userBookStore.postUserBooks(book).then(() => book)
    })
    .then((book) => {
      showDialog.value = false
      emit('chosen', book)
    })
    .catch(() => undefined) // The stores tell what went wrong
    .finally(() => (isChoosing.value = false))
}

function searchIsbn() {
  clearIsbnResult()
  isSearching.value = true
  bookStore
    .getBookByIsbn(isbn.value.trim())
    .then((book) => (isbnBook.value = book))
    .catch((error) => {
      const messages: Record<number, string> = { 404: 'editions.isbn-not-found', 422: 'editions.isbn-invalid' }
      isbnError.value = t(messages[error.response?.status] || 'error-occurred')
    })
    .finally(() => (isSearching.value = false))
}

function clearIsbnResult() {
  isbnBook.value = null
  isbnError.value = ''
}

function closeIsbn() {
  isbnOpen.value = false
  isbn.value = ''
  clearIsbnResult()
}
</script>

<style scoped lang="sass">
.edition-picker
  border-radius: 16px
  height: 80vh
  max-width: 720px
  width: 100%
  @media (max-width: $breakpoint-xs-max)
    border-radius: 16px 16px 0 0
    height: 88vh
    max-height: 88vh

.picker-title
  font-size: 1.25rem
  font-weight: 600
  line-height: 1.3
  margin: 0

.filters
  flex: 0 0 auto
  overflow-x: auto
  scrollbar-width: none
  .q-btn
    flex: 0 0 auto
    min-height: 40px

.covers
  display: grid
  gap: 1.25rem 1rem
  grid-template-columns: repeat(auto-fill, minmax(112px, 1fr))

.cover-skeleton
  aspect-ratio: 2 / 3
  border-radius: 6px
  height: auto

.edition
  background: none
  border: 0
  border-radius: 8px
  color: inherit
  cursor: pointer
  display: flex
  flex-direction: column
  font: inherit
  gap: 0.5rem
  padding: 0
  text-align: left
  &:focus-visible
    outline: 3px solid var(--q-primary)
    outline-offset: 3px
  &--current :deep(.edition-cover)
    outline: 3px solid var(--q-positive)
    outline-offset: 2px

.edition-badge
  color: #1b5e20
  font-size: 0.8125rem
  font-weight: 600

.edition-caption
  color: rgba(0, 0, 0, 0.72)
  font-size: 0.8125rem
  line-height: 1.35

.isbn-form
  margin: 0 auto
  max-width: 420px

.isbn-cover
  flex: 0 0 88px

.picker-actions
  padding-bottom: calc(8px + env(safe-area-inset-bottom))
  .q-btn
    min-height: 44px
</style>
