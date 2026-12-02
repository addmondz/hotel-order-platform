<script setup>
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import Icon from '../Icon.vue'
import ListFooter from '../ui/ListFooter.vue'
import Pager from '../ui/Pager.vue'
import PortalTop from './PortalTop.vue'
import ListSwitch from './ListSwitch.vue'
import OrderDetail from './OrderDetail.vue'
import { usePaged } from '../ui/usePaged'
import { api } from '../api'
import { dateTime, orderCode, plural, quantity } from '../format'
import { t } from '../i18n'
import { GROUPS, go, groupBadge, groupLabel, idParam, payBadge, payLabel } from './store'
import { editOrder, orderAgain } from './actions'

// Pesanan Saya (SPEC §5.1): status tabs Semua / Menunggu / Diproses / Dikirim / Selesai /
// Dibatalkan with counts, and order cards without any amounts. ?order=ID opens the detail.
const emit = defineEmits(['fail'])
const group = ref('all')
let quiet = false
const list = usePaged(({ limit, offset }) => {
  const q = new URLSearchParams({ limit, offset })
  if (group.value !== 'all') q.set('group', group.value)
  return api('/portal/orders?' + q)
}, {
  filters: {
    get: () => ({ group: group.value }),
    set: v => { quiet = true; group.value = GROUPS.includes(v.group) ? v.group : 'all'; nextTick(() => { quiet = false }) },
  },
})
const counts = computed(() => list.extra.value?.counts ?? {})
const tabs = computed(() => [{ key: 'all', label: t('All') }, ...GROUPS.map(g => ({ key: g, label: groupLabel(g) }))])
const openId = computed(() => idParam('order'))
const guard = p => p?.catch?.(e => emit('fail', e))
const busyAgain = ref(0)
async function again(order) {
  if (busyAgain.value) return
  busyAgain.value = order.id
  try { await orderAgain(order) } catch (e) { emit('fail', e) } finally { busyAgain.value = 0 }
}
function pick(key) { if (group.value !== key) group.value = key }
watch(group, () => { if (!quiet) guard(list.reload({ push: true })) })
watch(openId, (id, before) => { if (!id && before) guard(list.loaded.value ? Promise.resolve(list.resume()) : list.start()) })
onMounted(() => { if (!openId.value) guard(list.start()) })
function tabKey(e, i) {
  const keys = tabs.value.map(x => x.key)
  if (e.key === 'ArrowRight' || e.key === 'ArrowLeft') {
    e.preventDefault()
    const next = keys[(i + (e.key === 'ArrowRight' ? 1 : keys.length - 1)) % keys.length]
    pick(next)
    nextTick(() => e.target.parentElement?.children[keys.indexOf(next)]?.focus())
  }
}
</script>

<template>
  <OrderDetail v-if="openId" :id="openId" @fail="e => emit('fail', e)" />
  <template v-else>
    <PortalTop heading :title="t('My orders')" :sub="list.loaded.value ? plural(counts.all ?? list.total.value, 'order') : ''" back :back-label="t('Back to the account')" @back="go('/customer/account')" />
    <div class="pt-pad pt-list-page">
      <h1 class="pt-page-title pt-d-only">{{ t('My orders') }}</h1>
      <ListSwitch current="orders" />
      <div class="pt-utabs" role="tablist" :aria-label="t('Order status')">
        <button v-for="(tab, i) in tabs" :key="tab.key" type="button" role="tab" :aria-selected="group === tab.key" :tabindex="group === tab.key ? 0 : -1" @click="pick(tab.key)" @keydown="tabKey($event, i)">
          {{ tab.label }}<span v-if="counts[tab.key] != null" class="c">{{ counts[tab.key] }}</span>
        </button>
      </div>
      <div v-if="list.error.value && !list.items.value.length" class="alert error" role="alert">{{ t('Your orders could not be loaded.') }} <button class="pt-btn" type="button" @click="guard(list.reload())">{{ t('Try again') }}</button></div>
      <div v-if="list.loading.value && !list.items.value.length" class="pt-cards" aria-hidden="true"><div v-for="n in 3" :key="n" class="pt-oc pt-card-body"><span class="sk w60"></span><span class="sk w30" style="margin-top:10px"></span></div></div>
      <div v-else-if="list.loaded.value && !list.items.value.length && !list.error.value" class="pt-empty">
        <span class="ei"><Icon name="orders" :size="34" /></span>
        <h2>{{ group === 'all' ? t('No orders yet') : t('No orders here') }}</h2>
        <p>{{ group === 'all' ? t('Orders you send from the catalog appear here.') : t('There are no orders with this status.') }}</p>
        <button class="pt-btn primary" type="button" @click="go('/customer/catalog')">{{ t('Open the catalog') }}</button>
      </div>
      <ul v-if="list.items.value.length" class="pt-cards" style="list-style:none;margin:0" :aria-busy="list.loading.value">
        <li v-for="o in list.items.value" :key="o.id" class="pt-oc" :class="{ 'muted-card': o.group === 'cancelled' }">
          <div class="oh"><div><b>{{ t('Order {code}', { code: orderCode(o.id) }) }}</b><small>{{ dateTime(o.createdAt) }}</small></div><span class="badge" :class="groupBadge(o.group)">{{ groupLabel(o.group) }}</span></div>
          <ul class="ol"><li v-for="l in o.items.slice(0, 2)" :key="l.position"><span class="n" :title="l.productName">{{ l.productName }}</span><span class="q">×{{ quantity(l.quantity) }}<small>{{ l.unit }}</small></span></li></ul>
          <p v-if="o.items.length > 2" class="more">{{ t('+{n} more items', { n: o.items.length - 2 }) }}</p>
          <div v-if="o.invoiceNumber && o.paymentStatus" class="inv"><span><Icon name="file" :size="18" />{{ o.invoiceNumber }}</span><span class="badge" :class="payBadge(o.paymentStatus)">{{ payLabel(o.paymentStatus) }}</span></div>
          <div class="of">
            <span class="cnt">{{ plural(o.items.length, 'item') }}</span>
            <button v-if="o.editable" class="pt-btn outline" type="button" @click="editOrder(o)">{{ t('Change') }}</button>
            <button v-if="o.group !== 'pending'" class="pt-btn outline" type="button" :disabled="busyAgain === o.id" @click="again(o)">{{ t('Order again') }}</button>
            <button class="pt-btn" type="button" @click="go('/customer/orders?order=' + o.id, { state: { ptBack: true } })">{{ t('View details') }}</button>
          </div>
        </li>
      </ul>
      <ListFooter v-if="list.items.value.length" :count="list.items.value.length" :total="list.total.value" :loading="list.loading.value" :error="list.error.value" :has-more="list.hasMore.value" :appended="list.appended.value" @more="guard(list.more())" />
      <Pager v-if="list.total.value" :page="list.page.value" :per="list.per.value" :total="list.total.value" :loading="list.loading.value" @go="n => guard(list.goTo(n))" />
    </div>
  </template>
</template>
