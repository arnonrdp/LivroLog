<template>
  <div class="edition-cover">
    <img v-if="book.thumbnail && !failed" alt="" loading="lazy" :src="book.thumbnail" @error="failed = true" />
    <BookCoverPlaceholder v-else :title="book.title" />
  </div>
</template>

<script setup lang="ts">
import BookCoverPlaceholder from '@/components/common/BookCoverPlaceholder.vue'
import type { Book } from '@/models'
import { ref, watch } from 'vue'

const props = defineProps<{
  book: Pick<Book, 'thumbnail' | 'title'>
}>()

const failed = ref(false)

watch(
  () => props.book.thumbnail,
  () => (failed.value = false)
)
</script>

<style scoped lang="sass">
.edition-cover
  aspect-ratio: 2 / 3
  background: #f0f0f0
  border-radius: 6px
  box-shadow: 0 2px 8px rgba(0, 0, 0, 0.18)
  overflow: hidden
  width: 100%
  img
    display: block
    height: 100%
    object-fit: cover
    width: 100%
  :deep(.book-placeholder)
    height: 100%
    width: 100%
</style>
