<template>
  <div>
    <div :class="['content', { expanded: isExpanded || !isLong }]" v-html="html"></div>
    <q-btn
      v-if="isLong"
      class="q-mt-sm"
      color="primary"
      dense
      flat
      :label="$t(isExpanded ? 'book.see-less' : 'book.see-more')"
      no-caps
      @click="isExpanded = !isExpanded"
    />
  </div>
</template>

<script setup lang="ts">
import DOMPurify from 'dompurify'
import { computed, ref, watch } from 'vue'

const props = defineProps<{ description: string }>()

const isExpanded = ref(false)

// The sources send HTML, plain text with line breaks, or both
const html = computed(() => DOMPurify.sanitize(props.description.replace(/\n/g, '<br>')))
const isLong = computed(() => props.description.length > 300)

watch(
  () => props.description,
  () => (isExpanded.value = false)
)
</script>

<style scoped lang="sass">
.content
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
</style>
