<script setup>
import { computed, onMounted, ref } from 'vue'
import Icon from './Icon.vue'
import BrandLogo from './BrandLogo.vue'
import TransactionHistory from './TransactionHistory.vue'
import TabBar from './ui/TabBar.vue'
import AppearanceSetting from './ui/AppearanceSetting.vue'
import ShareOrder from './ui/ShareOrder.vue'
import { useScrolled } from './ui/useScrolled'
import { api, collection, resource } from './api'
import { date, money, orderCode, orderState, plural, stateLabel } from './format'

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
const catalog = ref(null)
const orders = ref([])
const cart = ref([])
const search = ref('')
const notes = ref('')
const pending = ref(false)
const error = ref('')
const notice = ref('')
const uncertain = ref(false)
const scrolled = useScrolled()
const supplierContact = import.meta.env.VITE_SUPPLIER_CONTACT || ''
const sellerName = import.meta.env.VITE_INVOICE_SELLER_NAME || 'OrderDesk'
const sellerAddress = import.meta.env.VITE_INVOICE_SELLER_ADDRESS || ''

const pages = {
  catalogue: { name: 'Catalog', icon: 'store' },
  cart: { name: 'Cart', icon: 'cart' },
  orders: { name: 'My orders', icon: 'orders' },
  account: { name: 'Account', icon: 'user' },
}
const brandName = computed(() => catalog.value?.hotel?.name || props.session.username)
const initial = computed(() => (brandName.value || 'H')[0].toUpperCase())
const cartCount = computed(() => {
  const total = cart.value.reduce((sum, row) => sum + (Number(row.quantity) || 0), 0)
  return Number.isInteger(total) ? total : cart.value.length
})
const tabs = computed(() => [
  { key: 'catalogue', label: 'Catalog', icon: 'store' },
  { key: 'cart', label: 'Cart', icon: 'cart', badge: cartCount.value, srLabel: cartCount.value ? 'Cart, ' + plural(cartCount.value, 'item') : 'Cart' },
  { key: 'orders', label: 'My orders', icon: 'orders' },
  { key: 'account', label: 'Account', avatar: initial.value },
])
const title = computed(() => details.value ? (details.value.invoiceNumber || 'Order ' + orderCode(details.value.id)) : pages[tab.value].name)
const filteredProducts = computed(() => {
  const term = search.value.trim().toLowerCase()
  return (catalog.value?.products ?? []).filter(p => [p.name, p.sku].some(v => String(v ?? '').toLowerCase().includes(term)))
})
const lineTotal = row => Math.round(Math.round(Number(row.price) * 100) * Math.round(Number(row.quantity) * 1000) / 1000) / 100
const estimate = computed(() => cart.value.reduce((total, line) => total + Math.round(lineTotal(line) * 100), 0) / 100)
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
async function loadCatalog() {
  catalog.value = await api('/portal/catalog')
  for (const row of cart.value) {
    const unit = catalog.value.products.find(p => p.id === row.productId)?.units.find(u => u.unit === row.unit)
    row.unavailable = !unit
    if (unit) row.price = unit.price
  }
}
async function loadOrders() {
  orders.value = collection(await api('/portal/orders'), 'orders')
}
onMounted(() => {
  if (route() === '/customer/transactions') setTab('account')
  return act(() => tab.value === 'orders' ? Promise.all([loadCatalog(), loadOrders()]) : loadCatalog())
})

function navigate(key) {
  if (controlsBusy.value) return
  setTab(key)
  details.value = null
  error.value = ''
  notice.value = ''
  search.value = key === 'catalogue' ? search.value : ''
  window.scrollTo(0, 0)
  if (key === 'catalogue' || key === 'cart') return act(loadCatalog)
  if (key === 'orders') return act(loadOrders)
}
function selectOrder(id) {
  return act(async () => {
    details.value = resource(await api('/portal/orders/' + encodeURIComponent(id)), 'order')
    setTab('orders')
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
        error.value = 'We couldn’t confirm the order was submitted. Check My orders before submitting the same order again.'
        window.scrollTo(0, 0)
        try { await loadOrders() } catch { /* Keep the original submission warning. */ }
        return
      }
      if (e.status === 400 || e.status === 409 || e.status === 422) {
        try { await loadCatalog() } catch { /* Keep the original validation reason. */ }
      }
      throw e
    }
    details.value = resource(submitted, 'order')
    cart.value = []
    notes.value = ''
    uncertain.value = false
    setTab('orders')
    notice.value = 'Order submitted. The supplier will confirm quantities before issuing the invoice.'
    window.scrollTo(0, 0)
  })
}
function printOrder() { window.print() }
</script>

<template>
  <div class="shell hotel-portal" :class="{ 'has-cartbar': tab === 'catalogue' && cart.length && !details }">
    <aside class="sidebar">
      <BrandLogo />
      <nav aria-label="Hotel portal">
        <span class="nav-caption">YOUR HOTEL</span>
        <button v-for="item in tabs" :key="item.key" type="button" :class="{ selected: tab === item.key }" :aria-current="tab === item.key ? 'page' : undefined" :disabled="controlsBusy" @click="navigate(item.key)">
          <Icon :name="pages[item.key].icon" /><span>{{ item.label }}</span>
          <span v-if="item.badge" class="nav-count"><span aria-hidden="true">{{ item.badge }}</span><span class="sr-only">, {{ plural(item.badge, 'item') }}</span></span>
        </button>
      </nav>
      <div class="sidebar-bottom">
        <div class="user-card"><span class="avatar">{{ initial }}</span><span class="user-name">{{ brandName }}<small>Hotel account</small></span></div>
        <button class="signout-button" type="button" :disabled="controlsBusy" @click="emit('sign-out')"><Icon name="logout" /> Sign out</button>
      </div>
    </aside>

    <main class="content">
      <header class="topbar" :class="{ scrolled, 'with-back': details }">
        <button v-if="details" class="icon-button" type="button" :disabled="controlsBusy" aria-label="Back to my orders" @click="navigate('orders')"><Icon name="back" :size="24" /></button>
        <span v-else class="topbar-brand"><span class="brand-symbol" aria-hidden="true">O</span><span class="wm">OrderDesk</span></span>
        <p class="mini" aria-hidden="true">{{ title }}</p>
        <div class="acts">
          <button v-if="details" class="icon-button" type="button" aria-label="Share order" @click="shareSheet?.open()"><Icon name="share" :size="22" /></button>
          <button v-if="details?.status === 'invoiced'" class="icon-button" type="button" aria-label="Print invoice" @click="printOrder"><Icon name="print" :size="22" /></button>
        </div>
      </header>
      <header class="page-head">
        <div class="page-title">
          <button v-if="details" class="back-link" type="button" :disabled="controlsBusy" @click="navigate('orders')"><Icon name="back" :size="18" /> My orders</button>
          <span v-if="details" class="badge" :class="'b-' + detailState">{{ stateLabel(detailState) }}</span>
          <h1>{{ title }}</h1>
          <p v-if="details">{{ orderCode(details.id) }} · {{ date(details.createdAt) }}</p>
          <p v-else-if="tab === 'catalogue'">Prices agreed for {{ brandName }}.</p>
          <p v-else-if="tab === 'cart'">Review quantities, then submit your order.</p>
          <p v-else-if="tab === 'orders'">Your submitted orders and issued invoices.</p>
          <p v-else>Your hotel’s invoices, payments and balance.</p>
        </div>
        <div class="page-actions">
          <button v-if="details?.status === 'invoiced'" class="primary desktop-only" type="button" @click="printOrder"><Icon name="print" /> Print invoice</button>
          <button v-else-if="tab === 'orders' && !details" class="secondary" type="button" :disabled="controlsBusy" @click="navigate('orders')">Refresh</button>
        </div>
      </header>

      <div v-if="error || sessionError" class="alert error" role="alert">{{ error || sessionError }}</div>
      <div v-if="notice" class="alert success" role="status">{{ notice }}</div>

      <!-- Catalog -->
      <template v-if="tab === 'catalogue'">
        <div class="filter-bar">
          <div class="search-row"><label class="search"><Icon name="search" /><input v-model="search" type="search" aria-label="Search products" placeholder="Product name or SKU" /></label></div>
        </div>
        <section class="list-panel" aria-label="Products" :aria-busy="pending">
          <div v-if="!catalog && pending" class="skeleton" aria-hidden="true"><div v-for="n in 4" :key="n" class="sk-row"><span class="sk w60"></span><span class="sk w30"></span></div></div>
          <div v-if="filteredProducts.length" class="dtable desktop-only t-catalog">
            <div class="thead" aria-hidden="true"><span>Product</span><span>SKU</span><span>Unit</span><span class="num">Price</span><span class="num">Quantity</span></div>
            <template v-for="product in filteredProducts" :key="product.id">
              <div v-for="(unit, ui) in product.units" :key="unit.unit" class="trow static" :class="{ cont: ui > 0 }">
                <span><b v-if="ui === 0" class="ell">{{ product.name }}</b><span v-else class="sr-only">{{ product.name }}</span></span>
                <span><template v-if="ui === 0"><span :class="{ muted: !product.sku }">{{ product.sku || '—' }}</span></template></span>
                <span>{{ unit.unit }}</span>
                <span class="num"><b>{{ money(unit.price) }}</b></span>
                <span class="num">
                  <span v-if="lineFor(product, unit)" class="stepper" role="group" :aria-label="'Quantity of ' + product.name + ' (' + unit.unit + ')'">
                    <button type="button" :aria-label="'Remove one ' + unit.unit" :disabled="controlsBusy" @click="step(lineFor(product, unit), -1)"><Icon name="minus" :size="18" /></button>
                    <span class="qv" aria-live="polite">{{ lineFor(product, unit).quantity }}</span>
                    <button type="button" :aria-label="'Add one ' + unit.unit" :disabled="controlsBusy" @click="step(lineFor(product, unit), 1)"><Icon name="plus" :size="18" /></button>
                  </span>
                  <button v-else type="button" class="secondary small add-btn" :aria-label="'Add ' + product.name + ' (' + unit.unit + ')'" :disabled="controlsBusy" @click="addItem(product, unit)"><Icon name="plus" :size="18" /> Add</button>
                </span>
              </div>
            </template>
          </div>
          <div v-if="filteredProducts.length" class="list mobile-list">
            <article v-for="product in filteredProducts" :key="product.id" class="pcard">
              <div class="pname">{{ product.name }}</div>
              <div v-if="product.sku" class="sku">{{ product.sku }}</div>
              <div v-for="unit in product.units" :key="unit.unit" class="unit-row">
                <span class="price">{{ money(unit.price) }} <small>/ {{ unit.unit }}</small></span>
                <span v-if="lineFor(product, unit)" class="stepper" role="group" :aria-label="'Quantity of ' + product.name + ' (' + unit.unit + ')'">
                  <button type="button" :aria-label="'Remove one ' + unit.unit" :disabled="controlsBusy" @click="step(lineFor(product, unit), -1)"><Icon name="minus" :size="18" /></button>
                  <span class="qv" aria-live="polite">{{ lineFor(product, unit).quantity }}</span>
                  <button type="button" :aria-label="'Add one ' + unit.unit" :disabled="controlsBusy" @click="step(lineFor(product, unit), 1)"><Icon name="plus" :size="18" /></button>
                </span>
                <button v-else type="button" class="secondary small add-btn" :aria-label="'Add ' + product.name + ' (' + unit.unit + ')'" :disabled="controlsBusy" @click="addItem(product, unit)"><Icon name="plus" :size="18" /> Add</button>
              </div>
            </article>
          </div>
          <div v-else-if="catalog" class="empty"><div class="empty-icon"><Icon name="products" :size="34" /></div><h2>{{ search ? 'No matching products' : 'No products listed yet' }}</h2></div>
          <div v-else-if="!pending" class="empty"><h2>Catalog unavailable</h2><button type="button" class="secondary" :disabled="controlsBusy" @click="act(loadCatalog)">Retry</button></div>
        </section>
        <button v-if="cart.length" class="cartbar" type="button" @click="navigate('cart')">
          <span class="sum">{{ plural(cartCount, 'item') }} · {{ money(estimate) }}</span>
          <span class="go">Review order <Icon name="arrow" :size="18" /></span>
        </button>
      </template>

      <!-- Cart -->
      <template v-else-if="tab === 'cart'">
        <form v-if="cart.length" class="cart-form" @submit.prevent="submitOrder">
          <section class="list-panel" aria-label="Cart">
            <div class="list">
              <div v-for="item in cart" :key="item.productId + ':' + item.unit" class="pcard">
                <div class="row"><span class="pname">{{ item.name }}</span><strong class="amt">{{ money(lineTotal(item)) }}</strong></div>
                <div class="sku">{{ money(item.price) }} / {{ item.unit }}</div>
                <div v-if="item.unavailable" class="alert error inline">No longer offered. Remove it to submit.</div>
                <div class="unit-row">
                  <button type="button" class="text-button danger-text" :disabled="controlsBusy" @click="cart.splice(cart.indexOf(item), 1)">Remove</button>
                  <span class="stepper" role="group" :aria-label="'Quantity of ' + item.name + ' (' + item.unit + ')'">
                    <button type="button" aria-label="Decrease quantity" :disabled="controlsBusy" @click="step(item, -1)"><Icon name="minus" :size="18" /></button>
                    <input v-model="item.quantity" class="qv-input" :aria-label="'Quantity for ' + item.name + ' (' + item.unit + ')'" type="number" required step="0.001" min="0.001" max="10000" inputmode="decimal" :disabled="controlsBusy" />
                    <button type="button" aria-label="Increase quantity" :disabled="controlsBusy" @click="step(item, 1)"><Icon name="plus" :size="18" /></button>
                  </span>
                </div>
              </div>
            </div>
          </section>
          <section class="panel padded stack">
            <label>Order notes (optional)<textarea v-model="notes" maxlength="1000" rows="2" :disabled="controlsBusy" placeholder="Delivery instructions or a purchase order reference"></textarea></label>
            <div class="foot-sum"><span>Estimated total</span><b>{{ money(estimate) }}</b></div>
            <p v-if="uncertain" class="hint">After checking that this order isn’t in My orders, you can try again.</p>
            <button v-if="uncertain" class="secondary block" type="button" :disabled="controlsBusy" @click="uncertain = false">I checked My orders</button>
            <button type="submit" class="primary block" :disabled="controlsBusy || uncertain || cart.some(row => row.unavailable)">{{ pending ? 'Submitting…' : 'Submit order · ' + money(estimate) }}</button>
            <p class="hint">Your supplier confirms quantities before issuing the invoice.</p>
          </section>
        </form>
        <div v-else class="empty"><div class="empty-icon"><Icon name="cart" :size="34" /></div><h2>Your cart is empty</h2><p>Add products from the catalog to start an order.</p><button class="primary" type="button" @click="navigate('catalogue')">Browse catalog</button></div>
      </template>

      <!-- My orders -->
      <section v-else-if="tab === 'orders' && !details" class="list-panel" aria-label="My orders">
        <div v-if="orders.length" class="dtable desktop-only t-myorders">
          <div class="thead" aria-hidden="true"><span>Order #</span><span>Invoice #</span><span>Date</span><span class="num">Items</span><span>Status</span><span class="num">Balance due</span><span class="num">Total</span></div>
          <button v-for="order in orders" :key="order.id" type="button" class="trow" :disabled="controlsBusy" @click="selectOrder(order.id)">
            <span><b class="ono">{{ orderCode(order.id) }}</b></span>
            <span><span class="sr-only">, </span><span :class="{ muted: !order.invoiceNumber }">{{ order.invoiceNumber || 'Not invoiced' }}</span></span>
            <span><span class="sr-only">, </span>{{ date(order.createdAt) }}</span>
            <span class="num"><span class="sr-only">, </span>{{ plural(order.items?.length || 0, 'item') }}</span>
            <span><span class="sr-only">, </span><span class="badge" :class="'b-' + orderState(order)">{{ stateLabel(orderState(order)) }}</span></span>
            <span class="num"><span class="sr-only">, </span><template v-if="orderState(order) === 'partial' || orderState(order) === 'invoiced'"><span class="due-text">{{ money(order.balance ?? order.total) }}</span><span class="sr-only"> due</span></template><span v-else-if="orderState(order) === 'paid'" class="muted">Paid</span><span v-else class="muted" aria-hidden="true">—</span></span>
            <span class="num"><span class="sr-only">, </span><span class="sr-only">total </span><b>{{ money(order.total) }}</b></span>
          </button>
        </div>
        <div v-if="orders.length" class="list mobile-list">
          <button v-for="order in orders" :key="order.id" type="button" class="row-item" :disabled="controlsBusy" @click="selectOrder(order.id)">
            <span class="row"><span class="ono">{{ orderCode(order.id) }}<small v-if="order.invoiceNumber"> · {{ order.invoiceNumber }}</small></span><span class="badge" :class="'b-' + orderState(order)">{{ stateLabel(orderState(order)) }}</span></span>
            <span class="row"><span class="meta">{{ date(order.createdAt) }} · {{ plural(order.items?.length || 0, 'item') }}</span><span class="right-col"><span v-if="orderState(order) === 'partial' || orderState(order) === 'invoiced'" class="due">{{ money(order.balance ?? order.total) }} due</span><span class="amt">{{ money(order.total) }}</span></span></span>
          </button>
        </div>
        <div v-else-if="!pending" class="empty"><div class="empty-icon"><Icon name="orders" :size="34" /></div><h2>No orders yet</h2><p>Place an order from the catalog to see it here.</p></div>
      </section>

      <template v-else-if="details">
        <section class="panel document" :class="{ 'print-document': details.status === 'invoiced' }">
          <header class="document-head"><div>
            <div class="eyebrow">{{ details.invoiceNumber ? 'INVOICE' : 'ORDER SUMMARY' }}</div><h2>{{ details.invoiceNumber || orderCode(details.id) }}</h2>
            <p>{{ details.issuedAt ? 'Issued ' + date(details.issuedAt) : 'Received ' + date(details.createdAt) }}</p>
          </div><span class="badge" :class="'b-' + detailState">{{ stateLabel(detailState) }}</span></header>
          <div class="document-parties">
            <div v-if="details.status === 'invoiced'"><span>From</span><strong>{{ sellerName }}</strong><span v-if="sellerAddress" class="seller-address">{{ sellerAddress }}</span></div>
            <div><span>{{ details.status === 'invoiced' ? 'Bill to' : 'Hotel' }}</span><strong>{{ details.customerName }}</strong></div>
          </div>
          <div class="table-wrap wide-only"><table>
            <thead><tr><th>Item</th><th>Unit</th><th class="right">Quantity</th><th class="right">Unit price</th><th class="right">Amount</th></tr></thead>
            <tbody><tr v-for="(item,i) in details.items" :key="i"><td>{{ item.productName }}</td><td>{{ item.unit }}</td><td class="right">{{ item.quantity }}</td><td class="right">{{ money(item.unitPrice) }}</td><td class="right">{{ money(item.lineTotal) }}</td></tr></tbody>
          </table></div>
          <div class="lines narrow-only">
            <div class="panel-head"><span>Items</span><span>{{ details.items.length }}</span></div>
            <div v-for="(l, i) in details.items" :key="i" class="line"><div><div class="n">{{ l.productName }}</div><div class="q">{{ l.quantity }} × {{ money(l.unitPrice) }} / {{ l.unit }}</div></div><div class="a">{{ money(l.lineTotal) }}</div></div>
          </div>
          <div class="order-total"><span>Total</span><strong>{{ money(details.total) }}</strong></div>
          <div v-if="details.status === 'invoiced' && details.balance != null" class="order-total paid-line"><span>{{ details.balance > 0 ? 'Balance due' : 'Paid in full' }}</span><strong :class="{ 'due-text': details.balance > 0 }">{{ money(details.balance) }}</strong></div>
          <p v-if="details.notes && details.status !== 'invoiced'" class="document-notes"><strong>Your notes</strong><br>{{ details.notes }}</p>
        </section>
        <p v-if="details.status === 'invoiced'" class="lock-note no-print" role="note"><Icon name="lock" :size="18" /><span><strong>Invoiced — locked.</strong> Your supplier has issued the invoice, so this order can’t be changed.</span></p>
        <div class="share-block no-print"><button class="secondary block" type="button" @click="shareSheet?.open()"><Icon name="share" /> Share order</button></div>
        <ShareOrder ref="shareSheet" :order="details" />
      </template>

      <!-- Account -->
      <template v-else-if="tab === 'account'">
        <div class="profile"><span class="avatar large-avatar">{{ initial }}</span><div><div class="nm">{{ brandName }}</div><div class="em">{{ session.username }}</div></div></div>
        <TransactionHistory :link-orders="true" @open-order="selectOrder" @sign-in-needed="emit('sign-in-needed')" />
        <AppearanceSetting />
        <div class="menu">
          <div class="menu-row static"><span class="ic"><Icon name="help" /></span><span class="tx">Need help or a password reset?<small>{{ supplierContact ? 'Contact supplier: ' + supplierContact : 'Contact your supplier directly.' }}</small></span></div>
          <button class="menu-row signout" type="button" :disabled="controlsBusy" @click="emit('sign-out')"><span class="ic"><Icon name="logout" /></span><span class="tx">Sign out</span></button>
        </div>
      </template>
    </main>

    <TabBar class="mobile-only" :tabs="tabs" :current="details ? 'orders' : tab" :disabled="controlsBusy" @select="navigate" />
  </div>
</template>
