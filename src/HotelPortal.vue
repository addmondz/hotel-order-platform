<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import Icon from './Icon.vue'
import BrandLogo from './BrandLogo.vue'
import TransactionHistory from './TransactionHistory.vue'
import TabBar from './ui/TabBar.vue'
import SettingsGroups from './ui/SettingsGroups.vue'
import ShareOrder from './ui/ShareOrder.vue'
import SearchField from './ui/SearchField.vue'
import Pager from './ui/Pager.vue'
import ListFooter from './ui/ListFooter.vue'
import { useScrolled } from './ui/useScrolled'
import { usePaged, isDesktop } from './ui/usePaged'
import { api, collection, resource } from './api'
import { date, money, orderCode, orderState, plural, quantity, stateLabel } from './format'
import { business, lineMinorOf, MONEY_SCALE } from './settings'
import PrintButton from './print/PrintButton.vue'
import { printNota, setActiveNota } from './print/printNota'
import { t } from './i18n'

const props = defineProps({ session: Object, busy: Boolean, sessionError: String })
const emit = defineEmits(['sign-out', 'sign-in-needed'])
const ownerPaths = { catalogue: '/customer/catalog', cart: '/customer/cart', orders: '/customer/orders', account: '/customer/account' }
const route = () => window.location.pathname.replace(/\/+$/, '')
const initialTab = () => route() === '/customer/transactions' ? 'account' : (Object.keys(ownerPaths).find(key => ownerPaths[key] === route()) || 'catalogue')
const tab = ref(initialTab())
function setTab(key) {
  tab.value = key
  if (ownerPaths[key] !== route()) window.history.replaceState(window.history.state, '', ownerPaths[key])
}
const details = ref(null)
const hotel = ref(null)
// Full catalog, only used to check the cart against current prices and availability.
const lookup = ref(null)
const cart = ref([])
const search = ref('')
const notes = ref('')
const pending = ref(false)
const error = ref('')
const notice = ref('')
const uncertain = ref(false)
const scrolled = useScrolled()
const supplierContact = import.meta.env.VITE_SUPPLIER_CONTACT || ''
// Seller block: the supplier's Settings > Business.
const sellerName = computed(() => business.value.name || 'OrderDesk')
const sellerAddress = computed(() => business.value.address)
let listScroll = 0

const catalogList = usePaged(async ({ limit, offset }) => {
  const q = new URLSearchParams({ limit, offset })
  if (search.value.trim()) q.set('q', search.value.trim())
  const data = await api('/portal/catalog?' + q)
  if (data?.hotel) hotel.value = data.hotel
  return data
})
const orderList = usePaged(({ limit, offset }) => api('/portal/orders?' + new URLSearchParams({ limit, offset })))
const lists = { catalogue: catalogList, orders: orderList }

const pages = computed(() => ({
  catalogue: { name: t('Catalog'), icon: 'store' },
  cart: { name: t('Cart'), icon: 'cart' },
  orders: { name: t('My orders'), icon: 'orders' },
  account: { name: t('Account'), icon: 'user' },
}))
const brandName = computed(() => hotel.value?.name || props.session.username)
const initial = computed(() => (brandName.value || 'H')[0].toUpperCase())
const cartCount = computed(() => {
  const total = cart.value.reduce((sum, row) => sum + (Number(row.quantity) || 0), 0)
  return Number.isInteger(total) ? total : cart.value.length
})
const tabs = computed(() => [
  { key: 'catalogue', label: t('Catalog'), icon: 'store' },
  { key: 'cart', label: t('Cart'), icon: 'cart', badge: cartCount.value, srLabel: cartCount.value ? t('Cart') + ', ' + plural(cartCount.value, 'item') : t('Cart') },
  { key: 'orders', label: t('My orders'), icon: 'orders' },
  { key: 'account', label: t('Account'), avatar: initial.value },
])
const title = computed(() => details.value ? (details.value.invoiceNumber || t('Order {code}', { code: orderCode(details.value.id) })) : pages.value[tab.value].name)
// Amounts are worked out in hundredths, rounded like the server.
const lineMinor = row => lineMinorOf(row.price, row.quantity)
const lineTotal = row => lineMinor(row) / MONEY_SCALE
const estimate = computed(() => cart.value.reduce((total, line) => total + lineMinor(line), 0) / MONEY_SCALE)
const controlsBusy = computed(() => props.busy || pending.value)
const shareSheet = ref(null)
const detailState = computed(() => orderState(details.value))

async function act(run) {
  if (pending.value) return
  pending.value = true
  error.value = ''
  try {
    await run()
  } catch (e) {
    if (e.status === 401) emit('sign-in-needed')
    else error.value = e.message
  } finally {
    pending.value = false
  }
}
async function guard(promise) {
  try { await promise } catch (e) { if (e.status === 401) emit('sign-in-needed') }
}
async function loadLookup() {
  const data = await api('/portal/catalog')
  lookup.value = data
  if (data?.hotel) hotel.value = data.hotel
  for (const row of cart.value) {
    const unit = (data.products ?? []).find(p => p.id === row.productId)?.units.find(u => u.unit === row.unit)
    row.unavailable = !unit
    if (unit) row.price = unit.price
  }
}
function startTab(key) {
  if (key === 'catalogue') return guard(catalogList.start())
  if (key === 'orders') return guard(orderList.start())
  if (key === 'cart') return act(loadLookup)
}
onMounted(() => {
  if (route() === '/customer/transactions') setTab('account')
  if (tab.value !== 'catalogue' && !hotel.value) guard(loadLookup())
  return startTab(tab.value)
})

let searchTimer = 0
watch(search, () => {
  clearTimeout(searchTimer)
  searchTimer = setTimeout(() => { if (tab.value === 'catalogue') guard(catalogList.reload()) }, 300)
})

function navigate(key) {
  if (controlsBusy.value) return
  const fromDetail = details.value && key === 'orders' && tab.value === 'orders' && orderList.loaded.value
  for (const [k, list] of Object.entries(lists)) if (k !== key) list.leave()
  setTab(key)
  details.value = null
  error.value = ''
  notice.value = ''
  if (fromDetail) {
    orderList.resume()
    requestAnimationFrame(() => window.scrollTo(0, listScroll))
    return
  }
  window.scrollTo(0, 0)
  return startTab(key)
}
function selectOrder(id) {
  return act(async () => {
    if (tab.value === 'orders' && !details.value) listScroll = window.scrollY
    else listScroll = 0
    const order = resource(await api('/portal/orders/' + encodeURIComponent(id)), 'order')
    if (tab.value !== 'orders') { catalogList.leave(); setTab('orders'); orderList.clear() }
    else orderList.leave()
    details.value = order
    window.scrollTo(0, 0)
  })
}
const lineFor = (product, unit) => cart.value.find(l => l.productId === product.id && l.unit === unit.unit)
function addItem(product, unit) {
  if (controlsBusy.value) return
  const line = lineFor(product, unit)
  if (line) line.quantity = (Number(line.quantity) || 0) + 1
  else cart.value.push({ productId: product.id, name: product.name, unit: unit.unit, price: unit.price, quantity: 1 })
}
function step(line, delta) {
  if (controlsBusy.value) return
  const next = Math.round(((Number(line.quantity) || 0) + delta) * 1000) / 1000
  if (next <= 0) cart.value.splice(cart.value.indexOf(line), 1)
  else line.quantity = Math.min(next, 10000)
}
function submitOrder() {
  if (controlsBusy.value || !cart.value.length || uncertain.value || cart.value.some(row => row.unavailable)) return
  return act(async () => {
    let submitted
    try {
      submitted = await api('/portal/orders', 'POST', {
        items: cart.value.map(({ productId, unit, quantity }) => ({ productId, unit, quantity: Number(quantity) })),
        notes: notes.value.trim(),
      })
    } catch (e) {
      if (!e.status || e.status >= 500) {
        uncertain.value = true
        setTab('orders')
        error.value = t('We couldn’t confirm the order was submitted. Check My orders before submitting the same order again.')
        window.scrollTo(0, 0)
        await guard(orderList.reload())
        return
      }
      if (e.status === 400 || e.status === 409 || e.status === 422) {
        try { await loadLookup() } catch { /* Keep the original validation reason. */ }
      }
      throw e
    }
    details.value = resource(submitted, 'order')
    cart.value = []
    notes.value = ''
    uncertain.value = false
    listScroll = 0
    orderList.clear()
    setTab('orders')
    notice.value = t('Order submitted. The supplier will confirm quantities before issuing the invoice.')
    window.scrollTo(0, 0)
  })
}
// Printed invoice (NOTA); the portal payload already carries the payments.
const notaSource = () => ({ doc: details.value, printedBy: props.session?.username })
watch(() => details.value?.status === 'invoiced' ? details.value.id : null, id => setActiveNota(id ? notaSource : null), { immediate: true })
function printOrder(paper) {
  if (details.value?.status === 'invoiced') printNota(notaSource(), typeof paper === 'string' ? paper : undefined)
}
</script>

<template>
  <div class="shell hotel-portal" :class="{ 'has-cartbar': tab === 'catalogue' && cart.length && !details }">
    <aside class="sidebar">
      <BrandLogo />
      <nav :aria-label="t('Hotel portal')">
        <span class="nav-caption">{{ t('YOUR HOTEL') }}</span>
        <button v-for="item in tabs" :key="item.key" type="button" :class="{ selected: tab === item.key }" :aria-current="tab === item.key ? 'page' : undefined" :disabled="controlsBusy" @click="navigate(item.key)">
          <Icon :name="pages[item.key].icon" /><span>{{ item.label }}</span>
          <span v-if="item.badge" class="nav-count"><span aria-hidden="true">{{ item.badge }}</span><span class="sr-only">, {{ plural(item.badge, 'item') }}</span></span>
        </button>
      </nav>
      <div class="sidebar-bottom">
        <div class="user-card"><span class="avatar">{{ initial }}</span><span class="user-name">{{ brandName }}<small>{{ t('Hotel account') }}</small></span></div>
        <button class="signout-button" type="button" :disabled="controlsBusy" @click="emit('sign-out')"><Icon name="logout" /> {{ t('Sign out') }}</button>
      </div>
    </aside>

    <main class="content">
      <header class="topbar" :class="{ scrolled, 'with-back': details }">
        <button v-if="details" class="icon-button" type="button" :disabled="controlsBusy" :aria-label="t('Back to my orders')" @click="navigate('orders')"><Icon name="back" :size="24" /></button>
        <span v-else class="topbar-brand"><span class="brand-symbol" aria-hidden="true">O</span><span class="wm">OrderDesk</span></span>
        <p class="mini" aria-hidden="true">{{ title }}</p>
        <div class="acts">
          <button v-if="details" class="icon-button" type="button" :aria-label="t('Share order')" @click="shareSheet?.open()"><Icon name="share" :size="22" /></button>
          <button v-if="details?.status === 'invoiced'" class="icon-button" type="button" :aria-label="t('Print invoice')" @click="printOrder()"><Icon name="print" :size="22" /></button>
        </div>
      </header>
      <header class="page-head">
        <div class="page-title">
          <button v-if="details" class="back-link" type="button" :disabled="controlsBusy" @click="navigate('orders')"><Icon name="back" :size="18" /> {{ t('My orders') }}</button>
          <span v-if="details" class="badge" :class="'b-' + detailState">{{ stateLabel(detailState) }}</span>
          <h1>{{ title }}</h1>
          <p v-if="details">{{ orderCode(details.id) }} · {{ date(details.createdAt) }}</p>
          <p v-else-if="tab === 'catalogue'">{{ t('Prices agreed for {hotel}.', { hotel: brandName }) }}</p>
          <p v-else-if="tab === 'cart'">{{ t('Review quantities, then submit your order.') }}</p>
          <p v-else-if="tab === 'orders'">{{ t('Your submitted orders and issued invoices.') }}</p>
          <p v-else>{{ t('Your hotel’s invoices, payments and balance.') }}</p>
        </div>
        <div class="page-actions">
          <PrintButton v-if="details?.status === 'invoiced'" class="desktop-only" @print="printOrder" />
          <button v-else-if="tab === 'orders' && !details" class="secondary" type="button" :disabled="controlsBusy" @click="guard(orderList.reload())">{{ t('Refresh') }}</button>
        </div>
      </header>

      <div v-if="error || sessionError" class="alert error" role="alert">{{ error || sessionError }}</div>
      <div v-if="notice" class="alert success" role="status">{{ notice }}</div>

      <!-- Catalog -->
      <template v-if="tab === 'catalogue'">
        <div class="filter-bar">
          <div class="search-row"><SearchField v-model="search" :label="t('Search products')" :placeholder="t('Product name or SKU')" /></div>
        </div>
        <section class="list-panel" :aria-label="t('Products')" :aria-busy="catalogList.loading.value">
          <p v-if="catalogList.loaded.value" class="list-count">{{ plural(catalogList.total.value, 'product') }}</p>
          <div v-if="!catalogList.items.value.length && catalogList.loading.value" class="skeleton" aria-hidden="true"><div v-for="n in 3" :key="n" class="sk-row"><span class="sk w60"></span><span class="sk w30"></span></div></div>
          <div v-if="catalogList.items.value.length" class="dtable desktop-only t-catalog" :class="{ 'is-loading': catalogList.loading.value }">
            <div class="thead" aria-hidden="true"><span>{{ t('Product') }}</span><span>{{ t('SKU') }}</span><span>{{ t('Unit') }}</span><span class="num">{{ t('Price') }}</span><span class="num">{{ t('Quantity') }}</span></div>
            <template v-for="product in catalogList.items.value" :key="product.id">
              <div v-for="(unit, ui) in product.units" :key="unit.unit" class="trow static" :class="{ cont: ui > 0 }">
                <span><b v-if="ui === 0" class="ell">{{ product.name }}</b><span v-else class="sr-only">{{ product.name }}</span></span>
                <span><template v-if="ui === 0"><span :class="{ muted: !product.sku }">{{ product.sku || '—' }}</span></template></span>
                <span>{{ unit.unit }}</span>
                <span class="num"><b>{{ money(unit.price) }}</b></span>
                <span class="num">
                  <span v-if="lineFor(product, unit)" class="stepper" role="group" :aria-label="t('Quantity of {product} ({unit})', { product: product.name, unit: unit.unit })">
                    <button type="button" :aria-label="t('Remove one {unit}', { unit: unit.unit })" :disabled="controlsBusy" @click="step(lineFor(product, unit), -1)"><Icon name="minus" :size="18" /></button>
                    <span class="qv" aria-live="polite">{{ quantity(lineFor(product, unit).quantity) }}</span>
                    <button type="button" :aria-label="t('Add one {unit}', { unit: unit.unit })" :disabled="controlsBusy" @click="step(lineFor(product, unit), 1)"><Icon name="plus" :size="18" /></button>
                  </span>
                  <button v-else type="button" class="secondary small add-btn" :aria-label="t('Add {product} ({unit})', { product: product.name, unit: unit.unit })" :disabled="controlsBusy" @click="addItem(product, unit)"><Icon name="plus" :size="18" /> {{ t('Add') }}</button>
                </span>
              </div>
            </template>
          </div>
          <div v-if="catalogList.items.value.length" class="list mobile-list">
            <article v-for="product in catalogList.items.value" :key="product.id" class="pcard">
              <div class="pname">{{ product.name }}</div>
              <div v-if="product.sku" class="sku">{{ product.sku }}</div>
              <div v-for="unit in product.units" :key="unit.unit" class="unit-row">
                <span class="price">{{ money(unit.price) }} <small>/ {{ unit.unit }}</small></span>
                <span v-if="lineFor(product, unit)" class="stepper" role="group" :aria-label="t('Quantity of {product} ({unit})', { product: product.name, unit: unit.unit })">
                  <button type="button" :aria-label="t('Remove one {unit}', { unit: unit.unit })" :disabled="controlsBusy" @click="step(lineFor(product, unit), -1)"><Icon name="minus" :size="18" /></button>
                  <span class="qv" aria-live="polite">{{ quantity(lineFor(product, unit).quantity) }}</span>
                  <button type="button" :aria-label="t('Add one {unit}', { unit: unit.unit })" :disabled="controlsBusy" @click="step(lineFor(product, unit), 1)"><Icon name="plus" :size="18" /></button>
                </span>
                <button v-else type="button" class="secondary small add-btn" :aria-label="t('Add {product} ({unit})', { product: product.name, unit: unit.unit })" :disabled="controlsBusy" @click="addItem(product, unit)"><Icon name="plus" :size="18" /> {{ t('Add') }}</button>
              </div>
            </article>
          </div>
          <div v-else-if="catalogList.loaded.value && !catalogList.loading.value" class="empty"><div class="empty-icon"><Icon name="products" :size="34" /></div><h2>{{ search ? t('No matching products') : t('No products listed yet') }}</h2></div>
          <div v-else-if="catalogList.error.value" class="empty"><h2>{{ t('Catalog unavailable') }}</h2><button type="button" class="secondary" :disabled="controlsBusy" @click="guard(catalogList.reload({ keepPage: true }))">{{ t('Try again') }}</button></div>
          <ListFooter v-if="catalogList.items.value.length" :count="catalogList.items.value.length" :total="catalogList.total.value" :loading="catalogList.loading.value" :error="catalogList.error.value" @more="catalogList.more()" />
          <Pager v-if="catalogList.total.value" :page="catalogList.page.value" :per="catalogList.per.value" :total="catalogList.total.value" :loading="catalogList.loading.value" :label="t('Catalog pages')" @go="catalogList.goTo" @per="catalogList.setPer" />
        </section>
        <button v-if="cart.length" class="cartbar" type="button" @click="navigate('cart')">
          <span class="sum">{{ plural(cartCount, 'item') }} · {{ money(estimate) }}</span>
          <span class="go">{{ t('Review order') }} <Icon name="arrow" :size="18" /></span>
        </button>
      </template>

      <!-- Cart -->
      <template v-else-if="tab === 'cart'">
        <form v-if="cart.length" class="cart-form" @submit.prevent="submitOrder">
          <section class="list-panel" :aria-label="t('Cart')">
            <div class="list">
              <div v-for="item in cart" :key="item.productId + ':' + item.unit" class="pcard">
                <div class="row"><span class="pname">{{ item.name }}</span><strong class="amt">{{ money(lineTotal(item)) }}</strong></div>
                <div class="sku">{{ money(item.price) }} / {{ item.unit }}</div>
                <div v-if="item.unavailable" class="alert error inline">{{ t('No longer offered. Remove it to submit.') }}</div>
                <div class="unit-row">
                  <button type="button" class="text-button danger-text" :disabled="controlsBusy" @click="cart.splice(cart.indexOf(item), 1)">{{ t('Remove') }}</button>
                  <span class="stepper" role="group" :aria-label="t('Quantity of {product} ({unit})', { product: item.name, unit: item.unit })">
                    <button type="button" :aria-label="t('Decrease quantity')" :disabled="controlsBusy" @click="step(item, -1)"><Icon name="minus" :size="18" /></button>
                    <input v-model="item.quantity" class="qv-input" :aria-label="t('Quantity for {product} ({unit})', { product: item.name, unit: item.unit })" type="number" required step="0.001" min="0.001" max="10000" inputmode="decimal" :disabled="controlsBusy" />
                    <button type="button" :aria-label="t('Increase quantity')" :disabled="controlsBusy" @click="step(item, 1)"><Icon name="plus" :size="18" /></button>
                  </span>
                </div>
              </div>
            </div>
          </section>
          <section class="panel padded stack">
            <label>{{ t('Order notes (optional)') }}<textarea v-model="notes" maxlength="1000" rows="2" :disabled="controlsBusy" :placeholder="t('Delivery instructions or a purchase order reference')"></textarea></label>
            <div class="foot-sum"><span>{{ t('Estimated total') }}</span><b>{{ money(estimate) }}</b></div>
            <p v-if="uncertain" class="hint">{{ t('After checking that this order isn’t in My orders, you can try again.') }}</p>
            <button v-if="uncertain" class="secondary block" type="button" :disabled="controlsBusy" @click="uncertain = false">{{ t('I checked My orders') }}</button>
            <button type="submit" class="primary block" :disabled="controlsBusy || uncertain || cart.some(row => row.unavailable)">{{ pending ? t('Submitting…') : t('Submit order · {amount}', { amount: money(estimate) }) }}</button>
            <p class="hint">{{ t('Your supplier confirms quantities before issuing the invoice.') }}</p>
          </section>
        </form>
        <div v-else class="empty"><div class="empty-icon"><Icon name="cart" :size="34" /></div><h2>{{ t('Your cart is empty') }}</h2><p>{{ t('Add products from the catalog to start an order.') }}</p><button class="primary" type="button" @click="navigate('catalogue')">{{ t('Browse catalog') }}</button></div>
      </template>

      <!-- My orders -->
      <section v-else-if="tab === 'orders' && !details" class="list-panel" :aria-label="t('My orders')" :aria-busy="orderList.loading.value">
        <div v-if="!orderList.items.value.length && orderList.loading.value" class="skeleton" aria-hidden="true"><div v-for="n in 3" :key="n" class="sk-row"><span class="sk w60"></span><span class="sk w30"></span></div></div>
        <div v-if="orderList.items.value.length" class="dtable desktop-only t-myorders" :class="{ 'is-loading': orderList.loading.value }">
          <div class="thead" aria-hidden="true"><span>{{ t('Order #') }}</span><span>{{ t('Invoice #') }}</span><span>{{ t('Date') }}</span><span class="num">{{ t('Items') }}</span><span>{{ t('Status') }}</span><span class="num">{{ t('Balance due') }}</span><span class="num">{{ t('Total') }}</span></div>
          <button v-for="order in orderList.items.value" :key="order.id" type="button" class="trow" :disabled="controlsBusy" @click="selectOrder(order.id)">
            <span><b class="ono">{{ orderCode(order.id) }}</b></span>
            <span><span class="sr-only">, </span><span :class="{ muted: !order.invoiceNumber }">{{ order.invoiceNumber || t('Not invoiced') }}</span></span>
            <span><span class="sr-only">, </span>{{ date(order.createdAt) }}</span>
            <span class="num"><span class="sr-only">, </span>{{ plural(order.items?.length || 0, 'item') }}</span>
            <span><span class="sr-only">, </span><span class="badge" :class="'b-' + orderState(order)">{{ stateLabel(orderState(order)) }}</span></span>
            <span class="num"><span class="sr-only">, </span><template v-if="orderState(order) === 'partial' || orderState(order) === 'invoiced'"><span class="due-text">{{ money(order.balance ?? order.total) }}</span><span class="sr-only"> {{ t('due') }}</span></template><span v-else-if="orderState(order) === 'paid' && Number(order.overpaid) > 0" class="credit-text">{{ t('Overpaid {amount}', { amount: money(order.overpaid) }) }}</span><span v-else-if="orderState(order) === 'paid'" class="muted">{{ t('Paid') }}</span><span v-else class="muted" aria-hidden="true">—</span></span>
            <span class="num"><span class="sr-only">, </span><span class="sr-only">{{ t('total') }} </span><b>{{ money(order.total) }}</b></span>
          </button>
        </div>
        <div v-if="orderList.items.value.length" class="list mobile-list">
          <button v-for="order in orderList.items.value" :key="order.id" type="button" class="row-item" :disabled="controlsBusy" @click="selectOrder(order.id)">
            <span class="row"><span class="ono">{{ orderCode(order.id) }}<small v-if="order.invoiceNumber"> · {{ order.invoiceNumber }}</small></span><span class="badge" :class="'b-' + orderState(order)">{{ stateLabel(orderState(order)) }}</span></span>
            <span class="row"><span class="meta">{{ date(order.createdAt) }} · {{ plural(order.items?.length || 0, 'item') }}</span><span class="right-col"><span v-if="orderState(order) === 'partial' || orderState(order) === 'invoiced'" class="due">{{ t('{amount} due', { amount: money(order.balance ?? order.total) }) }}</span><span class="amt">{{ money(order.total) }}</span></span></span>
          </button>
        </div>
        <div v-else-if="orderList.loaded.value && !orderList.loading.value" class="empty"><div class="empty-icon"><Icon name="orders" :size="34" /></div><h2>{{ t('No orders yet') }}</h2><p>{{ t('Place an order from the catalog to see it here.') }}</p></div>
        <div v-if="orderList.error.value && !orderList.items.value.length" class="alert error inline-retry" role="alert">{{ orderList.error.value }} <button class="text-button" type="button" @click="guard(orderList.reload({ keepPage: true }))">{{ t('Try again') }}</button></div>
        <ListFooter v-if="orderList.items.value.length" :count="orderList.items.value.length" :total="orderList.total.value" :loading="orderList.loading.value" :error="orderList.error.value" @more="orderList.more()" />
        <Pager v-if="orderList.total.value" :page="orderList.page.value" :per="orderList.per.value" :total="orderList.total.value" :loading="orderList.loading.value" :label="t('Order pages')" @go="orderList.goTo" @per="orderList.setPer" />
      </section>

      <template v-else-if="details">
        <section class="panel document" :class="{ 'print-document': details.status === 'invoiced' }">
          <header class="document-head"><div>
            <div class="eyebrow">{{ details.invoiceNumber ? t('INVOICE') : t('ORDER SUMMARY') }}</div><h2>{{ details.invoiceNumber || orderCode(details.id) }}</h2>
            <p>{{ details.issuedAt ? t('Issued {date}', { date: date(details.issuedAt) }) : t('Received {date}', { date: date(details.createdAt) }) }}</p>
            <p v-if="details.revisedAt" class="revised-note">{{ t('Revised {date}', { date: date(details.revisedAt) }) }}</p>
          </div><span class="badge" :class="'b-' + detailState">{{ stateLabel(detailState) }}</span></header>
          <div class="document-parties">
            <div v-if="details.status === 'invoiced'"><span>{{ t('From') }}</span><strong>{{ sellerName }}</strong><span v-if="sellerAddress" class="seller-address">{{ sellerAddress }}</span></div>
            <div><span>{{ details.status === 'invoiced' ? t('Bill to') : t('Hotel') }}</span><strong>{{ details.customerName }}</strong></div>
          </div>
          <div class="table-wrap wide-only"><table>
            <thead><tr><th>{{ t('Item') }}</th><th>{{ t('Unit') }}</th><th class="right">{{ t('Quantity') }}</th><th class="right">{{ t('Unit price') }}</th><th class="right">{{ t('Amount') }}</th></tr></thead>
            <tbody><tr v-for="(item,i) in details.items" :key="i"><td>{{ item.productName }}</td><td>{{ item.unit }}</td><td class="right">{{ quantity(item.quantity) }}</td><td class="right amount">{{ money(item.unitPrice) }}</td><td class="right amount">{{ money(item.lineTotal) }}</td></tr></tbody>
          </table></div>
          <div class="lines narrow-only">
            <div class="panel-head"><span>{{ t('Items') }}</span><span>{{ details.items.length }}</span></div>
            <div v-for="(l, i) in details.items" :key="i" class="line"><div><div class="n">{{ l.productName }}</div><div class="q">{{ quantity(l.quantity) }} × {{ money(l.unitPrice) }} / {{ l.unit }}</div></div><div class="a">{{ money(l.lineTotal) }}</div></div>
          </div>
          <div class="order-total"><span>{{ t('Total') }}</span><strong>{{ money(details.total) }}</strong></div>
          <div v-if="details.status === 'invoiced' && Number(details.overpaid) > 0" class="order-total paid-line"><span>{{ t('Received') }}</span><strong>{{ money(details.paidTotal) }}</strong></div>
          <div v-if="details.status === 'invoiced' && Number(details.overpaid) > 0" class="order-total paid-line credit-line"><span>{{ t('Overpaid') }} · {{ t('credit') }}</span><strong class="credit-text">{{ money(details.overpaid) }}</strong></div>
          <div v-else-if="details.status === 'invoiced' && details.balance != null" class="order-total paid-line"><span>{{ details.balance > 0 ? t('Balance due') : t('Paid in full') }}</span><strong :class="{ 'due-text': details.balance > 0 }">{{ money(details.balance) }}</strong></div>
          <p v-if="details.notes && details.status !== 'invoiced'" class="document-notes"><strong>{{ t('Your notes') }}</strong><br>{{ details.notes }}</p>
        </section>
        <div class="share-block no-print">
          <button class="secondary block" type="button" @click="shareSheet?.open()"><Icon name="share" /> {{ t('Share order') }}</button>
          <PrintButton v-if="details.status === 'invoiced'" class="mobile-only" block @print="printOrder" />
        </div>
        <ShareOrder ref="shareSheet" :order="details" />
      </template>

      <!-- Account -->
      <template v-else-if="tab === 'account'">
        <div class="profile"><span class="avatar large-avatar">{{ initial }}</span><div><div class="nm">{{ brandName }}</div><div class="em">{{ session.username }}</div></div></div>
        <TransactionHistory :link-orders="true" @open-order="selectOrder" @sign-in-needed="emit('sign-in-needed')" />
        <SettingsGroups @sign-in-needed="emit('sign-in-needed')" />
        <div class="menu">
          <div class="menu-row static"><span class="ic"><Icon name="help" /></span><span class="tx">{{ t('Need help or a password reset?') }}<small>{{ supplierContact ? t('Contact supplier: {contact}', { contact: supplierContact }) : t('Contact your supplier directly.') }}</small></span></div>
          <button class="menu-row signout" type="button" :disabled="controlsBusy" @click="emit('sign-out')"><span class="ic"><Icon name="logout" /></span><span class="tx">{{ t('Sign out') }}</span></button>
        </div>
      </template>
    </main>

    <TabBar class="mobile-only" :tabs="tabs" :current="details ? 'orders' : tab" :disabled="controlsBusy" @select="navigate" />
  </div>
</template>
