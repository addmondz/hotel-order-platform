<script setup>
import { computed, onMounted, ref } from 'vue'
import Icon from './Icon.vue'
import { api } from './api'
import { quantity, stateLabel } from './format'
import { LOCALES, locale, setLocale, t } from './i18n'

// Public packing page, /o/<token> (round 9). No sign in: anyone with the link sees the hotel
// and its items (no prices) and can tick lines as packed. When every line is ticked on an
// invoiced order the server moves it to Packed; unticking moves it back to Invoiced.
// Simple functional layout for now; the final design waits for the approved mockups.
const token = window.location.pathname.replace(/\/+$/, '').split('/').pop()
const order = ref(null)
const error = ref('')
const loading = ref(true)
const saving = ref(-1)
const packed = computed(() => (order.value?.items ?? []).filter(i => i.packed).length)

async function load() {
  loading.value = true
  error.value = ''
  try {
    order.value = await api('/public/orders/' + encodeURIComponent(token))
    document.title = order.value.hotel + ' · OrderDesk'
  } catch (e) {
    order.value = null
    error.value = e.status === 404 ? t('This link is not valid or the order no longer exists.') : e.message
  } finally {
    loading.value = false
  }
}
async function toggle(item) {
  if (saving.value !== -1 || !order.value?.packable) return
  saving.value = item.position
  error.value = ''
  try {
    order.value = await api('/public/orders/' + encodeURIComponent(token) + '/items/' + item.position + '/pack', 'POST', { packed: !item.packed, productId: item.productId, unit: item.unit })
  } catch (e) {
    error.value = e.message
    if (e.status === 409) await load()
  } finally {
    saving.value = -1
  }
}
onMounted(load)
</script>

<template>
  <main class="public-order">
    <header class="po-head">
      <span class="brand-symbol" aria-hidden="true">O</span>
      <div class="po-title">
        <h1>{{ order ? order.hotel : t('Packing list') }}</h1>
        <p v-if="order">{{ order.invoiceNumber || order.code }} · <span class="badge" :class="'b-' + order.status">{{ stateLabel(order.status) }}</span></p>
      </div>
      <select class="po-lang" :value="locale" :aria-label="t('Language')" @change="setLocale($event.target.value)">
        <option v-for="l in LOCALES" :key="l" :value="l">{{ l.toUpperCase() }}</option>
      </select>
    </header>
    <p v-if="loading && !order" class="hint" role="status">{{ t('Loading…') }}</p>
    <div v-if="error" class="alert error" role="alert">{{ error }} <button v-if="!order" class="text-button" type="button" @click="load">{{ t('Try again') }}</button></div>
    <template v-if="order">
      <p class="po-progress" role="status">{{ t('{done} of {total} packed', { done: packed, total: order.items.length }) }}</p>
      <p v-if="!order.packable" class="hint">{{ t('This order has been shipped or closed. Ticks can no longer be changed.') }}</p>
      <ul class="po-items">
        <li v-for="item in order.items" :key="item.position">
          <label class="po-item" :class="{ done: item.packed }">
            <input type="checkbox" :checked="item.packed" :disabled="!order.packable || saving !== -1" @change="toggle(item)" />
            <span class="po-name">{{ item.productName }}</span>
            <span class="po-qty">{{ quantity(item.quantity) }} {{ item.unit }}</span>
            <Icon v-if="saving === item.position" name="check" :size="16" class="po-saving" />
          </label>
        </li>
      </ul>
    </template>
  </main>
</template>

<style scoped>
.public-order { max-width: 640px; margin: 0 auto; padding: 16px; display: grid; gap: 12px; }
.po-head { display: flex; align-items: center; gap: 12px; }
.po-title { flex: 1; min-width: 0; }
.po-title h1 { margin: 0; font-size: 20px; }
.po-title p { margin: 2px 0 0; color: var(--muted); font-size: 14px; }
.po-lang { width: auto; }
.po-progress { margin: 0; font-weight: 600; }
.po-items { list-style: none; margin: 0; padding: 0; border: 1px solid var(--line); border-radius: var(--r-md); background: var(--surface); }
.po-items li + li { border-top: 1px solid var(--line); }
.po-item { display: flex; align-items: center; gap: 12px; min-height: 52px; padding: 8px 14px; margin: 0; font-weight: 400; cursor: pointer; }
.po-item input { width: 22px; height: 22px; flex: none; margin: 0; }
.po-name { flex: 1; min-width: 0; }
.po-qty { white-space: nowrap; font-variant-numeric: tabular-nums; color: var(--muted); }
.po-item.done .po-name { text-decoration: line-through; color: var(--muted); }
.po-saving { opacity: .5; }
</style>
