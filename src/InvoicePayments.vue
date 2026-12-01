<script setup>
import { t } from './i18n'
import { dateKey, day, money } from './format'
import { moneyPlaces } from './settings'
import MoneyInput from './ui/MoneyInput.vue'
import TableWrap from './ui/TableWrap.vue'
import { computed, onMounted, ref } from 'vue'
import { api } from './api'
import Icon from './Icon.vue'
import Sheet from './ui/Sheet.vue'
import VoidSheet from './ui/VoidSheet.vue'

const props = defineProps({ orderId: { type: Number, required: true } })
const emit = defineEmits(['sign-in-needed', 'changed'])
const MAX_RECEIPT_BYTES = 5 * 1024 * 1024
const receiptTypes = new Set(['image/jpeg', 'image/png', 'image/webp'])
const today = () => dateKey(new Date())
const formatDay = value => day(value)
const labels = { unpaid: 'Unpaid', partially_paid: 'Partially paid', paid: 'Paid' }
const summary = ref(null)
const loading = ref(false)
const saving = ref(false)
const open = ref(false)
const cannotConfirm = ref(false)
const loadError = ref('')
const formError = ref('')
const notice = ref('')
const amount = ref('')
const paidOn = ref(today())
const reference = ref('')
const receipt = ref(null)
// One id per payment form: a double click or a retry after a lost response sends the
// same id, and the server records the payment only once.
const requestKey = ref('')
const newKey = () => (globalThis.crypto?.randomUUID?.() || (Date.now().toString(36) + '-' + Math.random().toString(36).slice(2) + '-' + Math.random().toString(36).slice(2)))
const voiding = ref(null)
const voidBusy = ref(false)
const voidError = ref('')
const endpoint = computed(() => '/orders/' + props.orderId + '/payments')

async function load() {
  if (loading.value) return false
  loading.value = true
  loadError.value = ''
  try {
    summary.value = await api(endpoint.value)
    cannotConfirm.value = false
    return true
  } catch (e) {
    if (e.status === 401) emit('sign-in-needed')
    loadError.value = e.message
    return false
  } finally {
    loading.value = false
  }
}
onMounted(load)

function begin() {
  amount.value = ''
  paidOn.value = today()
  reference.value = ''
  receipt.value = null
  formError.value = ''
  notice.value = ''
  requestKey.value = newKey()
  open.value = true
}
function hideForm() {
  if (saving.value) return
  open.value = false
  receipt.value = null
  formError.value = ''
}
function setReceipt(event) {
  const input = event.target
  const file = input.files?.[0]
  receipt.value = null
  if (!file) { formError.value = ''; return }
  if (!receiptTypes.has(file.type) || file.size === 0 || file.size > MAX_RECEIPT_BYTES) {
    input.value = ''
    formError.value = t('Choose a JPEG, PNG or WebP receipt up to 5 MB.')
    return
  }
  receipt.value = file
  formError.value = ''
}
async function save() {
  if (saving.value || loading.value || cannotConfirm.value || !summary.value?.balance) return
  formError.value = ''
  notice.value = ''
  if (!Number.isFinite(Number(amount.value)) || Number(amount.value) <= 0 || Number(amount.value) > Number(summary.value.balance)) {
    formError.value = t('Enter an amount up to the remaining balance.')
    return
  }
  const data = new FormData()
  data.append('amount', moneyPlaces() ? Number(amount.value).toFixed(2) : String(Math.round(Number(amount.value))))
  data.append('paidOn', paidOn.value)
  if (reference.value.trim()) data.append('reference', reference.value.trim())
  if (receipt.value) data.append('receipt', receipt.value)
  data.append('requestKey', requestKey.value || (requestKey.value = newKey()))

  saving.value = true
  try {
    summary.value = await api(endpoint.value, 'POST', data)
    open.value = false
    receipt.value = null
    requestKey.value = ''
    notice.value = summary.value?.duplicate ? t('This payment was already recorded.') : t('Payment recorded.')
    emit('changed')
  } catch (e) {
    if (e.status === 401) {
      emit('sign-in-needed')
    } else if (!e.status || e.status >= 500) {
      cannotConfirm.value = true
      await load()
      formError.value = t('I couldn’t confirm the save. Check the payment history before recording this payment again.')
    } else {
      if (e.status === 409 || e.status === 422) await load()
      formError.value = e.message
    }
  } finally {
    saving.value = false
  }
}
function askVoid(p) {
  if (saving.value || voidBusy.value) return
  voidError.value = ''
  notice.value = ''
  voiding.value = p
}
async function voidPayment(reason) {
  const p = voiding.value
  if (!p || voidBusy.value) return
  voidBusy.value = true
  voidError.value = ''
  try {
    summary.value = await api(endpoint.value + '/' + p.id + '/void', 'POST', { reason })
    voiding.value = null
    notice.value = t('Payment voided. Record the correct amount as a new payment if needed.')
    emit('changed')
  } catch (e) {
    if (e.status === 401) emit('sign-in-needed')
    else if (e.status === 409) { voiding.value = null; await load(); formError.value = e.message }
    else voidError.value = e.message
  } finally {
    voidBusy.value = false
  }
}
</script>

<template>
  <section class="panel padded payment-panel no-print" aria-labelledby="payment-title">
    <header class="section-row payment-heading">
      <div><h2 id="payment-title">{{ t('Payments') }}</h2><p class="hint">{{ t('Record money already received. This does not charge the hotel.') }}</p></div>
    </header>
    <div v-if="loadError" class="alert error" role="alert">{{ loadError }} <button class="text-button" type="button" :disabled="loading || saving" @click="load">{{ t('Reload payments') }}</button></div>
    <p v-if="loading && !summary" class="hint" role="status">{{ t('Loading payments…') }}</p>
    <div v-if="notice" class="alert success" role="status">{{ notice }}</div>
    <div v-if="formError && !open" class="alert error" role="alert">{{ formError }}</div>

    <template v-if="summary">
      <dl class="payment-summary" :class="{ settled: summary.balance <= 0 }">
        <div><dt>{{ t('Total') }}</dt><dd>{{ money(summary.total ?? Number(summary.paidTotal) + Number(summary.balance)) }}</dd></div>
        <div><dt>{{ t('Received') }}</dt><dd>{{ money(summary.paidTotal) }}</dd></div>
        <div v-if="Number(summary.overpaid) > 0" class="bal credit"><dt>{{ t('Credit') }}</dt><dd>{{ money(summary.overpaid) }}</dd></div>
        <div v-else class="bal"><dt>{{ t('Balance') }}</dt><dd>{{ money(summary.balance) }}</dd></div>
      </dl>
      <p v-if="Number(summary.overpaid) > 0" class="alert warn overpaid-note" role="note">{{ t('Overpaid {amount}: the invoice was edited below what was already received. Refund the hotel or carry the credit forward.', { amount: money(summary.overpaid) }) }}</p>
      <p class="sr-only">{{ t('Payment status: {status}', { status: t(labels[summary.status]) }) }}</p>
      <button v-if="summary.balance > 0" type="button" class="primary block" :disabled="loading || cannotConfirm" @click="begin"><Icon name="wallet" /> {{ t('Record payment') }}</button>

      <h3>{{ t('Payment history') }}</h3>
      <TableWrap v-if="summary.payments.length">
        <table class="dt t-payments" :aria-label="t('Payment history')">
          <thead><tr>
            <th scope="col" class="c-date2"><span class="th-lbl">{{ t('Date received') }}</span></th>
            <th scope="col"><span class="th-lbl">{{ t('Reference') }}</span></th>
            <th scope="col" class="c-by wide"><span class="th-lbl">{{ t('Recorded by') }}</span></th>
            <th scope="col" class="num c-money"><span class="th-lbl">{{ t('Amount') }}</span></th>
            <th scope="col" class="c-proof"><span class="th-lbl">{{ t('Receipt') }}</span></th>
            <th scope="col" class="c-void"><span class="sr-only">{{ t('Actions') }}</span></th>
          </tr></thead>
          <tbody>
            <tr v-for="p in summary.payments" :key="p.id" class="static" :class="{ voided: p.voidedAt }">
              <td class="c-date2 tnum">{{ formatDay(p.paidOn) }}</td>
              <td><span class="ell" :class="{ muted: !p.reference }" :title="p.reference || undefined">{{ p.reference || t('No reference') }}</span>
                <span v-if="p.voidedAt" class="sub void-note" :title="t('Voided by {name}: {reason}', { name: p.voidedBy || '—', reason: p.voidReason || '—' })">{{ t('Voided: {reason}', { reason: p.voidReason || '—' }) }}</span>
                <span v-else class="sub not-wide" :title="t('Recorded by {name}', { name: p.recordedBy || '—' })">{{ t('by {name}', { name: p.recordedBy || '—' }) }}</span></td>
              <td class="c-by wide"><span class="ell muted-text" :title="p.recordedBy || undefined">{{ p.recordedBy || '—' }}</span></td>
              <td class="num c-money"><span class="money strong" :class="{ struck: p.voidedAt }">{{ money(p.amount) }}</span><span v-if="p.voidedAt" class="sr-only">{{ t('voided') }}</span></td>
              <td class="c-proof"><a v-if="p.receiptUrl" class="icon-btn" :href="p.receiptUrl" target="_blank" rel="noopener noreferrer" :aria-label="t('View receipt for the {date} payment (opens in a new tab)', { date: formatDay(p.paidOn) })" :title="t('View receipt')"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="m21.4 11.6-9.2 9.2a6 6 0 0 1-8.5-8.5l9.2-9.2a4 4 0 0 1 5.7 5.7l-9.2 9.2a2 2 0 0 1-2.8-2.8l8.5-8.5" /></svg></a><span v-else class="muted">{{ t('None') }}</span></td>
              <td class="c-void"><button v-if="!p.voidedAt" type="button" class="text-button void-btn" :disabled="saving || voidBusy" :aria-label="t('Void the {date} payment of {amount}', { date: formatDay(p.paidOn), amount: money(p.amount) })" @click="askVoid(p)">{{ t('Void') }}</button><span v-else class="badge b-cancelled">{{ t('Voided') }}</span></td>
            </tr>
          </tbody>
        </table>
      </TableWrap>
      <div v-if="summary.payments.length" class="list payment-history mobile-list">
        <div v-for="p in summary.payments" :key="p.id" class="row-item static" :class="{ voided: p.voidedAt }">
          <span class="row"><span class="pname">{{ formatDay(p.paidOn) }}</span><span class="amt" :class="{ struck: p.voidedAt }">{{ money(p.amount) }}</span></span>
          <span class="row"><span class="meta">{{ p.reference || t('No reference') }} · {{ p.recordedBy || '—' }}</span>
            <a v-if="p.receiptUrl" class="text-button" :href="p.receiptUrl" target="_blank" rel="noopener noreferrer" :aria-label="t('View receipt for the {date} payment (opens in a new tab)', { date: formatDay(p.paidOn) })">{{ t('Receipt') }}</a></span>
          <span v-if="p.voidedAt" class="row"><span class="meta void-note">{{ t('Voided: {reason}', { reason: p.voidReason || '—' }) }}</span></span>
          <span v-else class="row"><span></span><button type="button" class="text-button void-btn" :disabled="saving || voidBusy" :aria-label="t('Void the {date} payment of {amount}', { date: formatDay(p.paidOn), amount: money(p.amount) })" @click="askVoid(p)">{{ t('Void') }}</button></span>
        </div>
      </div>
      <p v-else class="hint">{{ t('No payments recorded.') }}</p>
    </template>

    <VoidSheet :open="!!voiding" :busy="voidBusy" :error="voidError" :title="t('Void payment')" :confirm-label="t('Void payment')"
      :message="voiding ? t('{amount} received {date}. It stays in the history, struck through, but no longer counts as paid. You can then record the correct amount.', { amount: money(voiding.amount), date: formatDay(voiding.paidOn) }) : ''"
      @close="voiding = null" @submit="voidPayment" />
    <Sheet :open="open" :title="t('Record payment')" :busy="saving" @close="hideForm">
      <form id="payment-form" class="sheet-form" @submit.prevent="save">
        <div v-if="formError" class="alert error" role="alert">{{ formError }}</div>
        <p v-if="summary" class="hint">{{ t('Balance due {amount}', { amount: money(summary.balance) }) }}</p>
        <label>{{ t('Amount') }} <MoneyInput v-model="amount" required :disabled="saving" /></label>
        <label>{{ t('Date received') }} <input v-model="paidOn" type="date" required :max="today()" :disabled="saving" /></label>
        <label>{{ t('Bank reference (optional)') }} <input v-model="reference" maxlength="120" :placeholder="t('e.g. transfer reference')" :disabled="saving" /></label>
        <label>{{ t('Receipt image (optional)') }} <input type="file" accept="image/jpeg,image/png,image/webp" :disabled="saving" @change="setReceipt" /><small class="hint">{{ t('JPEG, PNG or WebP, up to 5 MB.') }}</small></label>
      </form>
      <template #footer>
        <button class="primary block" form="payment-form" type="submit" :disabled="saving || loading || cannotConfirm || !(summary?.balance > 0)">{{ saving ? t('Recording…') : t('Save payment') }}</button>
      </template>
    </Sheet>
  </section>
</template>
