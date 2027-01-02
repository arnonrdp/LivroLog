<template>
  <div class="q-col-gutter-sm q-my-sm row text-center">
    <div v-for="stat in stats" :key="stat.label" class="col-4">
      <q-card bordered class="full-height q-pa-sm" flat>
        <div class="text-h5">{{ stat.value ?? '–' }}</div>
        <div class="text-caption text-grey-8">{{ stat.label }}</div>
      </q-card>
    </div>
  </div>

  <q-markup-table v-if="data" bordered class="q-mb-md" dense flat wrap-cells>
    <caption class="q-pa-sm text-left text-subtitle2">
      {{ $t('admin.weeks') }}
    </caption>
    <thead>
      <tr>
        <th class="text-left" scope="col">{{ $t('admin.week-of') }}</th>
        <th class="text-right" scope="col">{{ $t('admin.new-accounts') }}</th>
        <th class="text-right" scope="col">{{ $t('admin.finished-imports') }}</th>
        <th class="text-right" scope="col">{{ $t('admin.books-on-shelves') }}</th>
      </tr>
    </thead>
    <tbody>
      <tr v-for="week in data.weeks" :key="week.week">
        <td class="text-left">{{ formatWeek(week.week) }}</td>
        <td class="text-right">{{ week.accounts }}</td>
        <td class="text-right">{{ week.imports }}</td>
        <td class="text-right">{{ week.books }}</td>
      </tr>
    </tbody>
  </q-markup-table>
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
  weeks: { week: string; accounts: number; imports: number; books: number }[]
}

const $q = useQuasar()
const { locale, t } = useI18n()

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

// A date without an hour: in UTC, or Brazil would read the day before
function formatWeek(monday: string) {
  return new Date(monday).toLocaleDateString(locale.value, { day: '2-digit', month: '2-digit', timeZone: 'UTC' })
}
</script>
