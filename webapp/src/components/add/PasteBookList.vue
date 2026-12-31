<template>
  <div>
    <q-form @submit.prevent="submit">
      <p class="q-mb-sm text-body2">{{ $t('paste-list.desc') }}</p>
      <q-input
        v-model="list"
        :error="tooMany"
        :error-message="$t('paste-list.too-many', { count: titles, max: MAX_LINES })"
        input-class="paste-list-input"
        :label="$t('paste-list.label')"
        outlined
        :placeholder="$t('paste-list.placeholder')"
        stack-label
        type="textarea"
      />
      <q-select v-model="status" class="q-mb-md" emit-value :label="$t('paste-list.status')" map-options :options="statuses" outlined />
      <q-btn
        class="full-width"
        color="primary"
        :disable="titles < 1 || tooMany"
        :label="titles > 0 ? $t('paste-list.submit', titles) : $t('paste-list.title')"
        :loading="importStore.isLoading"
        no-caps
        size="lg"
        type="submit"
        unelevated
      />
    </q-form>

    <section v-if="importStore.unresolved.length > 0" ref="unresolvedSection" class="q-mt-lg">
      <h3 class="q-mb-xs q-mt-none text-subtitle1 text-weight-medium">{{ $t('paste-list.unresolved', importStore.unresolved.length) }}</h3>
      <p class="q-mb-sm text-body2">{{ $t('paste-list.unresolved-desc') }}</p>
      <q-list bordered class="rounded-borders" separator>
        <UnresolvedBookItem v-for="book in importStore.unresolved" :key="book.line" :book="book" @done="remove(book)" />
      </q-list>
    </section>

    <GoodReadsImportDialog v-model="showDialog" pasted @update:model-value="onDialog" />
  </div>
</template>

<script setup lang="ts">
import GoodReadsImportDialog from '@/components/home/GoodReadsImportDialog.vue'
import type { ReadingStatus } from '@/models'
import { useAuthStore, useGoodReadsImportStore } from '@/stores'
import type { UnresolvedBook } from '@/stores/goodreadsimport'
import { SessionStorage } from 'quasar'
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute } from 'vue-router'
import UnresolvedBookItem from './UnresolvedBookItem.vue'

const MAX_LINES = 200
const DRAFT_KEY = 'pastedList'

const authStore = useAuthStore()
const importStore = useGoodReadsImportStore()
const { t } = useI18n()
const route = useRoute()

// Signing up may reload the page, and nobody types a list twice
const list = ref(SessionStorage.getItem<string>(DRAFT_KEY) ?? '')
const showDialog = ref(false)
const status = ref<ReadingStatus>('read')
const unresolvedSection = ref<globalThis.HTMLElement>()

const statuses = computed(() =>
  (['read', 'reading', 'want_to_read', 're_reading', 'on_hold', 'abandoned'] as ReadingStatus[]).map((value) => ({
    label: t(`reading-statuses.${value}`),
    value
  }))
)
const titles = computed(() => list.value.split('\n').filter((line) => /[\p{L}\p{N}]/u.test(line)).length)
const tooMany = computed(() => titles.value > MAX_LINES)

watch(list, (text) => SessionStorage.set(DRAFT_KEY, text))

function onDialog(open: boolean) {
  if (!open) unresolvedSection.value?.scrollIntoView({ behavior: 'smooth' })
}

function remove(book: UnresolvedBook) {
  importStore.setUnresolved(importStore.unresolved.filter(({ line }) => line !== book.line))
}

function submit() {
  if (!authStore.isAuthenticated) {
    authStore.setRedirectPath(route.path)
    authStore.openAuthModal('register')
    return
  }

  importStore.postGoodReadsImports({ list: list.value, reading_status: status.value }).then((started) => {
    if (started) list.value = ''
    showDialog.value = Boolean(importStore.current)
  })
}
</script>

<style lang="sass">
// Below 16px, iPhones zoom the page when the field is tapped
.paste-list-input
  font-size: 16px
  line-height: 1.5
  min-height: 9rem
</style>
