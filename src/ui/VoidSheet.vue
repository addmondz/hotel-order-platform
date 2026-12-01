<script setup>
import { ref, watch } from 'vue'
import { t } from '../i18n'
import Sheet from './Sheet.vue'

// Asks for the reason before voiding an invoice or a payment. The reason is kept
// with the record and shown in the order history; nothing is deleted.
const props = defineProps({
  open: Boolean, busy: Boolean, title: String, message: String, confirmLabel: String,
  blocked: { type: String, default: '' }, error: { type: String, default: '' },
})
const emit = defineEmits(['close', 'submit'])
const reason = ref('')
const local = ref('')
watch(() => props.open, open => { if (open) { reason.value = ''; local.value = '' } })
function submit() {
  if (props.busy || props.blocked) return
  if (!reason.value.trim()) { local.value = t('Enter a reason.'); return }
  local.value = ''
  emit('submit', reason.value.trim())
}
</script>

<template>
  <Sheet :open="open" :title="title" :busy="busy" @close="emit('close')">
    <form id="void-form" class="sheet-form" @submit.prevent="submit">
      <div v-if="error || local" class="alert error" role="alert">{{ error || local }}</div>
      <p class="hint">{{ message }}</p>
      <p v-if="blocked" class="alert warn" role="note">{{ blocked }}</p>
      <label v-else>{{ t('Reason') }} <textarea v-model="reason" rows="3" maxlength="255" required :disabled="busy" :placeholder="t('e.g. amount entered twice')"></textarea></label>
    </form>
    <template #footer>
      <button class="danger block" form="void-form" type="submit" :disabled="busy || !!blocked">{{ busy ? t('Saving…') : confirmLabel }}</button>
    </template>
  </Sheet>
</template>
