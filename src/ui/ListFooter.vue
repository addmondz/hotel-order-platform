<script setup>
import { onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { intlLocale, t } from '../i18n'

// Phone list footer: infinite scroll (prefetch ~600px before the end), 3 skeleton
// rows while loading, a Load more fallback, inline retry, and "That's everything".
// `hasMore` comes from usePaged (server offset < total and the last page wasn't empty);
// without it the footer falls back to count < total.
const props = defineProps({ count: Number, total: Number, loading: Boolean, error: String, hasMore: { type: Boolean, default: undefined } })
const more = () => (props.hasMore === undefined ? props.count < props.total : props.hasMore)
const emit = defineEmits(['more'])
const sentinel = ref(null)
let observer = null
const fmt = n => Number(n).toLocaleString(intlLocale())
onMounted(() => {
  if (!('IntersectionObserver' in window)) return
  observer = new IntersectionObserver(entries => {
    if (entries.some(e => e.isIntersecting) && !props.loading && !props.error && more()) emit('more')
  }, { rootMargin: '0px 0px 600px 0px' })
  if (sentinel.value) observer.observe(sentinel.value)
})
// Re-check after each page arrives, in case the list is still shorter than the screen.
watch(() => [props.count, props.loading], () => {
  if (!observer || !sentinel.value) return
  observer.unobserve(sentinel.value)
  observer.observe(sentinel.value)
})
onBeforeUnmount(() => observer?.disconnect())
</script>

<template>
  <div class="list-foot mobile-only">
    <div v-if="loading && count" class="skeleton" aria-hidden="true"><div v-for="n in 3" :key="n" class="sk-row"><span class="sk w60"></span><span class="sk w30"></span></div></div>
    <p v-if="total" class="list-foot-count" aria-live="polite">{{ t('Showing {shown} of {total}', { shown: fmt(count), total: fmt(total) }) }}</p>
    <div v-if="error" class="alert error inline-retry" role="alert">{{ error }} <button class="text-button" type="button" @click="emit('more')">{{ t('Try again') }}</button></div>
    <button v-else-if="more()" class="secondary block load-more" type="button" :disabled="loading" @click="emit('more')">{{ loading ? t('Loading…') : t('Load more') }}</button>
    <p v-else-if="total > 0" class="list-end">{{ t('That’s everything') }}</p>
    <div ref="sentinel" class="list-sentinel" aria-hidden="true"></div>
  </div>
</template>
