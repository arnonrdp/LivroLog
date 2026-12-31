<template>
  <!-- Written for readers coming from Skoob, a Brazilian site: Portuguese whatever the interface language -->
  <q-page class="q-pa-md skoob-page" lang="pt-BR">
    <h1 class="text-h4 text-weight-medium q-mt-md q-mb-sm">{{ $t('skoob.title') }}</h1>
    <p class="text-body1">{{ $t('skoob.intro') }}</p>

    <p v-if="!authStore.isAuthenticated" class="text-grey-8">{{ $t('skoob.account-needed') }}</p>

    <!-- The way that works on the reader's device comes first -->
    <div class="column" :class="{ reverse: !$q.platform.is.mobile }">
      <section class="q-mb-xl">
        <h2 class="text-h6 q-mt-none q-mb-sm">{{ $t('skoob.list-title') }}</h2>
        <PasteBookList />
      </section>

      <section class="q-mb-xl">
        <h2 class="text-h6 q-mt-none q-mb-sm">{{ $t('skoob.computer-title') }}</h2>
        <p>{{ $t('skoob.computer-desc') }}</p>

        <div v-if="$q.platform.is.mobile" class="q-mb-md">
          <p class="q-mb-sm text-grey-8">{{ $t('skoob.on-phone') }}</p>
          <q-btn
            class="full-width"
            color="primary"
            :icon="canShare ? 'share' : 'content_copy'"
            :label="canShare ? $t('skoob.share-button') : $t('copy-link')"
            no-caps
            outline
            @click="sendLink"
          />
        </div>

        <ol class="q-pl-md text-body1">
          <li class="q-mb-md">
            <strong>{{ $t('skoob.step-1-title') }}</strong>
            <div>{{ $t('skoob.step-1-desc') }}</div>
            <q-btn
              class="q-mt-xs"
              color="primary"
              flat
              :href="EXTENSION_URL"
              icon-right="open_in_new"
              :label="$t('skoob.extension-button')"
              no-caps
              rel="noopener"
              target="_blank"
            />
          </li>
          <li v-for="step in [2, 3, 4]" :key="step" class="q-mb-md">
            <strong>{{ $t(`skoob.step-${step}-title`) }}</strong>
            <div>{{ $t(`skoob.step-${step}-desc`) }}</div>
          </li>
        </ol>

        <q-btn
          class="full-width"
          color="primary"
          icon="upload"
          :label="$t('skoob.import-button')"
          no-caps
          size="lg"
          unelevated
          @click="startImport"
        />
      </section>
    </div>

    <h2 class="text-h6 q-mt-none q-mb-sm">{{ $t('skoob.what-comes-title') }}</h2>
    <p>{{ $t('skoob.what-comes') }}</p>
    <p class="text-grey-8">{{ $t('skoob.third-party') }}</p>

    <GoodReadsImportDialog v-model="showImportDialog" from-skoob />
  </q-page>
</template>

<script setup lang="ts">
import PasteBookList from '@/components/add/PasteBookList.vue'
import GoodReadsImportDialog from '@/components/home/GoodReadsImportDialog.vue'
import { useAuthStore } from '@/stores'
import { copyToClipboard, useMeta, useQuasar } from 'quasar'
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'

const EXTENSION_URL = 'https://chromewebstore.google.com/detail/skoob-para-goodreads-e-li/opoganipadbfafmgibimagcploonelje'

const authStore = useAuthStore()
const { t } = useI18n()
const $q = useQuasar()

const canShare = typeof navigator.share === 'function'

const showImportDialog = ref(false)

useMeta(() => ({
  title: `${t('skoob.title')} | LivroLog`,
  meta: { description: { name: 'description', content: t('skoob.meta-description') } }
}))

function sendLink() {
  const url = `${window.location.origin}/skoob`

  if (canShare) {
    navigator.share({ title: t('skoob.title'), url }).catch((error) => {
      // Closing the share sheet is not a failure
      if (error.name !== 'AbortError') copyLink(url)
    })
  } else {
    copyLink(url)
  }
}

function copyLink(url: string) {
  copyToClipboard(url)
    .then(() => $q.notify({ message: t('copied'), type: 'positive' }))
    .catch(() => $q.notify({ message: t('error-occurred'), type: 'negative' }))
}

function startImport() {
  if (authStore.isAuthenticated) {
    showImportDialog.value = true
  } else {
    // Back here after signing up, not to the empty shelf
    authStore.setRedirectPath('/skoob')
    authStore.openAuthModal('register')
  }
}
</script>

<style scoped lang="sass">
.skoob-page
  margin: 0 auto
  max-width: 640px
</style>
