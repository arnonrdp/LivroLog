<template>
  <div class="q-col-gutter-sm q-my-sm row text-center">
    <div v-for="stat in stats" :key="stat.label" class="col-4">
      <q-card bordered class="full-height q-pa-sm" flat>
        <div class="text-h5">{{ stat.value ?? '–' }}</div>
        <div class="text-caption text-grey-8">{{ stat.label }}</div>
      </q-card>
    </div>
  </div>
</template>

<script setup lang="ts">
import api from '@/utils/axios'
import { useQuasar } from 'quasar'
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'

interface AdminStats {
  accounts: number
  accounts_with_5_books: number
  active_accounts: number
}

const $q = useQuasar()
const { t } = useI18n()

const data = ref<AdminStats>()

const stats = computed(() => [
  { label: t('admin.accounts'), value: data.value?.accounts },
  { label: t('admin.accounts-with-5-books'), value: data.value?.accounts_with_5_books },
  { label: t('admin.active-accounts'), value: data.value?.active_accounts }
])

onMounted(() => {
  api
    .get('/admin/stats')
    .then((response) => {
      data.value = response.data
    })
    .catch((error) => {
      $q.notify({ message: error.response?.data?.message || t('error-occurred'), type: 'negative' })
    })
})
</script>
