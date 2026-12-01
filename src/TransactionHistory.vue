<script setup>
import { t } from './i18n'
import { day, money, orderCode } from './format'
import { computed, ref, useId, watch } from 'vue'
import { api } from './api'

const props = defineProps({
  hotelId: [Number, String],
  linkOrders: Boolean,
})
const emit = defineEmits(['open-order', 'sign-in-needed'])
const uid = useId()
const timeZone = 'Asia/Kuala_Lumpur'
const monthParts = new Intl.DateTimeFormat('en-CA', { timeZone, month: '2-digit', year: 'numeric' }).formatToParts(new Date())
const currentMonth = monthParts.find(part => part.type === 'year').value + '-' + monthParts.find(part => part.type === 'month').value
const month = ref(currentMonth)
const summary = ref(null)
const error = ref('')
const loading = ref(false)
const endpoint = computed(() => props.hotelId == null ? '/portal/transactions' : '/customers/' + encodeURIComponent(props.hotelId) + '/transactions')
const validMonth = computed(() => /^[0-9]{4}-(0[1-9]|1[0-2])$/.test(month.value) && month.value >= '1900-01' && month.value <= currentMonth)
let requestId = 0

const formatMoney = value => money(value)
const formatDate = value => day(value)
const receiptLink = value => typeof value === 'string' && /^\/api\/[^\/]/.test(value) ? value : null

async function load() {
  const id = ++requestId
  summary.value = null
  error.value = ''
  if (!validMonth.value) {
    loading.value = false
    return
  }
  loading.value = true
  try {
    const data = await api(endpoint.value + '?month=' + encodeURIComponent(month.value))
    if (id === requestId) summary.value = data
  } catch (e) {
    if (id !== requestId) return
    error.value = e.message
    if (e.status === 401) emit('sign-in-needed')
  } finally {
    if (id === requestId) loading.value = false
  }
}
watch([month, endpoint], load, { immediate: true })
</script>

<template>
  <section class="panel padded ledger" :aria-labelledby="uid + '-title'" :aria-busy="loading">
    <header class="section-row ledger-heading">
      <div>
        <h2 :id="uid + '-title'">{{ t('Transaction history') }}</h2>
        <p class="hint">{{ t('Issued invoices, payments received and the balance owed.') }}</p>
      </div>
      <label class="ledger-picker" :for="uid + '-month'">
        {{ t('Statement month') }}
        <input :id="uid + '-month'" v-model.lazy="month" type="month" min="1900-01" :max="currentMonth"
          placeholder="YYYY-MM" pattern="[0-9]{4}-(0[1-9]|1[0-2])" :aria-invalid="!validMonth" />
      </label>
    </header>

    <p v-if="!validMonth" class="alert error" role="alert">{{ t('Choose a valid month up to the current month (YYYY-MM).') }}</p>
    <p v-else-if="loading" class="hint" role="status">{{ t('Loading transactions…') }}</p>
    <div v-else-if="error" class="alert error" role="alert">
      {{ error }} <button class="text-button" type="button" @click="load">{{ t('Try again') }}</button>
    </div>

    <template v-else-if="summary">
      <dl class="ledger-totals" :aria-label="t('Monthly totals')">
        <div><dt>{{ t('Opening balance') }}</dt><dd>{{ formatMoney(summary.openingBalance) }}</dd></div>
        <div><dt>{{ t('Invoiced') }}</dt><dd>{{ formatMoney(summary.invoicedTotal) }}</dd></div>
        <div><dt>{{ t('Paid') }}</dt><dd>{{ formatMoney(summary.paidTotal) }}</dd></div>
        <div class="ledger-closing"><dt>{{ t('Closing balance') }}</dt><dd>{{ formatMoney(summary.closingBalance) }}</dd></div>
      </dl>
      <p v-if="!summary.entries?.length" class="hint">{{ t('No invoices or payments posted this month.') }}</p>
      <div v-else class="table-wrap ledger-scroll" tabindex="0" role="region" :aria-label="t('Invoice and payment entries')">
        <table class="ledger-table">
          <caption class="ledger-sr-only">{{ t('Invoices and payments for {month}', { month: summary.month || month }) }}</caption>
          <thead><tr>
            <th scope="col">{{ t('Date') }}</th><th scope="col">{{ t('Transaction') }}</th><th scope="col">{{ t('Invoice / reference') }}</th>
            <th scope="col" class="right">{{ t('Amount') }}</th><th scope="col" class="right">{{ t('Balance') }}</th>
          </tr></thead>
          <tbody>
            <tr v-for="entry in summary.entries" :key="entry.type + '-' + entry.id">
              <td>{{ formatDate(entry.date) }}</td>
              <td>{{ entry.type === 'payment' ? t('Payment') : t('Invoice') }}</td>
              <td>
                <button v-if="linkOrders && entry.orderId" type="button" class="text-button ledger-ref"
                  @click="emit('open-order', entry.orderId)">{{ entry.invoiceNumber || t('Order {code}', { code: orderCode(entry.orderId) }) }}</button>
                <span v-else>{{ entry.invoiceNumber || (entry.orderId ? t('Order {code}', { code: orderCode(entry.orderId) }) : '—') }}</span>
                <small v-if="entry.reference" class="hint ledger-detail">{{ entry.reference }}</small>
                <a v-if="receiptLink(entry.receiptUrl)" class="text-button ledger-detail" :href="receiptLink(entry.receiptUrl)"
                  target="_blank" rel="noopener noreferrer">{{ t('View receipt') }} <span class="ledger-sr-only">{{ t('(opens in a new tab)') }}</span></a>
              </td>
              <td class="right ledger-number">{{ formatMoney(entry.type === 'payment' ? -Math.abs(Number(entry.amount)) : entry.amount) }}</td>
              <td class="right ledger-number">{{ formatMoney(entry.balance) }}</td>
            </tr>
          </tbody>
        </table>
      </div>
    </template>
  </section>
</template>

<style scoped>
.ledger { min-width: 0; }
.ledger-heading { align-items: flex-end; gap: 12px; }
.ledger-picker { min-width: 145px; }
.ledger-totals { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 8px; margin: 0 0 16px; }
.ledger-totals > div { padding: 10px 11px; min-width: 0; background: var(--group); border-radius: var(--r-md); }
.ledger-totals .ledger-closing { background: var(--b-inv-bg); }
.ledger-totals dt { color: var(--muted); font-size: 12px; font-weight: 600; }
.ledger-totals dd { margin: 4px 0 0; font-weight: 700; white-space: nowrap; font-variant-numeric: tabular-nums; overflow: hidden; text-overflow: ellipsis; }
.ledger-table { min-width: 550px; }
.ledger-table td { vertical-align: top; }
.ledger-table td:first-child, .ledger-number { white-space: nowrap; font-variant-numeric: tabular-nums; }
.ledger-ref { padding: 0; text-align: left; }
.ledger-detail { display: block; overflow-wrap: anywhere; }
.ledger-scroll:focus-visible { outline: 2px solid var(--accent, #245f49); outline-offset: -2px; }
.ledger-sr-only { position: absolute; width: 1px; height: 1px; padding: 0; margin: -1px; clip: rect(0, 0, 0, 0); overflow: hidden; white-space: nowrap; border: 0; }
@media (max-width: 690px) {
  .ledger-totals { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
@media (max-width: 480px) {
  .ledger-heading { flex-wrap: wrap; align-items: start; }
}
</style>
