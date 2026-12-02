<script setup>
import { t } from '../i18n'
import { nextTick, onBeforeUnmount, ref, useId, watch } from 'vue'
import Icon from '../Icon.vue'

// Bottom sheet on phones, centred dialog on wider screens.
const props = defineProps({ open: Boolean, title: String, busy: Boolean, wide: Boolean, noAutofocus: Boolean })
const emit = defineEmits(['close'])
const id = useId()
const panel = ref(null)
let lastFocus = null

function close() { if (!props.busy) emit('close') }
function onKey(e) {
  if (e.key === 'Escape') { e.preventDefault(); close() }
  if (e.key === 'Tab' && panel.value) {
    const items = [...panel.value.querySelectorAll('button:not(:disabled),input:not(:disabled),select:not(:disabled),textarea:not(:disabled),a[href]')]
    if (!items.length) return
    const first = items[0], last = items[items.length - 1]
    if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus() }
    else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus() }
  }
}
watch(() => props.open, async open => {
  if (open) {
    lastFocus = document.activeElement
    document.documentElement.classList.add('sheet-lock')
    await nextTick()
    // Forms normally focus their first field; `no-autofocus` keeps focus on the dialog itself
    // (no keyboard pops up on phones) unless a field is marked autofocus.
    const target = panel.value?.querySelector(props.noAutofocus ? '[autofocus]' : '[autofocus],input:not([type=hidden]):not(:disabled),select:not(:disabled),textarea') || panel.value
    target?.focus({ preventScroll: true })
  } else {
    document.documentElement.classList.remove('sheet-lock')
    lastFocus?.focus?.({ preventScroll: true })
  }
}, { immediate: true })
onBeforeUnmount(() => document.documentElement.classList.remove('sheet-lock'))
</script>

<template>
  <Teleport to="body">
    <Transition name="sheet">
      <div v-if="open" class="sheet-layer" @keydown="onKey">
        <div class="scrim" @click="close"></div>
        <section ref="panel" class="sheet" :class="{ wide }" role="dialog" aria-modal="true" :aria-labelledby="id" tabindex="-1">
          <div class="grab" aria-hidden="true"></div>
          <header class="sheet-head">
            <h2 :id="id">{{ title }}</h2>
            <button class="icon-button filled" type="button" :aria-label="t('Close')" :disabled="busy" @click="close"><Icon name="close" /></button>
          </header>
          <div class="sheet-body"><slot /></div>
          <footer v-if="$slots.footer" class="sheet-foot"><slot name="footer" /></footer>
        </section>
      </div>
    </Transition>
  </Teleport>
</template>
