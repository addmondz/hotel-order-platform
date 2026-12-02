<script setup>
import { computed, nextTick, onBeforeUnmount, ref, useId } from 'vue'
import Icon from '../Icon.vue'
import { t } from '../i18n'
import { printPaper, setPrintPaper } from './printNota'

// Split "Print invoice" button: the main part prints on the remembered paper,
// the chevron opens Cetak A4 / ½ halaman / continuous form (PRINT-SPEC §2.4).
const props = defineProps({ block: Boolean, busy: Boolean, compact: Boolean, short: Boolean })
const emit = defineEmits(['print'])
const uid = useId()
const open = ref(false)
const wrap = ref(null)
const papers = computed(() => [
  { value: 'a4', label: t('Print on A4'), hint: '210 × 297 mm' },
  { value: 'half', label: t('Print on half page'), hint: '8½ × 5½ in' },
  { value: 'cf', label: t('Print on continuous form'), hint: '9½ × 5½ in' },
])
const short = { a4: 'A4', half: '½', cf: 'CF' }

function toggle() {
  open.value = !open.value
  if (open.value) nextTick(() => wrap.value?.querySelector('[role="menuitemradio"][aria-checked="true"]')?.focus())
}
function close(focus = true) {
  if (!open.value) return
  open.value = false
  if (focus) nextTick(() => wrap.value?.querySelector('.print-split-toggle')?.focus())
}
function pick(paper) {
  setPrintPaper(paper)
  close(false)
  emit('print', paper)
}
function move(e, step) {
  const items = [...wrap.value.querySelectorAll('[role="menuitemradio"]')]
  const at = items.indexOf(document.activeElement)
  items[(at + step + items.length) % items.length]?.focus()
  e.preventDefault()
}
function outside(e) { if (open.value && !wrap.value?.contains(e.target)) close(false) }
document.addEventListener('pointerdown', outside)
onBeforeUnmount(() => document.removeEventListener('pointerdown', outside))
</script>

<template>
  <div ref="wrap" class="print-split" :class="{ block: props.block, compact: props.compact }" @keydown.esc.stop="close()">
    <button class="primary print-split-main" type="button" :disabled="busy" @click="emit('print', printPaper)">
      <Icon name="print" :size="20" />
      <span class="od-lbl-short">{{ t('Print') }}</span>
      <span class="od-lbl-full">{{ t('Print invoice') }}</span>
      <span class="print-split-paper" aria-hidden="true">{{ short[printPaper] }}</span>
    </button>
    <button class="primary print-split-toggle" type="button" :disabled="busy" aria-haspopup="menu" :aria-expanded="open" :aria-controls="open ? uid + '-menu' : undefined" :aria-label="t('Choose paper')" @click="toggle">
      <Icon name="chevron" />
    </button>
    <div v-if="open" :id="uid + '-menu'" class="print-menu" role="menu" :aria-label="t('Paper')" @keydown.down="move($event, 1)" @keydown.up="move($event, -1)">
      <button v-for="p in papers" :key="p.value" class="print-menu-item" type="button" role="menuitemradio" :aria-checked="p.value === printPaper" @click="pick(p.value)">
        <span class="print-menu-check"><Icon v-if="p.value === printPaper" name="check" :size="18" /></span>
        <span class="print-menu-text">{{ p.label }}<small>{{ p.hint }}</small></span>
      </button>
    </div>
  </div>
</template>
