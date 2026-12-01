<script setup>
import { t } from './i18n'
import { day, money } from './format'
import { moneyPlaces } from './settings'
import MoneyInput from './ui/MoneyInput.vue'
import { computed, onMounted, ref } from 'vue'
import { api } from './api'
import Icon from './Icon.vue'
import Sheet from './ui/Sheet.vue'

const props = defineProps({ orderId: { type: Number, required: true } })
const emit = defineEmits(['sign-in-needed', 'changed'])
const dateKey = new Intl.DateTimeFormat('sv-SE', { year: 'numeric', month: '2-digit', day: '2-digit', timeZone: 'Asia/Kuala_Lumpur' })
const MAX_RECEIPT_BYTES = 5 * 1024 * 1024
const receiptTypes = new Set(['image/jpeg', 'image/png', 'image/webp'])
const today = () => dateKey.format(new Date())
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

  saving.value = true
  try {
    summary.value = await api(endpoint.value, 'POST', data)
    open.value = false
    receipt.value = null
    notice.value = t('Payment recorded.')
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
      <div v-if="summary.payments.length" class="dtable desktop-only t-payments">
        <div class="thead" aria-hidden="true"><span>{{ t('Date received') }}</span><span>{{ t('Reference') }}</span><span>{{ t('Recorded by') }}</span><span class="num">{{ t('Amount') }}</span><span class="num">{{ t('Receipt') }}</span></div>
        <div v-for="p in summary.payments" :key="p.id" class="trow static">
          <span>{{ formatDay(p.paidOn) }}</span>
          <span><span class="sr-only">, </span><span class="ell" :class="{ muted: !p.reference }">{{ p.reference || t('No reference') }}</span></span>
          <span><span class="sr-only">, </span>{{ p.recordedBy || '—' }}</span>
          <span class="num"><span class="sr-only">, </span><b>{{ money(p.amount) }}</b></span>
          <span class="num"><a v-if="p.receiptUrl" class="text-button" :href="p.receiptUrl" target="_blank" rel="noopener noreferrer" :aria-label="t('View receipt for the {date} payment (opens in a new tab)', { date: formatDay(p.paidOn) })">{{ t('View receipt') }}</a><span v-else class="muted">{{ t('None') }}</span></span>
        </div>
      </div>
      <div v-if="summary.payments.length" class="list payment-history mobile-list">
        <div v-for="p in summary.payments" :key="p.id" class="row-item static">
          <span class="row"><span class="pname">{{ formatDay(p.paidOn) }}</span><span class="amt">{{ money(p.amount) }}</span></span>
          <span class="row"><span class="meta">{{ p.reference || t('No reference') }} · {{ p.recordedBy || '—' }}</span>
            <a v-if="p.receiptUrl" class="text-button" :href="p.receiptUrl" target="_blank" rel="noopener noreferrer" :aria-label="t('View receipt for the {date} payment (opens in a new tab)', { date: formatDay(p.paidOn) })">{{ t('Receipt') }}</a></span>
        </div>
      </div>
      <p v-else class="hint">{{ t('No payments recorded.') }}</p>
    </template>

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
