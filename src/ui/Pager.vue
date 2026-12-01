<script setup>
import { computed } from 'vue'
import Icon from '../Icon.vue'
import { intlLocale, t } from '../i18n'
import { PER_PAGE_OPTIONS } from './usePaged'

// Desktop pager: "Showing 1–25 of 132" on the left; Prev, page numbers and Next on the right.
const props = defineProps({ page: Number, per: Number, total: Number, loading: Boolean, label: String })
const emit = defineEmits(['go', 'per'])
const pages = computed(() => Math.max(1, Math.ceil(props.total / props.per)))
// Never "2.451–72 of 72": the range is clamped to the last page.
const shownPage = computed(() => Math.min(Math.max(1, props.page), pages.value))
const from = computed(() => (props.total ? (shownPage.value - 1) * props.per + 1 : 0))
const to = computed(() => Math.min(props.total, shownPage.value * props.per))
const fmt = n => Number(n).toLocaleString(intlLocale())
// 1 … 4 5 6 … 12
const numbers = computed(() => {
  const last = pages.value, cur = props.page
  const set = new Set([1, last, cur - 1, cur, cur + 1].filter(n => n >= 1 && n <= last))
  if (cur <= 3) [2, 3, 4].forEach(n => n <= last && set.add(n))
  if (cur >= last - 2) [last - 1, last - 2, last - 3].forEach(n => n >= 1 && set.add(n))
  const sorted = [...set].sort((a, b) => a - b)
  const out = []
  sorted.forEach((n, i) => { if (i && n - sorted[i - 1] > 1) out.push('…' + n); out.push(n) })
  return out
})
</script>

<template>
  <nav class="pager desktop-only" :aria-label="label || t('Pages')">
    <p class="pager-info" aria-live="polite">{{ t('Showing {from}–{to} of {total}', { from: fmt(from), to: fmt(to), total: fmt(total) }) }}</p>
    <label class="pager-per">{{ t('Rows per page') }}
      <select :value="per" :disabled="loading" @change="emit('per', Number($event.target.value))">
        <option v-for="n in PER_PAGE_OPTIONS" :key="n" :value="n">{{ n }}</option>
      </select>
    </label>
    <div class="pager-pages">
      <button type="button" class="pg" :disabled="loading || page <= 1" @click="emit('go', page - 1)"><Icon name="back" :size="18" /><span>{{ t('Previous') }}</span></button>
      <template v-for="n in numbers" :key="n">
        <span v-if="typeof n === 'string'" class="pg-gap" aria-hidden="true">…</span>
        <button v-else type="button" class="pg num" :class="{ current: n === page }" :aria-current="n === page ? 'page' : undefined" :aria-label="t('Page {n}', { n })" :disabled="loading && n !== page" @click="n !== page && emit('go', n)">{{ n }}</button>
      </template>
      <button type="button" class="pg" :disabled="loading || page >= pages" @click="emit('go', page + 1)"><span>{{ t('Next') }}</span><Icon name="arrow" :size="18" /></button>
    </div>
  </nav>
</template>
