<script setup>
import { computed, nextTick, ref } from 'vue'
import { currency, currencySymbol } from '../settings'

// Money input with the currency prefix. Rupiah: whole numbers, dots added while
// typing ("1.250.000"), numeric keypad. Ringgit: up to two decimals.
// v-model is a plain number string ("1250000" / "12.5") or ''.
defineOptions({ inheritAttrs: false })
const props = defineProps({ placeholder: [String, Number] })
const model = defineModel({ default: '' })
const input = ref(null)
const idr = computed(() => currency.value === 'IDR')
const group = digits => digits.replace(/\B(?=(\d{3})+(?!\d))/g, '.')
const shown = computed(() => {
  const raw = model.value === null || model.value === undefined ? '' : String(model.value)
  if (!idr.value) return raw
  // A saved amount with sen ("12.75" from MYR days) shows as "12,75", untouched until edited.
  const [whole, frac] = raw.split('.')
  const digits = whole.replace(/\D/g, '').replace(/^0+(?=\d)/, '')
  const sen = (frac || '').replace(/\D/g, '').replace(/0+$/, '')
  return digits || sen ? group(digits || '0') + (sen ? ',' + sen.padEnd(2, '0') : '') : ''
})
const hint = computed(() => {
  if (props.placeholder === '' || props.placeholder == null) return ''
  const n = Number(props.placeholder)
  if (!Number.isFinite(n)) return String(props.placeholder)
  return idr.value ? group(String(Math.round(n))) : n.toFixed(2)
})
async function onInput(e) {
  const el = e.target
  if (!idr.value) {
    let v = el.value.replace(/[^\d.]/g, '')
    const dot = v.indexOf('.')
    if (dot >= 0) v = v.slice(0, dot + 1) + v.slice(dot + 1).replace(/\./g, '').slice(0, 2)
    model.value = v
    if (el.value !== v) el.value = v
    return
  }
  // Keep the caret after the same number of digits once dots are re-inserted.
  const caret = el.selectionStart ?? el.value.length
  // Rupiah are whole: anything after a comma is dropped once the amount is edited.
  const comma = el.value.indexOf(',')
  const typed = comma >= 0 ? el.value.slice(0, comma) : el.value
  const digitsBefore = typed.slice(0, caret).replace(/\D/g, '').length
  const digits = typed.replace(/\D/g, '').replace(/^0+(?=\d)/, '').slice(0, 9)
  model.value = digits
  const text = digits ? group(digits) : ''
  el.value = text
  await nextTick()
  let pos = 0, seen = 0
  while (pos < text.length && seen < digitsBefore) { if (/\d/.test(text[pos])) seen++; pos++ }
  try { el.setSelectionRange(pos, pos) } catch { /* not focused */ }
}
defineExpose({ focus: () => input.value?.focus() })
</script>

<template>
  <span class="money-input">
    <span class="money-prefix" aria-hidden="true">{{ currencySymbol() }}</span>
    <input ref="input" v-bind="$attrs" :value="shown" type="text" :inputmode="idr ? 'numeric' : 'decimal'" autocomplete="off" :placeholder="hint" @input="onInput" />
  </span>
</template>
