<script setup>
import { computed, onBeforeUnmount, ref } from 'vue'
import Icon from '../Icon.vue'
import Sheet from './Sheet.vue'
import { orderCode } from '../format'
import { t } from '../i18n'
import { orderShareText, shareUrl, waLink } from '../share'

// Share sheet for one order: the public packing link (/o/<token>) with Copy link, then
// WhatsApp (hotel name, items, link); "More…" uses the system share sheet or copies the message.
const props = defineProps({ order: Object })
const open = ref(false)
const toast = ref('')
let toastTimer = null
const text = computed(() => props.order ? orderShareText(props.order) : '')
const link = computed(() => shareUrl(props.order))
const title = computed(() => t('Order {code}', { code: props.order ? orderCode(props.order.id) : '' }))

function show(message) {
  toast.value = message
  clearTimeout(toastTimer)
  toastTimer = setTimeout(() => { toast.value = '' }, 2200)
}
function legacyCopy(value) {
  // Plain-HTTP fallback (and when the clipboard API is refused).
  const area = document.createElement('textarea')
  area.value = value
  area.setAttribute('readonly', '')
  area.style.cssText = 'position:fixed;top:0;left:0;opacity:0'
  document.body.appendChild(area)
  area.select()
  const ok = document.execCommand('copy')
  area.remove()
  return ok
}
async function copy(value = text.value, done = t('Copied')) {
  let ok = false
  if (window.isSecureContext && navigator.clipboard?.writeText) {
    try { await navigator.clipboard.writeText(value); ok = true } catch { ok = false }
  }
  if (!ok) { try { ok = legacyCopy(value) } catch { ok = false } }
  show(ok ? done : t('Couldn’t copy. Select the text above and copy it.'))
}
const copyLink = () => copy(link.value, t('Link copied'))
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
  <Sheet :open="open" :title="t('Share {title}', { title })" @close="open = false">
    <div class="share-body">
      <template v-if="link">
        <label class="share-preview-label" for="share-link">{{ t('Packing link') }}</label>
        <div class="share-link-row">
          <input id="share-link" class="share-link" readonly :value="link" @focus="$event.target.select()" />
          <button class="secondary" type="button" @click="copyLink"><Icon name="copy" /> {{ t('Copy link') }}</button>
        </div>
        <p class="hint">{{ t('Anyone with the link can see the items (no prices) and tick them as packed.') }}</p>
      </template>
      <label class="share-preview-label" for="share-preview">{{ t('Message preview') }}</label>
      <textarea id="share-preview" class="share-preview" readonly :value="text" rows="7"></textarea>
    </div>
    <template #footer>
      <div class="share-actions">
        <a class="primary block wa" :href="waLink(text)" target="_blank" rel="noopener noreferrer" :aria-label="t('Share to WhatsApp, {title} (opens WhatsApp)', { title })"><Icon name="chat" /> {{ t('Share to WhatsApp') }}</a>
        <button class="secondary block" type="button" @click="more"><Icon name="share" /> {{ t('More…') }}<span class="sr-only">{{ t(' ways to share, or copy the message') }}</span></button>
      </div>
      <p class="share-toast" role="status" aria-live="polite">{{ toast }}</p>
    </template>
  </Sheet>
</template>
