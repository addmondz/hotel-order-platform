<script setup>
import { computed, ref, watch } from 'vue'
import Icon from '../Icon.vue'
import PortalTop from './PortalTop.vue'
import { api, resource } from '../api'
import { date, dateTime, day, orderCode, quantity } from '../format'
import { t } from '../i18n'
import { go, groupBadge, groupLabel, payBadge, payLabel } from './store'
import { editOrder, orderAgain } from './actions'

// Detail pesanan (SPEC §5.1): timeline, items (no prices), a link to the invoice, order info,
// "Pesan lagi" and "Ubah pesanan" (Ubah while the order is still editable).
const props = defineProps({ id: { type: String, required: true } })
const emit = defineEmits(['fail'])
const order = ref(null)
const error = ref('')
const busy = ref(false)
async function load() {
  error.value = ''
  try { order.value = resource(await api('/portal/orders/' + encodeURIComponent(props.id)), 'order') } catch (e) {
    if (e.status === 401) emit('fail', e)
    else error.value = e.status === 404 ? t('This order was not found.') : e.message
  }
}
watch(() => props.id, () => { order.value = null; load() }, { immediate: true })
const steps = computed(() => {
  const o = order.value
  if (!o) return []
  const at = key => o.timeline?.find(s => s.key === key)?.at ?? null
  const list = [
    { key: 'created', label: t('Order created'), at: at('created') },
    { key: 'invoiced', label: t('Confirmed by the supplier'), at: at('invoiced'), extra: o.invoiceNumber && at('invoiced') ? t('Invoice {number}', { number: o.invoiceNumber }) : '' },
    { key: 'packing', label: t('Being packed'), at: at('packing') },
    { key: 'shipped', label: t('Shipped'), at: at('shipped') },
    { key: 'completed', label: t('Completed'), at: at('completed') },
  ]
  // Packing counts as done once the order has shipped.
  if (list[3].at && !list[2].at) list[2].at = list[3].at
  const last = list.reduce((n, s, i) => (s.at ? i : n), 0)
  return list.map((s, i) => ({ ...s, done: i < last || (i === last && i === list.length - 1), current: i === last && i !== list.length - 1 }))
})
const packPercent = computed(() => order.value?.items.length ? Math.round(100 * order.value.packedCount / order.value.items.length) : 0)
const showPacking = computed(() => ['processing'].includes(order.value?.group) && order.value.packedCount > 0)
async function again() {
  if (busy.value) return
  busy.value = true
  try { await orderAgain(order.value) } catch (e) { emit('fail', e) } finally { busy.value = false }
}
const back = () => (window.history.state?.ptBack ? window.history.back() : go('/customer/orders'))
</script>

<template>
  <PortalTop heading :title="t('Order {code}', { code: orderCode(id) })" :sub="order ? groupLabel(order.group) : ''" back :back-label="t('Back to my orders')" @back="back" />
  <div class="pt-pad">
    <button class="pt-btn link pt-d-only" type="button" @click="back"><Icon name="back" :size="18" /> {{ t('My orders') }}</button>
    <div v-if="error" class="alert error" role="alert">{{ error }} <button class="pt-btn" type="button" @click="load">{{ t('Try again') }}</button></div>
    <div v-if="!order && !error" class="pt-card pt-card-body" aria-hidden="true" style="margin-top:12px"><span class="sk w60"></span><span class="sk w30" style="margin-top:10px"></span></div>
    <template v-if="order">
      <div class="pt-d-only" style="margin-top:8px"><h1 class="pt-page-title">{{ t('Order {code}', { code: orderCode(order.id) }) }} <span class="badge" :class="groupBadge(order.group)">{{ groupLabel(order.group) }}</span></h1></div>
      <div class="pt-detail">
        <div class="col">
          <section class="pt-card" :aria-label="t('Order status')">
            <header><h2>{{ t('Order status') }}</h2><small>{{ date(order.createdAt) }}</small></header>
            <p v-if="order.group === 'cancelled'" class="pt-card-body hint">{{ t('This order was cancelled.') }}</p>
            <ol v-else class="pt-tl" style="padding-top:12px">
              <li v-for="s in steps" :key="s.key" :class="{ done: s.done }" :aria-current="s.current ? 'step' : undefined">
                <span class="dot" aria-hidden="true"><Icon v-if="s.done" name="check" :size="14" /></span>
                <div>
                  <b>{{ s.label }}</b>
                  <small>{{ s.at ? dateTime(s.at) : t('Not yet') }}<template v-if="s.extra"> · {{ s.extra }}</template></small>
                  <div v-if="s.key === 'packing' && showPacking" class="pt-prog">
                    <div class="bar" role="progressbar" :aria-valuenow="order.packedCount" aria-valuemin="0" :aria-valuemax="order.items.length" :aria-label="t('Packed items')"><i :style="{ width: packPercent + '%' }"></i></div>
                    <p>{{ t('{done} of {total} items packed', { done: order.packedCount, total: order.items.length }) }}</p>
                  </div>
                </div>
              </li>
            </ol>
          </section>
          <section class="pt-card">
            <header><h2>{{ t('Items · {n}', { n: order.items.length }) }}</h2></header>
            <ul class="pt-il"><li v-for="l in order.items" :key="l.position"><span class="n">{{ l.productName }}<small v-if="l.productSku">{{ l.productSku }}</small></span><span class="q">{{ quantity(l.quantity) }}<small>{{ l.unit }}</small></span></li></ul>
          </section>
        </div>
        <div class="col">
          <button v-if="order.invoiceNumber && order.paymentStatus" class="pt-linkcard" type="button" @click="go('/customer/invoices?invoice=' + order.id, { state: { ptBack: true } })">
            <Icon name="file" :size="22" />
            <span class="tx">{{ t('Invoice {number}', { number: order.invoiceNumber }) }}<span class="badge" :class="payBadge(order.paymentStatus)">{{ payLabel(order.paymentStatus) }}</span></span>
            <Icon name="arrow" :size="20" />
          </button>
          <section class="pt-card">
            <header><h2>{{ t('Order info') }}</h2></header>
            <div class="pt-card-body"><dl class="pt-kv">
              <dt>{{ t('Delivery date') }}</dt><dd>{{ order.deliveryDate ? day(order.deliveryDate) : t('Not set') }}</dd>
              <template v-if="order.customerAddress"><dt>{{ t('Address') }}</dt><dd>{{ order.customerAddress }}</dd></template>
              <dt>{{ t('Notes') }}</dt><dd>{{ order.notes || '—' }}</dd>
            </dl></div>
          </section>
          <div class="pt-detail-acts">
            <button class="pt-btn primary block" type="button" :disabled="busy" @click="again"><Icon name="repeat" /> {{ t('Order again') }}</button>
            <button v-if="order.editable" class="pt-btn block" type="button" @click="editOrder(order)">{{ t('Change order') }}</button>
          </div>
        </div>
      </div>
    </template>
  </div>
</template>
