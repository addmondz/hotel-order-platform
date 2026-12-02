<script setup>
import { computed, ref, watch } from 'vue'
import Icon from '../Icon.vue'
import { t } from '../i18n'
import { quantity } from '../format'

// Shopee-style quantity (SPEC §0.2): bare − / + glyphs, only the number sits in a thin box.
// Spinbutton pattern: ↑/↓ ±1, PageUp/PageDown ±10, Home = min, End = max, Enter commits,
// an empty or invalid value falls back to the previous one on blur. Min 1, max 10 000.
// size 'md' (admin, 36×28 box) or 'lg' (customer, 36×32 box, 44px hit areas).
const props = defineProps({
  modelValue: { type: Number, default: 1 },
  min: { type: Number, default: 1 },
  max: { type: Number, default: 10000 },
  label: { type: String, default: '' },
  size: { type: String, default: 'md' },
  disabled: Boolean,
})
const emit = defineEmits(['update:modelValue'])
const draft = ref(quantity(props.modelValue))
watch(() => props.modelValue, v => { draft.value = quantity(v) })
const width = computed(() => `max(32px, ${String(draft.value).length}ch + 14px)`)
const clamp = n => Math.min(props.max, Math.max(props.min, Math.round(n * 1000) / 1000))
function set(n) {
  const next = clamp(n)
  draft.value = quantity(next)
  if (next !== props.modelValue) emit('update:modelValue', next)
}
function parse(text) {
  const raw = String(text).trim().replace(/\s/g, '')
  if (!raw) return NaN
  // id-ID: "1.000" is one thousand and "1,5" one and a half; plain "1.5" is also accepted.
  const normal = /^\d{1,3}(\.\d{3})+(,\d+)?$/.test(raw) ? raw.replace(/\./g, '').replace(',', '.') : raw.replace(',', '.')
  return /^\d+(\.\d+)?$/.test(normal) ? Number(normal) : NaN
}
function commit() {
  const n = parse(draft.value)
  if (!Number.isFinite(n) || n <= 0) { draft.value = quantity(props.modelValue); return }
  set(n)
}
function key(e) {
  const steps = { ArrowUp: 1, ArrowDown: -1, PageUp: 10, PageDown: -10 }
  if (e.key in steps) { e.preventDefault(); set(props.modelValue + steps[e.key]) }
  else if (e.key === 'Home') { e.preventDefault(); set(props.min) }
  else if (e.key === 'End') { e.preventDefault(); set(props.max) }
  else if (e.key === 'Enter') { e.preventDefault(); commit() }
}
</script>

<template>
  <div class="qty" :class="size" role="group" :aria-label="t('Quantity of {name}', { name: label })">
    <button type="button" :aria-label="t('Decrease quantity of {name}', { name: label })" :disabled="disabled || modelValue <= min" @click="set(modelValue - 1)"><Icon name="minus" :size="20" /></button>
    <input v-model="draft" type="text" inputmode="decimal" role="spinbutton" :aria-valuemin="min" :aria-valuemax="max" :aria-valuenow="modelValue"
      :aria-label="t('Quantity of {name}', { name: label })" :disabled="disabled" :style="{ width }" autocomplete="off" @keydown="key" @blur="commit" @focus="$event.target.select()" />
    <button type="button" :aria-label="t('Increase quantity of {name}', { name: label })" :disabled="disabled || modelValue >= max" @click="set(modelValue + 1)"><Icon name="plus" :size="20" /></button>
  </div>
</template>
