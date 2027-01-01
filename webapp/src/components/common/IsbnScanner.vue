<template>
  <q-dialog v-model="showDialog" :maximized="$q.screen.lt.sm" no-refocus @hide="onHide" @show="startCamera">
    <q-card class="isbn-scanner column no-wrap" data-testid="isbn-scanner">
      <q-card-section class="row items-center no-wrap">
        <h2 class="scanner-title col">{{ $t('scanner.open') }}</h2>
        <q-btn v-close-popup :aria-label="$t('close')" flat icon="close" round />
      </q-card-section>

      <!-- The camera stays on behind the book, so that the next one does not ask for permission again -->
      <div v-show="!book && !cameraFailed" class="camera">
        <video ref="video" autoplay muted playsinline />
        <div class="camera-frame" />
        <q-inner-loading :showing="!isReady || isSearching" />
      </div>

      <q-card-section v-if="book" class="col scroll" data-testid="scanned-book">
        <div class="row no-wrap">
          <div class="scanned-cover"><EditionCover :book="book" /></div>
          <div class="col q-pl-md">
            <div class="scanned-title">{{ book.title }}</div>
            <div class="text-body2 text-grey-8">{{ book.authors }}</div>
            <div class="text-caption text-grey-8">{{ describeEdition(book) }}</div>
            <div v-if="mine" class="on-shelf q-mt-sm">{{ $t(isOnShelf ? 'editions.on-shelf' : 'scanner.other-cover') }}</div>
          </div>
        </div>

        <div class="column q-gutter-y-sm q-mt-md">
          <template v-if="!isOnShelf">
            <q-btn
              color="primary"
              data-testid="scanner-put-next"
              :disable="!!saving"
              :label="$t('scanner.put-next')"
              :loading="saving === 'next'"
              no-caps
              unelevated
              @click="putOnShelf('next')"
            />
            <q-btn
              color="teal-9"
              data-testid="scanner-put"
              :disable="!!saving"
              :label="$t(mine ? 'editions.use-this' : 'scanner.put')"
              :loading="saving === 'close'"
              no-caps
              outline
              @click="putOnShelf('close')"
            />
          </template>
          <q-btn color="teal-9" data-testid="scanner-next" :disable="!!saving" flat :label="$t('scanner.next')" no-caps @click="scanNext" />
        </div>
      </q-card-section>

      <q-card-section v-else>
        <p class="text-body2 text-grey-9 text-center" role="status">
          {{ $t(cameraFailed ? 'scanner.no-camera' : isReady ? 'scanner.aim' : 'scanner.starting') }}
        </p>
        <form class="row no-wrap items-start q-gutter-x-sm" @submit.prevent="findBook(isbn)">
          <q-input
            v-model="isbn"
            class="col"
            data-testid="scanner-isbn"
            dense
            :error="!!isbnError"
            :error-message="isbnError"
            :label="$t('scanner.type-isbn')"
            outlined
            @update:model-value="isbnError = ''"
          />
          <q-btn
            class="isbn-submit"
            color="primary"
            data-testid="scanner-search"
            :disable="!isbn.trim()"
            :label="$t('search.button')"
            :loading="isSearching"
            no-caps
            type="submit"
            unelevated
          />
        </form>
      </q-card-section>
    </q-card>
  </q-dialog>
</template>

<script setup lang="ts">
import EditionCover from '@/components/common/EditionCover.vue'
import type { Book } from '@/models'
import { useAuthStore, useBookStore, useUserBookStore } from '@/stores'
import { loadIsbnReader } from '@/utils/barcode'
import { describeEdition } from '@/utils/edition'
import { computed, onBeforeUnmount, ref } from 'vue'
import { useI18n } from 'vue-i18n'

const emit = defineEmits<{
  'not-found': [isbn: string]
}>()

const showDialog = defineModel<boolean>({ default: false })

const { t } = useI18n()
const authStore = useAuthStore()
const bookStore = useBookStore()
const userBookStore = useUserBookStore()

const book = ref<Book | null>(null)
const cameraFailed = ref(false)
const isReady = ref(false)
const isSearching = ref(false)
const isbn = ref('')
const isbnError = ref('')
const saving = ref<'close' | 'next' | null>(null)
const video = ref<HTMLVideoElement>()

const canvas = document.createElement('canvas')
let lastIsbn = ''
let missedIsbn = ''
let readIsbn: Awaited<ReturnType<typeof loadIsbnReader>> | null = null
let stream: MediaStream | null = null
let timer: ReturnType<typeof setTimeout> | undefined

const mine = computed(() => userBookStore.shelfEdition(book.value))
const isOnShelf = computed(() => !!book.value?.id && mine.value?.id === book.value.id)

onBeforeUnmount(stopCamera)

function startCamera() {
  book.value = null
  cameraFailed.value = false
  isbn.value = ''
  isbnError.value = ''
  lastIsbn = ''
  missedIsbn = ''
  userBookStore.loadShelf()

  // mediaDevices does not exist without https
  const camera = navigator.mediaDevices
    ? navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment', width: { ideal: 1280 }, height: { ideal: 720 } } })
    : Promise.reject(new Error('No camera'))

  camera
    .then((opened) => {
      stream = opened
      // Closed while the browser was asking for permission
      if (!showDialog.value) return stopCamera()

      video.value!.srcObject = stream
      return loadIsbnReader().then((reader) => {
        readIsbn = reader
        isReady.value = true
        scan()
      })
    })
    .catch(() => {
      stopCamera()
      cameraFailed.value = true
    })
}

function stopCamera() {
  clearTimeout(timer)
  stream?.getTracks().forEach((track) => track.stop())
  stream = null
  isReady.value = false
}

function scan() {
  clearTimeout(timer)
  const width = video.value?.videoWidth
  const height = video.value?.videoHeight
  const context = canvas.getContext('2d', { willReadFrequently: true })
  if (!stream || !readIsbn || book.value || isSearching.value) return

  const again = () => (timer = setTimeout(scan, 150))
  if (!width || !height || !context) {
    again()
    return
  }

  canvas.width = width
  canvas.height = height
  context.drawImage(video.value!, 0, 0)
  readIsbn(context.getImageData(0, 0, width, height))
    // The book that was just read is still in front of the camera
    .then((found) => (found && found !== lastIsbn && !isSearching.value ? findBook(found) : again()))
    .catch(again)
}

function findBook(code: string) {
  const wanted = code.trim()
  if (!wanted || isSearching.value) return

  isSearching.value = true
  isbnError.value = ''
  lastIsbn = wanted
  bookStore
    .getBookByIsbn(wanted)
    .then((found) => (book.value = found))
    .catch((error) => {
      if (error.response?.status === 404) {
        missedIsbn = wanted
        showDialog.value = false
        return
      }
      isbnError.value = t(error.response?.status === 422 ? 'editions.isbn-invalid' : 'error-occurred')
    })
    .finally(() => {
      isSearching.value = false
      scan()
    })
}

function putOnShelf(then: 'close' | 'next') {
  if (!book.value) return
  if (!authStore.isAuthenticated) {
    authStore.openAuthModal('login')
    return
  }

  const other = mine.value
  const scanned = book.value
  saving.value = then
  const saved: Promise<unknown> = other
    ? bookStore.postExternalBook(scanned).then(({ id }) => userBookStore.replaceUserBook(other.id, id))
    : userBookStore.postUserBooks(scanned)

  saved
    .then(() => {
      if (then === 'next') scanNext()
      else showDialog.value = false
    })
    .catch(() => undefined) // The stores tell what went wrong
    .finally(() => (saving.value = null))
}

function scanNext() {
  book.value = null
  isbn.value = ''
  scan()
}

function onHide() {
  stopCamera()
  // After the dialog is gone, so that the search field can take the focus
  if (missedIsbn) emit('not-found', missedIsbn)
}
</script>

<style scoped lang="sass">
.isbn-scanner
  width: 440px

.scanner-title
  font-size: 1.25rem
  font-weight: 600
  line-height: 1.3
  margin: 0

.camera
  aspect-ratio: 4 / 3
  background: #111
  flex: 0 0 auto
  overflow: hidden
  position: relative
  video
    display: block
    height: 100%
    object-fit: cover
    width: 100%
  @media (max-width: $breakpoint-xs-max)
    aspect-ratio: auto
    flex: 1 1 auto
    min-height: 0

.camera-frame
  border: 3px solid #fff
  border-radius: 12px
  box-shadow: 0 0 0 100vmax rgba(0, 0, 0, 0.35)
  height: 30%
  left: 12%
  min-height: 110px
  position: absolute
  right: 12%
  top: 35%

.scanned-cover
  flex: 0 0 96px

.scanned-title
  font-size: 1.0625rem
  font-weight: 600
  line-height: 1.3

.on-shelf
  color: #1b5e20
  font-size: 0.875rem
  font-weight: 600

.isbn-submit
  min-height: 40px
</style>
