<template>
  <q-dialog v-model="isOpen">
    <q-card style="max-width: 95vw; width: 500px">
      <q-card-section class="row items-center q-pb-none">
        <div class="text-h6">{{ $t(pasted ? 'paste-list.title' : fromSkoob ? 'skoob.import-title' : 'import-goodreads-title') }}</div>
        <q-space />
        <q-btn v-close-popup dense flat icon="close" round />
      </q-card-section>

      <q-card-section>
        <!-- Instructions -->
        <div v-if="!current && !fromSkoob && !pasted" class="q-mb-md">
          <p class="text-body2 q-mb-sm">{{ $t('import-goodreads-instructions') }}</p>

          <!-- Step-by-step with visual guide -->
          <div class="instruction-steps q-mb-md">
            <div class="step-item">
              <div class="step-number">1</div>
              <div class="step-content">
                <div class="text-body2 text-weight-medium">{{ $t('import-step-1-title') }}</div>
                <div class="text-caption text-grey-7">{{ $t('import-step-1-desc') }}</div>
                <q-btn
                  class="q-mt-sm"
                  color="primary"
                  dense
                  flat
                  icon-right="open_in_new"
                  label="goodreads.com/review/import"
                  size="sm"
                  @click="openGoodReadsExport"
                />
              </div>
            </div>

            <div class="step-item">
              <div class="step-number">2</div>
              <div class="step-content">
                <div class="text-body2 text-weight-medium">{{ $t('import-step-2-title') }}</div>
                <div class="text-caption text-grey-7">{{ $t('import-step-2-desc') }}</div>
              </div>
            </div>

            <div class="step-item">
              <div class="step-number">3</div>
              <div class="step-content">
                <div class="text-body2 text-weight-medium">{{ $t('import-step-3-title') }}</div>
                <div class="text-caption text-grey-7">{{ $t('import-step-3-desc') }}</div>
              </div>
            </div>
          </div>

          <q-banner class="bg-info text-white" dense rounded>
            <template #avatar>
              <q-icon name="info" />
            </template>
            {{ $t('import-note') }}
          </q-banner>
        </div>

        <!-- Import Progress -->
        <div v-if="current?.active" aria-live="polite" class="q-pa-md text-center">
          <div class="text-h6 q-mb-md">{{ $t(isPreparing ? 'import-preparing' : 'import-in-progress') }}</div>
          <q-linear-progress
            :aria-label="$t(isPreparing ? 'import-preparing' : 'import-in-progress')"
            color="primary"
            :indeterminate="isPreparing"
            rounded
            size="12px"
            :value="current.processed / current.total"
          />
          <div class="q-mt-sm">
            {{ isPreparing ? $t('import-preparing-desc') : $t('import-progress', { processed: current.processed, total: current.total }) }}
          </div>
          <p v-if="current.paused" class="q-mb-none q-mt-md text-body1">{{ $t('import-paused', current.waiting) }}</p>
          <template v-else>
            <p v-if="current.waiting > 0" class="q-mb-none q-mt-md text-body2">{{ $t('import-waiting', { count: current.waiting }) }}</p>
            <p class="q-mt-md text-body2 text-grey-7">{{ $t('import-keeps-running') }}</p>
          </template>
        </div>

        <!-- Import Results -->
        <div v-else-if="current">
          <div class="text-center q-pa-md">
            <q-icon color="positive" name="check_circle" size="60px" />

            <div class="text-h6 q-mt-md">{{ $t('import-completed') }}</div>

            <!-- Statistics -->
            <div class="q-mt-lg">
              <q-list bordered class="rounded-borders text-left">
                <q-item>
                  <q-item-section avatar>
                    <q-icon color="positive" name="check_circle" />
                  </q-item-section>
                  <q-item-section>
                    <q-item-label>{{ $t('import-result.imported', current.imported) }}</q-item-label>
                  </q-item-section>
                </q-item>
                <q-item v-if="current.other_editions?.length">
                  <q-item-section avatar>
                    <q-icon color="warning" name="library_books" />
                  </q-item-section>
                  <q-item-section>
                    <q-item-label>{{ $t('import-result.other-editions', current.other_editions.length) }}</q-item-label>
                    <ul class="failed-titles q-mb-none q-mt-xs q-pl-md text-caption text-left">
                      <li v-for="(title, index) in current.other_editions" :key="index">{{ title }}</li>
                    </ul>
                  </q-item-section>
                </q-item>
                <q-item v-if="current.skipped > 0">
                  <q-item-section avatar>
                    <q-icon color="warning" name="info" />
                  </q-item-section>
                  <q-item-section>
                    <q-item-label>{{ $t('import-result.skipped', current.skipped) }}</q-item-label>
                  </q-item-section>
                </q-item>
                <q-item v-if="current.failed > 0">
                  <q-item-section avatar>
                    <q-icon :color="pasted ? 'warning' : 'negative'" :name="pasted ? 'help' : 'error'" />
                  </q-item-section>
                  <q-item-section>
                    <q-item-label>{{ $t(pasted ? 'paste-list.unresolved' : 'import-result.failed', current.failed) }}</q-item-label>
                    <ul v-if="current.failed_titles" class="failed-titles q-mb-none q-mt-xs q-pl-md text-caption text-left">
                      <li v-for="(title, index) in current.failed_titles" :key="index">{{ failedTitle(title) }}</li>
                    </ul>
                  </q-item-section>
                </q-item>
              </q-list>
            </div>

            <div class="column q-gutter-sm q-mt-md">
              <q-btn
                v-if="pasted && current.failed > 0"
                color="primary"
                :label="$t('paste-list.resolve')"
                no-caps
                unelevated
                @click="isOpen = false"
              />
              <q-btn v-else color="primary" :label="$t('close')" unelevated @click="isOpen = false" />
              <q-btn v-if="$route.path !== '/home'" color="primary" flat :label="$t('paste-list.see-shelf')" no-caps to="/home" />
            </div>
          </div>
        </div>

        <!-- File Upload, also while an import waits for tomorrow -->
        <div v-if="(!current || current.paused) && !pasted">
          <q-file
            v-model="selectedFile"
            accept=".csv"
            clearable
            filled
            :hint="$t('max-file-size')"
            :label="$t('select-csv-file')"
            max-file-size="10485760"
            @rejected="onFileRejected"
          >
            <template #prepend>
              <q-icon name="attach_file" />
            </template>
          </q-file>

          <q-btn
            class="q-mt-md full-width"
            color="primary"
            :disable="!selectedFile || importStore.isLoading"
            :label="$t('start-import')"
            :loading="importStore.isLoading"
            unelevated
            @click="startImport"
          />
        </div>
      </q-card-section>
    </q-card>
  </q-dialog>
</template>

<script setup lang="ts">
import { useGoodReadsImportStore } from '@/stores'
import { useQuasar } from 'quasar'
import { computed, onUnmounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'

const props = defineProps<{
  modelValue: boolean
  fromSkoob?: boolean // /skoob has its own steps
  pasted?: boolean // a list pasted in PasteBookList, which has its own field
}>()

const emit = defineEmits<{
  'update:modelValue': [value: boolean]
}>()

const $q = useQuasar()
const { t } = useI18n()
const importStore = useGoodReadsImportStore()

const selectedFile = ref<File | null>(null)

const current = computed(() => importStore.current)
// The queue is read once a minute, so at first nothing moves
const isPreparing = computed(() => !!current.value && current.value.processed === 0 && current.value.waiting === 0)
const isOpen = computed({
  get: () => props.modelValue,
  set: (value) => emit('update:modelValue', value)
})

watch(
  isOpen,
  (open, wasOpen) => {
    if (open) {
      importStore.setWatched(true)
      importStore.getGoodReadsImportsLatest()
    } else if (wasOpen) {
      selectedFile.value = null
      importStore.setWatched(false)
      importStore.dismiss()
    }
  },
  { immediate: true }
)

// Leaving the page also closes the window
onUnmounted(() => isOpen.value && importStore.setWatched(false))

function onFileRejected() {
  $q.notify({
    type: 'negative',
    message: t('file-too-large'),
    position: 'top'
  })
}

// The API sends '#12' for a line that has no title
function failedTitle(title: string) {
  return /^#\d+$/.test(title) ? t('import-line-without-title', { line: title.slice(1) }) : title
}

function startImport() {
  if (!selectedFile.value) return

  importStore.postGoodReadsImports(selectedFile.value).then((started) => {
    if (started) selectedFile.value = null
  })
}

function openGoodReadsExport() {
  window.open('https://www.goodreads.com/review/import', '_blank')
}
</script>

<style scoped lang="sass">
.failed-titles
  max-height: 160px
  overflow-y: auto

.instruction-steps
  .step-item
    display: flex
    gap: 1rem
    margin-bottom: 1.5rem

    &:last-child
      margin-bottom: 0

  .step-number
    flex-shrink: 0
    width: 32px
    height: 32px
    background: $primary
    color: white
    border-radius: 50%
    display: flex
    align-items: center
    justify-content: center
    font-weight: bold
    font-size: 1rem

  .step-content
    flex: 1
    padding-top: 0.25rem
</style>
