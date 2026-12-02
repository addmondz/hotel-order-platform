<script setup>
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import Icon from '../Icon.vue'
import ListFooter from '../ui/ListFooter.vue'
import Pager from '../ui/Pager.vue'
import PortalTop from './PortalTop.vue'
import ListSwitch from './ListSwitch.vue'
import InvoiceDetail from './InvoiceDetail.vue'
import { usePaged } from '../ui/usePaged'
import { api } from '../api'
import { date, money, orderCode, plural } from '../format'
import { t } from '../i18n'
import { go, idParam, payBadge, payLabel, summary } from './store'

// Tagihan Saya (SPEC §5.1): outstanding strip, tabs Semua / Belum dibayar / Dibayar sebagian /
// Lunas, invoice cards on phones and a table from 900px. Amounts appear only here.
const emit = defineEmits(['fail'])
const STATES = ['due', 'partial', 'paid']
const state = ref('all')
let quiet = false
const list = usePaged(({ limit, offset }) => {
  const q = new URLSearchParams({ limit, offset })
  if (state.value !== 'all') q.set('state', state.value)
  return api('/portal/invoices?' + q)
}, {
  filters: {
    get: () => ({ state: state.value }),
    set: v => { quiet = true; state.value = STATES.includes(v.state) ? v.state : 'all'; nextTick(() => { quiet = false }) },
  },
})
const counts = computed(() => list.extra.value?.counts ?? {})
const tabs = computed(() => [{ key: 'all', label: t('All') }, { key: 'due', label: t('Unpaid') }, { key: 'partial', label: t('Partially paid') }, { key: 'paid', label: t('Paid') }])
const openId = computed(() => idParam('invoice'))
const guard = p => p?.catch?.(e => emit('fail', e))
const open = inv => go('/customer/invoices?invoice=' + inv.id, { state: { ptBack: true } })
const isCredit = inv => Number(inv.overpaid) > 0
watch(state, () => { if (!quiet) guard(list.reload({ push: true })) })
watch(openId, (id, before) => { if (!id && before) guard(list.loaded.value ? Promise.resolve(list.resume()) : list.start()) })
onMounted(() => { if (!openId.value) guard(list.start()) })
function tabKey(e, i) {
  const keys = tabs.value.map(x => x.key)
  if (e.key === 'ArrowRight' || e.key === 'ArrowLeft') {
    e.preventDefault()
    const next = keys[(i + (e.key === 'ArrowRight' ? 1 : keys.length - 1)) % keys.length]
    state.value = next
    nextTick(() => e.target.parentElement?.children[keys.indexOf(next)]?.focus())
  }
}
</script>

<template>
  <InvoiceDetail v-if="openId" :id="openId" @fail="e => emit('fail', e)" />
  <template v-else>
    <PortalTop heading :title="t('My bills')" :sub="list.loaded.value ? plural(counts.all ?? list.total.value, 'invoice') : ''" back :back-label="t('Back to the account')" @back="go('/customer/account')" />
    <div class="pt-pad pt-list-page">
      <h1 class="pt-page-title pt-d-only">{{ t('My bills') }}</h1>
      <ListSwitch current="invoices" />
      <div v-if="summary && summary.outstandingCount" class="pt-dstrip"><small>{{ t('Outstanding · {n} unpaid invoices', { n: summary.outstandingCount }) }}</small><b class="money">{{ money(summary.outstanding) }}</b></div>
      <div class="pt-utabs" role="tablist" :aria-label="t('Payment status')">
        <button v-for="(tab, i) in tabs" :key="tab.key" type="button" role="tab" :aria-selected="state === tab.key" :tabindex="state === tab.key ? 0 : -1" @click="state = tab.key" @keydown="tabKey($event, i)">
          {{ tab.label }}<span v-if="counts[tab.key] != null" class="c">{{ counts[tab.key] }}</span>
        </button>
      </div>
      <div v-if="list.error.value && !list.items.value.length" class="alert error" role="alert">{{ t('Your bills could not be loaded.') }} <button class="pt-btn" type="button" @click="guard(list.reload())"><Icon name="refresh" :size="18" /> {{ t('Try again') }}</button></div>
      <div v-if="list.loading.value && !list.items.value.length" class="pt-cards" aria-hidden="true"><div v-for="n in 3" :key="n" class="pt-oc pt-card-body"><span class="sk w60"></span><span class="sk w30" style="margin-top:10px"></span></div></div>
      <div v-else-if="list.loaded.value && !list.items.value.length && !list.error.value" class="pt-empty">
        <span class="ei"><Icon name="invoice" :size="34" /></span>
        <h2>{{ state === 'all' ? t('No invoices yet') : t('No invoices here') }}</h2>
        <p>{{ t('Invoices appear here once the supplier sends them.') }}</p>
      </div>
      <template v-if="list.items.value.length">
        <ul class="pt-cards inv-cards" style="list-style:none;margin:0">
          <li v-for="inv in list.items.value" :key="inv.id" class="pt-oc">
            <div class="oh"><div><b>{{ inv.invoiceNumber }}</b><small>{{ t('Issued {date}', { date: date(inv.issuedAt) }) }}</small></div><span class="badge" :class="payBadge(inv.paymentStatus)">{{ payLabel(inv.paymentStatus) }}</span></div>
            <div class="pt-ikv">
              <div><small>{{ t('Total') }}</small><b class="money">{{ money(inv.total) }}</b></div>
              <div><small>{{ t('Amount paid') }}</small><b class="money ok">{{ money(inv.paidTotal) }}</b></div>
              <div v-if="isCredit(inv)"><small>{{ t('Overpaid') }}</small><b class="money ok">{{ money(inv.overpaid) }}</b></div>
              <div v-else><small>{{ t('Balance due') }}</small><b class="money" :class="{ due: Number(inv.balance) > 0 }">{{ money(inv.balance) }}</b></div>
            </div>
            <div class="of"><button class="pt-btn link" type="button" style="margin-right:auto" @click="go('/customer/orders?order=' + inv.id, { state: { ptBack: true } })">{{ t('Order {code}', { code: orderCode(inv.id) }) }} <Icon name="arrow" :size="16" /></button>
              <button class="pt-btn" type="button" @click="open(inv)">{{ t('View details') }}</button></div>
          </li>
        </ul>
        <div class="pt-invt table-wrap">
          <table class="dt">
            <thead><tr><th>{{ t('Invoice') }}</th><th>{{ t('Issued') }}</th><th>{{ t('Status') }}</th><th class="num">{{ t('Total') }}</th><th class="num">{{ t('Amount paid') }}</th><th class="num">{{ t('Balance') }}</th><th><span class="sr-only">{{ t('Open') }}</span></th></tr></thead>
            <tbody>
              <tr v-for="inv in list.items.value" :key="inv.id">
                <td><a class="row-link" :href="'/customer/invoices?invoice=' + inv.id" @click.prevent="open(inv)">{{ inv.invoiceNumber }}</a></td>
                <td>{{ date(inv.issuedAt) }}</td>
                <td><span class="badge" :class="payBadge(inv.paymentStatus)">{{ payLabel(inv.paymentStatus) }}</span></td>
                <td class="num"><span class="money">{{ money(inv.total) }}</span></td>
                <td class="num"><span class="money">{{ money(inv.paidTotal) }}</span></td>
                <td class="num"><span class="money" :class="{ 'due-text': Number(inv.balance) > 0, 'credit-text': isCredit(inv) }">{{ isCredit(inv) ? '+' + money(inv.overpaid) : money(inv.balance) }}</span></td>
                <td class="num"><Icon name="arrow" :size="18" /></td>
              </tr>
            </tbody>
          </table>
        </div>
      </template>
      <ListFooter v-if="list.items.value.length" :count="list.items.value.length" :total="list.total.value" :loading="list.loading.value" :error="list.error.value" :has-more="list.hasMore.value" :appended="list.appended.value" @more="guard(list.more())" />
      <Pager v-if="list.total.value" :page="list.page.value" :per="list.per.value" :total="list.total.value" :loading="list.loading.value" @go="n => guard(list.goTo(n))" />
    </div>
  </template>
</template>
