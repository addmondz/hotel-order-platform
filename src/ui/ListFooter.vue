<script setup>
import { onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { intlLocale, t } from '../i18n'

// Phone list footer: infinite scroll (prefetch ~600px before the end). While the next page
// loads a small spinner row says "Memuat…"; when it arrives a short "10 data baru dimuat"
// note confirms it, and the end of the list says "Semua data sudah dimuat".
// A Load more button stays as the fallback (no IntersectionObserver, or after an error).
// `hasMore` comes from usePaged (server offset < total and the last page wasn't empty);
// without it the footer falls back to count < total.
const props = defineProps({ count: Number, total: Number, loading: Boolean, error: String, hasMore: { type: Boolean, default: undefined }, appended: { type: Number, default: 0 } })
const more = () => (props.hasMore === undefined ? props.count < props.total : props.hasMore)
const emit = defineEmits(['more'])
const sentinel = ref(null)
const observing = ref(false)
const arrived = ref('')
let observer = null
let arrivedTimer = 0
const fmt = n => Number(n).toLocaleString(intlLocale())
onMounted(() => {
  if (!('IntersectionObserver' in window)) return
  observing.value = true
  observer = new IntersectionObserver(entries => {
    if (entries.some(e => e.isIntersecting) && !props.loading && !props.error && more()) emit('more')
  }, { rootMargin: '0px 0px 600px 0px' })
  if (sentinel.value) observer.observe(sentinel.value)
})
// Re-check after each page arrives, in case the list is still shorter than the screen.
watch(() => [props.count, props.loading], ([count, loading], [before, wasLoading] = []) => {
  if (wasLoading && !loading && count > before && props.appended > 0) {
    arrived.value = t('{n} more loaded', { n: fmt(props.appended) })
    clearTimeout(arrivedTimer)
    arrivedTimer = setTimeout(() => { arrived.value = '' }, 2500)
  }
  if (!observer || !sentinel.value) return
  observer.unobserve(sentinel.value)
  observer.observe(sentinel.value)
})
onBeforeUnmount(() => { observer?.disconnect(); clearTimeout(arrivedTimer) })
</script>

<template>
  <div class="list-foot mobile-only">
    <p v-if="loading && count" class="list-loading" role="status"><span class="spin" aria-hidden="true"></span>{{ t('Loading…') }}</p>
    <p v-else-if="arrived" class="list-arrived" role="status">{{ arrived }}</p>
    <p v-if="total" class="list-foot-count" aria-live="polite">{{ t('Showing {shown} of {total}', { shown: fmt(count), total: fmt(total) }) }}</p>
    <div v-if="error" class="alert error inline-retry" role="alert">{{ error }} <button class="text-button" type="button" @click="emit('more')">{{ t('Try again') }}</button></div>
    <button v-else-if="more() && !observing" class="secondary block load-more" type="button" :disabled="loading" @click="emit('more')">{{ loading ? t('Loading…') : t('Load more') }}</button>
    <p v-else-if="!more() && total > 0" class="list-end">{{ t('All data has been loaded') }}</p>
    <div ref="sentinel" class="list-sentinel" aria-hidden="true"></div>
  </div>
</template>
