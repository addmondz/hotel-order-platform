<script setup>
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import Icon from '../Icon.vue'
import SearchField from '../ui/SearchField.vue'
import QtyStepper from '../ui/QtyStepper.vue'
import ListFooter from '../ui/ListFooter.vue'
import Pager from '../ui/Pager.vue'
import PortalTop from './PortalTop.vue'
import CartLines from './CartLines.vue'
import { usePaged } from '../ui/usePaged'
import { api } from '../api'
import { plural } from '../format'
import { t } from '../i18n'
import { addToCart, cart, cartCount, go, hotel, lineFor, setQuantity } from './store'

// Katalog (SPEC §1.2, Revisi 3–5): search, chips "Semua" / "Sering dipesan", product rows
// (phones: name, code · unit, a 36px + that turns into the stepper) or cards (desktop,
// "+ Tambah"), and a sticky side cart on desktop. No prices anywhere.
const emit = defineEmits(['fail'])
const search = ref('')
const frequent = ref(false)
const frequentCount = ref(0)
const announce = ref('')
let quiet = false
const list = usePaged(async ({ limit, offset }) => {
  const q = new URLSearchParams({ limit, offset })
  if (search.value.trim()) q.set('q', search.value.trim())
  if (frequent.value) q.set('frequent', '1')
  const data = await api('/portal/catalog?' + q)
  frequentCount.value = data?.frequentCount ?? 0
  return data
}, {
  filters: {
    get: () => ({ q: search.value, filter: frequent.value ? 'frequent' : '' }),
    set: v => {
      quiet = true
      if ('q' in v) search.value = String(v.q ?? '').slice(0, 100)
      if ('filter' in v) frequent.value = v.filter === 'frequent'
      nextTick(() => { quiet = false })
    },
  },
})
// Every product + unit is its own entry (one unit per product in practice).
const entries = computed(() => list.items.value.flatMap(p => (p.units ?? []).map(u => ({ product: p, unit: u.unit, key: p.id + '|' + u.unit }))))
const meta = e => [e.product.sku, e.unit].filter(Boolean).join(' · ')
function add(e) {
  addToCart(e.product, e.unit)
  announce.value = t('{name} added to the cart', { name: e.product.name })
}
const guard = p => p?.catch?.(e => emit('fail', e))
onMounted(() => guard(list.start()))
let timer = 0
watch(search, () => { if (quiet) return; clearTimeout(timer); timer = setTimeout(() => guard(list.reload({ push: true })), 300) })
watch(frequent, () => { if (!quiet) guard(list.reload({ push: true })) })
defineExpose({ reload: () => guard(list.start({ reset: true })) })
</script>

<template>
  <PortalTop :title="t('Catalog')" :sub="hotel?.name" />
  <div class="pt-pad pt-cols">
    <section :aria-busy="list.loading.value">
      <h1 class="pt-page-title">{{ t('Catalog') }}</h1>
      <div class="pt-search"><SearchField v-model="search" :label="t('Search products')" :placeholder="t('Search name or product code')" /></div>
      <div class="pt-chips" role="group" :aria-label="t('Filter products')">
        <button class="pt-chip" type="button" :aria-pressed="!frequent" @click="frequent = false">{{ t('All') }}</button>
        <button v-if="frequentCount || frequent" class="pt-chip" type="button" :aria-pressed="frequent" @click="frequent = true">{{ t('Often ordered') }}</button>
      </div>
      <p v-if="list.loaded.value" class="pt-count">{{ plural(list.total.value, 'product') }}</p>
      <div v-if="list.error.value && !list.items.value.length" class="alert error" role="alert">{{ t('The catalog could not be loaded. Check your internet connection.') }} <button class="pt-btn primary" type="button" @click="guard(list.reload())"><Icon name="refresh" /> {{ t('Try again') }}</button></div>
      <div v-if="list.loading.value && !list.items.value.length" aria-hidden="true"><div v-for="n in 4" :key="n" class="pt-sk"><span class="sk w60"></span><span class="sk w30"></span></div></div>
      <div v-else-if="list.loaded.value && !entries.length && !list.error.value" class="pt-empty">
        <span class="ei"><Icon name="search" :size="34" /></span>
        <h2>{{ t('No matching products') }}</h2>
        <p>{{ search ? t('Try another name or product code.') : t('Your supplier has not added products yet.') }}</p>
        <button v-if="search || frequent" class="pt-btn" type="button" @click="search = ''; frequent = false">{{ t('Clear search') }}</button>
      </div>
      <!-- phones -->
      <ul class="pt-plist">
        <li v-for="e in entries" :key="e.key" class="pt-prow">
          <div><div class="pt-pname" :title="e.product.name">{{ e.product.name }}</div><div class="pt-pmeta">{{ meta(e) }}</div></div>
          <div class="pt-pact">
            <QtyStepper v-if="lineFor(e.product.id, e.unit)" size="lg" :label="e.product.name + ' (' + e.unit + ')'" :model-value="lineFor(e.product.id, e.unit).quantity" @update:model-value="setQuantity(lineFor(e.product.id, e.unit), $event)" />
            <button v-else class="pt-add" type="button" :aria-label="t('Add {name} to the cart', { name: e.product.name })" @click="add(e)"><Icon name="plus" :size="20" /><span class="lbl">{{ t('Add') }}</span></button>
          </div>
        </li>
      </ul>
      <!-- desktop -->
      <ul class="pt-pgrid">
        <li v-for="e in entries" :key="e.key" class="pt-pcard">
          <div><div class="pt-pname" :title="e.product.name">{{ e.product.name }}</div><div class="pt-pmeta">{{ meta(e) }}</div></div>
          <div class="act">
            <QtyStepper v-if="lineFor(e.product.id, e.unit)" size="lg" :label="e.product.name + ' (' + e.unit + ')'" :model-value="lineFor(e.product.id, e.unit).quantity" @update:model-value="setQuantity(lineFor(e.product.id, e.unit), $event)" />
            <button v-else class="pt-add" type="button" :aria-label="t('Add {name} to the cart', { name: e.product.name })" @click="add(e)"><Icon name="plus" :size="20" /><span class="lbl">{{ t('Add') }}</span></button>
          </div>
        </li>
      </ul>
      <ListFooter v-if="list.items.value.length" :count="list.items.value.length" :total="list.total.value" :loading="list.loading.value" :error="list.error.value" :has-more="list.hasMore.value" :appended="list.appended.value" @more="guard(list.more())" />
      <Pager v-if="list.total.value" :page="list.page.value" :per="list.per.value" :total="list.total.value" :loading="list.loading.value" :label="t('Product pages')" @go="n => guard(list.goTo(n))" />
      <p class="sr-only" aria-live="polite">{{ announce }}</p>
    </section>
    <aside class="pt-side pt-d-only" :aria-label="t('Cart')">
      <div class="pt-card pt-cart">
        <header><div><h2>{{ t('Cart ({n} items)', { n: cartCount }) }}</h2><small v-if="hotel">{{ t('For {hotel}', { hotel: hotel.name }) }}</small></div></header>
        <CartLines v-if="cart.length" />
        <p v-else class="pt-card-body hint">{{ t('Your cart is empty. Add products from the catalog.') }}</p>
        <div class="pt-card-body"><button class="pt-btn primary block" type="button" :disabled="!cart.length" @click="go('/customer/cart')">{{ t('View cart') }}</button>
          <p class="hint" style="text-align:center">{{ t('Quantities are confirmed by the supplier before the invoice is issued.') }}</p></div>
      </div>
    </aside>
  </div>
  <div v-if="cart.length" class="pt-float pt-m-only">
    <div class="pt-cartbar"><div><b>{{ plural(cartCount, 'item') }}</b><small>{{ t('in the cart') }}</small></div>
      <button class="pt-btn" type="button" @click="go('/customer/cart')">{{ t('View cart') }} <Icon name="arrow" :size="18" /></button></div>
  </div>
</template>
