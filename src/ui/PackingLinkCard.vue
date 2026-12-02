<script setup>
import { computed, onMounted, ref } from 'vue'
import Icon from '../Icon.vue'
import ConfirmDialog from './ConfirmDialog.vue'
import { api } from '../api'
import { date, dateTime, orderCode } from '../format'
import { t } from '../i18n'
import { copyText, packingShareText, packingUrl, waLink } from '../share'
import { toast } from './toast'

// "Daftar kemas" card on the staff order detail (SPEC §3.2/§3.4): the one place where the
// public packing link is created, copied, shared to WhatsApp, replaced or revoked.
// The public page itself has no share controls.
const props = defineProps({ order: { type: Object, required: true } })
const emit = defineEmits(['sign-in-needed'])
const link = ref(null)
const busy = ref(false)
const error = ref('')
const confirmRevoke = ref(false)
const url = computed(() => packingUrl(link.value?.path))
const progress = computed(() => link.value ? t('{done}/{total} packed', { done: link.value.packed, total: link.value.total }) : '')
const percent = computed(() => link.value?.total ? Math.round(100 * link.value.packed / link.value.total) : 0)
const shareText = computed(() => packingShareText({
  title: t('Packing list for order {code}', { code: orderCode(props.order.id) }),
  hotel: props.order.customerName,
  progress: link.value ? t('{done}/{total} already packed', { done: link.value.packed, total: link.value.total }) : '',
  url: url.value,
}))

async function run(fn) {
  if (busy.value) return
  busy.value = true
  error.value = ''
  try { link.value = await fn() } catch (e) {
    if (e.status === 401) emit('sign-in-needed')
    else error.value = e.message
  } finally { busy.value = false }
}
const base = () => '/orders/' + props.order.id + '/packing-link'
onMounted(() => run(() => api(base())))
const create = () => run(() => api(base(), 'POST'))
const rotate = () => run(async () => { const next = await api(base() + '?rotate=1', 'DELETE'); toast(t('New link created. The old link no longer works.')); return next })
const revoke = () => { confirmRevoke.value = false; return run(async () => { const next = await api(base(), 'DELETE'); toast(t('Link revoked')); return next }) }
async function copy() { toast((await copyText(url.value)) ? t('Link copied') : t('Couldn’t copy. Select the link and copy it.')) }
</script>

<template>
  <section class="packing-card no-print" :aria-labelledby="'pl-' + order.id" :aria-busy="busy">
    <header>
      <h2 :id="'pl-' + order.id"><Icon name="box" :size="20" /> {{ t('Packing list') }}</h2>
      <span v-if="link" class="badge" :class="link.active ? 'b-invoiced' : 'b-cancelled'">{{ link.active ? t('Active') : link.expired ? t('Expired') : t('Not active') }}</span>
    </header>
    <div v-if="error" class="alert error" role="alert">{{ error }}</div>
    <template v-if="link">
      <div class="pl-progress">
        <p><b class="tnum">{{ progress }}</b><span v-if="link.updatedAt" class="muted"> · {{ t('Updated {when}', { when: dateTime(link.updatedAt) }) }}</span></p>
        <div class="pl-bar" role="progressbar" :aria-valuenow="link.packed" aria-valuemin="0" :aria-valuemax="link.total" :aria-label="t('Packed items')"><span :style="{ width: percent + '%' }"></span></div>
      </div>
      <template v-if="link.active">
        <p class="hint">{{ t('Anyone with the link can see the items (no prices) and tick them as packed.') }} {{ t('Valid until {date}. A new link renews it for 14 days.', { date: date(link.expiresAt) }) }}</p>
        <div class="pl-ics" role="group" :aria-label="t('Packing list')">
          <a class="plic wa" :href="waLink(shareText)" target="_blank" rel="noopener noreferrer" :aria-label="t('Share to WhatsApp')"><Icon name="chat" :size="22" /><span class="pl">WhatsApp</span></a>
          <button class="plic" type="button" :disabled="busy" :aria-label="t('Copy link')" @click="copy"><Icon name="copy" :size="22" /><span class="pl">{{ t('Copy') }}</span></button>
          <button class="plic" type="button" :disabled="busy" :aria-label="t('New link')" @click="rotate"><Icon name="refresh" :size="22" /><span class="pl">{{ t('New') }}</span></button>
          <button class="plic danger" type="button" :disabled="busy" :aria-label="t('Revoke link')" @click="confirmRevoke = true"><Icon name="close" :size="22" /><span class="pl">{{ t('Revoke') }}</span></button>
        </div>
      </template>
      <template v-else-if="link.closed">
        <p class="hint">{{ t('This order is closed, so its packing link is no longer active.') }}</p>
      </template>
      <template v-else>
        <p class="hint">{{ link.expired ? t('The link has expired. Create a new one to share the packing list again.') : t('No active link. Create one to share the packing list with your team.') }}</p>
        <div class="pl-actions"><button class="primary small" type="button" :disabled="busy" @click="create"><Icon name="plus" /> {{ t('Create link') }}</button></div>
      </template>
    </template>
    <p v-else-if="!error" class="hint">{{ t('Loading…') }}</p>
    <ConfirmDialog :open="confirmRevoke" :busy="busy" :title="t('Revoke the packing link?')" :message="t('The current link stops working at once. You can create a new link later.')"
      :confirm-label="t('Revoke link')" :cancel-label="t('Keep it')" danger @confirm="revoke" @cancel="confirmRevoke = false" />
  </section>
</template>
