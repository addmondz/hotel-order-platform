<script setup>
import { computed, nextTick, onMounted, ref } from 'vue'
import Icon from './Icon.vue'
import BrandLogo from './BrandLogo.vue'
import PasswordField from './PasswordField.vue'
import HotelPortal from './HotelPortal.vue'
import HotelAccountTools from './HotelAccountTools.vue'
import InvoicePayments from './InvoicePayments.vue'
import AppearanceSetting from './ui/AppearanceSetting.vue'
import ShareOrder from './ui/ShareOrder.vue'
import Sheet from './ui/Sheet.vue'
import ConfirmDialog from './ui/ConfirmDialog.vue'
import TabBar from './ui/TabBar.vue'
import { useScrolled } from './ui/useScrolled'
import { api, collection, resource } from './api'
import { date, dateKey, money, orderCode, orderState, plural, stateLabel } from './format'

const currentPath = () => window.location.pathname.replace(/\/+$/, '') || '/'
const staffPaths = { orders: '/admin/orders', customers: '/admin/hotels', products: '/admin/products', invoices: '/admin/invoices', prices: '/admin/prices', more: '/admin/more' }
const customerPaths = ['/customer', '/customer/catalog', '/customer/cart', '/customer/orders', '/customer/transactions', '/customer/account']
const isStaffPath = path => path === '/admin' || Object.values(staffPaths).includes(path)
const isCustomerPath = path => customerPaths.includes(path)

// Remember the page a signed-out visitor asked for so we can return there after sign-in.
const requestedParam = new URLSearchParams(window.location.search).get('next') || ''
const startPath = currentPath()
const requestedPath = ref(isStaffPath(startPath) || isCustomerPath(startPath) ? startPath : (isStaffPath(requestedParam) || isCustomerPath(requestedParam) ? requestedParam : ''))
const pageForPath = path => Object.keys(staffPaths).find(key => staffPaths[key] === path) || 'orders'

const nav = [
  { key: 'orders', label: 'Orders', icon: 'orders', subtitle: 'WhatsApp and hotel portal orders, ready to invoice.' },
  { key: 'customers', label: 'Customers', icon: 'customers', subtitle: 'The hotels and hostels your team supplies.' },
  { key: 'products', label: 'Products', icon: 'products', subtitle: 'Selling units and base prices for your catalogue.' },
  { key: 'invoices', label: 'Invoices', icon: 'invoice', subtitle: 'Issued invoices, payments received and balances due.' },
  { key: 'prices', label: 'Customer prices', icon: 'prices', subtitle: 'Agreed rates for each customer without changing the catalogue.' },
  { key: 'more', label: 'More', icon: 'more', subtitle: 'Settings, prices and your account.' },
]
const sidebarNav = nav.filter(n => n.key !== 'more')
const page = ref(pageForPath(startPath))
const section = computed(() => nav.find(entry => entry.key === page.value))
const mode = ref('')
const loading = ref(true)
const session = ref(null)
const isHotelSession = computed(() => session.value?.role === 'hotel')
const busy = ref(false)
const error = ref('')
const notice = ref('')
const credentials = ref({ username: '', password: '' })
const orders = ref([])
const customers = ref([])
const products = ref([])
const prices = ref([])
const draft = ref(null)
const orderDraft = ref(null)
const orderSheet = ref(false)
const orderView = ref(null)
const search = ref('')
const filter = ref('all')
const invoiceFilter = ref('all')
const productFilter = ref('all')
const dateFrom = ref('')
const dateTo = ref('')
const pricingCustomer = ref('')
const pricingDraft = ref(null)
const confirm = ref(null)
const dateSheet = ref(false)
const shareSheet = ref(null)
const loginAlert = ref(null)
const usernameInput = ref(null)
const scrolled = useScrolled()

const sellerName = import.meta.env.VITE_INVOICE_SELLER_NAME || 'OrderDesk'
const sellerAddress = import.meta.env.VITE_INVOICE_SELLER_ADDRESS || ''
const supplierContact = import.meta.env.VITE_SUPPLIER_CONTACT || ''
const supplierHref = computed(() => /^(mailto:|tel:|https?:\/\/)/.test(supplierContact) ? supplierContact
  : /@/.test(supplierContact) ? 'mailto:' + supplierContact
  : /^\+?[0-9 ()-]{6,}$/.test(supplierContact) ? 'tel:' + supplierContact.replace(/[^0-9+]/g, '') : '')
let localItemId = 0
let pricingRequest = 0

const matching = (values, term) => values.some(v => String(v ?? '').toLowerCase().includes(term.toLowerCase().trim()))
const monthKey = dateKey(new Date()).slice(0, 7)
const orderStats = computed(() => {
  const list = orders.value
  return {
    open: list.filter(o => o.status === 'open').length,
    due: list.reduce((sum, o) => sum + (o.status === 'invoiced' ? Number(o.balance ?? o.total) : 0), 0),
    month: list.reduce((sum, o) => sum + (o.status !== 'cancelled' && dateKey(o.createdAt).slice(0, 7) === monthKey ? Number(o.total) : 0), 0),
  }
})
const orderChips = computed(() => {
  const count = state => orders.value.filter(o => orderState(o) === state).length
  return [
    { key: 'all', label: 'All', count: orders.value.length },
    ...['open', 'partial', 'invoiced', 'paid', 'cancelled'].map(key => ({ key, label: stateLabel(key), count: count(key) })),
  ]
})
const filteredOrders = computed(() => orders.value.filter(o =>
  (filter.value === 'all' || orderState(o) === filter.value) &&
  (!dateFrom.value || dateKey(o.createdAt) >= dateFrom.value) &&
  (!dateTo.value || dateKey(o.createdAt) <= dateTo.value) &&
  matching([orderCode(o.id), o.customerName, o.customerPhone, o.invoiceNumber], search.value)
))
const invoices = computed(() => orders.value.filter(o => o.status === 'invoiced'))
const invoiceChips = computed(() => [
  { key: 'all', label: 'All', count: invoices.value.length },
  { key: 'due', label: 'Unpaid', count: invoices.value.filter(o => orderState(o) === 'invoiced').length },
  { key: 'partial', label: 'Partially paid', count: invoices.value.filter(o => orderState(o) === 'partial').length },
  { key: 'paid', label: 'Paid', count: invoices.value.filter(o => orderState(o) === 'paid').length },
])
const filteredInvoices = computed(() => invoices.value.filter(o => {
  const state = orderState(o)
  return (invoiceFilter.value === 'all' || (invoiceFilter.value === 'due' ? state === 'invoiced' : state === invoiceFilter.value)) &&
    matching([orderCode(o.id), o.customerName, o.invoiceNumber], search.value)
}).sort((a, b) => String(b.issuedAt).localeCompare(String(a.issuedAt))))
const unpaidCount = computed(() => invoices.value.filter(o => orderState(o) !== 'paid').length)
const invoiceDue = computed(() => invoices.value.reduce((sum, o) => sum + Number(o.balance ?? o.total), 0))
const filteredCustomers = computed(() => customers.value.filter(c => matching([c.name, c.phone, c.notes], search.value)))
const productChips = computed(() => [
  { key: 'all', label: 'All', count: products.value.length },
  { key: 'active', label: 'Active', count: products.value.filter(p => p.active !== false).length },
  { key: 'inactive', label: 'Inactive', count: products.value.filter(p => p.active === false).length },
])
const filteredProducts = computed(() => products.value.filter(p =>
  (productFilter.value === 'all' || (productFilter.value === 'active') === (p.active !== false)) && matching([p.name, p.sku], search.value)))
const productFor = id => products.value.find(p => String(p.id) === String(id))
const unitFor = (id, unit) => productFor(id)?.units?.find(u => u.unit === unit)
const lineCents = ({ quantity, unitPrice, suggestedPrice }) =>
  Math.round(Math.round(Number(unitPrice === '' || unitPrice == null ? suggestedPrice : unitPrice) * 100) * Math.round(Number(quantity) * 1000) / 1000)
const estimatedTotal = computed(() => (orderDraft.value?.items ?? []).reduce((sum, item) => sum + lineCents(item), 0) / 100)
const savedOrder = computed(() => mode.value === 'view-order' ? orderView.value : null)
const savedState = computed(() => orderState(savedOrder.value))
const pageTitle = computed(() => mode.value === 'view-order' ? savedOrder.value.customerName
  : mode.value === 'edit-customer' ? (draft.value.id ? draft.value.name || 'Edit customer' : 'New customer')
  : mode.value === 'edit-product' ? (draft.value.id ? draft.value.name || 'Edit product' : 'New product')
  : section.value.label)
const backLabel = computed(() => savedOrder.value && page.value === 'invoices' ? 'Invoices' : section.value.label)
const createAction = computed(() => mode.value ? null
  : page.value === 'orders' ? { label: 'New order', run: newOrder }
  : page.value === 'customers' ? { label: 'New customer', run: () => editCustomer() }
  : page.value === 'products' ? { label: 'New product', run: () => editProduct() }
  : null)
const initial = computed(() => (session.value?.username || 'S')[0].toUpperCase())
const tabs = computed(() => [
  { key: 'orders', label: 'Orders', icon: 'orders', badge: orderStats.value.open, srLabel: orderStats.value.open ? 'Orders, ' + orderStats.value.open + ' open' : 'Orders' },
  { key: 'customers', label: 'Customers', icon: 'customers' },
  { key: 'products', label: 'Products', icon: 'products' },
  { key: 'invoices', label: 'Invoices', icon: 'invoice', dot: unpaidCount.value > 0, srLabel: unpaidCount.value ? 'Invoices, ' + unpaidCount.value + ' unpaid' : 'Invoices' },
  { key: 'more', label: 'More', avatar: initial.value },
])
const dateChipLabel = computed(() => {
  if (!dateFrom.value && !dateTo.value) return 'Date'
  const short = v => new Intl.DateTimeFormat('en-MY', { day: 'numeric', month: 'short', timeZone: 'UTC' }).format(new Date(v + 'T00:00:00Z'))
  return (dateFrom.value ? short(dateFrom.value) : '…') + ' – ' + (dateTo.value ? short(dateTo.value) : '…')
})
const validLine = item => item.productId !== '' && item.unit && Number(item.quantity) > 0
const canSaveOrder = computed(() => !!orderDraft.value && orderDraft.value.customerId !== '' && orderDraft.value.items.length > 0 && orderDraft.value.items.every(validLine))
const hasSearch = computed(() => !mode.value && ['orders', 'invoices', 'customers', 'products'].includes(page.value))
function focusSearch() {
  const input = document.querySelector('.search input')
  if (!input) return
  window.scrollTo({ top: Math.max(0, input.getBoundingClientRect().top + window.scrollY - 120), behavior: 'smooth' })
  input.focus({ preventScroll: true })
}
const basePrice = p => productFor(p.productId)?.units?.find(u => u.unit === p.unit)?.price ?? null
const tabKey = computed(() => page.value === 'prices' ? 'more' : page.value)

function syncSessionUrl() {
  const path = currentPath()
  let target = '/'
  if (session.value) {
    if (isHotelSession.value) target = isCustomerPath(path) ? path : '/customer'
    else target = isStaffPath(path) ? path : staffPaths.orders
  } else if (requestedPath.value) {
    target = '/?next=' + encodeURIComponent(requestedPath.value)
  }
  if (path + window.location.search !== target) window.history.replaceState(window.history.state, '', target)
}
function routeAfterSignIn() {
  const wanted = requestedPath.value
  requestedPath.value = ''
  if (wanted && (isHotelSession.value ? isCustomerPath(wanted) : isStaffPath(wanted))) {
    window.history.replaceState(window.history.state, '', wanted)
    if (!isHotelSession.value) page.value = pageForPath(wanted)
  }
  syncSessionUrl()
}
function clearMessages() {
  error.value = ''
  notice.value = ''
}
async function action(run) {
  if (busy.value) return
  clearMessages()
  busy.value = true
  try {
    return await run()
  } catch (e) {
    error.value = e.message
    if (e.status === 401 && session.value) sessionEnded()
  } finally {
    busy.value = false
  }
}

async function refresh() {
  if (!session.value || isHotelSession.value) return
  const [orderData, customerData, productData] = await Promise.all([api('/orders'), api('/customers'), api('/products')])
  orders.value = collection(orderData, 'orders')
  customers.value = collection(customerData, 'customers')
  products.value = collection(productData, 'products')
}
onMounted(async () => {
  try {
    session.value = resource(await api('/me'), 'user')
    requestedPath.value = ''
    syncSessionUrl()
    if (!isHotelSession.value && page.value === 'prices') navigate('prices', false)
    await refresh()
  } catch (e) {
    if (e.status !== 401) error.value = e.message
  } finally {
    syncSessionUrl()
    loading.value = false
  }
})
function signIn() {
  return action(async () => {
    session.value = resource(await api('/login', 'POST', credentials.value), 'user')
    credentials.value.password = ''
    filter.value = 'all'
    dateFrom.value = ''
    dateTo.value = ''
    mode.value = ''
    if (!isHotelSession.value) page.value = 'orders'
    routeAfterSignIn()
    await refresh()
  }).then(async () => {
    if (!session.value && error.value) {
      await nextTick()
      loginAlert.value?.focus()
    }
  })
}
function sessionEnded() {
  requestedPath.value = currentPath()
  session.value = null
  orderSheet.value = false
  confirm.value = null
  syncSessionUrl()
  credentials.value.password = ''
  error.value = 'Your session ended. Sign in again to continue.'
}
function signOut() {
  return action(async () => {
    await api('/logout', 'POST')
    session.value = null
    requestedPath.value = ''
    syncSessionUrl()
    prices.value = []
    orders.value = []
    customers.value = []
    products.value = []
    pricingCustomer.value = ''
    navigate('orders', false)
  })
}

function navigate(key, updateUrl = true) {
  if (updateUrl && session.value && !isHotelSession.value && staffPaths[key] && currentPath() !== staffPaths[key]) {
    window.history.replaceState(window.history.state, '', staffPaths[key])
  }
  page.value = key
  if (key === 'prices') {
    pricingRequest++
    pricingCustomer.value = ''
    pricingDraft.value = null
    prices.value = []
  }
  mode.value = ''
  orderView.value = null
  draft.value = null
  search.value = ''
  clearMessages()
  window.scrollTo(0, 0)
}
function back() {
  mode.value = ''
  orderView.value = null
  draft.value = null
  clearMessages()
  window.scrollTo(0, 0)
}

async function loadPrices(id) {
  const request = ++pricingRequest
  prices.value = []
  if (!id) return false
  const rows = collection(await api('/prices?customerId=' + encodeURIComponent(id)), 'prices')
  if (request !== pricingRequest) return false
  prices.value = rows
  return true
}
function clientPrice(productId, unit) {
  return prices.value.find(p => String(p.productId) === String(productId) && p.unit === unit)
}
function applySuggestion(item) {
  const productUnit = unitFor(item.productId, item.unit)
  const override = clientPrice(item.productId, item.unit)
  item.suggestedPrice = Number(override?.price ?? productUnit?.price ?? 0)
  item.priceSource = override ? 'Customer price' : 'Base price'
}
function setProduct(item) {
  const product = productFor(item.productId)
  item.unit = product?.units?.[0]?.unit ?? ''
  item.unitPrice = ''
  applySuggestion(item)
}
function setUnit(item) {
  item.unitPrice = ''
  applySuggestion(item)
}
function addLine() {
  orderDraft.value.items.push({ key: ++localItemId, productId: '', unit: '', quantity: 1, unitPrice: '', suggestedPrice: 0, priceSource: '' })
}
function newOrder() {
  if (busy.value) return
  clearMessages()
  pricingRequest++
  prices.value = []
  orderDraft.value = { customerId: '', notes: '', items: [] }
  orderSheet.value = true
}
function changeOrderCustomer() {
  return action(async () => {
    if (await loadPrices(orderDraft.value.customerId)) {
      for (const item of orderDraft.value.items) {
        item.unitPrice = ''
        applySuggestion(item)
      }
    }
  })
}
function openOrder(id) {
  return action(async () => {
    orderView.value = resource(await api('/orders/' + id), 'order')
    if (page.value !== 'invoices') page.value = 'orders'
    mode.value = 'view-order'
    window.scrollTo(0, 0)
  })
}
function editOrder() {
  return action(async () => {
    const o = orderView.value
    await loadPrices(o.customerId)
    orderDraft.value = {
      id: o.id,
      revision: o.revision,
      source: o.source,
      customerId: o.customerId,
      notes: o.notes || '',
      items: o.items.map(line => ({ ...line, key: ++localItemId, suggestedPrice: line.unitPrice, priceSource: 'Saved price' })),
    }
    orderDraftSnapshot = JSON.stringify(draftShape(orderDraft.value))
    orderSheet.value = true
  })
}
function closeOrderSheet() {
  if (busy.value) return
  const d = orderDraft.value
  const entered = d && !d.id && (d.items.some(i => i.productId !== '' || Number(i.quantity) > 0) || d.notes?.trim())
  const edited = d?.id && orderDraftSnapshot && JSON.stringify(draftShape(d)) !== orderDraftSnapshot
  if (entered || edited) {
    confirm.value = { discard: true, title: d.id ? 'Discard your changes?' : 'Discard this order?', message: d.id ? 'Your edits to this order will be lost.' : 'The items you entered will be lost.', label: d.id ? 'Discard changes' : 'Discard order', cancel: 'Keep editing', danger: true }
    return
  }
  orderSheet.value = false
}
let orderDraftSnapshot = ''
const draftShape = d => ({ c: String(d.customerId), n: d.notes || '', i: d.items.map(i => [String(i.productId), i.unit, String(i.quantity), String(i.unitPrice ?? '')]) })
function saveOrder() {
  return action(async () => {
    const d = orderDraft.value
    if (!d.items.length) throw new Error('Add at least one item to save the order.')
    if (!canSaveOrder.value) throw new Error('Choose a customer and complete every item before saving.')
    const body = {
      customerId: Number(d.customerId),
      notes: d.notes,
      ...(d.id ? { revision: d.revision } : {}),
      items: d.items.map(l => ({
        productId: Number(l.productId), unit: l.unit, quantity: Number(l.quantity),
        unitPrice: l.unitPrice === '' || l.unitPrice == null ? null : Number(l.unitPrice),
      })),
    }
    const data = await api(d.id ? '/orders/' + d.id : '/orders', d.id ? 'PUT' : 'POST', body)
    orderView.value = resource(data, 'order')
    if (page.value !== 'invoices') page.value = 'orders'
    mode.value = 'view-order'
    orderSheet.value = false
    if (!d.id) { filter.value = 'all'; dateFrom.value = ''; dateTo.value = ''; search.value = '' }
    notice.value = d.id ? 'Order updated.' : 'Order entered successfully.'
    await refresh()
    window.scrollTo(0, 0)
  })
}
const sheetError = computed(() => orderSheet.value ? error.value : '')
function askMoveOrder(next) {
  if (busy.value) return
  confirm.value = next === 'invoice'
    ? { next, title: 'Generate invoice for ' + orderCode(orderView.value.id) + '?', message: orderView.value.customerName + ' · ' + money(orderView.value.total) + '. Quantities and prices will be locked and it will be ready to print.', label: 'Generate invoice', cancel: 'Not yet', danger: false }
    : { next, title: 'Cancel order ' + orderCode(orderView.value.id) + '?', message: orderView.value.customerName + ' · ' + money(orderView.value.total) + '. The order stays in your history but can’t be invoiced. You can’t undo this.', label: 'Yes, cancel order', cancel: 'Keep order', danger: true }
}
function moveOrder() {
  const next = confirm.value?.next
  if (!next) return
  return action(async () => {
    const id = orderView.value.id
    try {
      orderView.value = resource(await api('/orders/' + id + '/' + next, 'POST', { revision: orderView.value.revision }), 'order')
    } finally {
      confirm.value = null
    }
    notice.value = next === 'invoice' ? 'Invoice issued. It is ready to print.' : 'Order cancelled.'
    await refresh()
  })
}
function printInvoice() {
  window.print()
}
async function paymentsChanged() {
  try {
    await refresh()
    const fresh = orders.value.find(o => o.id === orderView.value?.id)
    if (fresh && orderView.value) Object.assign(orderView.value, { paidTotal: fresh.paidTotal, balance: fresh.balance, paymentStatus: fresh.paymentStatus })
  } catch { /* The payment itself was saved; the list refreshes on the next visit. */ }
}

function editCustomer(item) {
  clearMessages()
  draft.value = item ? { ...item } : { name: '', phone: '', notes: '' }
  if (page.value !== 'customers') navigate('customers')
  mode.value = 'edit-customer'
  window.scrollTo(0, 0)
}
function saveCustomer() {
  return action(async () => {
    const d = draft.value
    await api(d.id ? '/customers/' + d.id : '/customers', d.id ? 'PUT' : 'POST', {
      name: d.name, phone: d.phone || '', notes: d.notes || ''
    })
    await refresh()
    back()
    notice.value = 'Customer saved.'
  })
}
function editProduct(item) {
  clearMessages()
  draft.value = item
    ? { ...item, units: item.units.map(u => ({ ...u, key: ++localItemId })) }
    : { name: '', sku: '', active: true, units: [{ unit: 'piece', price: '', stock: '', key: ++localItemId }] }
  mode.value = 'edit-product'
  window.scrollTo(0, 0)
}
function addUnit() {
  draft.value.units.push({ unit: '', price: '', stock: '', key: ++localItemId })
}
function saveProduct() {
  return action(async () => {
    const d = draft.value
    await api(d.id ? '/products/' + d.id : '/products', d.id ? 'PUT' : 'POST', {
      name: d.name, sku: d.sku, active: d.active,
      units: d.units.map(u => ({ unit: u.unit.trim(), price: Number(u.price), stock: u.stock === '' || u.stock == null ? null : Number(u.stock) })),
    })
    await refresh()
    back()
    notice.value = 'Product saved.'
  })
}
function changePricingCustomer() {
  pricingDraft.value = null
  return action(() => loadPrices(pricingCustomer.value))
}
function showCustomerPrices(customer) {
  navigate('prices')
  pricingCustomer.value = customer.id
  changePricingCustomer()
}
function editPrice(item) {
  clearMessages()
  pricingDraft.value = item ? { ...item, editing: true } : { productId: '', unit: '', price: '' }
}
function setPricingProduct() {
  pricingDraft.value.unit = productFor(pricingDraft.value.productId)?.units?.[0]?.unit ?? ''
}
function savePrice() {
  return action(async () => {
    const { productId, unit, price } = pricingDraft.value
    await api('/prices', 'PUT', { customerId: Number(pricingCustomer.value), productId: Number(productId), unit, price: Number(price) })
    await loadPrices(pricingCustomer.value)
    pricingDraft.value = null
    notice.value = 'Customer price saved.'
  })
}
function removePrice(item) {
  if (busy.value) return
  confirm.value = { remove: item, title: 'Remove this custom price?', message: 'Future orders for this customer will use the base price.', label: 'Remove price', cancel: 'Keep price', danger: true }
}
function confirmAction() {
  if (confirm.value?.discard) {
    confirm.value = null
    orderSheet.value = false
    return
  }
  if (confirm.value?.remove) {
    const item = confirm.value.remove
    return action(async () => {
      try {
        await api('/prices', 'DELETE', { customerId: Number(pricingCustomer.value), productId: Number(item.productId), unit: item.unit })
      } finally {
        confirm.value = null
      }
      await loadPrices(pricingCustomer.value)
      pricingDraft.value = null
      notice.value = 'Custom price removed.'
    })
  }
  return moveOrder()
}
</script>

<template>
  <main v-if="loading" class="loading-view" aria-busy="true"><span class="brand-symbol" aria-hidden="true">O</span> Opening OrderDesk…</main>

  <main v-else-if="!session" class="login-shell">
    <div class="login-visual">
      <BrandLogo />
      <div class="login-story">
        <h1>Ordering,<br> made simple.</h1>
        <p>Everyday supplies for your hostel.<br>Order, track, and manage invoices in one place.</p>
      </div>
      <small class="login-foot">For hostel owners &amp; managers</small>
    </div>
    <div class="login-main">
      <div class="login-card">
        <div class="login-mobile-brand"><BrandLogo /></div>
        <span class="login-eyebrow">YOUR HOSTEL, IN SYNC</span>
        <h1 id="sign-in-heading">Welcome back</h1>
        <p class="login-intro">Sign in to your OrderDesk account.</p>
        <form class="login-form" aria-labelledby="sign-in-heading" @submit.prevent="signIn">
          <div v-if="error" ref="loginAlert" class="alert error" role="alert" tabindex="-1">{{ error }}</div>
          <label>Email or username <input ref="usernameInput" v-model.trim="credentials.username" autocomplete="username" autocapitalize="none" spellcheck="false" required autofocus /></label>
          <PasswordField v-model="credentials.password" label="Password" autocomplete="current-password" required />
          <button class="primary block" :disabled="busy" type="submit">{{ busy ? 'Signing in…' : 'Sign in' }}</button>
        </form>
        <p class="login-help">Forgot password?
          <a v-if="supplierHref" :href="supplierHref">Contact supplier</a>
          <span v-else>Contact supplier to reset it.</span>
        </p>
      </div>
    </div>
  </main>

  <HotelPortal v-else-if="isHotelSession" :session="session" :busy="busy" :session-error="error" @sign-out="signOut" @sign-in-needed="sessionEnded" />

  <div v-else class="shell staff-shell" :class="{ 'has-fab': createAction }">
    <aside class="sidebar">
      <BrandLogo />
      <nav aria-label="Workspace">
        <span class="nav-caption">WORKSPACE</span>
        <button v-for="entry in sidebarNav" :key="entry.key" type="button" :class="{ selected: page === entry.key }" :aria-current="page === entry.key ? 'page' : undefined" :disabled="busy" @click="navigate(entry.key)">
          <Icon :name="entry.icon" /><span>{{ entry.label }}</span>
          <span v-if="entry.key === 'orders' && orderStats.open" class="nav-count"><span aria-hidden="true">{{ orderStats.open }}</span><span class="sr-only">, {{ orderStats.open }} open</span></span>
          <span v-if="entry.key === 'invoices' && unpaidCount" class="nav-count"><span aria-hidden="true">{{ unpaidCount }}</span><span class="sr-only">, {{ unpaidCount }} unpaid</span></span>
        </button>
      </nav>
      <div class="sidebar-bottom">
        <div class="user-card">
          <span class="avatar">{{ initial }}</span>
          <span class="user-name">{{ session.username || 'Staff' }}<small>Staff workspace</small></span>
        </div>
        <button class="signout-button" type="button" :class="{ selected: page === 'more' }" :aria-current="page === 'more' ? 'page' : undefined" :disabled="busy" @click="navigate('more')"><Icon name="settings" /> Settings</button>
        <button class="signout-button" type="button" :disabled="busy" @click="signOut()"><Icon name="logout" /> Sign out</button>
      </div>
    </aside>

    <main class="content">
      <header class="topbar" :class="{ scrolled, 'with-back': mode }">
        <button v-if="mode" class="icon-button" type="button" :disabled="busy" :aria-label="'Back to ' + backLabel.toLowerCase()" @click="back"><Icon name="back" :size="24" /></button>
        <span v-else class="topbar-brand"><span class="brand-symbol" aria-hidden="true">O</span><span class="wm">OrderDesk</span></span>
        <p class="mini" aria-hidden="true">{{ pageTitle }}</p>
        <div class="acts">
          <button v-if="hasSearch" class="icon-button" type="button" aria-label="Search" @click="focusSearch"><Icon name="search" :size="22" /></button>
          <button v-if="savedOrder" class="icon-button" type="button" aria-label="Share order" @click="shareSheet?.open()"><Icon name="share" :size="22" /></button>
          <button v-if="savedOrder?.status === 'invoiced'" class="icon-button" type="button" aria-label="Print invoice" @click="printInvoice"><Icon name="print" :size="22" /></button>
        </div>
      </header>

      <header class="page-head">
        <div class="page-title">
          <button v-if="mode" class="back-link" type="button" :disabled="busy" @click="back"><Icon name="back" :size="18" /> {{ backLabel }}</button>
          <span v-if="savedOrder" class="badge" :class="'b-' + savedState">{{ stateLabel(savedState) }}</span>
          <h1>{{ pageTitle }}</h1>
          <p v-if="!mode && section.subtitle">{{ section.subtitle }}</p>
          <p v-else-if="savedOrder">{{ orderCode(savedOrder.id) }}<template v-if="savedOrder.invoiceNumber"> · {{ savedOrder.invoiceNumber }}</template> · {{ date(savedOrder.createdAt) }}<template v-if="savedOrder.source === 'portal'"> · Hotel portal</template></p>
        </div>
        <div class="page-actions">
          <button v-if="createAction" class="primary desktop-only" :disabled="busy" type="button" @click="createAction.run()"><Icon name="plus" /> {{ createAction.label }}</button>
          <button v-if="savedOrder?.status === 'invoiced'" class="primary desktop-only" type="button" @click="printInvoice"><Icon name="print" /> Print invoice</button>
        </div>
      </header>
      <div v-if="error && !orderSheet && !confirm" class="alert error" role="alert">{{ error }}</div>
      <div v-if="notice" class="alert success" role="status">{{ notice }}</div>

      <!-- Orders -->
      <template v-if="page === 'orders' && !mode">
        <div class="stats">
          <div class="stat"><span class="k">Open</span><span class="v">{{ orderStats.open }}</span></div>
          <div class="stat warn"><span class="k">Due</span><span class="v">{{ money(orderStats.due) }}</span></div>
          <div class="stat"><span class="k">This month</span><span class="v">{{ money(orderStats.month) }}</span></div>
        </div>
        <div class="filter-bar">
          <div class="chips" role="group" aria-label="Order status">
            <button v-for="c in orderChips" :key="c.key" class="chip" type="button" :aria-pressed="filter === c.key" @click="filter = c.key">{{ c.label }} <span class="c">{{ c.count }}</span></button>
            <button class="chip" type="button" :aria-pressed="!!(dateFrom || dateTo)" aria-haspopup="dialog" @click="dateSheet = true"><Icon name="calendar" :size="18" /> {{ dateChipLabel }}</button>
          </div>
          <div class="search-row">
            <label class="search"><Icon name="search" /><input v-model="search" type="search" aria-label="Search orders" placeholder="Order, invoice or hotel" /></label>
          </div>
        </div>
        <section class="list-panel" aria-label="Orders">
          <p class="list-count">{{ plural(filteredOrders.length, 'order') }}</p>
          <div v-if="filteredOrders.length" class="dtable desktop-only t-orders">
            <div class="thead" aria-hidden="true"><span>Order #</span><span>Customer</span><span>Date</span><span>Status</span><span class="num">Balance due</span><span class="num">Total</span></div>
            <button v-for="o in filteredOrders" :key="o.id" class="trow" type="button" :disabled="busy" @click="openOrder(o.id)">
              <span><b class="ono">{{ orderCode(o.id) }}</b><small v-if="o.invoiceNumber" class="sub">{{ o.invoiceNumber }}</small></span>
              <span><span class="sr-only">, </span><span class="ell">{{ o.customerName }}</span><small v-if="o.source === 'portal'" class="sub">Hotel portal</small></span>
              <span><span class="sr-only">, </span>{{ date(o.createdAt) }}</span>
              <span><span class="sr-only">, </span><span class="badge" :class="'b-' + orderState(o)">{{ stateLabel(orderState(o)) }}</span></span>
              <span class="num"><span class="sr-only">, </span><template v-if="o.status === 'invoiced' && Number(o.balance) > 0"><span class="due-text">{{ money(o.balance) }}</span><span class="sr-only"> due</span></template><template v-else-if="orderState(o) === 'paid'"><span class="muted">Paid</span></template><span v-else class="muted" aria-hidden="true">—</span></span>
              <span class="num"><span class="sr-only">, </span><span class="sr-only">total </span><b>{{ money(o.total) }}</b></span>
            </button>
          </div>
          <div v-if="filteredOrders.length" class="list mobile-list">
            <button v-for="o in filteredOrders" :key="o.id" class="row-item" type="button" :disabled="busy" @click="openOrder(o.id)">
              <span class="row"><span class="ono">{{ orderCode(o.id) }}<small v-if="o.invoiceNumber"> · {{ o.invoiceNumber }}</small></span><span class="badge" :class="'b-' + orderState(o)">{{ stateLabel(orderState(o)) }}</span></span>
              <span class="row"><span class="cname">{{ o.customerName }}<template v-if="o.source === 'portal'"> · Hotel portal</template></span></span>
              <span class="row"><span class="meta">{{ date(o.createdAt) }}</span><span class="right-col"><span v-if="orderState(o) === 'partial'" class="due">{{ money(o.balance) }} due</span><span class="amt">{{ money(o.total) }}</span></span></span>
            </button>
          </div>
          <div v-else class="empty"><div class="empty-icon"><Icon name="orders" :size="34" /></div><h2>{{ orders.length ? 'No matching orders' : 'No orders yet' }}</h2><p>{{ orders.length ? 'Try another search, status or date.' : 'Add a customer and a product, then enter your first order.' }}</p></div>
        </section>
      </template>

      <!-- Invoices -->
      <template v-else-if="page === 'invoices' && !mode">
        <div class="stats two">
          <div class="stat"><span class="k">Invoices</span><span class="v">{{ invoices.length }}</span></div>
          <div class="stat warn"><span class="k">Balance due</span><span class="v">{{ money(invoiceDue) }}</span></div>
        </div>
        <div class="filter-bar">
          <div class="chips" role="group" aria-label="Payment status">
            <button v-for="c in invoiceChips" :key="c.key" class="chip" type="button" :aria-pressed="invoiceFilter === c.key" @click="invoiceFilter = c.key">{{ c.label }} <span class="c">{{ c.count }}</span></button>
          </div>
          <div class="search-row"><label class="search"><Icon name="search" /><input v-model="search" type="search" aria-label="Search invoices" placeholder="Invoice, order or hotel" /></label></div>
        </div>
        <section class="list-panel" aria-label="Invoices">
          <div v-if="filteredInvoices.length" class="dtable desktop-only t-invoices">
            <div class="thead" aria-hidden="true"><span>Invoice #</span><span>Order #</span><span>Customer</span><span>Issued</span><span>Status</span><span class="num">Balance due</span><span class="num">Total</span></div>
            <button v-for="o in filteredInvoices" :key="o.id" class="trow" type="button" :disabled="busy" @click="openOrder(o.id)">
              <span><b class="ono">{{ o.invoiceNumber || '—' }}</b></span>
              <span><span class="sr-only">, </span>{{ orderCode(o.id) }}</span>
              <span><span class="sr-only">, </span><span class="ell">{{ o.customerName }}</span></span>
              <span><span class="sr-only">, </span><span class="sr-only">issued </span>{{ date(o.issuedAt) }}</span>
              <span><span class="sr-only">, </span><span class="badge" :class="'b-' + orderState(o)">{{ orderState(o) === 'invoiced' ? 'Unpaid' : stateLabel(orderState(o)) }}</span></span>
              <span class="num"><span class="sr-only">, </span><template v-if="orderState(o) !== 'paid'"><span class="due-text">{{ money(o.balance ?? o.total) }}</span><span class="sr-only"> due</span></template><span v-else class="muted">Paid</span></span>
              <span class="num"><span class="sr-only">, </span><span class="sr-only">total </span><b>{{ money(o.total) }}</b></span>
            </button>
          </div>
          <div v-if="filteredInvoices.length" class="list mobile-list">
            <button v-for="o in filteredInvoices" :key="o.id" class="row-item" type="button" :disabled="busy" @click="openOrder(o.id)">
              <span class="row"><span class="ono">{{ o.invoiceNumber || orderCode(o.id) }}</span><span class="badge" :class="'b-' + orderState(o)">{{ orderState(o) === 'invoiced' ? 'Unpaid' : stateLabel(orderState(o)) }}</span></span>
              <span class="row"><span class="cname">{{ o.customerName }}</span></span>
              <span class="row"><span class="meta">Issued {{ date(o.issuedAt) }} · {{ orderCode(o.id) }}</span><span class="right-col"><span v-if="orderState(o) !== 'paid'" class="due">{{ money(o.balance ?? o.total) }} due</span><span class="amt">{{ money(o.total) }}</span></span></span>
            </button>
          </div>
          <div v-else class="empty"><div class="empty-icon"><Icon name="invoice" :size="34" /></div><h2>{{ invoices.length ? 'No matching invoices' : 'No invoices yet' }}</h2><p>{{ invoices.length ? 'Try another search or status.' : 'Generate an invoice from an open order.' }}</p></div>
        </section>
      </template>

      <!-- Order detail -->
      <template v-else-if="savedOrder">
        <section class="panel document" :class="{ 'print-document': savedOrder.status === 'invoiced' }">
          <header class="document-head">
            <div>
              <div class="eyebrow">{{ savedOrder.status === 'invoiced' ? 'INVOICE' : 'ORDER SUMMARY' }}</div>
              <h2>{{ savedOrder.invoiceNumber || orderCode(savedOrder.id) }}</h2>
              <p>{{ savedOrder.issuedAt ? 'Issued ' + date(savedOrder.issuedAt) : 'Entered ' + date(savedOrder.createdAt) }}</p>
            </div>
            <span class="badge" :class="'b-' + savedState">{{ stateLabel(savedState) }}</span>
          </header>
          <div v-if="savedOrder.status === 'invoiced' || savedOrder.customerPhone" class="document-parties">
            <div v-if="savedOrder.status === 'invoiced'"><span>From</span><strong>{{ sellerName }}</strong><span v-if="sellerAddress" class="seller-address">{{ sellerAddress }}</span></div>
            <div v-if="savedOrder.status === 'invoiced'"><span>Bill to</span><strong>{{ savedOrder.customerName }}</strong><span v-if="savedOrder.customerPhone">{{ savedOrder.customerPhone }}</span></div>
            <div v-else><span>Phone</span><strong>{{ savedOrder.customerPhone }}</strong></div>
          </div>
          <div class="table-wrap wide-only"><table>
            <thead><tr><th>Item</th><th>Unit</th><th class="right">Quantity</th><th class="right">Unit price</th><th class="right">Amount</th></tr></thead>
            <tbody><tr v-for="(l, i) in savedOrder.items" :key="i">
              <td>{{ l.productName }}</td><td>{{ l.unit }}</td><td class="right">{{ l.quantity }}</td><td class="right">{{ money(l.unitPrice) }}</td><td class="right">{{ money(l.lineTotal) }}</td>
            </tr></tbody>
          </table></div>
          <div class="lines narrow-only">
            <div class="panel-head"><span>Items</span><span>{{ savedOrder.items.length }}</span></div>
            <div v-for="(l, i) in savedOrder.items" :key="i" class="line"><div><div class="n">{{ l.productName }}</div><div class="q">{{ l.quantity }} × {{ money(l.unitPrice) }} / {{ l.unit }}</div></div><div class="a">{{ money(l.lineTotal) }}</div></div>
          </div>
          <div class="order-total"><span>Total</span><strong>{{ money(savedOrder.total) }}</strong></div>
          <p v-if="savedOrder.notes && savedOrder.status !== 'invoiced'" class="document-notes"><strong>Notes</strong><br>{{ savedOrder.notes }}</p>
        </section>
        <p v-if="savedOrder.status === 'invoiced'" class="lock-note no-print" role="note"><Icon name="lock" :size="18" /><span><strong>Invoiced — locked.</strong> Items, prices and customer can’t be changed. Payments can still be recorded.</span></p>
        <p v-else-if="savedOrder.status === 'cancelled'" class="lock-note no-print" role="note"><Icon name="lock" :size="18" /><span><strong>Cancelled — locked.</strong> This order can’t be edited or invoiced.</span></p>
        <div v-if="savedOrder.status === 'open'" class="detail-actions no-print">
          <button class="primary block" type="button" :disabled="busy" @click="askMoveOrder('invoice')"><Icon name="file" /> Generate invoice</button>
          <button class="secondary block" type="button" :disabled="busy" @click="editOrder"><Icon name="edit" /> Edit order</button>
        </div>
        <div class="share-block no-print"><button class="secondary block" type="button" @click="shareSheet?.open()"><Icon name="share" /> Share order</button></div>
        <ShareOrder ref="shareSheet" :order="savedOrder" :from="sellerName" allow-customer />
        <InvoicePayments v-if="savedOrder.status === 'invoiced'" :key="savedOrder.id" :order-id="savedOrder.id" @sign-in-needed="sessionEnded" @changed="paymentsChanged" />
        <section v-if="savedOrder.createdBy" class="panel activity-summary no-print" aria-label="Staff activity">
          <h2>Staff activity</h2>
          <dl><div><dt>Entered by</dt><dd>{{ savedOrder.createdBy }}</dd></div>
            <div v-if="savedOrder.updatedBy"><dt>Last updated by</dt><dd>{{ savedOrder.updatedBy }}</dd></div>
            <div v-if="savedOrder.issuedBy"><dt>Invoice issued by</dt><dd>{{ savedOrder.issuedBy }}</dd></div></dl>
        </section>
        <div v-if="savedOrder.status === 'open'" class="danger-zone no-print">
          <p>Cancelling removes this order from invoicing. You can’t undo it.</p>
          <button class="danger-outline block" type="button" :disabled="busy" @click="askMoveOrder('cancel')"><Icon name="trash" /> Cancel order</button>
        </div>
      </template>

      <!-- Customers -->
      <template v-else-if="page === 'customers' && !mode">
        <div class="filter-bar">
          <div class="search-row"><label class="search"><Icon name="search" /><input v-model="search" type="search" aria-label="Search customers" placeholder="Name, phone or notes" /></label></div>
        </div>
        <section class="list-panel" aria-label="Customers">
          <div v-if="filteredCustomers.length" class="dtable desktop-only t-customers">
            <div class="thead" aria-hidden="true"><span>Customer</span><span>Phone</span><span>Notes</span><span></span></div>
            <button v-for="c in filteredCustomers" :key="c.id" class="trow" type="button" :disabled="busy" @click="editCustomer(c)">
              <span><b class="ell">{{ c.name }}</b></span>
              <span><span class="sr-only">, </span><span :class="{ muted: !c.phone }">{{ c.phone || 'No phone' }}</span></span>
              <span><span class="sr-only">, </span><span class="ell" :class="{ muted: !c.notes }">{{ c.notes || 'No notes' }}</span></span>
              <span class="chev-cell" aria-hidden="true"><Icon name="arrow" :size="18" /></span>
            </button>
          </div>
          <div v-if="filteredCustomers.length" class="list mobile-list">
            <button v-for="c in filteredCustomers" :key="c.id" class="row-item with-chev" type="button" :disabled="busy" @click="editCustomer(c)">
              <span class="row"><span class="pname">{{ c.name }}</span></span>
              <span class="row"><span class="meta">{{ c.phone || 'No phone' }}<template v-if="c.notes"> · {{ c.notes }}</template></span></span>
              <Icon class="chev" name="arrow" />
            </button>
          </div>
          <div v-else class="empty"><div class="empty-icon"><Icon name="customers" :size="34" /></div><h2>{{ customers.length ? 'No matching customers' : 'No customers yet' }}</h2><p>{{ customers.length ? 'Try another search.' : 'Add your first customer to start entering orders.' }}</p></div>
        </section>
      </template>

      <template v-else-if="mode === 'edit-customer'">
        <form class="panel padded edit-panel stack" @submit.prevent="saveCustomer">
          <div class="fields"><label>Customer name <input v-model.trim="draft.name" required maxlength="160" /></label><label>Phone <input v-model.trim="draft.phone" type="tel" maxlength="60" /></label></div>
          <label>Notes <textarea v-model="draft.notes" rows="3" maxlength="1000"></textarea></label>
          <div class="actions"><button class="secondary" :disabled="busy" type="button" @click="back">Back</button><button class="primary" :disabled="busy" type="submit">Save customer</button></div>
        </form>
        <div v-if="draft.id" class="menu">
          <button class="menu-row" type="button" :disabled="busy" @click="showCustomerPrices(draft)"><span class="ic"><Icon name="prices" /></span><span class="tx">Manage prices<small>Agreed rates for this customer</small></span><Icon class="chev" name="arrow" /></button>
        </div>
        <HotelAccountTools v-if="draft.id" :hotel="draft" @open-order="openOrder" @sign-in-needed="sessionEnded" />
      </template>

      <!-- Products -->
      <template v-else-if="page === 'products' && !mode">
        <div class="filter-bar">
          <div class="chips" role="group" aria-label="Product status">
            <button v-for="c in productChips" :key="c.key" class="chip" type="button" :aria-pressed="productFilter === c.key" @click="productFilter = c.key">{{ c.label }} <span class="c">{{ c.count }}</span></button>
          </div>
          <div class="search-row"><label class="search"><Icon name="search" /><input v-model="search" type="search" aria-label="Search products" placeholder="Product name or SKU" /></label></div>
        </div>
        <section class="list-panel" aria-label="Products">
          <div v-if="filteredProducts.length" class="dtable desktop-only t-products">
            <div class="thead" aria-hidden="true"><span>Product</span><span>SKU</span><span>Unit</span><span class="num">Base price</span><span class="num">Stock</span><span>Status</span></div>
            <button v-for="p in filteredProducts" :key="p.id" class="trow" type="button" :disabled="busy" @click="editProduct(p)">
              <span><b class="ell">{{ p.name }}</b></span>
              <span><span class="sr-only">, </span><span :class="{ muted: !p.sku }">{{ p.sku || 'No SKU' }}</span></span>
              <span class="stacked"><span class="sr-only">, </span><span v-for="u in p.units" :key="u.unit">{{ u.unit }}</span></span>
              <span class="num stacked"><span class="sr-only">, </span><span v-for="u in p.units" :key="u.unit">{{ money(u.price) }}</span></span>
              <span class="num stacked"><span class="sr-only">, </span><span v-for="u in p.units" :key="u.unit" :class="{ muted: u.stock == null }">{{ u.stock == null ? 'Not tracked' : u.stock + ' in stock' }}</span></span>
              <span><span class="sr-only">, </span><span class="badge" :class="p.active === false ? 'b-cancelled' : 'b-active'">{{ p.active === false ? 'Inactive' : 'Active' }}</span></span>
            </button>
          </div>
          <div v-if="filteredProducts.length" class="list mobile-list">
            <button v-for="p in filteredProducts" :key="p.id" class="row-item" type="button" :disabled="busy" @click="editProduct(p)">
              <span class="row"><span class="pname">{{ p.name }}</span><span class="badge" :class="p.active === false ? 'b-cancelled' : 'b-active'">{{ p.active === false ? 'Inactive' : 'Active' }}</span></span>
              <span class="row"><span class="meta sku">{{ p.sku || 'No SKU' }}</span></span>
              <span class="unit-list"><span v-for="u in p.units" :key="u.unit" class="unit-chip">{{ money(u.price) }} / {{ u.unit }}<template v-if="u.stock != null"> · {{ u.stock }} in stock</template></span></span>
            </button>
          </div>
          <div v-else class="empty"><div class="empty-icon"><Icon name="products" :size="34" /></div><h2>{{ products.length ? 'No matching products' : 'No products yet' }}</h2><p>{{ products.length ? 'Try another search or filter.' : 'Add a product and set its first selling unit and price.' }}</p></div>
        </section>
      </template>

      <form v-else-if="mode === 'edit-product'" class="panel padded edit-panel stack" @submit.prevent="saveProduct">
        <div class="fields"><label>Product name <input v-model.trim="draft.name" required maxlength="160" /></label><label>SKU <input v-model.trim="draft.sku" maxlength="64" /></label></div>
        <label class="check"><input v-model="draft.active" type="checkbox" /> Active and available for new orders</label>
        <div class="section-row"><div><h2>Selling units</h2><p class="hint">Set a price and optionally track stock manually for each unit, such as piece, carton, or kg. Orders do not deduct stock automatically.</p></div></div>
        <div v-for="(u,i) in draft.units" :key="u.key" class="unit-fields">
          <label>Unit <input v-model.trim="u.unit" required maxlength="35" placeholder="e.g. carton" /></label>
          <label>Base price (RM) <input v-model="u.price" required type="number" min="0" step="0.01" inputmode="decimal" /></label>
          <label>Stock (optional) <input v-model="u.stock" type="number" min="0" max="10000" step="0.001" inputmode="decimal" placeholder="Not tracked" /></label>
          <button type="button" class="icon-button remove-button" :aria-label="'Remove unit ' + (i + 1)" :disabled="draft.units.length < 2" @click="draft.units.splice(i, 1)"><Icon name="close" /></button>
        </div>
        <button class="secondary" type="button" @click="addUnit"><Icon name="plus" /> Add unit</button>
        <div class="actions"><button class="secondary" :disabled="busy" type="button" @click="back">Back</button><button class="primary" :disabled="busy" type="submit">Save product</button></div>
      </form>

      <!-- Customer prices -->
      <template v-else-if="page === 'prices'">
        <section class="panel padded stack">
          <label>Customer
            <select v-model="pricingCustomer" :disabled="busy" @change="changePricingCustomer">
              <option value="" disabled>Select a customer</option>
              <option v-for="c in customers" :key="c.id" :value="c.id">{{ c.name }}</option>
            </select>
          </label>
          <button v-if="pricingCustomer && !pricingDraft" class="secondary" type="button" :disabled="busy" @click="editPrice()"><Icon name="plus" /> Add custom price</button>
          <form v-if="pricingDraft" class="stack price-form" @submit.prevent="savePrice">
            <div class="fields three">
              <label>Product
                <select v-model="pricingDraft.productId" :disabled="pricingDraft.editing" required @change="setPricingProduct">
                  <option value="" disabled>Select product</option>
                  <option v-for="p in products" :key="p.id" :value="p.id">{{ p.name }}</option>
                </select>
              </label>
              <label>Unit
                <select v-model="pricingDraft.unit" :disabled="pricingDraft.editing" required>
                  <option value="" disabled>Select unit</option>
                  <option v-for="u in productFor(pricingDraft.productId)?.units ?? []" :key="u.unit" :value="u.unit">{{ u.unit }}</option>
                </select>
              </label>
              <label>Customer price (RM) <input v-model="pricingDraft.price" type="number" required min="0" step="0.01" inputmode="decimal" /></label>
            </div>
            <div class="actions"><button class="secondary" :disabled="busy" type="button" @click="pricingDraft = null">Back</button><button class="primary" :disabled="busy" type="submit">Save custom price</button></div>
          </form>
        </section>
        <section v-if="pricingCustomer && prices.length" class="list-panel" aria-label="Custom prices">
          <div class="dtable desktop-only t-prices">
            <div class="thead" aria-hidden="true"><span>Product</span><span>Unit</span><span class="num">Base price</span><span class="num">Customer price</span><span class="num">Actions</span></div>
            <div v-for="p in prices" :key="p.productId + ':' + p.unit" class="trow static">
              <span><b class="ell">{{ productFor(p.productId)?.name || p.productName || 'Product ' + p.productId }}</b></span>
              <span>{{ p.unit }}</span>
              <span class="num muted">{{ basePrice(p) == null ? '—' : money(basePrice(p)) }}</span>
              <span class="num"><b>{{ money(p.price) }}</b></span>
              <span class="num"><span class="row-actions"><button class="chip small" :disabled="busy" type="button" :aria-label="'Edit price for ' + (productFor(p.productId)?.name || p.productName) + ', ' + p.unit" @click="editPrice(p)">Edit</button><button class="chip small danger-text" :disabled="busy" type="button" :aria-label="'Remove price for ' + (productFor(p.productId)?.name || p.productName) + ', ' + p.unit" @click="removePrice(p)">Remove</button></span></span>
            </div>
          </div>
          <div class="list mobile-list">
            <div v-for="p in prices" :key="p.productId + ':' + p.unit" class="row-item static">
              <span class="row"><span class="pname">{{ productFor(p.productId)?.name || p.productName || 'Product ' + p.productId }}</span><span class="amt">{{ money(p.price) }}</span></span>
              <span class="row"><span class="meta">per {{ p.unit }}</span><span class="row-actions"><button class="chip small" :disabled="busy" type="button" @click="editPrice(p)">Edit</button><button class="chip small danger-text" :disabled="busy" type="button" @click="removePrice(p)">Remove</button></span></span>
            </div>
          </div>
        </section>
        <div v-else-if="!pricingDraft" class="empty"><div class="empty-icon"><Icon name="prices" :size="34" /></div><h2>{{ pricingCustomer ? 'No custom prices' : 'Select a customer' }}</h2><p>{{ pricingCustomer ? 'This customer currently uses base prices for all products.' : 'Choose the customer whose prices you want to view or edit.' }}</p></div>
      </template>

      <!-- More -->
      <template v-else-if="page === 'more'">
        <div class="profile"><span class="avatar large-avatar">{{ initial }}</span><div><div class="nm">{{ session.username || 'Staff' }}</div><div class="em">Staff workspace</div></div></div>
        <div class="menu">
          <button class="menu-row" type="button" :disabled="busy" @click="navigate('prices')"><span class="ic"><Icon name="prices" /></span><span class="tx">Customer prices<small>Agreed rates per customer</small></span><Icon class="chev" name="arrow" /></button>
          <button class="menu-row" type="button" :disabled="busy" @click="navigate('invoices')"><span class="ic"><Icon name="wallet" /></span><span class="tx">Invoices &amp; payments<small>{{ money(invoiceDue) }} due</small></span><Icon class="chev" name="arrow" /></button>
        </div>
        <AppearanceSetting />
        <div class="menu">
          <button class="menu-row signout" type="button" :disabled="busy" @click="signOut()"><span class="ic"><Icon name="logout" /></span><span class="tx">Sign out</span></button>
        </div>
      </template>
    </main>

    <TabBar class="mobile-only" :tabs="tabs" :current="tabKey" :disabled="busy" :fab="createAction ? 'plus' : ''" :fab-label="createAction?.label" @select="navigate" @fab="createAction?.run()" />

    <Sheet :open="orderSheet" :busy="busy" :title="orderDraft?.id ? 'Edit order' : 'New order'" @close="closeOrderSheet">
      <form v-if="orderDraft" id="order-form" class="sheet-form" @submit.prevent="saveOrder">
        <div v-if="sheetError" class="alert error" role="alert">{{ sheetError }}</div>
        <label>Customer
          <select v-model="orderDraft.customerId" :disabled="busy || orderDraft.source === 'portal'" required @change="changeOrderCustomer">
            <option value="" disabled>Select a customer</option>
            <option v-for="c in customers" :key="c.id" :value="c.id">{{ c.name }}</option>
          </select>
        </label>
        <p v-if="orderDraft.source === 'portal'" class="hint">The customer is locked for orders submitted through the portal.</p>
        <p v-else-if="!customers.length" class="hint">Add a customer in Customers before entering an order.</p>
        <label>Notes <input v-model="orderDraft.notes" placeholder="Delivery details or reference (optional)" maxlength="1000" /></label>
        <div class="li-head"><span>Items <span class="cnt">{{ orderDraft.items.length }}</span></span></div>
        <div v-if="!orderDraft.items.length" class="li-empty">No items yet. Add the first product to this order.</div>
        <div v-for="(item, i) in orderDraft.items" :key="item.key" class="line-card">
          <div class="line-card-head"><strong>Item {{ i + 1 }}</strong><button class="icon-button remove-button" type="button" :aria-label="'Remove item ' + (i + 1)" @click="orderDraft.items.splice(i, 1)"><Icon name="trash" /></button></div>
          <label>Product
            <select v-model="item.productId" required @change="setProduct(item)">
              <option value="" disabled>Select product</option>
              <option v-for="p in products.filter(p => p.active !== false || String(p.id) === String(item.productId))" :key="p.id" :value="p.id">{{ p.name }}</option>
            </select>
          </label>
          <label>Unit
            <select v-model="item.unit" required @change="setUnit(item)">
              <option value="" disabled>Select unit</option>
              <option v-if="item.unit && !productFor(item.productId)?.units?.some(u => u.unit === item.unit)" :value="item.unit">{{ item.unit }}</option>
              <option v-for="u in productFor(item.productId)?.units ?? []" :key="u.unit" :value="u.unit">{{ u.unit }}</option>
            </select>
            <small v-if="unitFor(item.productId, item.unit)?.stock != null" class="hint">{{ unitFor(item.productId, item.unit).stock }} in stock</small>
          </label>
          <label>Quantity <input v-model="item.quantity" required type="number" step="0.001" min="0.001" inputmode="decimal" /></label>
          <label>Unit price (RM)
            <input v-model="item.unitPrice" type="number" step="0.01" min="0" inputmode="decimal" :placeholder="item.productId ? item.suggestedPrice.toFixed(2) : '0.00'" />
            <small v-if="item.productId" class="hint">{{ item.priceSource }} · leave blank to use it</small>
          </label>
          <div class="line-card-total"><span>Line total</span><strong>{{ money(lineCents(item) / 100) }}</strong></div>
        </div>
        <p v-if="!products.some(p => p.active !== false)" class="hint">Add an active product in Products before entering an order.</p>
        <button class="secondary block" type="button" @click="addLine"><Icon name="plus" /> Add item</button>
      </form>
      <template #footer>
        <div class="foot-sum"><span>{{ plural(orderDraft?.items.length || 0, 'item') }}</span><b>{{ money(estimatedTotal) }}</b></div>
        <p v-if="orderDraft && !canSaveOrder" class="hint foot-hint">{{ orderDraft.customerId === '' ? 'Choose a customer' : !orderDraft.items.length ? 'Add at least one item' : 'Complete each item' }} to save.</p>
        <button class="primary block" form="order-form" type="submit" :disabled="busy || !canSaveOrder">{{ busy ? 'Saving…' : (orderDraft?.id ? 'Save changes' : 'Save order') }}</button>
      </template>
    </Sheet>

    <Sheet :open="dateSheet" title="Date range" @close="dateSheet = false">
      <div class="sheet-form">
        <label>From <input v-model="dateFrom" type="date" :max="dateTo || undefined" /></label>
        <label>To <input v-model="dateTo" type="date" :min="dateFrom || undefined" /></label>
        <p class="hint">{{ plural(filteredOrders.length, 'order') }} {{ filteredOrders.length === 1 ? 'matches' : 'match' }}.</p>
      </div>
      <template #footer>
        <div class="foot-actions"><button class="secondary" type="button" :disabled="!dateFrom && !dateTo" @click="dateFrom = ''; dateTo = ''; dateSheet = false">Clear</button><button class="primary" type="button" @click="dateSheet = false">Show orders</button></div>
      </template>
    </Sheet>

    <ConfirmDialog :open="!!confirm" :busy="busy" :title="confirm?.title" :message="confirm?.message" :confirm-label="confirm?.label" :cancel-label="confirm?.cancel || 'Keep it'" :danger="confirm?.danger" @confirm="confirmAction" @cancel="confirm = null" />
    <div v-if="error && confirm" class="sr-only" role="alert">{{ error }}</div>
  </div>
</template>
