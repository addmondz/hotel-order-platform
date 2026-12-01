<script setup>
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import Icon from './Icon.vue'
import BrandLogo from './BrandLogo.vue'
import PasswordField from './PasswordField.vue'
import HotelPortal from './HotelPortal.vue'
import HotelAccountTools from './HotelAccountTools.vue'
import InvoicePayments from './InvoicePayments.vue'
import SettingsGroups from './ui/SettingsGroups.vue'
import ShareOrder from './ui/ShareOrder.vue'
import Sheet from './ui/Sheet.vue'
import ConfirmDialog from './ui/ConfirmDialog.vue'
import TabBar from './ui/TabBar.vue'
import SearchField from './ui/SearchField.vue'
import MoneyInput from './ui/MoneyInput.vue'
import Pager from './ui/Pager.vue'
import ListFooter from './ui/ListFooter.vue'
import Toast from './ui/Toast.vue'
import OrderHistory from './ui/OrderHistory.vue'
import PrintButton from './print/PrintButton.vue'
import { printNota, setActiveNota } from './print/printNota'
import { isDesktop, usePaged } from './ui/usePaged'
import { useScrolled } from './ui/useScrolled'
import { api, collection, resource } from './api'
import { date, money, moneyShort, orderCode, orderState, plural, quantity, stateLabel } from './format'
import { intlLocale, locale, setLocale, t, useDefaultLocale } from './i18n'
import { applySettings, business, businessLanguage, currency, lineMinorOf, MONEY_SCALE } from './settings'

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

const nav = computed(() => [
  { key: 'orders', label: t('Orders'), icon: 'orders', subtitle: t('WhatsApp and hotel portal orders, ready to invoice.') },
  { key: 'customers', label: t('Customers'), icon: 'customers', subtitle: t('The hotels and guesthouses your team supplies.') },
  { key: 'products', label: t('Products'), icon: 'products', subtitle: t('Selling units and base prices for your catalogue.') },
  { key: 'invoices', label: t('Invoices'), icon: 'invoice', subtitle: t('Issued invoices, payments received and balances due.') },
  { key: 'prices', label: t('Customer prices'), icon: 'prices', subtitle: t('Agreed rates for each customer without changing the catalogue.') },
  { key: 'more', label: t('More'), icon: 'more', subtitle: t('Settings, prices and your account.') },
])
const sidebarNav = computed(() => nav.value.filter(n => n.key !== 'more'))
const page = ref(pageForPath(startPath))
const section = computed(() => nav.value.find(entry => entry.key === page.value))
const mode = ref('')
const loading = ref(true)
const session = ref(null)
const isHotelSession = computed(() => session.value?.role === 'hotel')
const busy = ref(false)
const error = ref('')
const notice = ref('')
const credentials = ref({ username: '', password: '' })
// Full pick lists for the order and price forms; the visible lists below are paged on the server.
const customers = ref([])
const products = ref([])
const summary = ref(null)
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

// Seller block: Settings > Business (name, phone, address).
const sellerName = computed(() => business.value.name || 'OrderDesk')
const sellerAddress = computed(() => business.value.address)
const supplierContact = import.meta.env.VITE_SUPPLIER_CONTACT || ''
const supplierHref = computed(() => /^(mailto:|tel:|https?:\/\/)/.test(supplierContact) ? supplierContact
  : /@/.test(supplierContact) ? 'mailto:' + supplierContact
  : /^\+?[0-9 ()-]{6,}$/.test(supplierContact) ? 'tel:' + supplierContact.replace(/[^0-9+]/g, '') : '')
let localItemId = 0
let listScroll = 0
// Lists that changed while a detail view was open; they reload on Back.
const stale = new Set()

const query = params => '?' + new URLSearchParams(Object.entries(params).filter(([, v]) => v !== '' && v != null)).toString()
// Filters kept in the URL (?status=&q=&from=&to=). Values read from the URL are
// applied quietly so the filter watchers don't start a second load.
let quietFilters = false
const ORDER_STATES = ['all', 'open', 'invoiced', 'partial', 'paid', 'cancelled']
const INVOICE_STATES = ['all', 'due', 'partial', 'paid']
const PRODUCT_STATES = ['all', 'active', 'inactive']
const isDay = v => /^\d{4}-\d{2}-\d{2}$/.test(v) && !Number.isNaN(Date.parse(v + 'T00:00:00Z'))
function urlFilters(getState, setState) {
  return {
    get: () => ({ ...getState(), q: search.value }),
    set: values => {
      quietFilters = true
      if ('q' in values) searchSilently(String(values.q).slice(0, 100))
      setState(values)
      nextTick(() => { quietFilters = false })
    },
  }
}
const orderList = usePaged(({ limit, offset }) => api('/orders' + query({ limit, offset, status: filter.value, from: dateFrom.value, to: dateTo.value, q: search.value.trim() })), {
  filters: urlFilters(() => ({ status: filter.value, from: dateFrom.value, to: dateTo.value }), v => {
    if (ORDER_STATES.includes(v.status)) filter.value = v.status
    if ('from' in v) dateFrom.value = isDay(v.from) ? v.from : ''
    if ('to' in v) dateTo.value = isDay(v.to) ? v.to : ''
  }),
})
const invoiceList = usePaged(({ limit, offset }) => api('/orders' + query({ limit, offset, scope: 'invoices', status: invoiceFilter.value, q: search.value.trim() })), {
  filters: urlFilters(() => ({ status: invoiceFilter.value }), v => { if (INVOICE_STATES.includes(v.status)) invoiceFilter.value = v.status }),
})
const customerList = usePaged(({ limit, offset }) => api('/customers' + query({ limit, offset, q: search.value.trim() })), { filters: urlFilters(() => ({}), () => {}) })
const productList = usePaged(({ limit, offset }) => api('/products' + query({ limit, offset, q: search.value.trim(), active: productFilter.value === 'all' ? '' : String(productFilter.value === 'active') })), {
  filters: urlFilters(() => ({ status: productFilter.value }), v => { if (PRODUCT_STATES.includes(v.status)) productFilter.value = v.status }),
})
const priceList = usePaged(({ limit, offset }) => api('/prices' + query({ limit, offset, customerId: pricingCustomer.value })))
const lists = { orders: orderList, invoices: invoiceList, customers: customerList, products: productList, prices: priceList }
const currentList = computed(() => lists[page.value] ?? null)

const orderStats = computed(() => summary.value?.orders ?? { counts: {}, open: 0, due: 0, month: 0 })
const invoiceStats = computed(() => summary.value?.invoices ?? { counts: {}, total: 0, unpaid: 0, due: 0 })
const orderChips = computed(() => ['all', 'open', 'partial', 'invoiced', 'paid', 'cancelled'].map(key => ({
  key, label: key === 'all' ? t('All') : stateLabel(key), count: orderStats.value.counts[key] ?? 0,
})))
const invoiceChips = computed(() => [
  { key: 'all', label: t('All'), count: invoiceStats.value.counts.all ?? 0 },
  { key: 'due', label: t('Unpaid'), count: invoiceStats.value.counts.due ?? 0 },
  { key: 'partial', label: t('Partially paid'), count: invoiceStats.value.counts.partial ?? 0 },
  { key: 'paid', label: t('Paid'), count: invoiceStats.value.counts.paid ?? 0 },
])
const unpaidCount = computed(() => invoiceStats.value.unpaid ?? 0)
const productChips = computed(() => {
  const counts = productList.extra.value?.counts ?? {}
  return [
    { key: 'all', label: t('All'), count: counts.all ?? 0 },
    { key: 'active', label: t('Active'), count: counts.active ?? 0 },
    { key: 'inactive', label: t('Inactive'), count: counts.inactive ?? 0 },
  ]
})
const hasOrderFilters = computed(() => filter.value !== 'all' || !!dateFrom.value || !!dateTo.value || !!search.value.trim())
const productFor = id => products.value.find(p => String(p.id) === String(id))
const unitFor = (id, unit) => productFor(id)?.units?.find(u => u.unit === unit)
// Line total in stored hundredths, rounded like the server.
const lineMinor = ({ quantity: q, unitPrice, suggestedPrice }) =>
  lineMinorOf(unitPrice === '' || unitPrice == null ? suggestedPrice : unitPrice, q)
const lineAmount = item => lineMinor(item) / MONEY_SCALE
const estimatedTotal = computed(() => (orderDraft.value?.items ?? []).reduce((sum, item) => sum + lineMinor(item), 0) / MONEY_SCALE)
const savedOrder = computed(() => mode.value === 'view-order' ? orderView.value : null)
const savedState = computed(() => orderState(savedOrder.value))
const canEditOrder = computed(() => savedOrder.value && (savedOrder.value.status === 'open' || savedOrder.value.status === 'invoiced'))
const pageTitle = computed(() => mode.value === 'view-order' ? savedOrder.value.customerName
  : mode.value === 'edit-customer' ? (draft.value.id ? draft.value.name || t('Edit customer') : t('New customer'))
  : mode.value === 'edit-product' ? (draft.value.id ? draft.value.name || t('Edit product') : t('New product'))
  : section.value.label)
const backLabel = computed(() => savedOrder.value && page.value === 'invoices' ? t('Invoices') : section.value.label)
const createAction = computed(() => mode.value ? null
  : page.value === 'orders' ? { label: t('New order'), run: newOrder }
  : page.value === 'customers' ? { label: t('New customer'), run: () => editCustomer() }
  : page.value === 'products' ? { label: t('New product'), run: () => editProduct() }
  : null)
const initial = computed(() => (session.value?.username || 'S')[0].toUpperCase())
const tabs = computed(() => [
  { key: 'orders', label: t('Orders'), icon: 'orders', badge: orderStats.value.open, srLabel: orderStats.value.open ? t('Orders, {n} open', { n: orderStats.value.open }) : t('Orders') },
  { key: 'customers', label: t('Customers'), icon: 'customers' },
  { key: 'products', label: t('Products'), icon: 'products' },
  { key: 'invoices', label: t('Invoices'), icon: 'invoice', dot: unpaidCount.value > 0, srLabel: unpaidCount.value ? t('Invoices, {n} unpaid', { n: unpaidCount.value }) : t('Invoices') },
  { key: 'more', label: t('More'), avatar: initial.value },
])
const dateChipLabel = computed(() => {
  if (!dateFrom.value && !dateTo.value) return t('Date')
  const short = v => new Intl.DateTimeFormat(intlLocale(), { day: 'numeric', month: 'short', timeZone: 'UTC' }).format(new Date(v + 'T00:00:00Z')).replace(/\./g, '')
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
const tabKey = computed(() => page.value === 'prices' ? 'more' : page.value)

function syncSessionUrl() {
  const path = currentPath()
  let target = '/'
  if (session.value) {
    if (isHotelSession.value) target = isCustomerPath(path) ? path + window.location.search : '/customer'
    else target = isStaffPath(path) ? path + window.location.search : staffPaths.orders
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

async function loadSettings() {
  try {
    applySettings(await api('/settings'))
    useDefaultLocale(businessLanguage.value)
  } catch (e) { if (e.status === 401) throw e }
}
async function refreshLookups() {
  const [customerData, productData] = await Promise.all([api('/customers'), api('/products')])
  customers.value = collection(customerData, 'customers')
  products.value = collection(productData, 'products')
}
async function refreshSummary() {
  summary.value = await api('/orders/summary')
}
// Load the visible list for the current page (first visit honours ?page=&per=).
function startList(first = false) {
  for (const [key, list] of Object.entries(lists)) if (key !== page.value) list.leave()
  const list = currentList.value
  if (!list || (page.value === 'prices' && !pricingCustomer.value)) return
  return first ? list.start() : list.reload()
}
async function refresh(first = false) {
  if (!session.value || isHotelSession.value) return
  await loadSettings()
  await Promise.all([refreshLookups(), refreshSummary(), startList(first)])
}
onMounted(async () => {
  try {
    session.value = resource(await api('/me'), 'user')
    requestedPath.value = ''
    syncSessionUrl()
    if (isHotelSession.value) await loadSettings()
    else await refresh(true)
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
    if (isHotelSession.value) await loadSettings()
    else await refresh(true)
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
  error.value = t('Your session ended. Sign in again to continue.')
}
function signOut() {
  return action(async () => {
    await api('/logout', 'POST')
    session.value = null
    requestedPath.value = ''
    syncSessionUrl()
    Object.values(lists).forEach(list => list.clear())
    customers.value = []
    products.value = []
    summary.value = null
    pricingCustomer.value = ''
    navigate('orders', false)
  })
}

function navigate(key, updateUrl = true) {
  if (updateUrl && session.value && !isHotelSession.value && staffPaths[key] && currentPath() + window.location.search !== staffPaths[key]) {
    window.history.replaceState(window.history.state, '', staffPaths[key])
  }
  page.value = key
  if (key === 'prices') {
    pricingCustomer.value = ''
    pricingDraft.value = null
    priceList.clear()
  }
  mode.value = ''
  orderView.value = null
  draft.value = null
  searchSilently('')
  clearMessages()
  window.scrollTo(0, 0)
  if (session.value && !isHotelSession.value) startList()
}
function back() {
  mode.value = ''
  orderView.value = null
  draft.value = null
  clearMessages()
  if (stale.has(page.value)) { stale.delete(page.value); listScroll = 0; currentList.value?.reload({ keepPage: true }) }
  else currentList.value?.resume()
  // Return to the same place in the list, with the pages already loaded.
  nextTick(() => window.scrollTo(0, listScroll))
}
function leaveListForDetail() {
  if (!mode.value) listScroll = window.scrollY
  currentList.value?.leave()
}

// Filters reset the list to page 1. Typing in search waits 300 ms.
let searchTimer = null
let quietSearch = false
function searchSilently(value) {
  quietSearch = true
  search.value = value
  nextTick(() => { quietSearch = false })
}
watch(search, () => {
  if (quietSearch || quietFilters) return
  clearTimeout(searchTimer)
  searchTimer = setTimeout(() => { if (!mode.value) currentList.value?.reload() }, 300)
})
watch([filter, dateFrom, dateTo], () => { if (!quietFilters && page.value === 'orders' && !mode.value) orderList.reload() })
watch(invoiceFilter, () => { if (!quietFilters && page.value === 'invoices' && !mode.value) invoiceList.reload() })
watch(productFilter, () => { if (!quietFilters && page.value === 'products' && !mode.value) productList.reload() })
watch(isDesktop, () => { if (!mode.value && session.value && !isHotelSession.value) currentList.value?.reload({ keepPage: true }) })

async function loadPrices(id) {
  if (!id) return []
  return collection(await api('/prices?customerId=' + encodeURIComponent(id)), 'prices')
}
function applySuggestion(item, customerPrices) {
  const productUnit = unitFor(item.productId, item.unit)
  const override = customerPrices.find(p => String(p.productId) === String(item.productId) && p.unit === item.unit)
  item.suggestedPrice = Number(override?.price ?? productUnit?.price ?? 0)
  item.priceSource = override ? t('Customer price') : t('Base price')
}
let draftPrices = []
function setProduct(item) {
  const product = productFor(item.productId)
  item.unit = product?.units?.[0]?.unit ?? ''
  item.unitPrice = ''
  applySuggestion(item, draftPrices)
}
function setUnit(item) {
  item.unitPrice = ''
  applySuggestion(item, draftPrices)
}
function addLine() {
  orderDraft.value.items.push({ key: ++localItemId, productId: '', unit: '', quantity: 1, unitPrice: '', suggestedPrice: 0, priceSource: '' })
}
function newOrder() {
  if (busy.value) return
  clearMessages()
  draftPrices = []
  orderDraft.value = { customerId: '', notes: '', items: [] }
  orderDraftSnapshot = ''
  orderSheet.value = true
}
function changeOrderCustomer() {
  return action(async () => {
    const id = orderDraft.value.customerId
    const rows = await loadPrices(id)
    if (orderDraft.value?.customerId !== id) return
    draftPrices = rows
    for (const item of orderDraft.value.items) {
      item.unitPrice = ''
      applySuggestion(item, draftPrices)
    }
  })
}
function openOrder(id) {
  return action(async () => {
    const order = resource(await api('/orders/' + id), 'order')
    leaveListForDetail()
    orderView.value = order
    if (page.value !== 'invoices' && page.value !== 'orders') { page.value = 'orders'; stale.add('orders') }
    mode.value = 'view-order'
    window.scrollTo(0, 0)
  })
}
function editOrder() {
  return action(async () => {
    const o = orderView.value
    draftPrices = await loadPrices(o.customerId)
    orderDraft.value = {
      id: o.id,
      revision: o.revision,
      source: o.source,
      status: o.status,
      paidTotal: Number(o.paidTotal || 0),
      customerId: o.customerId,
      notes: o.notes || '',
      items: o.items.map(line => ({ ...line, key: ++localItemId, suggestedPrice: line.unitPrice, priceSource: t('Saved price') })),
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
    confirm.value = { discard: true, title: d.id ? t('Discard your changes?') : t('Discard this order?'), message: d.id ? t('Your edits to this order will be lost.') : t('The items you entered will be lost.'), label: d.id ? t('Discard changes') : t('Discard order'), cancel: t('Keep editing'), danger: true }
    return
  }
  orderSheet.value = false
}
let orderDraftSnapshot = ''
const draftShape = d => ({ c: String(d.customerId), n: d.notes || '', i: d.items.map(i => [String(i.productId), i.unit, String(i.quantity), String(i.unitPrice ?? '')]) })
function saveOrder() {
  return action(async () => {
    const d = orderDraft.value
    if (!d.items.length) throw new Error(t('Add at least one item to save the order.'))
    if (!canSaveOrder.value) throw new Error(t('Choose a customer and complete every item before saving.'))
    const body = {
      customerId: Number(d.customerId),
      notes: d.notes,
      ...(d.id ? { revision: d.revision } : {}),
      items: d.items.map(l => ({
        productId: Number(l.productId), unit: l.unit, quantity: Number(l.quantity),
        unitPrice: l.unitPrice === '' || l.unitPrice == null ? null : Number(l.unitPrice),
      })),
    }
    const data = resource(await api(d.id ? '/orders/' + d.id : '/orders', d.id ? 'PUT' : 'POST', body), 'order')
    if (!mode.value) leaveListForDetail()
    orderView.value = data
    if (page.value !== 'invoices' && page.value !== 'orders') { page.value = 'orders'; stale.add('orders') }
    mode.value = 'view-order'
    orderSheet.value = false
    if (!d.id) {
      filter.value = 'all'; dateFrom.value = ''; dateTo.value = ''; searchSilently('')
      stale.add('orders')
    } else {
      orderList.patch(data)
      invoiceList.patch(data)
    }
    notice.value = d.id ? t('Order updated.') : t('Order entered successfully.')
    await refreshSummary()
    window.scrollTo(0, 0)
  })
}
const sheetError = computed(() => orderSheet.value ? error.value : '')
function askMoveOrder(next) {
  if (busy.value) return
  const o = orderView.value
  confirm.value = next === 'invoice'
    ? { next, title: t('Generate invoice for {code}?', { code: orderCode(o.id) }), message: t('{customer} · {total}. It will be ready to print. Staff can still edit it later.', { customer: o.customerName, total: money(o.total) }), label: t('Generate invoice'), cancel: t('Not yet'), danger: false }
    : { next, title: t('Cancel order {code}?', { code: orderCode(o.id) }), message: t('{customer} · {total}. The order stays in your history but can’t be invoiced. You can’t undo this.', { customer: o.customerName, total: money(o.total) }), label: t('Yes, cancel order'), cancel: t('Keep order'), danger: true }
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
    orderList.patch(orderView.value)
    stale.add('invoices')
    notice.value = next === 'invoice' ? t('Invoice issued. It is ready to print.') : t('Order cancelled.')
    await refreshSummary()
  })
}
// Printed invoice (NOTA): payments are fetched fresh so the note box is current.
const notaPayments = ref({ key: '', list: [] })
const notaKey = o => o ? o.id + ':' + o.revision + ':' + o.paidTotal : ''
async function loadNotaPayments(order = savedOrder.value) {
  if (order?.status !== 'invoiced') return []
  const data = await api('/orders/' + order.id + '/payments')
  notaPayments.value = { key: notaKey(order), list: data?.payments || [] }
  return notaPayments.value.list
}
const notaSource = (payments = notaPayments.value.list) => ({ doc: { ...savedOrder.value, payments }, printedBy: session.value?.username })
watch(() => savedOrder.value?.status === 'invoiced' ? notaKey(savedOrder.value) : '', key => {
  setActiveNota(key ? () => notaSource(notaPayments.value.key === key ? notaPayments.value.list : []) : null)
  if (key) loadNotaPayments().catch(() => {})
}, { immediate: true })
const printing = ref(false)
async function printInvoice(paper) {
  if (printing.value || savedOrder.value?.status !== 'invoiced') return
  printing.value = true
  try {
    const payments = await loadNotaPayments()
    await printNota(notaSource(payments), typeof paper === 'string' ? paper : undefined)
  } catch (e) {
    if (e.status === 401) sessionEnded()
    error.value = e.message
  } finally { printing.value = false }
}
async function paymentsChanged() {
  try {
    const fresh = resource(await api('/orders/' + orderView.value.id), 'order')
    if (orderView.value?.id === fresh.id) Object.assign(orderView.value, { paidTotal: fresh.paidTotal, balance: fresh.balance, overpaid: fresh.overpaid, paymentStatus: fresh.paymentStatus })
    orderList.patch(fresh)
    invoiceList.patch(fresh)
    await refreshSummary()
  } catch { /* The payment itself was saved; the list refreshes on the next visit. */ }
}

function editCustomer(item) {
  clearMessages()
  if (page.value !== 'customers') navigate('customers')
  leaveListForDetail()
  draft.value = item ? { ...item, code: item.code || '', address: item.address || '' } : { name: '', phone: '', notes: '', code: '', address: '' }
  mode.value = 'edit-customer'
  window.scrollTo(0, 0)
}
function saveCustomer() {
  return action(async () => {
    const d = draft.value
    const saved = await api(d.id ? '/customers/' + d.id : '/customers', d.id ? 'PUT' : 'POST', {
      name: d.name, phone: d.phone || '', notes: d.notes || '', code: d.code || '', address: d.address || ''
    })
    await refreshLookups()
    if (d.id) customerList.patch(saved)
    else stale.add('customers')
    back()
    notice.value = t('Customer saved.')
  })
}
// Next free code for the product's first letter (B0065 style), as the server assigns it.
const nextProductCode = computed(() => {
  const name = (draft.value?.name || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').trim()
  const letter = /^[a-z]/i.test(name) ? name[0].toUpperCase() : 'X'
  const used = (products.value || []).map(p => p.sku || '').filter(c => new RegExp('^' + letter + '\\d{4}$', 'i').test(c)).map(c => Number(c.slice(1)))
  return letter + String(Math.min(9999, (used.length ? Math.max(...used) : 0) + 1)).padStart(4, '0')
})
function editProduct(item) {
  clearMessages()
  leaveListForDetail()
  draft.value = item
    ? { ...item, units: item.units.map(u => ({ ...u, price: String(u.price), key: ++localItemId })) }
    : { name: '', sku: '', active: true, units: [{ unit: 'pcs', price: '', stock: '', key: ++localItemId }] }
  mode.value = 'edit-product'
  window.scrollTo(0, 0)
}
function addUnit() {
  draft.value.units.push({ unit: '', price: '', stock: '', key: ++localItemId })
}
function saveProduct() {
  return action(async () => {
    const d = draft.value
    const saved = await api(d.id ? '/products/' + d.id : '/products', d.id ? 'PUT' : 'POST', {
      name: d.name, sku: d.sku, active: d.active,
      units: d.units.map(u => ({ unit: u.unit.trim(), price: Number(u.price), stock: u.stock === '' || u.stock == null ? null : Number(u.stock) })),
    })
    await refreshLookups()
    if (d.id) productList.patch(saved)
    else stale.add('products')
    back()
    notice.value = t('Product saved.')
  })
}
function changePricingCustomer() {
  pricingDraft.value = null
  if (!pricingCustomer.value) { priceList.clear(); return }
  return action(() => priceList.reload())
}
function showCustomerPrices(customer) {
  navigate('prices')
  pricingCustomer.value = customer.id
  changePricingCustomer()
}
function editPrice(item) {
  clearMessages()
  pricingDraft.value = item ? { ...item, price: String(item.price), editing: true } : { productId: '', unit: '', price: '' }
}
function setPricingProduct() {
  pricingDraft.value.unit = productFor(pricingDraft.value.productId)?.units?.[0]?.unit ?? ''
}
function savePrice() {
  return action(async () => {
    const { productId, unit, price } = pricingDraft.value
    await api('/prices', 'PUT', { customerId: Number(pricingCustomer.value), productId: Number(productId), unit, price: Number(price) })
    await priceList.reload({ keepPage: true })
    pricingDraft.value = null
    notice.value = t('Customer price saved.')
  })
}
function removePrice(item) {
  if (busy.value) return
  confirm.value = { remove: item, title: t('Remove this custom price?'), message: t('Future orders for this customer will use the base price.'), label: t('Remove price'), cancel: t('Keep price'), danger: true }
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
      await priceList.reload({ keepPage: true })
      pricingDraft.value = null
      notice.value = t('Custom price removed.')
    })
  }
  return moveOrder()
}
async function currencyChanged() {
  await action(async () => {
    await Promise.all([refreshLookups(), refreshSummary()])
    Object.values(lists).forEach(list => list.clear())
  })
}
</script>

<template>
  <main v-if="loading" class="loading-view" aria-busy="true"><span class="brand-symbol" aria-hidden="true">O</span> {{ t('Opening OrderDesk…') }}</main>

  <main v-else-if="!session" class="login-shell">
    <div class="login-visual">
      <BrandLogo />
      <div class="login-story">
        <h1>{{ t('Ordering,') }}<br> {{ t('made simple.') }}</h1>
        <p>{{ t('Everyday supplies for your hotel.') }}<br>{{ t('Order, track, and manage invoices in one place.') }}</p>
      </div>
      <small class="login-foot">{{ t('For hotel owners & managers') }}</small>
    </div>
    <div class="login-main">
      <div class="login-card">
        <div class="login-mobile-brand"><BrandLogo /></div>
        <span class="login-eyebrow">{{ t('YOUR HOTEL, IN SYNC') }}</span>
        <h1 id="sign-in-heading">{{ t('Welcome back') }}</h1>
        <p class="login-intro">{{ t('Sign in to your OrderDesk account.') }}</p>
        <form class="login-form" aria-labelledby="sign-in-heading" @submit.prevent="signIn">
          <div v-if="error" ref="loginAlert" class="alert error" role="alert" tabindex="-1">{{ error }}</div>
          <label>{{ t('Email or username') }} <input ref="usernameInput" v-model.trim="credentials.username" autocomplete="username" autocapitalize="none" spellcheck="false" required autofocus /></label>
          <PasswordField v-model="credentials.password" :label="t('Password')" autocomplete="current-password" required />
          <button class="primary block" :disabled="busy" type="submit">{{ busy ? t('Signing in…') : t('Sign in') }}</button>
        </form>
        <p class="login-help">{{ t('Forgot password?') }}
          <a v-if="supplierHref" :href="supplierHref">{{ t('Contact supplier') }}</a>
          <span v-else>{{ t('Contact your supplier to reset it.') }}</span>
        </p>
        <p class="login-lang">
          <button type="button" class="text-button" :aria-pressed="locale === 'id'" lang="id" @click="setLocale('id')">Bahasa Indonesia</button>
          <span aria-hidden="true">·</span>
          <button type="button" class="text-button" :aria-pressed="locale === 'en'" lang="en" @click="setLocale('en')">English</button>
        </p>
      </div>
    </div>
  </main>

  <HotelPortal v-else-if="isHotelSession" :session="session" :busy="busy" :session-error="error" @sign-out="signOut" @sign-in-needed="sessionEnded" />

  <div v-else class="shell staff-shell" :class="{ 'has-fab': createAction }">
    <aside class="sidebar">
      <BrandLogo />
      <nav :aria-label="t('Workspace')">
        <span class="nav-caption">{{ t('WORKSPACE') }}</span>
        <button v-for="entry in sidebarNav" :key="entry.key" type="button" :class="{ selected: page === entry.key }" :aria-current="page === entry.key ? 'page' : undefined" :disabled="busy" @click="navigate(entry.key)">
          <Icon :name="entry.icon" /><span>{{ entry.label }}</span>
          <span v-if="entry.key === 'orders' && orderStats.open" class="nav-count"><span aria-hidden="true">{{ orderStats.open }}</span><span class="sr-only">, {{ t('{n} open', { n: orderStats.open }) }}</span></span>
          <span v-if="entry.key === 'invoices' && unpaidCount" class="nav-count"><span aria-hidden="true">{{ unpaidCount }}</span><span class="sr-only">, {{ t('{n} unpaid', { n: unpaidCount }) }}</span></span>
        </button>
      </nav>
      <div class="sidebar-bottom">
        <div class="user-card">
          <span class="avatar">{{ initial }}</span>
          <span class="user-name">{{ session.username || t('Staff') }}<small>{{ t('Staff workspace') }}</small></span>
        </div>
        <button class="signout-button" type="button" :class="{ selected: page === 'more' }" :aria-current="page === 'more' ? 'page' : undefined" :disabled="busy" @click="navigate('more')"><Icon name="settings" /> {{ t('Settings') }}</button>
        <button class="signout-button" type="button" :disabled="busy" @click="signOut()"><Icon name="logout" /> {{ t('Sign out') }}</button>
      </div>
    </aside>

    <main class="content">
      <header class="topbar" :class="{ scrolled, 'with-back': mode }">
        <button v-if="mode" class="icon-button" type="button" :disabled="busy" :aria-label="t('Back to {page}', { page: backLabel })" @click="back"><Icon name="back" :size="24" /></button>
        <span v-else class="topbar-brand"><span class="brand-symbol" aria-hidden="true">O</span><span class="wm">OrderDesk</span></span>
        <p class="mini" aria-hidden="true">{{ pageTitle }}</p>
        <div class="acts">
          <button v-if="hasSearch" class="icon-button" type="button" :aria-label="t('Search')" @click="focusSearch"><Icon name="search" :size="22" /></button>
          <button v-if="savedOrder" class="icon-button" type="button" :aria-label="t('Share order')" @click="shareSheet?.open()"><Icon name="share" :size="22" /></button>
          <button v-if="savedOrder?.status === 'invoiced'" class="icon-button" type="button" :disabled="printing" :aria-label="t('Print invoice')" @click="printInvoice()"><Icon name="print" :size="22" /></button>
        </div>
      </header>

      <header class="page-head">
        <div class="page-title">
          <button v-if="mode" class="back-link" type="button" :disabled="busy" @click="back"><Icon name="back" :size="18" /> {{ backLabel }}</button>
          <span v-if="savedOrder" class="badge" :class="'b-' + savedState">{{ stateLabel(savedState) }}</span>
          <h1>{{ pageTitle }}</h1>
          <p v-if="!mode && section.subtitle">{{ section.subtitle }}</p>
          <p v-else-if="savedOrder">{{ orderCode(savedOrder.id) }}<template v-if="savedOrder.invoiceNumber"> · {{ savedOrder.invoiceNumber }}</template> · {{ date(savedOrder.createdAt) }}<template v-if="savedOrder.source === 'portal'"> · {{ t('Hotel portal') }}</template></p>
        </div>
        <div class="page-actions">
          <button v-if="createAction" class="primary desktop-only" :disabled="busy" type="button" @click="createAction.run()"><Icon name="plus" /> {{ createAction.label }}</button>
          <!-- Order detail (desktop): Edit, Share/export, then the primary action (Generate invoice or Print invoice). -->
          <template v-if="savedOrder">
            <button v-if="canEditOrder" class="secondary desktop-only" type="button" :disabled="busy" @click="editOrder"><Icon name="edit" /> {{ t('Edit order') }}</button>
            <button class="secondary desktop-only" type="button" @click="shareSheet?.open()"><Icon name="share" /> {{ t('Share order') }}</button>
            <button v-if="savedOrder.status === 'open'" class="primary desktop-only" type="button" :disabled="busy" @click="askMoveOrder('invoice')"><Icon name="file" /> {{ t('Generate invoice') }}</button>
          </template>
          <PrintButton v-if="savedOrder?.status === 'invoiced'" class="desktop-only" :busy="printing" @print="printInvoice" />
        </div>
      </header>
      <div v-if="error && !orderSheet && !confirm" class="alert error" role="alert">{{ error }}</div>
      <div v-if="notice" class="alert success" role="status">{{ notice }}</div>

      <!-- Orders -->
      <template v-if="page === 'orders' && !mode">
        <div class="stats">
          <div class="stat"><span class="k">{{ t('Open') }}</span><span class="v">{{ orderStats.open }}</span></div>
          <div class="stat warn"><span class="k">{{ t('Due') }}</span><span class="v"><span aria-hidden="true">{{ moneyShort(orderStats.due) }}</span><span class="sr-only">{{ money(orderStats.due) }}</span></span></div>
          <div class="stat"><span class="k">{{ t('This month') }}</span><span class="v"><span aria-hidden="true">{{ moneyShort(orderStats.month) }}</span><span class="sr-only">{{ money(orderStats.month) }}</span></span></div>
        </div>
        <div class="filter-bar">
          <div class="chips" role="group" :aria-label="t('Order status')">
            <button v-for="c in orderChips" :key="c.key" class="chip" type="button" :aria-pressed="filter === c.key" @click="filter = c.key">{{ c.label }} <span class="c">{{ c.count }}</span></button>
            <button class="chip" type="button" :aria-pressed="!!(dateFrom || dateTo)" aria-haspopup="dialog" @click="dateSheet = true"><Icon name="calendar" :size="18" /> {{ dateChipLabel }}</button>
          </div>
          <div class="search-row"><SearchField v-model="search" :label="t('Search orders')" :placeholder="t('Order, invoice or hotel')" /></div>
        </div>
        <section class="list-panel" :aria-label="t('Orders')" :aria-busy="orderList.loading.value">
          <p class="list-count">{{ plural(orderList.total.value, 'order') }}</p>
          <div v-if="orderList.items.value.length || (isDesktop && orderList.loading.value)" class="dtable desktop-only t-orders" :class="{ 'is-loading': orderList.loading.value }">
            <div class="thead" aria-hidden="true"><span>{{ t('Order #') }}</span><span>{{ t('Customer') }}</span><span>{{ t('Date') }}</span><span>{{ t('Status') }}</span><span class="num">{{ t('Balance due') }}</span><span class="num">{{ t('Total') }}</span></div>
            <template v-if="!orderList.loading.value || orderList.items.value.length">
              <button v-for="o in orderList.items.value" :key="o.id" class="trow" type="button" :disabled="busy" @click="openOrder(o.id)">
                <span><b class="ono">{{ orderCode(o.id) }}</b><small v-if="o.invoiceNumber" class="sub">{{ o.invoiceNumber }}</small></span>
                <span><span class="sr-only">, </span><span class="ell">{{ o.customerName }}</span><small v-if="o.source === 'portal'" class="sub">{{ t('Hotel portal') }}</small></span>
                <span><span class="sr-only">, </span>{{ date(o.createdAt) }}</span>
                <span><span class="sr-only">, </span><span class="badge" :class="'b-' + orderState(o)">{{ stateLabel(orderState(o)) }}</span></span>
                <span class="num"><span class="sr-only">, </span><template v-if="o.status === 'invoiced' && Number(o.balance) > 0"><span class="due-text">{{ money(o.balance) }}</span><span class="sr-only"> {{ t('due') }}</span></template><template v-else-if="orderState(o) === 'paid'"><span v-if="Number(o.overpaid) > 0" class="credit-text">{{ t('Overpaid {amount}', { amount: money(o.overpaid) }) }}</span><span v-else class="muted">{{ t('Paid') }}</span></template><span v-else class="muted" aria-hidden="true">—</span></span>
                <span class="num"><span class="sr-only">, </span><span class="sr-only">{{ t('total') }} </span><b>{{ money(o.total) }}</b></span>
              </button>
            </template>
            <div v-else class="skeleton" aria-hidden="true"><div v-for="n in 6" :key="n" class="sk-row"><span class="sk w60"></span><span class="sk w30"></span></div></div>
          </div>
          <div v-if="orderList.items.value.length" class="list mobile-list">
            <button v-for="o in orderList.items.value" :key="o.id" class="row-item" type="button" :disabled="busy" @click="openOrder(o.id)">
              <span class="row"><span class="ono">{{ orderCode(o.id) }}<small v-if="o.invoiceNumber"> · {{ o.invoiceNumber }}</small></span><span class="badge" :class="'b-' + orderState(o)">{{ stateLabel(orderState(o)) }}</span></span>
              <span class="row"><span class="cname">{{ o.customerName }}<template v-if="o.source === 'portal'"> · {{ t('Hotel portal') }}</template></span></span>
              <span class="row"><span class="meta">{{ date(o.createdAt) }}</span><span class="right-col"><span v-if="orderState(o) === 'partial'" class="due">{{ t('{amount} due', { amount: money(o.balance) }) }}</span><span class="amt">{{ money(o.total) }}</span></span></span>
            </button>
          </div>
          <div v-else-if="orderList.loading.value" class="skeleton mobile-only" aria-hidden="true"><div v-for="n in 3" :key="n" class="sk-row"><span class="sk w60"></span><span class="sk w30"></span></div></div>
          <div v-if="!orderList.items.value.length && orderList.loaded.value && !orderList.loading.value" class="empty"><div class="empty-icon"><Icon name="orders" :size="34" /></div><h2>{{ hasOrderFilters ? t('No matching orders') : t('No orders yet') }}</h2><p>{{ hasOrderFilters ? t('Try another search, status or date.') : t('Add a customer and a product, then enter your first order.') }}</p></div>
          <div v-if="orderList.error.value && !orderList.items.value.length" class="alert error inline-retry" role="alert">{{ orderList.error.value }} <button class="text-button" type="button" @click="orderList.reload({ keepPage: true })">{{ t('Try again') }}</button></div>
          <ListFooter v-if="orderList.items.value.length" :count="orderList.items.value.length" :total="orderList.total.value" :loading="orderList.loading.value" :error="orderList.error.value" @more="orderList.more()" />
          <Pager v-if="orderList.total.value" :page="orderList.page.value" :per="orderList.per.value" :total="orderList.total.value" :loading="orderList.loading.value" :label="t('Order pages')" @go="orderList.goTo" @per="orderList.setPer" />
        </section>
      </template>

      <!-- Invoices -->
      <template v-else-if="page === 'invoices' && !mode">
        <div class="stats two">
          <div class="stat"><span class="k">{{ t('Invoices') }}</span><span class="v">{{ invoiceStats.total }}</span></div>
          <div class="stat warn"><span class="k">{{ t('Balance due') }}</span><span class="v"><span aria-hidden="true">{{ moneyShort(invoiceStats.due) }}</span><span class="sr-only">{{ money(invoiceStats.due) }}</span></span></div>
        </div>
        <div class="filter-bar">
          <div class="chips" role="group" :aria-label="t('Payment status')">
            <button v-for="c in invoiceChips" :key="c.key" class="chip" type="button" :aria-pressed="invoiceFilter === c.key" @click="invoiceFilter = c.key">{{ c.label }} <span class="c">{{ c.count }}</span></button>
          </div>
          <div class="search-row"><SearchField v-model="search" :label="t('Search invoices')" :placeholder="t('Invoice, order or hotel')" /></div>
        </div>
        <section class="list-panel" :aria-label="t('Invoices')" :aria-busy="invoiceList.loading.value">
          <div v-if="invoiceList.items.value.length || (isDesktop && invoiceList.loading.value)" class="dtable desktop-only t-invoices" :class="{ 'is-loading': invoiceList.loading.value }">
            <div class="thead" aria-hidden="true"><span>{{ t('Invoice #') }}</span><span>{{ t('Order #') }}</span><span>{{ t('Customer') }}</span><span>{{ t('Issued') }}</span><span>{{ t('Status') }}</span><span class="num">{{ t('Balance due') }}</span><span class="num">{{ t('Total') }}</span></div>
            <template v-if="!invoiceList.loading.value || invoiceList.items.value.length">
              <button v-for="o in invoiceList.items.value" :key="o.id" class="trow" type="button" :disabled="busy" @click="openOrder(o.id)">
                <span><b class="ono">{{ o.invoiceNumber || '—' }}</b></span>
                <span><span class="sr-only">, </span>{{ orderCode(o.id) }}</span>
                <span><span class="sr-only">, </span><span class="ell">{{ o.customerName }}</span></span>
                <span><span class="sr-only">, </span><span class="sr-only">{{ t('issued') }} </span>{{ date(o.issuedAt) }}</span>
                <span><span class="sr-only">, </span><span class="badge" :class="'b-' + orderState(o)">{{ orderState(o) === 'invoiced' ? t('Unpaid') : stateLabel(orderState(o)) }}</span></span>
                <span class="num"><span class="sr-only">, </span><template v-if="orderState(o) !== 'paid'"><span class="due-text">{{ money(o.balance ?? o.total) }}</span><span class="sr-only"> {{ t('due') }}</span></template><span v-else-if="Number(o.overpaid) > 0" class="credit-text">{{ t('Overpaid {amount}', { amount: money(o.overpaid) }) }}</span><span v-else class="muted">{{ t('Paid') }}</span></span>
                <span class="num"><span class="sr-only">, </span><span class="sr-only">{{ t('total') }} </span><b>{{ money(o.total) }}</b></span>
              </button>
            </template>
            <div v-else class="skeleton" aria-hidden="true"><div v-for="n in 6" :key="n" class="sk-row"><span class="sk w60"></span><span class="sk w30"></span></div></div>
          </div>
          <div v-if="invoiceList.items.value.length" class="list mobile-list">
            <button v-for="o in invoiceList.items.value" :key="o.id" class="row-item" type="button" :disabled="busy" @click="openOrder(o.id)">
              <span class="row"><span class="ono">{{ o.invoiceNumber || orderCode(o.id) }}</span><span class="badge" :class="'b-' + orderState(o)">{{ orderState(o) === 'invoiced' ? t('Unpaid') : stateLabel(orderState(o)) }}</span></span>
              <span class="row"><span class="cname">{{ o.customerName }}</span></span>
              <span class="row"><span class="meta">{{ t('Issued {date}', { date: date(o.issuedAt) }) }} · {{ orderCode(o.id) }}</span><span class="right-col"><span v-if="orderState(o) !== 'paid'" class="due">{{ t('{amount} due', { amount: money(o.balance ?? o.total) }) }}</span><span v-else-if="Number(o.overpaid) > 0" class="due credit-text">{{ t('Overpaid {amount}', { amount: money(o.overpaid) }) }}</span><span class="amt">{{ money(o.total) }}</span></span></span>
            </button>
          </div>
          <div v-else-if="invoiceList.loading.value" class="skeleton mobile-only" aria-hidden="true"><div v-for="n in 3" :key="n" class="sk-row"><span class="sk w60"></span><span class="sk w30"></span></div></div>
          <div v-if="!invoiceList.items.value.length && invoiceList.loaded.value && !invoiceList.loading.value" class="empty"><div class="empty-icon"><Icon name="invoice" :size="34" /></div><h2>{{ invoiceStats.total ? t('No matching invoices') : t('No invoices yet') }}</h2><p>{{ invoiceStats.total ? t('Try another search or status.') : t('Generate an invoice from an open order.') }}</p></div>
          <div v-if="invoiceList.error.value && !invoiceList.items.value.length" class="alert error inline-retry" role="alert">{{ invoiceList.error.value }} <button class="text-button" type="button" @click="invoiceList.reload({ keepPage: true })">{{ t('Try again') }}</button></div>
          <ListFooter v-if="invoiceList.items.value.length" :count="invoiceList.items.value.length" :total="invoiceList.total.value" :loading="invoiceList.loading.value" :error="invoiceList.error.value" @more="invoiceList.more()" />
          <Pager v-if="invoiceList.total.value" :page="invoiceList.page.value" :per="invoiceList.per.value" :total="invoiceList.total.value" :loading="invoiceList.loading.value" :label="t('Invoice pages')" @go="invoiceList.goTo" @per="invoiceList.setPer" />
        </section>
      </template>

      <!-- Order detail -->
      <template v-else-if="savedOrder">
        <section class="panel document" :class="{ 'print-document': savedOrder.status === 'invoiced' }">
          <header class="document-head">
            <div>
              <div class="eyebrow">{{ savedOrder.status === 'invoiced' ? t('INVOICE') : t('ORDER SUMMARY') }}</div>
              <h2>{{ savedOrder.invoiceNumber || orderCode(savedOrder.id) }}</h2>
              <p>{{ savedOrder.issuedAt ? t('Issued {date}', { date: date(savedOrder.issuedAt) }) : t('Entered {date}', { date: date(savedOrder.createdAt) }) }}</p>
              <p v-if="savedOrder.revisedAt" class="revised-note">{{ t('Revised {date}', { date: date(savedOrder.revisedAt) }) }}</p>
            </div>
            <span class="badge" :class="'b-' + savedState">{{ stateLabel(savedState) }}</span>
          </header>
          <div v-if="savedOrder.status === 'invoiced' || savedOrder.customerPhone" class="document-parties">
            <div v-if="savedOrder.status === 'invoiced'"><span>{{ t('From') }}</span><strong>{{ sellerName }}</strong><span v-if="sellerAddress" class="seller-address">{{ sellerAddress }}</span></div>
            <div v-if="savedOrder.status === 'invoiced'"><span>{{ t('Bill to') }}</span><strong>{{ savedOrder.customerName }}</strong><span v-if="savedOrder.customerPhone">{{ savedOrder.customerPhone }}</span></div>
            <div v-else><span>{{ t('Phone') }}</span><strong>{{ savedOrder.customerPhone }}</strong></div>
          </div>
          <div class="table-wrap wide-only"><table>
            <thead><tr><th>{{ t('Item') }}</th><th>{{ t('Unit') }}</th><th class="right">{{ t('Quantity') }}</th><th class="right">{{ t('Unit price') }}</th><th class="right">{{ t('Amount') }}</th></tr></thead>
            <tbody><tr v-for="(l, i) in savedOrder.items" :key="i">
              <td>{{ l.productName }}</td><td>{{ l.unit }}</td><td class="right">{{ quantity(l.quantity) }}</td><td class="right amount">{{ money(l.unitPrice) }}</td><td class="right amount">{{ money(l.lineTotal) }}</td>
            </tr></tbody>
          </table></div>
          <div class="lines narrow-only">
            <div class="panel-head"><span>{{ t('Items') }}</span><span>{{ savedOrder.items.length }}</span></div>
            <div v-for="(l, i) in savedOrder.items" :key="i" class="line"><div><div class="n">{{ l.productName }}</div><div class="q">{{ quantity(l.quantity) }} × {{ money(l.unitPrice) }} / {{ l.unit }}</div></div><div class="a">{{ money(l.lineTotal) }}</div></div>
          </div>
          <div class="order-total"><span>{{ t('Total') }}</span><strong>{{ money(savedOrder.total) }}</strong></div>
          <template v-if="Number(savedOrder.overpaid) > 0">
            <div class="order-total paid-line"><span>{{ t('Received') }}</span><strong>{{ money(savedOrder.paidTotal) }}</strong></div>
            <div class="order-total paid-line credit-line"><span>{{ t('Overpaid') }} · {{ t('credit') }}</span><strong class="credit-text">{{ money(savedOrder.overpaid) }}</strong></div>
          </template>
          <p v-if="savedOrder.notes && savedOrder.status !== 'invoiced'" class="document-notes"><strong>{{ t('Notes') }}</strong><br>{{ savedOrder.notes }}</p>
        </section>
        <p v-if="savedOrder.status === 'cancelled'" class="lock-note no-print" role="note"><Icon name="alert" :size="18" /><span>{{ t('Cancelled orders can’t be edited or invoiced.') }}</span></p>
        <!-- Order actions (phones): one group, same order as the desktop header; the primary action takes the full width. -->
        <div class="order-actions no-print" role="group" :aria-label="t('Order actions')">
          <button v-if="canEditOrder" class="secondary block" type="button" :disabled="busy" @click="editOrder"><Icon name="edit" /> {{ t('Edit order') }}</button>
          <button class="secondary block" type="button" @click="shareSheet?.open()"><Icon name="share" /> {{ t('Share order') }}</button>
          <button v-if="savedOrder.status === 'open'" class="primary block wide" type="button" :disabled="busy" @click="askMoveOrder('invoice')"><Icon name="file" /> {{ t('Generate invoice') }}</button>
          <PrintButton v-if="savedOrder.status === 'invoiced'" class="wide" block :busy="printing" @print="printInvoice" />
        </div>
        <ShareOrder ref="shareSheet" :order="savedOrder" />
        <InvoicePayments v-if="savedOrder.status === 'invoiced'" :key="savedOrder.id + ':' + savedOrder.revision" :order-id="savedOrder.id" @sign-in-needed="sessionEnded" @changed="paymentsChanged" />
        <section v-if="savedOrder.createdBy" class="panel activity-summary no-print" :aria-label="t('Staff activity')">
          <h2>{{ t('Staff activity') }}</h2>
          <dl><div><dt>{{ t('Entered by') }}</dt><dd>{{ savedOrder.createdBy }}</dd></div>
            <div v-if="savedOrder.updatedBy"><dt>{{ t('Last updated by') }}</dt><dd>{{ savedOrder.updatedBy }}</dd></div>
            <div v-if="savedOrder.issuedBy"><dt>{{ t('Invoice issued by') }}</dt><dd>{{ savedOrder.issuedBy }}</dd></div></dl>
        </section>
        <OrderHistory :key="'h' + savedOrder.id + ':' + savedOrder.revision" :order-id="savedOrder.id" @sign-in-needed="sessionEnded" />
        <div v-if="savedOrder.status === 'open'" class="danger-zone no-print">
          <p>{{ t('Cancelling removes this order from invoicing. You can’t undo it.') }}</p>
          <button class="danger-outline block" type="button" :disabled="busy" @click="askMoveOrder('cancel')"><Icon name="trash" /> {{ t('Cancel order') }}</button>
        </div>
      </template>

      <!-- Customers -->
      <template v-else-if="page === 'customers' && !mode">
        <div class="filter-bar">
          <div class="search-row"><SearchField v-model="search" :label="t('Search customers')" :placeholder="t('Name, phone or notes')" /></div>
        </div>
        <section class="list-panel" :aria-label="t('Customers')" :aria-busy="customerList.loading.value">
          <p class="list-count">{{ plural(customerList.total.value, 'customer') }}</p>
          <div v-if="customerList.items.value.length || (isDesktop && customerList.loading.value)" class="dtable desktop-only t-customers" :class="{ 'is-loading': customerList.loading.value }">
            <div class="thead" aria-hidden="true"><span>{{ t('Customer') }}</span><span>{{ t('Phone') }}</span><span>{{ t('Notes') }}</span><span></span></div>
            <template v-if="!customerList.loading.value || customerList.items.value.length">
              <button v-for="c in customerList.items.value" :key="c.id" class="trow" type="button" :disabled="busy" @click="editCustomer(c)">
                <span><b class="ell">{{ c.name }}</b><small v-if="c.code" class="row-code">{{ c.code }}</small></span>
                <span><span class="sr-only">, </span><span :class="{ muted: !c.phone }">{{ c.phone || t('No phone') }}</span></span>
                <span><span class="sr-only">, </span><span class="ell" :class="{ muted: !c.notes }">{{ c.notes || t('No notes') }}</span></span>
                <span class="chev-cell" aria-hidden="true"><Icon name="arrow" :size="18" /></span>
              </button>
            </template>
            <div v-else class="skeleton" aria-hidden="true"><div v-for="n in 6" :key="n" class="sk-row"><span class="sk w60"></span><span class="sk w30"></span></div></div>
          </div>
          <div v-if="customerList.items.value.length" class="list mobile-list">
            <button v-for="c in customerList.items.value" :key="c.id" class="row-item with-chev" type="button" :disabled="busy" @click="editCustomer(c)">
              <span class="row"><span class="pname">{{ c.name }}</span></span>
              <span class="row"><span class="meta"><template v-if="c.code">{{ c.code }} · </template>{{ c.phone || t('No phone') }}<template v-if="c.notes"> · {{ c.notes }}</template></span></span>
              <Icon class="chev" name="arrow" />
            </button>
          </div>
          <div v-else-if="customerList.loading.value" class="skeleton mobile-only" aria-hidden="true"><div v-for="n in 3" :key="n" class="sk-row"><span class="sk w60"></span><span class="sk w30"></span></div></div>
          <div v-if="!customerList.items.value.length && customerList.loaded.value && !customerList.loading.value" class="empty"><div class="empty-icon"><Icon name="customers" :size="34" /></div><h2>{{ customerList.extra.value.all ? t('No matching customers') : t('No customers yet') }}</h2><p>{{ customerList.extra.value.all ? t('Try another search.') : t('Add your first customer to start entering orders.') }}</p></div>
          <ListFooter v-if="customerList.items.value.length" :count="customerList.items.value.length" :total="customerList.total.value" :loading="customerList.loading.value" :error="customerList.error.value" @more="customerList.more()" />
          <Pager v-if="customerList.total.value" :page="customerList.page.value" :per="customerList.per.value" :total="customerList.total.value" :loading="customerList.loading.value" :label="t('Customer pages')" @go="customerList.goTo" @per="customerList.setPer" />
        </section>
      </template>

      <template v-else-if="mode === 'edit-customer'">
        <form class="panel padded edit-panel stack" @submit.prevent="saveCustomer">
          <div class="fields"><label>{{ t('Customer name') }} <input v-model.trim="draft.name" required maxlength="150" /></label><label>{{ t('Phone') }} <input v-model.trim="draft.phone" type="tel" maxlength="50" placeholder="+62 812-3456-7890" /></label></div>
          <label>{{ t('Address') }} <textarea v-model="draft.address" rows="2" maxlength="500" autocomplete="street-address" :aria-describedby="'customer-address-hint'"></textarea><small id="customer-address-hint" class="hint">{{ t('Printed on invoices.') }}</small></label>
          <label>{{ t('Customer code') }} <input v-model.trim="draft.code" maxlength="16" autocapitalize="characters" :placeholder="draft.id ? 'PLG-' + String(draft.id).padStart(4, '0') : 'PLG-0000'" aria-describedby="customer-code-hint" /><small id="customer-code-hint" class="hint">{{ t('Optional. Leave empty to use PLG and the customer number.') }}</small></label>
          <label>{{ t('Notes') }} <textarea v-model="draft.notes" rows="3" maxlength="1000"></textarea></label>
          <div class="actions"><button class="secondary" :disabled="busy" type="button" @click="back">{{ t('Back') }}</button><button class="primary" :disabled="busy" type="submit">{{ t('Save customer') }}</button></div>
        </form>
        <div v-if="draft.id" class="menu">
          <button class="menu-row" type="button" :disabled="busy" @click="showCustomerPrices(draft)"><span class="ic"><Icon name="prices" /></span><span class="tx">{{ t('Manage prices') }}<small>{{ t('Agreed rates for this customer') }}</small></span><Icon class="chev" name="arrow" /></button>
        </div>
        <HotelAccountTools v-if="draft.id" :hotel="draft" @open-order="openOrder" @sign-in-needed="sessionEnded" />
      </template>

      <!-- Products -->
      <template v-else-if="page === 'products' && !mode">
        <div class="filter-bar">
          <div class="chips" role="group" :aria-label="t('Product status')">
            <button v-for="c in productChips" :key="c.key" class="chip" type="button" :aria-pressed="productFilter === c.key" @click="productFilter = c.key">{{ c.label }} <span class="c">{{ c.count }}</span></button>
          </div>
          <div class="search-row"><SearchField v-model="search" :label="t('Search products')" :placeholder="t('Product name or SKU')" /></div>
        </div>
        <section class="list-panel" :aria-label="t('Products')" :aria-busy="productList.loading.value">
          <div v-if="productList.items.value.length || (isDesktop && productList.loading.value)" class="dtable desktop-only t-products" :class="{ 'is-loading': productList.loading.value }">
            <div class="thead" aria-hidden="true"><span>{{ t('Product') }}</span><span>{{ t('SKU') }}</span><span>{{ t('Unit') }}</span><span class="num">{{ t('Base price') }}</span><span class="num">{{ t('Stock') }}</span><span>{{ t('Status') }}</span></div>
            <template v-if="!productList.loading.value || productList.items.value.length">
              <button v-for="p in productList.items.value" :key="p.id" class="trow" type="button" :disabled="busy" @click="editProduct(p)">
                <span><b class="ell">{{ p.name }}</b></span>
                <span><span class="sr-only">, </span><span :class="{ muted: !p.sku }">{{ p.sku || t('No SKU') }}</span></span>
                <span class="stacked"><span class="sr-only">, </span><span v-for="u in p.units" :key="u.unit">{{ u.unit }}</span></span>
                <span class="num stacked"><span class="sr-only">, </span><span v-for="u in p.units" :key="u.unit">{{ money(u.price) }}</span></span>
                <span class="num stacked"><span class="sr-only">, </span><span v-for="u in p.units" :key="u.unit" :class="{ muted: u.stock == null }">{{ u.stock == null ? t('Not tracked') : t('{n} in stock', { n: quantity(u.stock) }) }}</span></span>
                <span><span class="sr-only">, </span><span class="badge" :class="p.active === false ? 'b-cancelled' : 'b-active'">{{ p.active === false ? t('Inactive') : t('Active') }}</span></span>
              </button>
            </template>
            <div v-else class="skeleton" aria-hidden="true"><div v-for="n in 6" :key="n" class="sk-row"><span class="sk w60"></span><span class="sk w30"></span></div></div>
          </div>
          <div v-if="productList.items.value.length" class="list mobile-list">
            <button v-for="p in productList.items.value" :key="p.id" class="row-item" type="button" :disabled="busy" @click="editProduct(p)">
              <span class="row"><span class="pname">{{ p.name }}</span><span class="badge" :class="p.active === false ? 'b-cancelled' : 'b-active'">{{ p.active === false ? t('Inactive') : t('Active') }}</span></span>
              <span class="row"><span class="meta sku">{{ p.sku || t('No SKU') }}</span></span>
              <span class="unit-list"><span v-for="u in p.units" :key="u.unit" class="unit-chip">{{ money(u.price) }} / {{ u.unit }}<template v-if="u.stock != null"> · {{ t('{n} in stock', { n: quantity(u.stock) }) }}</template></span></span>
            </button>
          </div>
          <div v-else-if="productList.loading.value" class="skeleton mobile-only" aria-hidden="true"><div v-for="n in 3" :key="n" class="sk-row"><span class="sk w60"></span><span class="sk w30"></span></div></div>
          <div v-if="!productList.items.value.length && productList.loaded.value && !productList.loading.value" class="empty"><div class="empty-icon"><Icon name="products" :size="34" /></div><h2>{{ productChips[0].count || search ? t('No matching products') : t('No products yet') }}</h2><p>{{ productChips[0].count || search ? t('Try another search or filter.') : t('Add a product and set its first selling unit and price.') }}</p></div>
          <ListFooter v-if="productList.items.value.length" :count="productList.items.value.length" :total="productList.total.value" :loading="productList.loading.value" :error="productList.error.value" @more="productList.more()" />
          <Pager v-if="productList.total.value" :page="productList.page.value" :per="productList.per.value" :total="productList.total.value" :loading="productList.loading.value" :label="t('Product pages')" @go="productList.goTo" @per="productList.setPer" />
        </section>
      </template>

      <form v-else-if="mode === 'edit-product'" class="panel padded edit-panel stack" @submit.prevent="saveProduct">
        <div class="fields"><label>{{ t('Product name') }} <input v-model.trim="draft.name" required maxlength="150" /></label><label>{{ t('Product code') }} <input v-model.trim="draft.sku" maxlength="64" autocapitalize="characters" :placeholder="nextProductCode" aria-describedby="product-code-hint" /><small id="product-code-hint" class="hint" :class="{ 'warn-text': (draft.sku || '').length > 14 }">{{ (draft.sku || '').length > 14 ? t('Longer than 14 characters: the invoice will cut it off.') : t('Optional. Up to 14 characters fit on the invoice. Leave empty for the next code, e.g. {code}.', { code: nextProductCode }) }}</small></label></div>
        <label class="check"><input v-model="draft.active" type="checkbox" /> {{ t('Active and available for new orders') }}</label>
        <div class="section-row"><div><h2>{{ t('Selling units') }}</h2><p class="hint">{{ t('Set a price and optionally track stock manually for each unit, such as pcs, carton or kg. Orders do not deduct stock automatically.') }}</p></div></div>
        <div v-for="(u,i) in draft.units" :key="u.key" class="unit-fields">
          <label>{{ t('Unit') }} <input v-model.trim="u.unit" required maxlength="32" :placeholder="t('e.g. carton')" /></label>
          <label>{{ t('Base price') }} <MoneyInput v-model="u.price" required /></label>
          <label>{{ t('Stock (optional)') }} <input v-model="u.stock" type="number" min="0" max="10000" step="0.001" inputmode="decimal" :placeholder="t('Not tracked')" /></label>
          <button type="button" class="icon-button remove-button" :aria-label="t('Remove unit {n}', { n: i + 1 })" :disabled="draft.units.length < 2" @click="draft.units.splice(i, 1)"><Icon name="close" /></button>
        </div>
        <button class="secondary" type="button" @click="addUnit"><Icon name="plus" /> {{ t('Add unit') }}</button>
        <div class="actions"><button class="secondary" :disabled="busy" type="button" @click="back">{{ t('Back') }}</button><button class="primary" :disabled="busy" type="submit">{{ t('Save product') }}</button></div>
      </form>

      <!-- Customer prices -->
      <template v-else-if="page === 'prices'">
        <section class="panel padded stack">
          <label>{{ t('Customer') }}
            <select v-model="pricingCustomer" :disabled="busy" @change="changePricingCustomer">
              <option value="" disabled>{{ t('Select a customer') }}</option>
              <option v-for="c in customers" :key="c.id" :value="c.id">{{ c.name }}</option>
            </select>
          </label>
          <button v-if="pricingCustomer && !pricingDraft" class="secondary" type="button" :disabled="busy" @click="editPrice()"><Icon name="plus" /> {{ t('Add custom price') }}</button>
          <form v-if="pricingDraft" class="stack price-form" @submit.prevent="savePrice">
            <div class="fields three">
              <label>{{ t('Product') }}
                <select v-model="pricingDraft.productId" :disabled="pricingDraft.editing" required @change="setPricingProduct">
                  <option value="" disabled>{{ t('Select product') }}</option>
                  <option v-for="p in products" :key="p.id" :value="p.id">{{ p.name }}</option>
                </select>
              </label>
              <label>{{ t('Unit') }}
                <select v-model="pricingDraft.unit" :disabled="pricingDraft.editing" required>
                  <option value="" disabled>{{ t('Select unit') }}</option>
                  <option v-for="u in productFor(pricingDraft.productId)?.units ?? []" :key="u.unit" :value="u.unit">{{ u.unit }}</option>
                </select>
              </label>
              <label>{{ t('Customer price') }} <MoneyInput v-model="pricingDraft.price" required /></label>
            </div>
            <div class="actions"><button class="secondary" :disabled="busy" type="button" @click="pricingDraft = null">{{ t('Back') }}</button><button class="primary" :disabled="busy" type="submit">{{ t('Save custom price') }}</button></div>
          </form>
        </section>
        <section v-if="pricingCustomer && priceList.items.value.length" class="list-panel" :aria-label="t('Custom prices')">
          <div class="dtable desktop-only t-prices">
            <div class="thead" aria-hidden="true"><span>{{ t('Product') }}</span><span>{{ t('Unit') }}</span><span class="num">{{ t('Base price') }}</span><span class="num">{{ t('Customer price') }}</span><span class="num">{{ t('Actions') }}</span></div>
            <div v-for="p in priceList.items.value" :key="p.productId + ':' + p.unit" class="trow static">
              <span><b class="ell">{{ p.productName }}</b></span>
              <span>{{ p.unit }}</span>
              <span class="num muted">{{ p.basePrice == null ? '—' : money(p.basePrice) }}</span>
              <span class="num"><b>{{ money(p.price) }}</b></span>
              <span class="num"><span class="row-actions"><button class="chip small" :disabled="busy" type="button" :aria-label="t('Edit price for {product}, {unit}', { product: p.productName, unit: p.unit })" @click="editPrice(p)">{{ t('Edit') }}</button><button class="chip small danger-text" :disabled="busy" type="button" :aria-label="t('Remove price for {product}, {unit}', { product: p.productName, unit: p.unit })" @click="removePrice(p)">{{ t('Remove') }}</button></span></span>
            </div>
          </div>
          <div class="list mobile-list">
            <div v-for="p in priceList.items.value" :key="p.productId + ':' + p.unit" class="row-item static">
              <span class="row"><span class="pname">{{ p.productName }}</span><span class="amt">{{ money(p.price) }}</span></span>
              <span class="row"><span class="meta">{{ t('per {unit}', { unit: p.unit }) }}</span><span class="row-actions"><button class="chip small" :disabled="busy" type="button" :aria-label="t('Edit price for {product}, {unit}', { product: p.productName, unit: p.unit })" @click="editPrice(p)">{{ t('Edit') }}</button><button class="chip small danger-text" :disabled="busy" type="button" :aria-label="t('Remove price for {product}, {unit}', { product: p.productName, unit: p.unit })" @click="removePrice(p)">{{ t('Remove') }}</button></span></span>
            </div>
          </div>
          <ListFooter :count="priceList.items.value.length" :total="priceList.total.value" :loading="priceList.loading.value" :error="priceList.error.value" @more="priceList.more()" />
          <Pager :page="priceList.page.value" :per="priceList.per.value" :total="priceList.total.value" :loading="priceList.loading.value" :label="t('Price pages')" @go="priceList.goTo" @per="priceList.setPer" />
        </section>
        <div v-else-if="!pricingDraft && !priceList.loading.value" class="empty"><div class="empty-icon"><Icon name="prices" :size="34" /></div><h2>{{ pricingCustomer ? t('No custom prices') : t('Select a customer') }}</h2><p>{{ pricingCustomer ? t('This customer currently uses base prices for all products.') : t('Choose the customer whose prices you want to view or edit.') }}</p></div>
      </template>

      <!-- More -->
      <template v-else-if="page === 'more'">
        <div class="profile"><span class="avatar large-avatar">{{ initial }}</span><div><div class="nm">{{ session.username || t('Staff') }}</div><div class="em">{{ t('Staff workspace') }}</div></div></div>
        <div class="menu">
          <button class="menu-row" type="button" :disabled="busy" @click="navigate('prices')"><span class="ic"><Icon name="prices" /></span><span class="tx">{{ t('Customer prices') }}<small>{{ t('Agreed rates per customer') }}</small></span><Icon class="chev" name="arrow" /></button>
          <button class="menu-row" type="button" :disabled="busy" @click="navigate('invoices')"><span class="ic"><Icon name="wallet" /></span><span class="tx">{{ t('Invoices & payments') }}<small>{{ t('{amount} due', { amount: money(invoiceStats.due) }) }}</small></span><Icon class="chev" name="arrow" /></button>
        </div>
        <SettingsGroups business @currency-changed="currencyChanged" @sign-in-needed="sessionEnded" />
        <div class="menu">
          <button class="menu-row signout" type="button" :disabled="busy" @click="signOut()"><span class="ic"><Icon name="logout" /></span><span class="tx">{{ t('Sign out') }}</span></button>
        </div>
      </template>
    </main>

    <TabBar class="mobile-only" :tabs="tabs" :current="tabKey" :disabled="busy" :fab="createAction ? 'plus' : ''" :fab-label="createAction?.label" @select="navigate" @fab="createAction?.run()" />

    <Sheet :open="orderSheet" :busy="busy" :title="orderDraft?.id ? t('Edit order') : t('New order')" @close="closeOrderSheet">
      <form v-if="orderDraft" id="order-form" class="sheet-form" @submit.prevent="saveOrder">
        <div v-if="sheetError" class="alert error" role="alert">{{ sheetError }}</div>
        <p v-if="orderDraft.status === 'invoiced'" class="hint invoice-edit-note">{{ t('This order is invoiced. Saving updates the invoice total, balance and payment status.') }}</p>
        <p v-if="orderDraft.status === 'invoiced' && orderDraft.paidTotal > 0 && orderDraft.items.length && estimatedTotal < orderDraft.paidTotal" class="alert warn" role="note">{{ t('The new total is below the {paid} already received. The difference will show as overpaid credit.', { paid: money(orderDraft.paidTotal) }) }}</p>
        <label>{{ t('Customer') }}
          <select v-model="orderDraft.customerId" :disabled="busy || orderDraft.source === 'portal' || orderDraft.paidTotal > 0" required @change="changeOrderCustomer">
            <option value="" disabled>{{ t('Select a customer') }}</option>
            <option v-for="c in customers" :key="c.id" :value="c.id">{{ c.name }}</option>
          </select>
        </label>
        <p v-if="orderDraft.source === 'portal'" class="hint">{{ t('The customer is locked for orders submitted through the portal.') }}</p>
        <p v-else-if="orderDraft.paidTotal > 0" class="hint">{{ t('The customer is locked because payments have been recorded for this invoice.') }}</p>
        <p v-else-if="!customers.length" class="hint">{{ t('Add a customer in Customers before entering an order.') }}</p>
        <label>{{ t('Notes') }} <input v-model="orderDraft.notes" :placeholder="t('Delivery details or reference (optional)')" maxlength="1000" /></label>
        <div class="li-head"><span>{{ t('Items') }} <span class="cnt">{{ orderDraft.items.length }}</span></span></div>
        <div v-if="!orderDraft.items.length" class="li-empty">{{ t('No items yet. Add the first product to this order.') }}</div>
        <div v-for="(item, i) in orderDraft.items" :key="item.key" class="line-card">
          <div class="line-card-head"><strong>{{ t('Item {n}', { n: i + 1 }) }}</strong><button class="icon-button remove-button" type="button" :aria-label="t('Remove item {n}', { n: i + 1 })" @click="orderDraft.items.splice(i, 1)"><Icon name="trash" /></button></div>
          <label>{{ t('Product') }}
            <select v-model="item.productId" required @change="setProduct(item)">
              <option value="" disabled>{{ t('Select product') }}</option>
              <option v-for="p in products.filter(p => p.active !== false || String(p.id) === String(item.productId))" :key="p.id" :value="p.id">{{ p.name }}</option>
            </select>
          </label>
          <label>{{ t('Unit') }}
            <select v-model="item.unit" required @change="setUnit(item)">
              <option value="" disabled>{{ t('Select unit') }}</option>
              <option v-if="item.unit && !productFor(item.productId)?.units?.some(u => u.unit === item.unit)" :value="item.unit">{{ item.unit }}</option>
              <option v-for="u in productFor(item.productId)?.units ?? []" :key="u.unit" :value="u.unit">{{ u.unit }}</option>
            </select>
            <small v-if="unitFor(item.productId, item.unit)?.stock != null" class="hint">{{ t('{n} in stock', { n: quantity(unitFor(item.productId, item.unit).stock) }) }}</small>
          </label>
          <label>{{ t('Quantity') }} <input v-model="item.quantity" required type="number" step="0.001" min="0.001" inputmode="decimal" /></label>
          <label>{{ t('Unit price') }}
            <MoneyInput v-model="item.unitPrice" :placeholder="item.productId ? item.suggestedPrice : ''" />
            <small v-if="item.productId" class="hint">{{ t('{source} · leave blank to use it', { source: item.priceSource }) }}</small>
          </label>
          <div class="line-card-total"><span>{{ t('Line total') }}</span><strong>{{ money(lineAmount(item)) }}</strong></div>
        </div>
        <p v-if="!products.some(p => p.active !== false)" class="hint">{{ t('Add an active product in Products before entering an order.') }}</p>
        <button class="secondary block" type="button" @click="addLine"><Icon name="plus" /> {{ t('Add item') }}</button>
      </form>
      <template #footer>
        <div class="foot-sum"><span>{{ plural(orderDraft?.items.length || 0, 'item') }}</span><b>{{ money(estimatedTotal) }}</b></div>
        <p v-if="orderDraft && !canSaveOrder" class="hint foot-hint">{{ orderDraft.customerId === '' ? t('Choose a customer to save.') : !orderDraft.items.length ? t('Add at least one item to save.') : t('Complete each item to save.') }}</p>
        <button class="primary block" form="order-form" type="submit" :disabled="busy || !canSaveOrder">{{ busy ? t('Saving…') : (orderDraft?.id ? t('Save changes') : t('Save order')) }}</button>
      </template>
    </Sheet>

    <Sheet :open="dateSheet" :title="t('Date range')" @close="dateSheet = false">
      <div class="sheet-form">
        <label>{{ t('From') }} <input v-model="dateFrom" type="date" :max="dateTo || undefined" /></label>
        <label>{{ t('To') }} <input v-model="dateTo" type="date" :min="dateFrom || undefined" /></label>
        <p class="hint" aria-live="polite">{{ orderList.loading.value ? t('Counting…') : (orderList.total.value === 1 ? t('1 order matches.') : t('{n} orders match.', { n: orderList.total.value })) }}</p>
      </div>
      <template #footer>
        <div class="foot-actions"><button class="secondary" type="button" :disabled="!dateFrom && !dateTo" @click="dateFrom = ''; dateTo = ''; dateSheet = false">{{ t('Clear') }}</button><button class="primary" type="button" @click="dateSheet = false">{{ t('Show orders') }}</button></div>
      </template>
    </Sheet>

    <ConfirmDialog :open="!!confirm" :busy="busy" :title="confirm?.title" :message="confirm?.message" :confirm-label="confirm?.label" :cancel-label="confirm?.cancel || t('Keep it')" :danger="confirm?.danger" @confirm="confirmAction" @cancel="confirm = null" />
    <div v-if="error && confirm" class="sr-only" role="alert">{{ error }}</div>
  </div>
  <Toast />
</template>
