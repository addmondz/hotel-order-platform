<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import Icon from './Icon.vue'
import { publicApi } from './api'
import { quantity, zoned } from './format'
import { intlLocale, t } from './i18n'

// Public packing page, /o/<token> (SPEC §3). No sign in, no prices, no share controls:
// anyone with the link sees the hotel and its items and ticks lines as packed. Ticks are
// optimistic (reverted with an alert when the save fails) and the list re-syncs every 10s
// while the page is visible. The server moves an invoiced order to Packed when every
// line is ticked, and back when one is unticked.
const token = window.location.pathname.replace(/\/+$/, '').split('/').pop()
const order = ref(null)
const gone = ref('')   // '' | 'invalid' (404) | 'inactive' (410) | 'limited' (429)
const fetchedAt = ref(null)
const loadError = ref('')
const loading = ref(true)
const pending = ref(new Set())
const failed = ref(null)
const changedByOthers = ref(false)
const filter = ref('all')
let timer = 0

const items = computed(() => order.value?.items ?? [])
const packed = computed(() => items.value.filter(i => i.packed).length)
const left = computed(() => items.value.length - packed.value)
const percent = computed(() => items.value.length ? Math.round(100 * packed.value / items.value.length) : 0)
const shown = computed(() => filter.value === 'todo' ? items.value.filter(i => !i.packed) : filter.value === 'done' ? items.value.filter(i => i.packed) : items.value)
const updated = computed(() => fetchedAt.value ? zoned(intlLocale(), { hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).format(fetchedAt.value) : '')
const filters = computed(() => [
  { key: 'all', label: t('All'), n: items.value.length },
  { key: 'todo', label: t('To pack'), n: left.value },
  { key: 'done', label: t('Packed'), n: packed.value },
])
const url = (suffix = '') => '/public/orders/' + encodeURIComponent(token) + suffix

// Keep local state for lines with a save in flight; take the server's for the rest.
function merge(next, { notice = false } = {}) {
  const before = new Map(items.value.map(i => [i.position, i.packed]))
  let changed = false
  next.items = next.items.map(i => {
    if (pending.value.has(i.position)) return { ...i, packed: before.get(i.position) ?? i.packed }
    if (before.has(i.position) && before.get(i.position) !== i.packed) changed = true
    return i
  })
  if (notice && changed) changedByOthers.value = true
  order.value = next
}
async function load({ quiet = false } = {}) {
  if (!quiet) { loading.value = true; loadError.value = '' }
  try {
    const next = await publicApi(url())
    gone.value = ''
    loadError.value = ''
    merge(next, { notice: quiet && !!order.value })
    fetchedAt.value = new Date()
    document.title = t('Packing list') + ' · ' + next.hotel
    if (!timer) startPolling()
  } catch (e) {
    if (e.status === 404 || e.status === 410 || e.status === 429) {
      gone.value = e.status === 429 ? 'limited' : (e.status === 410 ? 'inactive' : 'invalid')
      order.value = null
      stopPolling()
    }
    else if (!quiet) loadError.value = t('The packing list could not be loaded. Check your internet connection.')
  } finally {
    if (!quiet) loading.value = false
  }
}
async function toggle(item, value) {
  if (!order.value || order.value.readOnly || pending.value.has(item.position)) return
  failed.value = null
  item.packed = value
  pending.value = new Set([...pending.value, item.position])
  try {
    const next = await publicApi(url('/items/' + item.position + '/pack'), 'POST', { packed: value, productName: item.productName, unit: item.unit, quantity: item.quantity })
    pending.value.delete(item.position)
    pending.value = new Set(pending.value)
    merge(next)
  } catch (e) {
    pending.value.delete(item.position)
    pending.value = new Set(pending.value)
    item.packed = !value
    if (e.status === 404 || e.status === 410 || e.status === 429) { gone.value = e.status === 429 ? 'limited' : (e.status === 410 ? 'inactive' : 'invalid'); order.value = null; stopPolling(); return }
    failed.value = { item, value, message: [409, 429].includes(e.status) ? e.message : '' }
    if (e.status === 409) load({ quiet: true })
  }
}
function retry() {
  const f = failed.value
  if (!f) return
  const item = items.value.find(i => i.position === f.item.position)
  failed.value = null
  if (item) toggle(item, f.value)
}
function startPolling() {
  stopPolling()
  timer = setInterval(() => { if (document.visibilityState === 'visible' && !pending.value.size && !gone.value) load({ quiet: true }) }, 10000)
}
function stopPolling() { clearInterval(timer); timer = 0 }
function onVisible() { if (document.visibilityState === 'visible' && order.value) load({ quiet: true }) }
onMounted(async () => {
  await load()
  document.addEventListener('visibilitychange', onVisible)
})
onBeforeUnmount(() => { stopPolling(); document.removeEventListener('visibilitychange', onVisible) })
</script>

<template>
  <div class="sh">
    <main v-if="gone" class="sh-gone">
      <span class="sh-gone-ic"><Icon name="lock" :size="34" /></span>
      <h1>{{ gone === 'invalid' ? t('This link is no longer valid') : t('This link is not active') }}</h1>
      <p v-if="gone === 'limited'">{{ t('Too many requests, try again shortly.') }}</p>
      <p v-else-if="gone === 'inactive'">{{ t('The order is closed or the link has expired. Ask your supplier for a new link.') }}</p>
      <p v-else>{{ t('Ask your supplier for a new link.') }}</p>
    </main>
    <template v-else>
      <header class="sh-top">
        <p class="sh-brand"><span class="sh-logo" aria-hidden="true">OD</span>{{ t('Packing list') }} · OrderDesk</p>
        <template v-if="order">
          <h1 class="sh-title">{{ order.hotel }}</h1>
          <p class="sh-sub">{{ t('Order {code}', { code: order.code }) }} · {{ t('{n} kinds of items', { n: items.length }) }}</p>
          <div class="sh-prog">
            <p class="t"><b role="status">{{ t('{done}/{total} packed', { done: packed, total: items.length }) }}</b><span>{{ left ? t('{n} to go', { n: left }) : '' }}</span></p>
            <div class="bar" role="progressbar" :aria-valuenow="packed" aria-valuemin="0" :aria-valuemax="items.length" :aria-label="t('Packed items')"><i :style="{ width: percent + '%' }"></i></div>
          </div>
          <p v-if="!order.readOnly" class="sh-note">{{ t('Anyone with this link can tick items. There are no prices on this page.') }}</p>
        </template>
        <h1 v-else class="sh-title">{{ t('Packing list') }}</h1>
      </header>

      <main class="sh-body" :aria-busy="loading">
        <div v-if="loadError" class="alert error sh-alert" role="alert">{{ loadError }} <button class="text-button" type="button" @click="load()"><Icon name="refresh" :size="18" /> {{ t('Try again') }}</button></div>
        <ul v-if="loading && !order" class="pk" aria-hidden="true"><li v-for="n in 5" :key="n" class="pk-sk"><span class="sk w60"></span><span class="sk w30"></span></li></ul>
        <template v-if="order">
          <p v-if="!items.length" class="hint">{{ t('This order has no items.') }}</p>
          <div v-else-if="!left && !order.readOnly" class="alert success sh-alert" role="status"><Icon name="checkCircle" :size="20" /> {{ t('Everything is packed. Thank you!') }}</div>
          <div v-if="changedByOthers" class="alert info sh-alert" role="status">{{ t('Someone else just updated the list. The view has been refreshed.') }} <button class="text-button" type="button" @click="changedByOthers = false">{{ t('Close') }}</button></div>
          <div v-if="failed" class="alert error sh-alert" role="alert">{{ failed.message || t('The change was not saved. The tick on “{name}” was put back.', { name: failed.item.productName }) }} <button class="text-button" type="button" @click="retry">{{ t('Try again') }}</button></div>
          <p v-if="order.readOnly" class="alert warn sh-alert" role="note">{{ t('This order has been shipped, so ticks can no longer be changed.') }}</p>
          <div class="sh-seg" role="group" :aria-label="t('Show')">
            <button v-for="f in filters" :key="f.key" type="button" class="chip" :aria-pressed="filter === f.key" @click="filter = f.key">{{ f.label }} <span class="c">{{ f.n }}</span></button>
          </div>
          <ul v-if="shown.length" class="pk">
            <li v-for="item in shown" :key="item.position" :class="{ done: item.packed }">
              <label>
                <input type="checkbox" :checked="item.packed" :disabled="order.readOnly" :aria-busy="pending.has(item.position)" @change="toggle(item, $event.target.checked)" />
                <span class="nm"><span class="t1">{{ item.productName }}</span><small v-if="item.sku">{{ item.sku }}</small></span>
                <span class="qt">{{ quantity(item.quantity) }}<small>{{ item.unit }}</small></span>
              </label>
            </li>
          </ul>
          <p v-else class="hint sh-empty">{{ filter === 'todo' ? t('Nothing left to pack.') : t('Nothing packed yet.') }}</p>
          <p v-if="updated" class="updated" aria-live="polite">{{ t('Updated {time}', { time: updated }) }}</p>
        </template>
      </main>
    </template>
  </div>
</template>

<style scoped>
.sh { min-height: 100vh; background: var(--page); }
.sh-top { position: sticky; top: 0; z-index: 15; padding: 10px 16px 12px; background: var(--surface); border-bottom: 1px solid var(--line); }
.sh-brand { display: flex; align-items: center; gap: 8px; margin: 0 0 6px; font-size: 12px; color: var(--muted); }
.sh-logo { display: grid; place-items: center; width: 24px; height: 24px; border-radius: var(--r-xs); background: var(--brand); color: #fff; font-size: 11px; font-weight: 700; }
.sh-title { margin: 0; font-size: 24px; line-height: 32px; font-weight: 700; overflow-wrap: anywhere; }
.sh-sub { margin: 2px 0 0; font-size: 14px; color: var(--muted); }
.sh-prog { margin-top: 12px; }
.sh-prog .t { display: flex; justify-content: space-between; align-items: baseline; gap: 8px; margin: 0; font-size: 14px; color: var(--muted); }
.sh-prog .t b { font-size: 18px; line-height: 24px; color: var(--text); font-variant-numeric: tabular-nums; }
.bar { height: 8px; margin-top: 8px; border-radius: var(--r-xs); background: var(--group-2); overflow: hidden; }
.bar > i { display: block; height: 100%; background: var(--brand); border-radius: var(--r-xs); transition: width .2s; }
:root[data-theme="dark"] .bar > i { background: #5cc2ab; }
.sh-note { display: none; }
.sh-body { padding: 0 16px 24px; }
.sh-alert { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin: 12px 0 0; }
.alert.info { background: var(--b-open-bg); color: var(--b-open-fg); }
.alert.warn { background: var(--b-part-bg); color: var(--b-part-fg); }
.sh-seg { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 8px; margin: 16px 0 8px; }
.sh-seg .chip { justify-content: center; min-height: 44px; border: 0; border-radius: var(--r-sm); background: var(--group); color: var(--text); font-size: 14px; font-weight: 600; }
.sh-seg .chip[aria-pressed="true"] { background: var(--text); color: var(--surface); }
.sh-seg .c { margin-left: 4px; font-size: 12px; opacity: .75; }
.pk { list-style: none; margin: 0; padding: 0; background: var(--surface); border: 1px solid var(--line); border-radius: var(--r-md); overflow: hidden; }
.pk li { border-bottom: 1px solid var(--hair); }
.pk li:last-child { border-bottom: 0; }
.pk li.done { background: var(--group); }
.pk label { display: grid; grid-template-columns: 44px minmax(0, 1fr) auto; gap: 8px; align-items: center; min-height: 64px; padding: 8px 16px 8px 8px; cursor: pointer; }
.pk label:hover { background: var(--row-hover); }
.pk input[type="checkbox"] { appearance: none; -webkit-appearance: none; width: 28px; height: 28px; margin: 0 auto; border: 2px solid var(--input); border-radius: var(--r-xs); background: var(--surface); cursor: pointer; }
.pk input[type="checkbox"]:checked { background: var(--brand) url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='white' stroke-width='3.5' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='m5 12 5 5 9-10'/%3E%3C/svg%3E") center / 20px no-repeat; border-color: var(--brand); }
.pk input[type="checkbox"]:disabled { cursor: not-allowed; opacity: .7; }
.pk .nm { font-size: 16px; line-height: 22px; font-weight: 600; overflow-wrap: anywhere; }
.pk .nm small { display: block; font-size: 12px; line-height: 16px; color: var(--muted); font-weight: 400; }
.pk .qt { font-size: 18px; line-height: 24px; font-weight: 700; font-variant-numeric: tabular-nums; white-space: nowrap; text-align: right; }
.pk .qt small { margin-left: 3px; font-size: 12px; font-weight: 600; color: var(--muted); }
.pk li.done .t1 { text-decoration: line-through; text-decoration-thickness: 1px; color: var(--muted); }
.pk li.done .qt { color: var(--muted); }
.pk-sk { display: grid; gap: 8px; padding: 16px; }
.updated { margin: 12px 0 0; font-size: 12px; line-height: 16px; color: var(--muted); text-align: center; }
.sh-empty { text-align: center; padding: 24px 0; }
.sh-gone { display: grid; justify-items: center; gap: 8px; padding: 96px 24px; text-align: center; }
.sh-gone-ic { display: grid; place-items: center; width: 72px; height: 72px; border-radius: var(--r-lg); background: var(--group); color: var(--muted); }
.sh-gone h1 { margin: 8px 0 0; font-size: 24px; }
.sh-gone p { margin: 0; color: var(--muted); }
@media (min-width: 900px) {
  .sh { display: grid; grid-template-columns: 320px minmax(0, 1fr); gap: 24px; align-items: start; max-width: 1040px; margin: 0 auto; padding: 32px 24px; }
  .sh-top { top: 24px; border: 1px solid var(--line); border-radius: var(--r-md); padding: 20px; }
  .sh-note { display: block; margin: 16px 0 0; font-size: 12px; line-height: 16px; color: var(--muted); }
  .sh-body { padding: 0; }
  .sh-seg { margin-top: 0; }
  .pk label { min-height: 56px; }
  .sh-gone { grid-column: 1 / -1; }
}
</style>
