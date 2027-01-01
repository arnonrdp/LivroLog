<template>
  <q-page class="book-page">
    <!-- Loading State -->
    <div v-if="isLoading" class="loading-container">
      <q-spinner-dots color="primary" size="3rem" />
    </div>

    <!-- Error State -->
    <div v-else-if="error" class="error-container">
      <q-icon color="negative" name="error" size="4rem" />
      <h3>{{ $t('book.not-found') }}</h3>
      <q-btn color="primary" :label="$t('book.back-to-search')" no-caps outline to="/search" />
    </div>

    <!-- Book Content -->
    <div v-else-if="book" class="book-content">
      <!-- Back Button -->
      <div class="back-nav q-mb-md">
        <q-btn color="grey-7" dense flat icon="arrow_back" :label="$t('book.back')" no-caps @click="goBack" />
      </div>

      <!-- Book Header -->
      <div class="book-header">
        <!-- Cover -->
        <div class="book-cover">
          <img v-if="book.thumbnail && !imageError" :alt="book.title" :src="highResThumbnail" @error="handleImageError" />
          <BookCoverPlaceholder v-else size="lg" :title="book.title" />
          <q-btn
            v-if="(book.editions_count || 0) > 1 || isInLibrary"
            class="full-width q-mt-sm"
            color="teal-9"
            data-testid="see-covers"
            flat
            :label="(book.editions_count || 0) > 1 ? $t('editions.see-covers', { count: book.editions_count }) : $t('change-cover')"
            no-caps
            @click="showPicker = true"
          />
        </div>

        <!-- Info -->
        <div class="book-info">
          <h1 class="book-title">{{ book.title }}</h1>
          <p v-if="book.subtitle" class="book-subtitle">{{ book.subtitle }}</p>
          <p class="book-author">{{ $t('book.by-author', { author: book.authors || $t('book.unknown-author') }) }}</p>

          <!-- Rating Summary -->
          <div class="ratings-container">
            <!-- Local (LivroLog) Rating -->
            <div v-if="stats && stats.review_count > 0" class="rating-summary">
              <div class="rating-source">LivroLog</div>
              <div class="rating-row">
                <div class="stars">
                  <q-icon
                    v-for="n in 5"
                    :key="n"
                    :color="n <= Math.round(stats.average_rating || 0) ? 'amber' : 'grey-4'"
                    name="star"
                    size="1.25rem"
                  />
                </div>
                <span class="rating-value">{{ stats.average_rating?.toFixed(1) || '-' }}</span>
                <span class="rating-count">({{ $t('book.reviews-count', { count: stats.review_count || 0 }) }})</span>
              </div>
            </div>

            <!-- Amazon Rating -->
            <div v-if="book.amazon_rating" class="rating-summary amazon-rating">
              <div class="rating-source">Amazon</div>
              <div class="rating-row">
                <div class="stars">
                  <q-icon v-for="n in 5" :key="n" :color="n <= Math.round(book.amazon_rating) ? 'orange-7' : 'grey-4'" name="star" size="1.25rem" />
                </div>
                <span class="rating-value">{{ book.amazon_rating.toFixed(1) }}</span>
                <span v-if="book.amazon_rating_count" class="rating-count">
                  ({{ formatRatingCount(book.amazon_rating_count) }} {{ $t('book.amazon-reviews') }})
                </span>
              </div>
            </div>

            <!-- No ratings at all -->
            <div v-if="(!stats || stats.review_count === 0) && !book.amazon_rating" class="no-rating">
              <span class="rating-count">{{ $t('book.no-ratings-yet') }}</span>
            </div>
          </div>

          <!-- Action Buttons -->
          <div class="action-buttons">
            <!-- Add to Shelf Button (for authenticated users) -->
            <template v-if="isAuthenticated">
              <q-btn-dropdown v-if="!isInLibrary" color="primary" :label="$t('book.add-to-shelf')" no-caps rounded unelevated>
                <q-list>
                  <q-item v-for="status in readingStatuses" :key="status.value" v-close-popup clickable @click="addToLibrary(status.value)">
                    <q-item-section>
                      <q-item-label>{{ $t(`reading-statuses.${status.value}`) }}</q-item-label>
                    </q-item-section>
                  </q-item>
                </q-list>
              </q-btn-dropdown>
              <q-btn
                v-else-if="!isThisEditionInLibrary"
                color="primary"
                data-testid="use-this-cover"
                :label="$t('editions.use-this')"
                :loading="isReplacing"
                no-caps
                rounded
                unelevated
                @click="useThisCover"
              />
              <q-btn v-else color="positive" icon="check" :label="$t('book.in-library')" no-caps outline rounded />
            </template>

            <!-- CTA for guests -->
            <q-btn v-else color="primary" :label="$t('book.add-to-shelf')" no-caps rounded unelevated @click="promptLogin" />

            <!-- Amazon button: always opens the viewer's store; changed in Settings, not here -->
            <q-btn
              v-if="primaryAmazonStore"
              class="amazon-btn bg-amazon-orange"
              :href="primaryAmazonStore.url"
              icon="shopping_cart"
              :label="$t(book.amazon_asin ? 'book.buy-amazon' : book.amazon_other_edition ? 'editions.buy-another' : 'search-on-amazon')"
              no-caps
              rounded
              target="_blank"
              unelevated
              @click="trackAffiliateClick(book?.id, primaryAmazonStore.region)"
            />
          </div>
          <p v-if="primaryAmazonStore" class="affiliate-disclosure">{{ $t('affiliate-disclosure') }}</p>
        </div>
      </div>

      <!-- Description Section -->
      <section v-if="book.description" class="section description-section">
        <h2>{{ $t('book.description') }}</h2>
        <div :class="['description-content', { expanded: descriptionExpanded }]" v-html="sanitizedDescription"></div>
        <q-btn
          v-if="book.description && book.description.length > 300"
          class="q-mt-sm"
          color="primary"
          dense
          flat
          :label="descriptionExpanded ? $t('book.see-less') : $t('book.see-more')"
          no-caps
          @click="descriptionExpanded = !descriptionExpanded"
        />
      </section>

      <!-- Details Section -->
      <section class="section details-section">
        <h2>{{ $t('book.details') }}</h2>
        <div class="details-grid">
          <div v-if="book.isbn" class="detail-item">
            <span class="detail-label">ISBN</span>
            <span class="detail-value">{{ book.isbn }}</span>
          </div>
          <div v-if="book.page_count" class="detail-item">
            <span class="detail-label">{{ $t('book.pages') }}</span>
            <span class="detail-value">{{ book.page_count }}</span>
          </div>
          <div v-if="book.language" class="detail-item">
            <span class="detail-label">{{ $t('book.language') }}</span>
            <span class="detail-value">{{ book.language.toUpperCase() }}</span>
          </div>
          <div v-if="book.format" class="detail-item">
            <span class="detail-label">{{ $t('editions.format') }}</span>
            <span class="detail-value">{{ $t(`editions.${book.format}`) }}</span>
          </div>
          <div v-if="book.publisher" class="detail-item">
            <span class="detail-label">{{ $t('book.publisher') }}</span>
            <span class="detail-value">{{ book.publisher }}</span>
          </div>
        </div>
      </section>

      <!-- Reviews Section -->
      <section class="section reviews-section">
        <div class="section-header">
          <h2>{{ $t('book.reviews') }} ({{ reviews.length }})</h2>
        </div>

        <!-- Loading reviews -->
        <div v-if="isLoadingReviews" class="reviews-loading">
          <q-spinner-dots color="primary" size="2rem" />
        </div>

        <!-- No reviews -->
        <div v-else-if="reviews.length === 0" class="no-reviews">
          <p>{{ $t('book.no-reviews') }}</p>
        </div>

        <!-- Reviews list -->
        <div v-else class="reviews-list">
          <div v-for="review in reviews" :key="review.id" class="review-card">
            <div class="review-header">
              <q-avatar size="40px">
                <q-img v-if="review.user?.avatar" :src="review.user.avatar" />
                <q-icon v-else color="grey" name="person" size="24px" />
              </q-avatar>
              <div class="review-meta">
                <router-link v-if="review.user?.username" class="reviewer-name" :to="`/${review.user.username}`">
                  {{ review.user?.display_name || review.user?.username || $t('book.anonymous') }}
                </router-link>
                <span v-else class="reviewer-name">
                  {{ review.user?.display_name || $t('book.anonymous') }}
                </span>
                <div class="review-rating">
                  <q-icon v-for="n in 5" :key="n" :color="n <= review.rating ? 'amber' : 'grey-4'" name="star" size="0.9rem" />
                  <span v-if="review.created_at" class="review-date">
                    {{ formatDate(review.created_at) }}
                  </span>
                </div>
              </div>
            </div>
            <div class="review-content">
              <p v-if="review.edition && describeEdition(review.edition)" class="review-edition">
                {{ $t('editions.read-edition', { edition: describeEdition(review.edition) }) }}
              </p>
              <p v-if="review.title" class="review-title">{{ review.title }}</p>
              <p class="review-text">{{ review.content }}</p>
            </div>
          </div>
        </div>
      </section>

      <!-- CTA for guests -->
      <section v-if="!isAuthenticated" class="cta-section">
        <div class="cta-content">
          <q-icon color="primary" name="bookmark_add" size="2.5rem" />
          <h3>{{ $t('book.cta-title') }}</h3>
          <p>{{ $t('book.cta-subtitle') }}</p>
          <div class="cta-buttons">
            <q-btn color="primary" :label="$t('signup')" no-caps rounded unelevated @click="openRegister" />
            <q-btn color="primary" flat :label="$t('book.already-have-account')" no-caps @click="promptLogin" />
          </div>
        </div>
      </section>
    </div>

    <EditionPicker v-model="showPicker" :book="book" @chosen="(chosen) => router.replace(`/books/${chosen.id}`)" />
  </q-page>
</template>

<script setup lang="ts">
import { resolvePreferredRegion, trackAffiliateClick } from '@/config/amazon'
import BookCoverPlaceholder from '@/components/common/BookCoverPlaceholder.vue'
import EditionPicker from '@/components/common/EditionPicker.vue'
import type { Book, ReadingStatus, Review } from '@/models'
import { useAuthStore, useUserBookStore, useUserStore } from '@/stores'
import api from '@/utils/axios'
import { describeEdition } from '@/utils/edition'
import DOMPurify from 'dompurify'
import { useMeta } from 'quasar'
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'

interface BookStats {
  total_readers: number
  average_rating: number | null
  review_count: number
  rating_distribution: Record<string, number>
}

const props = defineProps<{
  bookId: string
}>()

const router = useRouter()
const { t } = useI18n()
const authStore = useAuthStore()
const userStore = useUserStore()
const userBookStore = useUserBookStore()

const book = ref<Book | null>(null)
const stats = ref<BookStats | null>(null)
const reviews = ref<Review[]>([])
const isLoading = ref(true)
const isLoadingReviews = ref(false)
const error = ref(false)
const descriptionExpanded = ref(false)
const imageError = ref(false)
const isReplacing = ref(false)
const showPicker = ref(false)

const sanitizedDescription = computed(() => {
  if (!book.value?.description) return ''
  // Convert newlines to <br> tags for proper HTML rendering
  const withLineBreaks = book.value.description.replace(/\n/g, '<br>')
  return DOMPurify.sanitize(withLineBreaks)
})

const baseUrl = import.meta.env.VITE_FRONTEND_URL || 'https://livrolog.com'

// Dynamic SEO Meta Tags for Book Page
const pageTitle = computed(() => {
  if (book.value) {
    const author = book.value.authors || t('book.unknown-author')
    return `${book.value.title} - ${author} | LivroLog`
  }
  return 'LivroLog'
})

const pageDescription = computed(() => {
  if (book.value) {
    const desc = book.value.description || ''
    const truncated = desc.length > 160 ? desc.substring(0, 157) + '...' : desc
    const rating = stats.value?.average_rating ? ` - ${stats.value.average_rating.toFixed(1)}/5` : ''
    return truncated || `${book.value.title} ${t('book.by-author', { author: book.value.authors || t('book.unknown-author') })}${rating}`
  }
  return t('description')
})

const pageImage = computed(() => {
  // Same card the crawler gets, so preview and page stay in sync
  return book.value?.thumbnail || `${import.meta.env.VITE_API_URL}/books/${props.bookId}/og-image`
})

useMeta(() => ({
  title: pageTitle.value,
  meta: {
    description: { name: 'description', content: pageDescription.value },
    // Open Graph
    ogType: { property: 'og:type', content: 'book' },
    ogTitle: { property: 'og:title', content: pageTitle.value },
    ogDescription: { property: 'og:description', content: pageDescription.value },
    ogImage: { property: 'og:image', content: pageImage.value },
    ogUrl: { property: 'og:url', content: `${baseUrl}/books/${props.bookId}` },
    // Book specific OG tags
    ogBookAuthor: { property: 'og:book:author', content: book.value?.authors || '' },
    ogBookIsbn: { property: 'og:book:isbn', content: book.value?.isbn || '' },
    // Twitter
    twitterCard: { name: 'twitter:card', content: 'summary_large_image' },
    twitterTitle: { name: 'twitter:title', content: pageTitle.value },
    twitterDescription: { name: 'twitter:description', content: pageDescription.value },
    twitterImage: { name: 'twitter:image', content: pageImage.value }
  }
}))

const isAuthenticated = computed(() => authStore.isAuthenticated)

const isInLibrary = computed(() => isAuthenticated.value && !!userBookStore.shelfEdition(book.value))
const isThisEditionInLibrary = computed(() => userBookStore.shelfEdition(book.value)?.id === book.value?.id)

const readingStatuses: { value: ReadingStatus }[] = [
  { value: 'want_to_read' },
  { value: 'reading' },
  { value: 'read' },
  { value: 're_reading' },
  { value: 'on_hold' },
  { value: 'abandoned' }
]

// Helper to safely check URL hostname
function isAllowedImageHost(url: string): { isGoogle: boolean; isAmazon: boolean } {
  try {
    const parsed = new URL(url)
    const hostname = parsed.hostname.toLowerCase()
    return {
      isGoogle: hostname === 'books.google.com' || hostname.endsWith('.books.google.com'),
      isAmazon:
        hostname === 'amazon.com' || hostname.endsWith('.amazon.com') || hostname === 'media-amazon.com' || hostname.endsWith('.media-amazon.com')
    }
  } catch {
    return { isGoogle: false, isAmazon: false }
  }
}

// Convert thumbnail URL to high resolution version
const highResThumbnail = computed(() => {
  if (!book.value?.thumbnail) return ''

  const url = book.value.thumbnail
  const { isGoogle, isAmazon } = isAllowedImageHost(url)

  // Google Books: only upgrade zoom if there's NO imgtk token
  // The imgtk token is tied to a specific zoom level, changing zoom breaks it
  if (isGoogle) {
    // If URL has imgtk parameter, don't modify it - the token is zoom-specific
    if (url.includes('imgtk=')) {
      return url
    }
    // Only modify zoom for URLs without imgtk (older/simpler format)
    return url.replace(/zoom=\d/, 'zoom=0')
  }

  // Amazon: change size parameter to _SL1500_ (1500px)
  if (isAmazon) {
    // Pattern matches _SX###_, _SY###_, _SL###_, _SS###_, _AC_SX###_, etc.
    const sizePattern = /(\._[A-Z]{2}\d+_|\._AC_[A-Z]{2}\d+_)/
    if (sizePattern.test(url)) {
      return url.replace(sizePattern, '._SL1500_')
    }
    // If no size param, add one before extension
    return url.replace(/\.(\w{3,4})$/, '._SL1500_.$1')
  }

  return url
})

// Amazon links for purchase button
const amazonLinks = computed(() => {
  if (!book.value) return []

  // Priority 1: Use amazon_links from API if available
  if (book.value.amazon_links && Array.isArray(book.value.amazon_links) && book.value.amazon_links.length > 0) {
    return book.value.amazon_links
  }

  // Priority 2: Fallback to amazon_buy_link
  if (book.value.amazon_buy_link) {
    return [
      {
        region: book.value.amazon_region || 'BR',
        label: `Amazon ${book.value.amazon_region || 'BR'}`,
        url: book.value.amazon_buy_link,
        domain: book.value.amazon_region === 'US' ? 'amazon.com' : 'amazon.com.br'
      }
    ]
  }

  return []
})

// The store saved in Settings wins; the browser language only decides when none is set.
const primaryAmazonStore = computed(() => {
  const links = amazonLinks.value
  if (!links.length) return undefined

  const region = resolvePreferredRegion(userStore.me?.preferred_amazon_region, book.value)

  return links.find((link) => link.region === region) ?? links[0]
})

// Another edition of the work opens in this same page
watch(() => props.bookId, loadBook, { immediate: true })

userBookStore.loadShelf()

function loadBook() {
  isLoading.value = true
  error.value = false
  imageError.value = false

  // Load book data
  api
    .get(`/books/${props.bookId}`, {
      params: {
        with: ['details']
      }
    })
    .then((response) => {
      book.value = response.data
      loadStats()
      loadReviews()
    })
    .catch((err) => {
      console.error('Error loading book:', err)
      error.value = true
    })
    .finally(() => {
      isLoading.value = false
    })
}

function loadStats() {
  if (!props.bookId) return

  api
    .get(`/books/${props.bookId}/stats`)
    .then((response) => {
      stats.value = response.data
    })
    .catch((err) => {
      console.error('Error loading stats:', err)
    })
}

function loadReviews() {
  if (!props.bookId) return

  isLoadingReviews.value = true

  api
    .get(`/books/${props.bookId}/reviews`)
    .then((response) => {
      reviews.value = response.data.data || []
    })
    .catch((err) => {
      console.error('Error loading reviews:', err)
    })
    .finally(() => {
      isLoadingReviews.value = false
    })
}

function addToLibrary(readingStatus: ReadingStatus) {
  if (!book.value) return

  userBookStore.postUserBooks(book.value, false, readingStatus)
}

function useThisCover() {
  const mine = userBookStore.shelfEdition(book.value)
  if (!mine || !book.value) return

  isReplacing.value = true
  userBookStore
    .replaceUserBook(mine.id, book.value.id)
    .catch(() => undefined) // The store tells what went wrong
    .finally(() => (isReplacing.value = false))
}

function promptLogin() {
  authStore.setRedirectPath(`/books/${props.bookId}`)
  authStore.openAuthModal('login')
}

function openRegister() {
  authStore.setRedirectPath(`/books/${props.bookId}`)
  authStore.openAuthModal('register')
}

function goBack() {
  if (window.history.length > 2) {
    router.back()
  } else {
    router.push('/search')
  }
}

function formatDate(dateString: string): string {
  const date = new Date(dateString)
  const now = new Date()
  const diffTime = Math.abs(now.getTime() - date.getTime())
  const diffDays = Math.ceil(diffTime / (1000 * 60 * 60 * 24))

  if (diffDays < 1) return t('book.today')
  if (diffDays === 1) return t('book.yesterday')
  if (diffDays < 7) return t('book.days-ago', { days: diffDays })
  if (diffDays < 30) return t('book.weeks-ago', { weeks: Math.floor(diffDays / 7) })
  if (diffDays < 365) return t('book.months-ago', { months: Math.floor(diffDays / 30) })
  return t('book.years-ago', { years: Math.floor(diffDays / 365) })
}

function formatRatingCount(count: number): string {
  if (count >= 1000000) {
    return (count / 1000000).toFixed(1).replace(/\.0$/, '') + 'M'
  }
  if (count >= 1000) {
    return (count / 1000).toFixed(1).replace(/\.0$/, '') + 'K'
  }
  return count.toString()
}

function handleImageError() {
  imageError.value = true
}
</script>

<style scoped lang="sass">
.book-page
  max-width: 900px
  margin: 0 auto
  padding: 1rem

.loading-container,
.error-container
  align-items: center
  display: flex
  flex-direction: column
  gap: 1rem
  justify-content: center
  min-height: 50vh
  text-align: center

  h3
    color: #4a4a68
    font-size: 1.25rem
    margin: 0

.book-content
  padding-bottom: 2rem

.back-nav
  margin-bottom: 1rem

.book-header
  display: flex
  gap: 2rem
  margin-bottom: 2rem

  @media (max-width: 600px)
    flex-direction: column
    align-items: center
    text-align: center

.book-cover
  flex-shrink: 0
  width: 200px

  @media (max-width: 600px)
    width: 160px

  img
    width: 100%
    height: auto
    border-radius: 8px
    box-shadow: 0 8px 30px rgba(0, 0, 0, 0.15)
    object-fit: contain

.book-info
  flex: 1

.book-title
  color: #1a1a2e
  font-size: 1.75rem
  font-weight: 700
  line-height: 1.2
  margin: 0 0 0.5rem

.book-subtitle
  color: #4a4a68
  font-size: 1.1rem
  margin: 0 0 0.5rem

.book-author
  color: #6b6b8d
  font-size: 1rem
  margin: 0 0 1rem

.ratings-container
  display: flex
  flex-direction: column
  gap: 0.5rem
  margin-bottom: 1.5rem

.rating-summary
  display: flex
  flex-direction: column
  gap: 0.25rem

  @media (max-width: 600px)
    align-items: center

.rating-source
  color: #6b6b8d
  font-size: 0.75rem
  font-weight: 500
  text-transform: uppercase
  letter-spacing: 0.5px

.rating-row
  align-items: center
  display: flex
  gap: 0.5rem

  @media (max-width: 600px)
    justify-content: center

.amazon-rating
  .rating-source
    color: #ff9900

.no-rating
  padding: 0.25rem 0

.stars
  display: flex

.rating-value
  color: #1a1a2e
  font-size: 1.1rem
  font-weight: 600

.rating-count
  color: #6b6b8d
  font-size: 0.9rem

.action-buttons
  display: flex
  flex-wrap: wrap
  gap: 0.75rem

  @media (max-width: 600px)
    justify-content: center

.amazon-btn
  :deep(.q-btn__content)
    gap: 0.5rem

  // Amazon brand orange - filled style for maximum conversion
  &.bg-amazon-orange
    background: linear-gradient(180deg, #FFB84D 0%, #FF9900 100%) !important
    border: none !important
    color: #111 !important
    font-weight: 600
    box-shadow: 0 2px 8px rgba(255, 153, 0, 0.4)

    &:hover
      background: linear-gradient(180deg, #FFC266 0%, #FFa31a 100%) !important
      box-shadow: 0 4px 12px rgba(255, 153, 0, 0.5)
      transform: translateY(-1px)

    &:active
      transform: translateY(0)
      box-shadow: 0 2px 6px rgba(255, 153, 0, 0.3)

    :deep(.q-icon)
      color: #111 !important

.section
  margin-bottom: 2rem
  padding-top: 1.5rem
  border-top: 1px solid #e8e8e8

  h2
    color: #1a1a2e
    font-size: 1.25rem
    font-weight: 600
    margin: 0 0 1rem

.description-content
  color: #4a4a68
  line-height: 1.7
  max-height: 150px
  overflow: hidden
  position: relative

  &.expanded
    max-height: none

  &:not(.expanded)::after
    background: linear-gradient(transparent, white)
    bottom: 0
    content: ''
    height: 50px
    left: 0
    position: absolute
    right: 0

  :deep(p)
    margin: 0 0 0.75rem
    &:last-child
      margin-bottom: 0

  :deep(ul), :deep(ol)
    margin: 0 0 0.75rem
    padding-left: 1.5rem

  :deep(li)
    margin-bottom: 0.25rem

  :deep(br)
    display: block
    margin-top: 0.5rem

.details-grid
  display: grid
  gap: 1rem
  grid-template-columns: repeat(auto-fill, minmax(200px, 1fr))

.detail-item
  display: flex
  flex-direction: column
  gap: 0.25rem

.detail-label
  color: #6b6b8d
  font-size: 0.8rem
  text-transform: uppercase

.detail-value
  color: #1a1a2e
  font-size: 0.95rem

.section-header
  align-items: center
  display: flex
  justify-content: space-between
  margin-bottom: 1rem

.reviews-loading
  padding: 2rem
  text-align: center

.no-reviews
  color: #6b6b8d
  padding: 2rem
  text-align: center

  p
    margin: 0

.reviews-list
  display: flex
  flex-direction: column
  gap: 1.5rem

.review-card
  background: #f8f9fc
  border-radius: 12px
  padding: 1.25rem

.review-header
  align-items: flex-start
  display: flex
  gap: 0.75rem
  margin-bottom: 0.75rem

.review-meta
  flex: 1

.reviewer-name
  color: #1a1a2e
  font-weight: 600
  text-decoration: none

  &:hover
    text-decoration: underline

.review-rating
  align-items: center
  display: flex
  gap: 0.5rem
  margin-top: 0.25rem

.review-date
  color: #6b6b8d
  font-size: 0.8rem

.review-content
  .review-title
    color: #1a1a2e
    font-weight: 600
    margin: 0 0 0.5rem

  .review-edition
  color: #55556f
  font-size: 0.8125rem
  margin: 0 0 0.25rem

.review-text
    color: #4a4a68
    line-height: 1.6
    margin: 0

.cta-section
  background: linear-gradient(135deg, #f5f7fa 0%, #e8ecf3 100%)
  border-radius: 16px
  margin-top: 2rem
  padding: 2.5rem 1.5rem
  text-align: center

.cta-content
  max-width: 400px
  margin: 0 auto

  h3
    color: #1a1a2e
    font-size: 1.25rem
    font-weight: 600
    margin: 1rem 0 0.5rem

  p
    color: #6b6b8d
    font-size: 0.95rem
    margin: 0 0 1.5rem

.cta-buttons
  display: flex
  flex-wrap: wrap
  gap: 0.75rem
  justify-content: center

.affiliate-disclosure
  font-size: 0.7rem
  margin: 0.5rem 0 0
  opacity: 0.6
</style>
