<script setup>
import { computed, onBeforeUnmount, ref } from 'vue'
import Icon from '../Icon.vue'
import Sheet from './Sheet.vue'
import { orderCode } from '../format'
import { orderShareText, waLink, waPhone } from '../share'

// Share sheet for one order. WhatsApp first; "More…" uses the system share sheet or copies.
const props = defineProps({ order: Object, from: String, allowCustomer: Boolean })
const open = ref(false)
const toast = ref('')
let toastTimer = null
const text = computed(() => props.order ? orderShareText(props.order, { from: props.from }) : '')
const phone = computed(() => props.allowCustomer ? waPhone(props.order?.customerPhone) : null)
const title = computed(() => props.order ? 'Order ' + orderCode(props.order.id) : 'Order')

function show(message) {
  toast.value = message
  clearTimeout(toastTimer)
  toastTimer = setTimeout(() => { toast.value = '' }, 2200)
}
function legacyCopy() {
  // Plain-HTTP fallback (and when the clipboard API is refused).
  const area = document.createElement('textarea')
  area.value = text.value
  area.setAttribute('readonly', '')
  area.style.cssText = 'position:fixed;top:0;left:0;opacity:0'
  document.body.appendChild(area)
  area.select()
  const ok = document.execCommand('copy')
  area.remove()
  return ok
}
async function copy() {
  let ok = false
  if (window.isSecureContext && navigator.clipboard?.writeText) {
    try { await navigator.clipboard.writeText(text.value); ok = true } catch { ok = false }
  }
  if (!ok) { try { ok = legacyCopy() } catch { ok = false } }
  show(ok ? 'Copied' : 'Couldn’t copy. Select the text above and copy it.')
}
async function more() {
  if (navigator.share) {
    try { await navigator.share({ title: title.value, text: text.value }); return } catch (e) { if (e?.name === 'AbortError') return }
  }
  await copy()
}
onBeforeUnmount(() => clearTimeout(toastTimer))
defineExpose({ open: () => { open.value = true } })
</script>

<template>
  <Sheet :open="open" :title="'Share ' + title" @close="open = false">
    <div class="share-body">
      <label class="share-preview-label" for="share-preview">Message preview</label>
      <textarea id="share-preview" class="share-preview" readonly :value="text" rows="9"></textarea>
    </div>
    <template #footer>
      <div class="share-actions">
        <a class="primary block wa" :href="waLink(text)" target="_blank" rel="noopener noreferrer" :aria-label="'Share to WhatsApp, ' + title + ' (opens WhatsApp)'"><Icon name="chat" /> Share to WhatsApp</a>
        <a v-if="phone" class="secondary block" :href="waLink(text, phone)" target="_blank" rel="noopener noreferrer" :aria-label="'Send to customer on WhatsApp, +' + phone + ' (opens WhatsApp)'"><Icon name="send" /> Send to customer on WhatsApp</a>
        <button class="secondary block" type="button" @click="more"><Icon name="share" /> More…<span class="sr-only"> ways to share, or copy the message</span></button>
      </div>
      <p class="share-toast" role="status" aria-live="polite">{{ toast }}</p>
    </template>
  </Sheet>
</template>
