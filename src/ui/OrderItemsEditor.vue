<script setup>
import { ref } from 'vue'
import Icon from '../Icon.vue'
import MoneyInput from './MoneyInput.vue'
import QtyStepper from './QtyStepper.vue'
import ProductPickerSheet from './ProductPickerSheet.vue'
import { t } from '../i18n'
import { money } from '../format'
import { lineMinorOf, MONEY_SCALE } from '../settings'

// Admin order items, compact rows (SPEC §2.1 variant A): line 1 product name (opens the
// picker) and a small delete; line 2 the price typed inline (dashed underline, no
// auto-fill) with "/ unit" and the stepper. No per-row subtotal on phones; from a 700px
// wide container (the desktop dialog) the rows become columns Produk / Harga / Jumlah /
// Subtotal / delete. Items are edited in place: { key, productId, unit, quantity, unitPrice }.
const props = defineProps({ items: { type: Array, required: true }, products: { type: Array, default: () => [] }, showErrors: Boolean })
const picking = ref(null)
const productFor = id => props.products.find(p => String(p.id) === String(id))
const nameOf = item => productFor(item.productId)?.name || item.productName || ''
const hasPrice = item => item.unitPrice !== '' && item.unitPrice != null
const subtotal = item => hasPrice(item) ? money(lineMinorOf(item.unitPrice, item.quantity) / MONEY_SCALE) : '—'
const priceWidth = item => Math.max(4, String(item.unitPrice ?? '').length + Math.floor(String(item.unitPrice ?? '').length / 3) + 1) + 'ch'
function pick(item) { picking.value = item }
function select({ productId, unit }) {
  const item = picking.value
  picking.value = null
  if (!item) return
  if (String(item.productId) !== String(productId) || item.unit !== unit) {
    item.productId = productId
    item.unit = unit
    item.unitPrice = ''
    item.productName = productFor(productId)?.name
  }
}
function remove(i) { props.items.splice(i, 1) }
defineExpose({ pickItem: item => { picking.value = item } })
</script>

<template>
  <div class="items">
    <div class="ahead" aria-hidden="true"><span>{{ t('Product') }}</span><span class="r">{{ t('Price') }}</span><span class="c">{{ t('Quantity') }}</span><span class="r">{{ t('Subtotal') }}</span><span></span></div>
    <ul class="alist">
      <li v-for="(item, i) in items" :key="item.key" class="arow" :class="{ 'has-err': showErrors && item.productId === '' }">
        <div class="a1">
          <button type="button" class="pick" :class="{ err: item.productId === '' }" :aria-label="(nameOf(item) || t('Choose product')) + ', ' + t('item {n}. Tap to change', { n: i + 1 })" @click="pick(item)">
            <span class="pn" :title="nameOf(item)">{{ nameOf(item) || t('Choose product') }}</span><Icon name="chevron" :size="14" />
          </button>
          <span class="sub" :class="{ zero: !hasPrice(item) }">{{ subtotal(item) }}</span>
          <button type="button" class="del" :aria-label="t('Remove item {n}: {name}', { n: i + 1, name: nameOf(item) || t('no product') })" @click="remove(i)"><Icon name="close" :size="18" /></button>
        </div>
        <div class="a2">
          <div class="pcell">
            <label class="pr" :class="{ empty: !hasPrice(item) }">
              <MoneyInput v-model="item.unitPrice" :aria-label="t('Unit price, item {n}', { n: i + 1 })" :style="{ width: priceWidth(item) }" placeholder="0" />
            </label>
            <span v-if="item.unit" class="un">/ {{ item.unit }}</span>
          </div>
          <QtyStepper v-model="item.quantity" size="md" :label="nameOf(item) || t('item {n}', { n: i + 1 })" />
        </div>
        <p v-if="showErrors && item.productId === ''" class="rowerr" role="alert"><Icon name="alert" :size="14" /> {{ t('Choose a product.') }}</p>
      </li>
    </ul>
    <ProductPickerSheet :open="!!picking" :products="products" :selected="picking" @select="select" @close="picking = null" />
  </div>
</template>
