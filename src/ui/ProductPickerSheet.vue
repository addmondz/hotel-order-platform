<script setup>
import { computed, nextTick, ref, watch } from 'vue'
import Sheet from './Sheet.vue'
import SearchField from './SearchField.vue'
import Icon from '../Icon.vue'
import { t } from '../i18n'
import { quantity } from '../format'

// "Pilih produk" (SPEC §2.4): search + list of product · unit entries (active products,
// plus the current one when it is inactive). ↑ ↓ Enter pick, Esc closes.
const props = defineProps({ open: Boolean, products: { type: Array, default: () => [] }, selected: { type: Object, default: null } })
const emit = defineEmits(['select', 'close'])
const q = ref('')
const cursor = ref(0)
const search = ref(null)
watch(() => props.open, open => { if (open) { q.value = ''; cursor.value = 0; nextTick(() => search.value?.focus()) } })
const entries = computed(() => props.products.flatMap(p => (p.units ?? []).map(u => ({ product: p, unit: u.unit, stock: u.stock, multi: (p.units ?? []).length > 1 })))
  .filter(e => e.product.active !== false || (props.selected && String(props.selected.productId) === String(e.product.id))))
const shown = computed(() => {
  const term = q.value.trim().toLowerCase()
  const list = term ? entries.value.filter(e => [e.product.name, e.product.sku, e.product.legacySku].some(v => String(v ?? '').toLowerCase().includes(term))) : entries.value
  return list.slice(0, 200)
})
watch(shown, () => { cursor.value = 0 })
const isCurrent = e => props.selected && String(props.selected.productId) === String(e.product.id) && props.selected.unit === e.unit
function key(e) {
  if (e.key === 'ArrowDown') { e.preventDefault(); cursor.value = Math.min(shown.value.length - 1, cursor.value + 1) }
  else if (e.key === 'ArrowUp') { e.preventDefault(); cursor.value = Math.max(0, cursor.value - 1) }
  else if (e.key === 'Enter' && shown.value[cursor.value]) { e.preventDefault(); pick(shown.value[cursor.value]) }
}
function pick(e) { emit('select', { productId: e.product.id, unit: e.unit }) }
</script>

<template>
  <Sheet :open="open" :title="t('Choose product')" @close="emit('close')">
    <div class="picker" @keydown="key">
      <SearchField ref="search" v-model="q" :label="t('Search products')" :placeholder="t('Product name or code')" />
      <ul class="picker-list" role="listbox" :aria-label="t('Products')">
        <li v-for="(e, i) in shown" :key="e.product.id + '|' + e.unit" role="option" :aria-selected="isCurrent(e)">
          <button type="button" class="picker-row" :class="{ cursor: i === cursor }" @click="pick(e)">
            <span class="pn">{{ e.product.name }}<template v-if="e.multi"> · {{ e.unit }}</template></span>
            <small>{{ [e.product.sku, e.unit, e.stock != null ? t('stock {n}', { n: quantity(e.stock) }) : ''].filter(Boolean).join(' · ') }}</small>
            <Icon v-if="isCurrent(e)" name="check" :size="20" class="picker-check" />
          </button>
        </li>
      </ul>
      <p v-if="!shown.length" class="hint picker-empty">{{ t('No products') }}</p>
    </div>
  </Sheet>
</template>
