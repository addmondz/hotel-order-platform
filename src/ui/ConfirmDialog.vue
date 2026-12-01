<script setup>
import { nextTick, ref, useId, watch } from 'vue'
import Icon from '../Icon.vue'

const props = defineProps({ open: Boolean, title: String, message: String, confirmLabel: { type: String, default: 'Confirm' }, cancelLabel: { type: String, default: 'Keep it' }, danger: Boolean, busy: Boolean })
const emit = defineEmits(['confirm', 'cancel'])
const id = useId()
const cancelButton = ref(null)
let lastFocus = null
watch(() => props.open, async open => {
  if (open) { lastFocus = document.activeElement; await nextTick(); cancelButton.value?.focus() }
  else lastFocus?.focus?.({ preventScroll: true })
})
function onKey(e) {
  if (e.key === 'Escape' && !props.busy) emit('cancel')
}
</script>

<template>
  <Teleport to="body">
    <Transition name="fade">
      <div v-if="open" class="dialog-layer" @keydown="onKey">
        <div class="scrim" @click="!busy && emit('cancel')"></div>
        <section class="dialog" role="alertdialog" aria-modal="true" :aria-labelledby="id" :aria-describedby="id + '-d'">
          <div class="dialog-icon" :class="{ danger }"><Icon :name="danger ? 'alert' : 'file'" :size="24" /></div>
          <h2 :id="id">{{ title }}</h2>
          <p :id="id + '-d'">{{ message }}</p>
          <div class="dialog-actions">
            <button :class="danger ? 'danger' : 'primary'" class="block" type="button" :disabled="busy" @click="emit('confirm')">{{ confirmLabel }}</button>
            <button ref="cancelButton" class="secondary block" type="button" :disabled="busy" @click="emit('cancel')">{{ cancelLabel }}</button>
          </div>
        </section>
      </div>
    </Transition>
  </Teleport>
</template>
