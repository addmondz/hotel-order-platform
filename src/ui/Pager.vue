<script setup>
import { computed } from 'vue'
import { intlLocale, t } from '../i18n'
import { PER_PAGE_OPTIONS } from './usePaged'

// Desktop pager (table spec §9): "Menampilkan 1–25 dari 132" on the left, rows per page,
// then arrow-only ‹ › buttons around the page numbers (first, last, current ±1, "…" gaps).
// With a single page only the info is shown (plus the per-page select when it isn't 25,
// so a larger page size can be changed back).
const props = defineProps({ page: Number, per: Number, total: Number, loading: Boolean, label: String })
const emit = defineEmits(['go', 'per'])
const pages = computed(() => Math.max(1, Math.ceil(props.total / props.per)))
// Never "2.451–72 of 72": the range is clamped to the last page.
const shownPage = computed(() => Math.min(Math.max(1, props.page), pages.value))
const from = computed(() => (props.total ? (shownPage.value - 1) * props.per + 1 : 0))
const to = computed(() => Math.min(props.total, shownPage.value * props.per))
const fmt = n => Number(n).toLocaleString(intlLocale())
const numbers = computed(() => {
  const last = pages.value, cur = shownPage.value
  const set = new Set([1, last, cur - 1, cur, cur + 1])
  if (cur <= 2) set.add(3)
  if (cur >= last - 1) set.add(last - 2)
  const sorted = [...set].filter(n => n >= 1 && n <= last).sort((a, b) => a - b)
  const out = []
  sorted.forEach((n, i) => {
    const gap = i ? n - sorted[i - 1] : 1
    if (gap === 2) out.push(n - 1) // never hide a single page behind "…"
    else if (gap > 2) out.push('…' + n)
    out.push(n)
  })
  return out
})
const showPer = computed(() => pages.value > 1 || props.per !== PER_PAGE_OPTIONS[0])
</script>

<template>
  <nav class="pager desktop-only" :aria-label="label || t('Pages')">
    <p class="pager-info" aria-live="polite">{{ t('Showing {from}–{to} of {total}', { from: fmt(from), to: fmt(to), total: fmt(total) }) }}</p>
    <label v-if="showPer" class="pager-per"><span class="lbl-long">{{ t('Rows per page') }}</span><span class="lbl-short" aria-hidden="true">{{ t('Per page') }}</span>
      <select :value="per" :disabled="loading" :aria-label="t('Rows per page')" @change="emit('per', Number($event.target.value))">
        <option v-for="n in PER_PAGE_OPTIONS" :key="n" :value="n">{{ n }}</option>
      </select>
    </label>
    <ul v-if="pages > 1" class="pager-pages">
      <li><button type="button" class="pg arrow" :aria-label="t('Previous page')" :disabled="loading || shownPage <= 1" @click="emit('go', shownPage - 1)"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="m15 18-6-6 6-6" /></svg></button></li>
      <li v-for="n in numbers" :key="n">
        <span v-if="typeof n === 'string'" class="pg-gap" aria-hidden="true">…</span>
        <button v-else type="button" class="pg num" :class="{ current: n === shownPage }" :aria-current="n === shownPage ? 'page' : undefined" :aria-label="t('Page {n}', { n })" :disabled="loading && n !== shownPage" @click="n !== shownPage && emit('go', n)">{{ n }}</button>
      </li>
      <li><button type="button" class="pg arrow" :aria-label="t('Next page')" :disabled="loading || shownPage >= pages" @click="emit('go', shownPage + 1)"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="m9 18 6-6-6-6" /></svg></button></li>
    </ul>
  </nav>
</template>
