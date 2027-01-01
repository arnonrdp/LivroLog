<template>
  <q-layout view="hHh lpR fFf">
    <TheHeader v-if="$route.path !== '/reset-password'" />
    <q-page-container>
      <RouterView v-slot="{ Component }">
        <Transition name="fade">
          <component :is="Component" />
        </Transition>
      </RouterView>
    </q-page-container>
    <AuthModal />
  </q-layout>
</template>

<script setup lang="ts">
import AuthModal from '@/components/auth/AuthModal.vue'
import TheHeader from '@/components/TheHeader.vue'
import { htmlLang } from '@/locales'
import { useMeta } from 'quasar'
import { onMounted, watchEffect } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import { useAuthStore, useGoodReadsImportStore, useUserStore } from './stores'

const userStore = useUserStore()
const authStore = useAuthStore()
const importStore = useGoodReadsImportStore()
const route = useRoute()
const router = useRouter()
const { locale, t } = useI18n({ useScope: 'global' })

// useMeta only appends, so the ones from index.html would stay as a second, generic description
document.head.querySelectorAll('meta[name="description"], meta[name="keywords"], meta[name="author"]').forEach((tag) => tag.remove())

// Only the locale-reactive tags live here. The Open Graph/Twitter defaults come
// from index.html, which already emits them with property= (useMeta emitted them
// with name=, which Facebook and WhatsApp ignore). Routes that need their own
// preview override them individually.
useMeta(() => ({
  title: 'LivroLog',
  meta: {
    description: { name: 'description', content: t('description') },
    keywords: { name: 'keywords', content: t('keywords') },
    author: { name: 'author', content: 'Arnon Rodrigues' }
  }
}))

// Quasar writes lang="en-US" when it starts, whatever index.html says
watchEffect(() => {
  document.documentElement.lang = htmlLang(locale.value)
})

onMounted(() => {
  // Restore session first to get user data
  authStore.restoreSession()

  if (typeof userStore.me.locale === 'string' && userStore.me.locale) {
    locale.value = userStore.me.locale
  }

  // Who left while an import was running hears how it ended on any page; the shelf asks by itself
  router.isReady().then(() => {
    if (authStore.isAuthenticated && route.path !== '/home') importStore.getGoodReadsImportsLatest()
  })
})
</script>
