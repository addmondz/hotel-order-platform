<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import Icon from '../Icon.vue'
import PortalTop from './PortalTop.vue'
import { api } from '../api'
import { date, day, money, orderCode, quantity } from '../format'
import { t } from '../i18n'
import { go, payBadge, payLabel } from './store'
import { printNota, setActiveNota } from '../print/printNota'

// Detail tagihan (SPEC §5.1): header, priced items, totals with "Sisa tagihan", payments,
// and "Cetak / Unduh PDF" through the NOTA print layout (Save as PDF in the print dialog).
const props = defineProps({ id: { type: String, required: true }, username: String })
const emit = defineEmits(['fail'])
const inv = ref(null)
const error = ref('')
async function load() {
  error.value = ''
  try { inv.value = await api('/portal/invoices/' + encodeURIComponent(props.id)) } catch (e) {
    if (e.status === 401) emit('fail', e)
    else error.value = e.status === 404 ? t('This invoice was not found.') : e.message
  }
}
watch(() => props.id, () => { inv.value = null; load() }, { immediate: true })
const source = () => ({ doc: inv.value, printedBy: props.username })
watch(inv, v => setActiveNota(v ? source : null))
onBeforeUnmount(() => setActiveNota(null))
const print = () => inv.value && printNota(source())
const credit = computed(() => Number(inv.value?.overpaid) > 0)
const back = () => (window.history.state?.ptBack ? window.history.back() : go('/customer/invoices'))
</script>

<template>
  <PortalTop :title="inv?.invoiceNumber || t('Invoice')" :sub="inv ? payLabel(inv.paymentStatus) : ''" back :back-label="t('Back to my bills')" @back="back" />
  <div class="pt-pad">
    <button class="pt-btn link pt-d-only" type="button" @click="back"><Icon name="back" :size="18" /> {{ t('My bills') }}</button>
    <div v-if="error" class="alert error" role="alert">{{ error }} <button class="pt-btn" type="button" @click="load">{{ t('Try again') }}</button></div>
    <div v-if="!inv && !error" class="pt-card pt-card-body" aria-hidden="true" style="margin-top:12px"><span class="sk w60"></span><span class="sk w30" style="margin-top:10px"></span></div>
    <div v-if="inv" class="pt-detail">
      <div class="col">
        <section class="pt-card">
          <div class="pt-card-body">
            <div style="display:flex;justify-content:space-between;gap:12px;align-items:flex-start"><h1 class="pt-page-title" style="overflow-wrap:anywhere">{{ inv.invoiceNumber }}</h1><span class="badge" :class="payBadge(inv.paymentStatus)">{{ payLabel(inv.paymentStatus) }}</span></div>
            <dl class="pt-kv" style="margin-top:12px">
              <dt>{{ t('Issued') }}</dt><dd>{{ date(inv.issuedAt) }}<span v-if="inv.revisedAt" class="pt-revised">{{ t('Revised {date}', { date: date(inv.revisedAt) }) }}</span></dd>
              <dt>{{ t('Order') }}</dt><dd><a href="#" @click.prevent="go('/customer/orders?order=' + inv.id, { state: { ptBack: true } })">{{ orderCode(inv.id) }}</a></dd>
              <dt>{{ t('Ordered by') }}</dt><dd>{{ inv.customerName }}<template v-if="inv.customerAddress"><br><span class="muted" style="font-weight:400">{{ inv.customerAddress }}</span></template></dd>
            </dl>
          </div>
        </section>
        <section class="pt-card">
          <header><h2>{{ t('Items · {n}', { n: inv.items.length }) }}</h2></header>
          <ul class="pt-il">
            <li v-for="l in inv.items" :key="l.position">
              <span class="n">{{ l.productName }}<small>{{ quantity(l.quantity) }} {{ l.unit }} × {{ l.unitPrice == null ? '—' : money(l.unitPrice) }}</small></span>
              <span class="q money">{{ l.lineTotal == null ? '—' : money(l.lineTotal) }}</span>
            </li>
          </ul>
          <div class="pt-tt">
            <div><span>{{ t('Invoice total') }}</span><b class="money">{{ money(inv.total) }}</b></div>
            <div><span>{{ t('Already paid') }}</span><span class="money ok">{{ money(inv.paidTotal) }}</span></div>
            <div v-if="credit" class="bal credit"><span>{{ t('Overpaid') }}</span><b class="money">{{ money(inv.overpaid) }}</b></div>
            <div v-else-if="inv.status === 'refunded'" class="bal paid"><span>{{ t('Refunded') }}</span><b class="money">{{ money(0) }}</b></div>
            <div v-else class="bal" :class="{ paid: Number(inv.balance) <= 0 }"><span>{{ t('Balance due') }}</span><b class="money">{{ money(inv.balance) }}</b></div>
          </div>
        </section>
      </div>
      <div class="col">
        <section class="pt-card">
          <header><h2>{{ t('Payments · {n}', { n: inv.payments.length }) }}</h2></header>
          <ul v-if="inv.payments.length" class="pt-il">
            <li v-for="(p, i) in inv.payments" :key="i"><span class="n">{{ p.reference || t('Payment') }}<small>{{ day(p.paidOn) }}</small></span><span class="q money">{{ money(p.amount) }}</span></li>
          </ul>
          <p v-else class="pt-card-body hint">{{ t('No payments recorded yet.') }}</p>
        </section>
        <p class="hint">{{ t('Opens the printable invoice. Choose “Save as PDF” to download it.') }}</p>
        <button class="pt-btn primary block pt-d-only" type="button" @click="print"><Icon name="print" /> {{ t('Print / Download PDF') }}</button>
      </div>
    </div>
  </div>
  <div v-if="inv" class="pt-float pt-m-only"><button class="pt-btn primary block" type="button" @click="print"><Icon name="print" /> {{ t('Print / Download PDF') }}</button></div>
</template>
