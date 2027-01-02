<template>
  <!-- Brazilian editions and dates: Portuguese whatever the interface language -->
  <q-page class="moment-page q-pa-md" lang="pt-BR">
    <h1 class="q-mb-sm q-mt-md text-h4 text-weight-medium">{{ pt('moment.title') }}</h1>
    <p class="text-body1">{{ pt('moment.intro') }}</p>

    <div v-if="bookStore.isLoading && !bookStore.momentSections.length" class="moment-grid">
      <q-skeleton v-for="n in 6" :key="n" height="180px" />
    </div>

    <p v-else-if="!bookStore.momentSections.length" class="q-my-xl text-center text-grey-8">{{ pt('moment.empty') }}</p>

    <section v-for="section in bookStore.momentSections" :key="section.title" class="q-mt-lg">
      <h2 class="q-mb-md q-mt-none text-h6">{{ section.title }}</h2>
      <ul class="moment-grid">
        <li v-for="book in section.books" :key="book.id" class="moment-book" data-testid="moment-book">
          <router-link aria-hidden="true" class="moment-cover" tabindex="-1" :to="`/books/${book.id}`">
            <EditionCover :book="book" />
          </router-link>
          <div class="moment-text">
            <h3>
              <router-link :to="`/books/${book.id}`">{{ book.title }}</router-link>
            </h3>
            <p class="text-grey-8">{{ book.authors }}</p>
            <p class="moment-reason">{{ book.reason }}</p>
            <div class="moment-actions">
              <q-btn
                v-if="userBookStore.shelfEdition(book)"
                color="positive"
                data-testid="moment-on-shelf"
                icon="check"
                :label="pt('book.in-library')"
                no-caps
                outline
                padding="xs md"
                rounded
                :to="`/books/${book.id}`"
              />
              <q-btn
                v-else
                color="primary"
                data-testid="moment-want"
                :disable="adding !== null"
                :label="pt('want-to-read')"
                :loading="adding === book.id"
                no-caps
                padding="xs md"
                rounded
                unelevated
                @click="wantToRead(book)"
              />
              <q-btn
                color="amber-8"
                data-testid="moment-amazon"
                :href="book.amazon_buy_link"
                :label="pt('buy-on-amazon')"
                no-caps
                padding="xs md"
                rel="sponsored noopener"
                rounded
                target="_blank"
                text-color="dark"
                unelevated
                @click="trackAffiliateClick(book.id, 'BR', 'livros_do_momento')"
              />
            </div>
          </div>
        </li>
      </ul>
    </section>

    <p class="q-mt-xl text-caption text-grey-8">{{ pt('affiliate-disclosure') }}</p>
  </q-page>
</template>

<script setup lang="ts">
import EditionCover from '@/components/common/EditionCover.vue'
import { trackAffiliateClick } from '@/config/amazon'
import type { Book } from '@/models'
import { useAuthStore, useBookStore, useUserBookStore } from '@/stores'
import { useMeta, useQuasar } from 'quasar'
import { onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'

const PATH = '/livros-do-momento'

const $q = useQuasar()
const authStore = useAuthStore()
const bookStore = useBookStore()
const userBookStore = useUserBookStore()
const { t } = useI18n()

const adding = ref<Book['id'] | null>(null)

useMeta(() => ({
  title: `${pt('moment.meta-title')} | LivroLog`,
  meta: {
    description: { name: 'description', content: pt('moment.intro') },
    // Nothing to find here between one list and the next
    robots: { name: 'robots', content: bookStore.isLoading || bookStore.momentSections.length ? 'index, follow' : 'noindex, follow' }
  }
}))

onMounted(() => {
  userBookStore.loadShelf()
  bookStore.getBooksMoment().catch(() => $q.notify({ message: t('error-occurred'), type: 'negative' }))
})

function pt(key: string) {
  return t(key, {}, { locale: 'pt' })
}

function wantToRead(book: Book) {
  if (!authStore.isAuthenticated) {
    // Back here after signing up, not to the empty shelf
    authStore.setRedirectPath(PATH)
    authStore.openAuthModal('register')
    return
  }

  adding.value = book.id
  userBookStore
    .postUserBooks(book, false, 'want_to_read')
    .catch(() => undefined) // the store has told the reader
    .finally(() => (adding.value = null))
}
</script>

<style scoped lang="sass">
.moment-page
  margin: 0 auto
  max-width: 1080px

.moment-grid
  display: grid
  gap: 1rem
  grid-template-columns: repeat(auto-fill, minmax(min(100%, 320px), 1fr))
  list-style: none
  margin: 0
  padding: 0

.moment-book
  background: white
  border: 1px solid rgba(0, 0, 0, 0.08)
  border-radius: 12px
  display: flex
  gap: 1rem
  padding: 1rem

.moment-cover
  flex: 0 0 104px

.moment-text
  display: flex
  flex: 1
  flex-direction: column
  min-width: 0
  h3
    font-size: 1.05rem
    font-weight: 600
    line-height: 1.3
    margin: 0
    a
      color: inherit
      text-decoration: none
      &:hover
        text-decoration: underline
  p
    margin: 0.25rem 0 0

.moment-reason
  font-size: 0.9rem

.moment-actions
  display: grid
  gap: 0.5rem
  margin-top: auto
  padding-top: 0.75rem
</style>
