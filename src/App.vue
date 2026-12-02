<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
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
import TableWrap from './ui/TableWrap.vue'
import BalanceCell from './ui/BalanceCell.vue'
import SkeletonRows from './ui/SkeletonRows.vue'
import StockText from './ui/StockText.vue'
import ListFooter from './ui/ListFooter.vue'
import Toast from './ui/Toast.vue'
import OrderHistory from './ui/OrderHistory.vue'
import VoidSheet from './ui/VoidSheet.vue'
import PrintButton from './print/PrintButton.vue'
import { printNota, setActiveNota } from './print/printNota'
import { isDesktop, usePaged } from './ui/usePaged'
import { useScrolled } from './ui/useScrolled'
import { api, collection, resource } from './api'
import { EDITABLE, date, isBilled, money, moneyShort, orderCode, orderState, paymentState, plural, quantity, stateLabel } from './format'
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
const ORDER_STATES = ['all', 'pending', 'invoiced', 'packed', 'shipped', 'partial_paid', 'completed', 'refunded', 'cancelled']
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

const orderStats = computed(() => summary.value?.orders ?? { counts: {}, pending: 0, due: 0, month: 0 })
const invoiceStats = computed(() => summary.value?.invoices ?? { counts: {}, total: 0, unpaid: 0, due: 0 })
const orderChips = computed(() => ORDER_STATES.map(key => ({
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
// Table helpers: an unpaid invoice gets the red "Belum dibayar" badge; product second lines.
const invoiceState = o => isBilled(o) ? paymentState(o) : orderState(o)
const invoiceBadge = o => ({ due: 'b-unpaid', partial: 'b-partial', paid: 'b-paid' })[invoiceState(o)] || 'b-' + orderState(o)
// Prices are typed per order (round 9): a line without one shows a dash.
const priceText = v => v == null || v === '' ? '—' : money(v)
const unpriced = o => (o?.items ?? []).filter(l => l.unitPrice == null).length
const unitNames = p => (p.units ?? []).map(u => u.unit).join(', ')
const unitPrices = p => (p.units ?? []).map(u => u.unit + ' ' + money(u.price)).join(' · ')
const productMeta = p => [p.sku, p.legacySku ? t('old code {code}', { code: p.legacySku }) : '', unitNames(p)].filter(Boolean).join(' · ')
const hasOrderFilters = computed(() => filter.value !== 'all' || !!dateFrom.value || !!dateTo.value || !!search.value.trim())
const productFor = id => products.value.find(p => String(p.id) === String(id))
const unitFor = (id, unit) => productFor(id)?.units?.find(u => u.unit === unit)
// Line total in stored hundredths, rounded like the server.
const lineMinor = ({ quantity: q, unitPrice }) =>
  unitPrice === '' || unitPrice == null ? 0 : lineMinorOf(unitPrice, q)
const lineAmount = item => lineMinor(item) / MONEY_SCALE
const estimatedTotal = computed(() => (orderDraft.value?.items ?? []).reduce((sum, item) => sum + lineMinor(item), 0) / MONEY_SCALE)
const savedOrder = computed(() => mode.value === 'view-order' ? orderView.value : null)
const savedState = computed(() => orderState(savedOrder.value))
const canEditOrder = computed(() => !!savedOrder.value && EDITABLE.includes(savedOrder.value.status))
const savedBilled = computed(() => isBilled(savedOrder.value))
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
  { key: 'orders', label: t('Orders'), icon: 'orders', badge: orderStats.value.pending, srLabel: orderStats.value.pending ? t('Orders, {n} pending', { n: orderStats.value.pending }) : t('Orders') },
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
const hasPrice = item => item.unitPrice !== '' && item.unitPrice != null
// An invoiced order needs every price; a pending one may be saved with blanks and priced later.
const validLine = item => item.productId !== '' && item.unit && Number(item.quantity) > 0 && (!isBilled(orderDraft.value) || hasPrice(item))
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
    else {
      await refresh(true)
      await openDetailFromUrl()
    }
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
  // A section change is a history entry of its own (Back returns to the previous section).
  if (updateUrl && session.value && !isHotelSession.value && staffPaths[key] && currentPath() + window.location.search !== staffPaths[key]) {
    window.history.pushState(null, '', staffPaths[key])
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
// In-app Back: when the detail has its own history entry, step back through history
// (the popstate handler closes the detail), so the browser/Android Back stays in step.
function back() {
  clearMessages()
  if (window.history.state?.odDetail) { window.history.back(); return }
  closeDetail()
  const url = listUrl()
  if (url !== window.location.pathname + window.location.search) window.history.replaceState(window.history.state, '', url)
}
function closeDetail() {
  mode.value = ''
  orderView.value = null
  draft.value = null
  if (stale.has(page.value)) { stale.delete(page.value); listScroll = 0; currentList.value?.reload({ keepPage: true }) }
  else currentList.value?.resume()
  // Return to the same place in the list, with the pages already loaded.
  nextTick(() => window.scrollTo(0, listScroll))
}
function leaveListForDetail() {
  if (!mode.value) { listScroll = window.scrollY; lastListUrl = listUrl() }
  currentList.value?.leave()
}

// ---- Back/forward history ----
// Sections are paths (/admin/orders …), list filters are query parameters (usePaged), and an open
// detail adds ?order= / ?customer= / ?product= to the list URL on an entry of its own.
const DETAIL_KEYS = ['order', 'customer', 'product']
let lastListUrl = ''
function listUrl() {
  const q = new URLSearchParams(window.location.search)
  DETAIL_KEYS.forEach(k => q.delete(k))
  const rest = q.toString()
  return window.location.pathname + (rest ? '?' + rest : '')
}
function pushDetail(key, value) {
  const q = new URLSearchParams(window.location.search)
  DETAIL_KEYS.forEach(k => q.delete(k))
  q.set(key, String(value))
  const path = staffPaths[page.value] || window.location.pathname
  const url = path + '?' + q.toString()
  if (url === window.location.pathname + window.location.search) return
  if (window.history.state?.odDetail) window.history.replaceState({ odDetail: true }, '', url)
  else window.history.pushState({ odDetail: true }, '', url)
}
// Open the detail named in the URL (deep link, Back/Forward). Returns true when one was opened.
// Row links are real links: a plain click opens the detail in place, while Ctrl/Cmd/Shift/middle
// click (or "Open in new tab") follows the href, which deep-links to the same detail.
function detailHref(key, id) {
  return (staffPaths[page.value] || window.location.pathname) + '?' + key + '=' + id
}
function rowOpen(event, open) {
  if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return
  event.preventDefault()
  if (!busy.value) open()
}
async function openDetailFromUrl() {
  const q = new URLSearchParams(window.location.search)
  const id = key => { const v = q.get(key); return v === 'new' ? 'new' : (/^\d{1,15}$/.test(v || '') ? v : '') }
  const order = id('order'), customer = id('customer'), product = id('product')
  if (order && order !== 'new') {
    if (!(mode.value === 'view-order' && String(orderView.value?.id) === order)) await openOrder(order, { fromHistory: true })
    return true
  }
  if (customer) {
    if (!(mode.value === 'edit-customer' && String(draft.value?.id ?? 'new') === customer)) editCustomer(customer === 'new' ? null : customers.value.find(c => String(c.id) === customer) || null, { fromHistory: true })
    return true
  }
  if (product) {
    if (!(mode.value === 'edit-product' && String(draft.value?.id ?? 'new') === product)) editProduct(product === 'new' ? null : products.value.find(p => String(p.id) === product) || null, { fromHistory: true })
    return true
  }
  return false
}
async function onPopState() {
  if (!session.value || isHotelSession.value) return
  const key = pageForPath(currentPath())
  const pageChanged = key !== page.value
  if (pageChanged) {
    for (const [k, list] of Object.entries(lists)) if (k !== key) list.leave()
    page.value = key
    if (key === 'prices') { pricingCustomer.value = ''; pricingDraft.value = null; priceList.clear() }
  }
  if (await openDetailFromUrl()) return
  const fromDetail = !!mode.value
  if (fromDetail) {
    mode.value = ''
    orderView.value = null
    draft.value = null
  }
  if (!pageChanged && fromDetail && listUrl() === lastListUrl && !stale.has(page.value)) {
    currentList.value?.resume()
    nextTick(() => window.scrollTo(0, listScroll))
    return
  }
  stale.delete(page.value)
  if (!fromDetail || pageChanged) window.scrollTo(0, 0)
  const list = currentList.value
  if (list && !(page.value === 'prices' && !pricingCustomer.value)) await list.start({ reset: true }).catch(() => {})
}
onMounted(() => window.addEventListener('popstate', onPopState))
onBeforeUnmount(() => window.removeEventListener('popstate', onPopState))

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
  searchTimer = setTimeout(() => { if (!mode.value) currentList.value?.reload({ push: true }) }, 300)
})
// "Clear filters" on a filtered empty list: back to all rows in one reload.
function clearFilters() {
  quietFilters = true
  filter.value = 'all'; dateFrom.value = ''; dateTo.value = ''
  invoiceFilter.value = 'all'; productFilter.value = 'all'
  searchSilently('')
  nextTick(() => { quietFilters = false })
  currentList.value?.reload({ push: true })
}
watch([filter, dateFrom, dateTo], () => { if (!quietFilters && page.value === 'orders' && !mode.value) orderList.reload({ push: true }) })
watch(invoiceFilter, () => { if (!quietFilters && page.value === 'invoices' && !mode.value) invoiceList.reload({ push: true }) })
watch(productFilter, () => { if (!quietFilters && page.value === 'products' && !mode.value) productList.reload({ push: true }) })
watch(isDesktop, () => { if (!mode.value && session.value && !isHotelSession.value) currentList.value?.reload({ keepPage: true }) })

async function loadPrices(id) {
  if (!id) return []
  return collection(await api('/prices?customerId=' + encodeURIComponent(id)), 'prices')
}
// Round 9: staff type every price fresh; nothing is filled from the price lists.
function applySuggestion(item) {
  item.suggestedPrice = null
  item.priceSource = ''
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
    orderDraft.value.moveConfirmed = false
    const rows = await loadPrices(id)
    if (orderDraft.value?.customerId !== id) return
    draftPrices = rows
    for (const item of orderDraft.value.items) {
      item.unitPrice = ''
      applySuggestion(item, draftPrices)
    }
  })
}
function openOrder(id, { fromHistory = false } = {}) {
  return action(async () => {
    const order = resource(await api('/orders/' + id), 'order')
    leaveListForDetail()
    orderView.value = order
    if (page.value !== 'invoices' && page.value !== 'orders') { page.value = 'orders'; stale.add('orders') }
    mode.value = 'view-order'
    if (!fromHistory) pushDetail('order', order.id)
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
      items: o.items.map(line => ({ ...line, unitPrice: line.unitPrice ?? '', key: ++localItemId, suggestedPrice: null, priceSource: '' })),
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
    // Moving an issued invoice to another hotel re-addresses the bill: ask first.
    const before = d.id ? orderView.value : null
    if (before && isBilled(before) && String(before.customerId) !== String(d.customerId) && !d.moveConfirmed) {
      const to = customers.value.find(c => String(c.id) === String(d.customerId))?.name || ''
      confirm.value = {
        moveHotel: true,
        title: t('Move invoice {invoice} to {customer}?', { invoice: before.invoiceNumber || orderCode(before.id), customer: to }),
        message: t('The invoice keeps its number, but it will be billed to {to} instead of {from}, and reprints will show the new hotel. The move is recorded in the order history.', { to, from: before.customerName }),
        label: t('Move invoice'), cancel: t('Keep editing'), danger: false,
      }
      return
    }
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
      quietFilters = true
      filter.value = 'all'; dateFrom.value = ''; dateTo.value = ''; searchSilently('')
      nextTick(() => { quietFilters = false })
      stale.add('orders')
      pushDetail('order', data.id)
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
  if (next === 'invoice' && unpriced(o)) {
    error.value = t('Enter a unit price for every item before sending the invoice.')
    return
  }
  confirm.value = next === 'invoice'
    ? { next, title: t('Send invoice for {code}?', { code: orderCode(o.id) }), message: t('{customer} · {total}. It will be ready to print. Staff can still edit it later.', { customer: o.customerName, total: money(o.total) }), label: t('Send invoice'), cancel: t('Not yet'), danger: false }
    : next === 'ship'
      ? { next, title: t('Mark {code} as shipped?', { code: orderCode(o.id) }), message: t('{customer} · {total}. The order moves to Shipped, then follows the payments.', { customer: o.customerName, total: money(o.total) }), label: t('Mark shipped'), cancel: t('Not yet'), danger: false }
      : next === 'refund'
        ? { next, title: t('Refund {code}?', { code: o.invoiceNumber || orderCode(o.id) }), message: t('{customer} · {total}. The order is marked Refunded and leaves the balances. You can’t undo this.', { customer: o.customerName, total: money(o.total) }), label: t('Mark refunded'), cancel: t('Keep order'), danger: true }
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
    invoiceList.patch(orderView.value)
    notice.value = { invoice: t('Invoice sent. It is ready to print.'), ship: t('Order marked as shipped.'), refund: t('Order marked as refunded.') }[next] || t('Order cancelled.')
    await refreshSummary()
  })
}
// Void an issued invoice (a mistake): it becomes cancelled, keeps its number and
// the reason is recorded in the history. Payments must be voided first.
const voidingInvoice = ref(false)
const voidInvoiceError = ref('')
function askVoidInvoice() {
  if (busy.value) return
  voidInvoiceError.value = ''
  voidingInvoice.value = true
}
function voidInvoice(reason) {
  return action(async () => {
    const id = orderView.value.id
    try {
      orderView.value = resource(await api('/orders/' + id + '/void', 'POST', { reason, revision: orderView.value.revision }), 'order')
      voidingInvoice.value = false
    } catch (e) {
      voidInvoiceError.value = e.message
      if (e.status === 409 && orderView.value?.id === id) await paymentsChanged()
      return
    }
    orderList.patch(orderView.value)
    invoiceList.patch(orderView.value)
    stale.add('invoices')
    notice.value = t('Invoice voided.')
    await refreshSummary()
  })
}
// Printed invoice (NOTA): payments are fetched fresh so the note box is current.
const notaPayments = ref({ key: '', list: [] })
const notaKey = o => o ? o.id + ':' + o.revision + ':' + o.paidTotal : ''
// Issued invoices print; a voided one still prints, marked BATAL (for the paper trail).
const isPrintable = o => !!o && !!o.invoiceNumber && (isBilled(o) || o.status === 'refunded' || (o.status === 'cancelled' && !!o.voidedAt))
const printable = computed(() => isPrintable(savedOrder.value))
async function loadNotaPayments(order = savedOrder.value) {
  if (!isBilled(order) && order?.status !== 'refunded') return []
  const data = await api('/orders/' + order.id + '/payments')
  notaPayments.value = { key: notaKey(order), list: data?.payments || [] }
  return notaPayments.value.list
}
const notaSource = (payments = notaPayments.value.list) => ({ doc: { ...savedOrder.value, payments }, printedBy: session.value?.username })
watch(() => isPrintable(savedOrder.value) ? notaKey(savedOrder.value) : '', key => {
  setActiveNota(key ? () => notaSource(notaPayments.value.key === key ? notaPayments.value.list : []) : null)
  if (key) loadNotaPayments().catch(() => {})
}, { immediate: true })
const printing = ref(false)
async function printInvoice(paper) {
  if (printing.value || !printable.value) return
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
    if (orderView.value?.id === fresh.id) Object.assign(orderView.value, { status: fresh.status, paidTotal: fresh.paidTotal, balance: fresh.balance, overpaid: fresh.overpaid, paymentStatus: fresh.paymentStatus })
    orderList.patch(fresh)
    invoiceList.patch(fresh)
    await refreshSummary()
  } catch { /* The payment itself was saved; the list refreshes on the next visit. */ }
}

function editCustomer(item, { fromHistory = false } = {}) {
  clearMessages()
  if (page.value !== 'customers') navigate('customers', !fromHistory)
  leaveListForDetail()
  draft.value = item ? { ...item, code: item.code || '', address: item.address || '' } : { name: '', phone: '', notes: '', code: '', address: '', username: '', usernameEdited: false, password: '', email: '' }
  mode.value = 'edit-customer'
  if (!fromHistory) pushDetail('customer', item?.id ?? 'new')
  window.scrollTo(0, 0)
}
// New customer: suggest a free hotel login from the name (hotelwtc, hotelwtc2 …) until staff edit it.
let usernameTimer = 0
watch(() => mode.value === 'edit-customer' && !draft.value?.id ? draft.value.name : null, name => {
  clearTimeout(usernameTimer)
  if (name == null || draft.value.usernameEdited) return
  usernameTimer = setTimeout(async () => {
    try {
      const s = await api('/customers/username-suggestion?name=' + encodeURIComponent(name))
      if (mode.value === 'edit-customer' && !draft.value.id && !draft.value.usernameEdited && draft.value.name === name) draft.value.username = name.trim() ? s.username : ''
    } catch { /* the field can still be typed */ }
  }, 300)
})
function saveCustomer() {
  return action(async () => {
    const d = draft.value
    const login = !d.id && d.username?.trim() ? { username: d.username.trim().toLowerCase(), password: d.password, ...(d.email?.trim() ? { email: d.email.trim() } : {}) } : {}
    const saved = await api(d.id ? '/customers/' + d.id : '/customers', d.id ? 'PUT' : 'POST', {
      name: d.name, phone: d.phone || '', notes: d.notes || '', code: d.code || '', address: d.address || '', ...login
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
function editProduct(item, { fromHistory = false } = {}) {
  clearMessages()
  leaveListForDetail()
  draft.value = item
    ? { ...item, units: item.units.map(u => ({ ...u, price: String(u.price), key: ++localItemId })) }
    : { name: '', sku: '', active: true, units: [{ unit: 'pcs', price: '', stock: '', key: ++localItemId }] }
  mode.value = 'edit-product'
  if (!fromHistory) pushDetail('product', item?.id ?? 'new')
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
  if (confirm.value?.moveHotel) {
    confirm.value = null
    if (orderDraft.value) orderDraft.value.moveConfirmed = true
    return saveOrder()
  }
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
          <label>{{ t('Username') }} <input ref="usernameInput" v-model.trim="credentials.username" autocomplete="username" autocapitalize="none" spellcheck="false" required autofocus /></label>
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
          <span v-if="entry.key === 'orders' && orderStats.pending" class="nav-count"><span aria-hidden="true">{{ orderStats.pending }}</span><span class="sr-only">, {{ t('{n} pending', { n: orderStats.pending }) }}</span></span>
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
          <button v-if="printable" class="icon-button" type="button" :disabled="printing" :aria-label="t('Print invoice')" @click="printInvoice()"><Icon name="print" :size="22" /></button>
        </div>
      </header>

      <header class="page-head">
        <div class="page-title">
          <button v-if="mode" class="back-link" type="button" :disabled="busy" @click="back"><Icon name="back" :size="18" /> {{ backLabel }}</button>
          <span v-if="savedOrder" class="badge" :class="'b-' + savedState">{{ stateLabel(savedState) }}</span>
          <h1>{{ pageTitle }}</h1>
          <p v-if="!mode && section.subtitle">{{ section.subtitle }}</p>
          <p v-else-if="savedOrder">{{ orderCode(savedOrder.id) }}<template v-if="savedOrder.invoiceNumber"> · {{ savedOrder.invoiceNumber }}</template> · {{ date(savedOrder.createdAt) }}<template v-if="savedOrder.source === 'portal'"> · {{ t('Hotel portal') }}</template><span v-if="savedOrder.revisedAt" class="revised-inline"> · {{ t('Revised {date}', { date: date(savedOrder.revisedAt) }) }}</span></p>
        </div>
        <div class="page-actions">
          <button v-if="createAction" class="primary desktop-only" :disabled="busy" type="button" @click="createAction.run()"><Icon name="plus" /> {{ createAction.label }}</button>
          <!-- Order detail (desktop): Edit, Share/export, then the primary action (Generate invoice or Print invoice). -->
          <template v-if="savedOrder">
            <button v-if="canEditOrder" class="secondary desktop-only" type="button" :disabled="busy" @click="editOrder"><Icon name="edit" /> {{ t('Edit order') }}</button>
            <button class="secondary desktop-only" type="button" @click="shareSheet?.open()"><Icon name="share" /> {{ t('Share order') }}</button>
            <button v-if="savedOrder.status === 'pending'" class="primary desktop-only" type="button" :disabled="busy" @click="askMoveOrder('invoice')"><Icon name="file" /> {{ t('Send invoice') }}</button>
            <button v-if="savedOrder.status === 'invoiced' || savedOrder.status === 'packed'" class="secondary desktop-only" type="button" :disabled="busy" @click="askMoveOrder('ship')"><Icon name="arrow" /> {{ t('Mark shipped') }}</button>
          </template>
          <PrintButton v-if="printable" class="desktop-only" :busy="printing" @print="printInvoice" />
        </div>
      </header>
      <div v-if="error && !orderSheet && !confirm" class="alert error" role="alert">{{ error }}</div>
      <div v-if="notice" class="alert success" role="status">{{ notice }}</div>

      <!-- Orders -->
      <template v-if="page === 'orders' && !mode">
        <div class="stats">
          <div class="stat"><span class="k">{{ t('Pending') }}</span><span class="v">{{ orderStats.pending }}</span></div>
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
          <TableWrap :list="orderList" v-if="orderList.items.value.length || (isDesktop && orderList.loading.value)">
            <table class="dt t-orders" :class="{ 'is-loading': orderList.loading.value && orderList.items.value.length }" :aria-label="t('Order list')">
              <thead><tr>
                <th scope="col" class="c-no"><span class="th-lbl">{{ t('Order #') }}</span></th>
                <th scope="col"><span class="th-lbl">{{ t('Customer') }}</span></th>
                <th scope="col" class="c-date"><span class="th-lbl">{{ t('Date') }}</span></th>
                <th scope="col" class="c-status"><span class="th-lbl">{{ t('Status') }}</span></th>
                <th scope="col" class="num c-money wide"><span class="th-lbl">{{ t('Balance due') }}</span></th>
                <th scope="col" class="num c-money c-money-n"><span class="th-lbl">{{ t('Total') }}</span></th>
                <th scope="col" class="c-act"><span class="sr-only">{{ t('Open details') }}</span></th>
              </tr></thead>
              <tbody v-if="orderList.items.value.length">
                <tr v-for="o in orderList.items.value" :key="o.id">
                  <td class="c-no"><a class="row-link ono" :href="detailHref('order', o.id)" :aria-disabled="busy || undefined" :aria-label="t('Open order {code}', { code: orderCode(o.id) })" @click="rowOpen($event, () => openOrder(o.id))">{{ orderCode(o.id) }}</a><span v-if="o.invoiceNumber" class="sub tnum">{{ o.invoiceNumber }}</span></td>
                  <td><span class="ell strong" :title="o.customerName">{{ o.customerName }}</span><span v-if="o.source === 'portal'" class="sub">{{ t('Hotel portal') }}</span></td>
                  <td class="c-date tnum">{{ date(o.createdAt) }}</td>
                  <td class="c-status"><span class="badge" :class="'b-' + orderState(o)">{{ stateLabel(orderState(o)) }}</span></td>
                  <td class="num c-money wide"><BalanceCell :order="o" /></td>
                  <td class="num c-money c-money-n"><span class="sr-only">{{ t('total') }} </span><span class="money strong">{{ money(o.total) }}</span><BalanceCell :order="o" as="sub" /></td>
                  <td class="c-act" aria-hidden="true"><Icon name="arrow" :size="18" /></td>
                </tr>
              </tbody>
              <tbody v-else><SkeletonRows :cols="['c-no', '', 'c-date', 'c-status', 'num wide', 'num', 'c-act']" /></tbody>
            </table>
            <Pager v-if="orderList.total.value" :page="orderList.page.value" :per="orderList.per.value" :total="orderList.total.value" :loading="orderList.loading.value" :label="t('Order pages')" @go="orderList.goTo" />
          </TableWrap>
          <div v-if="orderList.items.value.length" class="list mobile-list">
            <button v-for="o in orderList.items.value" :key="o.id" class="row-item" type="button" :disabled="busy" @click="openOrder(o.id)">
              <span class="row"><span class="ono">{{ orderCode(o.id) }}<small v-if="o.invoiceNumber"> · {{ o.invoiceNumber }}</small></span><span class="badge" :class="'b-' + orderState(o)">{{ stateLabel(orderState(o)) }}</span></span>
              <span class="row"><span class="cname">{{ o.customerName }}<template v-if="o.source === 'portal'"> · {{ t('Hotel portal') }}</template></span></span>
              <span class="row"><span class="meta">{{ date(o.createdAt) }}</span><span class="right-col"><span v-if="isBilled(o) && Number(o.paidTotal) > 0 && Number(o.balance) > 0" class="due">{{ t('{amount} due', { amount: money(o.balance) }) }}</span><span v-else-if="Number(o.overpaid) > 0" class="due credit-text">{{ t('Overpaid {amount}', { amount: money(o.overpaid) }) }}</span><span class="amt">{{ money(o.total) }}</span></span></span>
            </button>
          </div>
          <div v-else-if="orderList.loading.value" class="skeleton mobile-only" aria-hidden="true"><div v-for="n in 3" :key="n" class="sk-row"><span class="sk w60"></span><span class="sk w30"></span></div></div>
          <div v-if="!orderList.items.value.length && orderList.loaded.value && !orderList.loading.value" class="empty"><div class="empty-icon"><Icon name="orders" :size="34" /></div><h2>{{ hasOrderFilters ? t('No matching orders') : t('No orders yet') }}</h2><p>{{ hasOrderFilters ? t('Try another search, status or date.') : t('Add a customer and a product, then enter your first order.') }}</p><button v-if="hasOrderFilters" class="secondary" type="button" :disabled="busy" @click="clearFilters">{{ t('Clear filters') }}</button></div>
          <div v-if="orderList.error.value && !orderList.items.value.length" class="alert error inline-retry" role="alert">{{ orderList.error.value }} <button class="text-button" type="button" @click="orderList.reload({ keepPage: true })">{{ t('Try again') }}</button></div>
          <ListFooter v-if="orderList.items.value.length" :appended="orderList.appended.value" :count="orderList.items.value.length" :has-more="orderList.hasMore.value" :total="orderList.total.value" :loading="orderList.loading.value" :error="orderList.error.value" @more="orderList.more()" />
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
          <TableWrap :list="invoiceList" v-if="invoiceList.items.value.length || (isDesktop && invoiceList.loading.value)">
            <table class="dt t-invoices" :class="{ 'is-loading': invoiceList.loading.value && invoiceList.items.value.length }" :aria-label="t('Invoice list')">
              <thead><tr>
                <th scope="col" class="c-inv"><span class="th-lbl">{{ t('Invoice #') }}</span></th>
                <th scope="col" class="c-ord xwide"><span class="th-lbl">{{ t('Order #') }}</span></th>
                <th scope="col"><span class="th-lbl">{{ t('Customer') }}</span></th>
                <th scope="col" class="c-date"><span class="th-lbl">{{ t('Issued') }}</span></th>
                <th scope="col" class="c-status"><span class="th-lbl">{{ t('Status') }}</span></th>
                <th scope="col" class="num c-money wide"><span class="th-lbl">{{ t('Balance due') }}</span></th>
                <th scope="col" class="num c-money c-money-n"><span class="th-lbl">{{ t('Total') }}</span></th>
                <th scope="col" class="c-act"><span class="sr-only">{{ t('Open details') }}</span></th>
              </tr></thead>
              <tbody v-if="invoiceList.items.value.length">
                <tr v-for="o in invoiceList.items.value" :key="o.id">
                  <td class="c-inv"><a class="row-link ono tnum" :href="detailHref('order', o.id)" :aria-disabled="busy || undefined" :aria-label="t('Open invoice {code}', { code: o.invoiceNumber || orderCode(o.id) })" @click="rowOpen($event, () => openOrder(o.id))">{{ o.invoiceNumber || '—' }}</a><span class="sub not-xwide">{{ t('Order {code}', { code: orderCode(o.id) }) }}</span></td>
                  <td class="c-ord xwide tnum">{{ orderCode(o.id) }}</td>
                  <td><span class="ell strong" :title="o.customerName">{{ o.customerName }}</span></td>
                  <td class="c-date tnum"><span class="sr-only">{{ t('issued') }} </span>{{ date(o.issuedAt) }}</td>
                  <td class="c-status"><span class="badge" :class="invoiceBadge(o)">{{ stateLabel(invoiceState(o)) }}</span></td>
                  <td class="num c-money wide"><BalanceCell :order="o" /></td>
                  <td class="num c-money c-money-n"><span class="sr-only">{{ t('total') }} </span><span class="money strong">{{ money(o.total) }}</span><BalanceCell :order="o" as="sub" /></td>
                  <td class="c-act" aria-hidden="true"><Icon name="arrow" :size="18" /></td>
                </tr>
              </tbody>
              <tbody v-else><SkeletonRows :cols="['c-inv', 'xwide', '', 'c-date', 'c-status', 'num wide', 'num', 'c-act']" /></tbody>
            </table>
            <Pager v-if="invoiceList.total.value" :page="invoiceList.page.value" :per="invoiceList.per.value" :total="invoiceList.total.value" :loading="invoiceList.loading.value" :label="t('Invoice pages')" @go="invoiceList.goTo" />
          </TableWrap>
          <div v-if="invoiceList.items.value.length" class="list mobile-list">
            <button v-for="o in invoiceList.items.value" :key="o.id" class="row-item" type="button" :disabled="busy" @click="openOrder(o.id)">
              <span class="row"><span class="ono">{{ o.invoiceNumber || orderCode(o.id) }}</span><span class="badge" :class="invoiceBadge(o)">{{ stateLabel(invoiceState(o)) }}</span></span>
              <span class="row"><span class="cname">{{ o.customerName }}</span></span>
              <span class="row"><span class="meta">{{ t('Issued {date}', { date: date(o.issuedAt) }) }} · {{ orderCode(o.id) }}</span><span class="right-col"><span v-if="invoiceState(o) === 'due' || invoiceState(o) === 'partial'" class="due">{{ t('{amount} due', { amount: money(o.balance ?? o.total) }) }}</span><span v-else-if="Number(o.overpaid) > 0" class="due credit-text">{{ t('Overpaid {amount}', { amount: money(o.overpaid) }) }}</span><span class="amt">{{ money(o.total) }}</span></span></span>
            </button>
          </div>
          <div v-else-if="invoiceList.loading.value" class="skeleton mobile-only" aria-hidden="true"><div v-for="n in 3" :key="n" class="sk-row"><span class="sk w60"></span><span class="sk w30"></span></div></div>
          <div v-if="!invoiceList.items.value.length && invoiceList.loaded.value && !invoiceList.loading.value" class="empty"><div class="empty-icon"><Icon name="invoice" :size="34" /></div><h2>{{ invoiceStats.total ? t('No matching invoices') : t('No invoices yet') }}</h2><p>{{ invoiceStats.total ? t('Try another search or status.') : t('Generate an invoice from an open order.') }}</p><button v-if="invoiceFilter !== 'all' || search.trim()" class="secondary" type="button" :disabled="busy" @click="clearFilters">{{ t('Clear filters') }}</button></div>
          <div v-if="invoiceList.error.value && !invoiceList.items.value.length" class="alert error inline-retry" role="alert">{{ invoiceList.error.value }} <button class="text-button" type="button" @click="invoiceList.reload({ keepPage: true })">{{ t('Try again') }}</button></div>
          <ListFooter v-if="invoiceList.items.value.length" :appended="invoiceList.appended.value" :count="invoiceList.items.value.length" :has-more="invoiceList.hasMore.value" :total="invoiceList.total.value" :loading="invoiceList.loading.value" :error="invoiceList.error.value" @more="invoiceList.more()" />
        </section>
      </template>

      <!-- Order detail -->
      <template v-else-if="savedOrder">
        <section class="panel document" :class="{ 'print-document': savedBilled }">
          <header class="document-head">
            <div>
              <div class="eyebrow">{{ savedBilled ? t('INVOICE') : t('ORDER SUMMARY') }}</div>
              <h2>{{ savedOrder.invoiceNumber || orderCode(savedOrder.id) }}</h2>
              <p>{{ savedOrder.issuedAt ? t('Issued {date}', { date: date(savedOrder.issuedAt) }) : t('Entered {date}', { date: date(savedOrder.createdAt) }) }}</p>
              <p v-if="savedOrder.revisedAt" class="revised-note">{{ t('Revised {date}', { date: date(savedOrder.revisedAt) }) }}</p>
            </div>
            <span class="badge" :class="'b-' + savedState">{{ stateLabel(savedState) }}</span>
          </header>
          <div v-if="savedBilled || savedOrder.customerPhone" class="document-parties">
            <div v-if="savedBilled"><span>{{ t('From') }}</span><strong>{{ sellerName }}</strong><span v-if="sellerAddress" class="seller-address">{{ sellerAddress }}</span></div>
            <div v-if="savedBilled"><span>{{ t('Bill to') }}</span><strong>{{ savedOrder.customerName }}</strong><span v-if="savedOrder.customerPhone">{{ savedOrder.customerPhone }}</span></div>
            <div v-else><span>{{ t('Phone') }}</span><strong>{{ savedOrder.customerPhone }}</strong></div>
          </div>
          <div class="table-wrap wide-only"><table>
            <thead><tr><th>{{ t('Item') }}</th><th>{{ t('Unit') }}</th><th class="right">{{ t('Quantity') }}</th><th class="right">{{ t('Unit price') }}</th><th class="right">{{ t('Amount') }}</th></tr></thead>
            <tbody><tr v-for="(l, i) in savedOrder.items" :key="i">
              <td>{{ l.productName }}</td><td>{{ l.unit }}</td><td class="right">{{ quantity(l.quantity) }}</td><td class="right amount">{{ priceText(l.unitPrice) }}</td><td class="right amount">{{ priceText(l.lineTotal) }}</td>
            </tr></tbody>
          </table></div>
          <div class="lines narrow-only">
            <div class="panel-head"><span>{{ t('Items') }}</span><span>{{ savedOrder.items.length }}</span></div>
            <div v-for="(l, i) in savedOrder.items" :key="i" class="line"><div><div class="n">{{ l.productName }}</div><div class="q">{{ quantity(l.quantity) }} × {{ priceText(l.unitPrice) }} / {{ l.unit }}</div></div><div class="a">{{ priceText(l.lineTotal) }}</div></div>
          </div>
          <div class="order-total"><span>{{ t('Total') }}</span><strong>{{ money(savedOrder.total) }}</strong></div>
          <p v-if="unpriced(savedOrder)" class="alert warn no-print" role="note">{{ t('{n} items have no price yet. Edit the order and type every price before sending the invoice.', { n: unpriced(savedOrder) }) }}</p>
          <template v-if="Number(savedOrder.overpaid) > 0">
            <div class="order-total paid-line"><span>{{ t('Received') }}</span><strong>{{ money(savedOrder.paidTotal) }}</strong></div>
            <div class="order-total paid-line credit-line"><span>{{ t('Overpaid') }} · {{ t('credit') }}</span><strong class="credit-text">{{ money(savedOrder.overpaid) }}</strong></div>
          </template>
          <p v-if="savedOrder.notes && !savedBilled" class="document-notes"><strong>{{ t('Notes') }}</strong><br>{{ savedOrder.notes }}</p>
        </section>
        <p v-if="savedOrder.status === 'cancelled' && savedOrder.voidedAt" class="lock-note void-banner no-print" role="note"><Icon name="alert" :size="18" /><span>{{ t('Invoice {number} was voided by {name} on {date}. Reason: {reason}', { number: savedOrder.invoiceNumber || orderCode(savedOrder.id), name: savedOrder.voidedBy || '—', date: date(savedOrder.voidedAt), reason: savedOrder.voidReason || '—' }) }}</span></p>
        <p v-else-if="savedOrder.status === 'cancelled'" class="lock-note no-print" role="note"><Icon name="alert" :size="18" /><span>{{ t('Cancelled orders can’t be edited or invoiced.') }}</span></p>
        <!-- Order actions (phones): one group, same order as the desktop header; the primary action takes the full width. -->
        <div class="order-actions no-print" role="group" :aria-label="t('Order actions')">
          <button v-if="canEditOrder" class="secondary block" type="button" :disabled="busy" @click="editOrder"><Icon name="edit" /> {{ t('Edit order') }}</button>
          <button class="secondary block" type="button" @click="shareSheet?.open()"><Icon name="share" /> {{ t('Share order') }}</button>
          <button v-if="savedOrder.status === 'pending'" class="primary block wide" type="button" :disabled="busy" @click="askMoveOrder('invoice')"><Icon name="file" /> {{ t('Send invoice') }}</button>
          <button v-if="savedOrder.status === 'invoiced' || savedOrder.status === 'packed'" class="secondary block" type="button" :disabled="busy" @click="askMoveOrder('ship')"><Icon name="arrow" /> {{ t('Mark shipped') }}</button>
          <PrintButton v-if="printable" class="wide" block :busy="printing" @print="printInvoice" />
        </div>
        <ShareOrder ref="shareSheet" :order="savedOrder" />
        <InvoicePayments v-if="savedBilled" :key="savedOrder.id + ':' + savedOrder.revision" :order-id="savedOrder.id" @sign-in-needed="sessionEnded" @changed="paymentsChanged" />
        <section v-if="savedOrder.createdBy" class="panel activity-summary no-print" :aria-label="t('Staff activity')">
          <h2>{{ t('Staff activity') }}</h2>
          <dl><div><dt>{{ t('Entered by') }}</dt><dd>{{ savedOrder.createdBy }}</dd></div>
            <div v-if="savedOrder.updatedBy"><dt>{{ t('Last updated by') }}</dt><dd>{{ savedOrder.updatedBy }}</dd></div>
            <div v-if="savedOrder.issuedBy"><dt>{{ t('Invoice issued by') }}</dt><dd>{{ savedOrder.issuedBy }}</dd></div></dl>
        </section>
        <OrderHistory :key="'h' + savedOrder.id + ':' + savedOrder.revision" :order-id="savedOrder.id" @sign-in-needed="sessionEnded" />
        <div v-if="savedOrder.status === 'pending' && !savedOrder.invoiceNumber" class="danger-zone no-print">
          <p>{{ t('Cancelling removes this order from invoicing. You can’t undo it.') }}</p>
          <button class="danger-outline block" type="button" :disabled="busy" @click="askMoveOrder('cancel')"><Icon name="trash" /> {{ t('Cancel order') }}</button>
        </div>
        <div v-else-if="savedBilled || (savedOrder.status === 'pending' && savedOrder.invoiceNumber)" class="danger-zone no-print">
          <template v-if="['shipped', 'partial_paid', 'completed'].includes(savedOrder.status)">
            <p>{{ t('Goods returned or money given back? Mark the order as refunded. You can’t undo it.') }}</p>
            <button class="danger-outline block" type="button" :disabled="busy" @click="askMoveOrder('refund')"><Icon name="trash" /> {{ t('Mark refunded') }}</button>
          </template>
          <p>{{ t('Issued by mistake? Voiding cancels this invoice and keeps its number in the records. You can’t undo it.') }}</p>
          <button class="danger-outline block" type="button" :disabled="busy" @click="askVoidInvoice"><Icon name="trash" /> {{ t('Void invoice') }}</button>
        </div>
        <VoidSheet :open="voidingInvoice" :busy="busy" :error="voidInvoiceError" :title="t('Void invoice {number}?', { number: savedOrder.invoiceNumber || '' })" :confirm-label="t('Void invoice')"
          :message="t('{customer} · {total}. The invoice becomes cancelled; its number is not reused.', { customer: savedOrder.customerName, total: money(savedOrder.total) })"
          :blocked="Number(savedOrder.paidTotal) > 0 ? t('This invoice has payments. Void the payments first, then void the invoice.') : ''"
          @close="voidingInvoice = false" @submit="voidInvoice" />
      </template>

      <!-- Customers -->
      <template v-else-if="page === 'customers' && !mode">
        <div class="filter-bar">
          <div class="search-row"><SearchField v-model="search" :label="t('Search customers')" :placeholder="t('Name, phone or notes')" /></div>
        </div>
        <section class="list-panel" :aria-label="t('Customers')" :aria-busy="customerList.loading.value">
          <p class="list-count">{{ plural(customerList.total.value, 'customer') }}</p>
          <TableWrap :list="customerList" v-if="customerList.items.value.length || (isDesktop && customerList.loading.value)">
            <table class="dt t-customers" :class="{ 'is-loading': customerList.loading.value && customerList.items.value.length }" :aria-label="t('Customer list')">
              <thead><tr>
                <th scope="col" class="c-flex2"><span class="th-lbl">{{ t('Customer') }}</span></th>
                <th scope="col" class="c-tel"><span class="th-lbl">{{ t('Phone') }}</span></th>
                <th scope="col"><span class="th-lbl">{{ t('Notes') }}</span></th>
                <th scope="col" class="c-act"><span class="sr-only">{{ t('Open details') }}</span></th>
              </tr></thead>
              <tbody v-if="customerList.items.value.length">
                <tr v-for="c in customerList.items.value" :key="c.id">
                  <td class="c-flex2"><a class="row-link" :href="detailHref('customer', c.id)" :aria-disabled="busy || undefined" :aria-label="t('Open customer {name}', { name: c.name })" @click="rowOpen($event, () => editCustomer(c))"><span class="ell strong" :title="c.name">{{ c.name }}</span></a><span v-if="c.code" class="sub tnum" :title="c.code">{{ c.code }}</span></td>
                  <td class="c-tel tnum"><span v-if="c.phone" class="ell" :title="c.phone">{{ c.phone }}</span><template v-else><span class="muted" aria-hidden="true">—</span><span class="sr-only">{{ t('No phone') }}</span></template></td>
                  <td><span v-if="c.notes" class="ell muted-text" :title="c.notes">{{ c.notes }}</span><template v-else><span class="muted" aria-hidden="true">—</span><span class="sr-only">{{ t('No notes') }}</span></template></td>
                  <td class="c-act" aria-hidden="true"><Icon name="arrow" :size="18" /></td>
                </tr>
              </tbody>
              <tbody v-else><SkeletonRows :cols="['c-flex2', 'c-tel', '', 'c-act']" /></tbody>
            </table>
            <Pager v-if="customerList.total.value" :page="customerList.page.value" :per="customerList.per.value" :total="customerList.total.value" :loading="customerList.loading.value" :label="t('Customer pages')" @go="customerList.goTo" />
          </TableWrap>
          <div v-if="customerList.items.value.length" class="list mobile-list">
            <button v-for="c in customerList.items.value" :key="c.id" class="row-item with-chev" type="button" :disabled="busy" @click="editCustomer(c)">
              <span class="row"><span class="pname">{{ c.name }}</span></span>
              <span class="row"><span class="meta"><template v-if="c.code">{{ c.code }} · </template>{{ c.phone || t('No phone') }}<template v-if="c.notes"> · {{ c.notes }}</template></span></span>
              <Icon class="chev" name="arrow" />
            </button>
          </div>
          <div v-else-if="customerList.loading.value" class="skeleton mobile-only" aria-hidden="true"><div v-for="n in 3" :key="n" class="sk-row"><span class="sk w60"></span><span class="sk w30"></span></div></div>
          <div v-if="!customerList.items.value.length && customerList.loaded.value && !customerList.loading.value" class="empty"><div class="empty-icon"><Icon name="customers" :size="34" /></div><h2>{{ customerList.extra.value.all ? t('No matching customers') : t('No customers yet') }}</h2><p>{{ customerList.extra.value.all ? t('Try another search.') : t('Add your first customer to start entering orders.') }}</p><button v-if="search.trim()" class="secondary" type="button" :disabled="busy" @click="clearFilters">{{ t('Clear filters') }}</button></div>
          <ListFooter v-if="customerList.items.value.length" :appended="customerList.appended.value" :count="customerList.items.value.length" :has-more="customerList.hasMore.value" :total="customerList.total.value" :loading="customerList.loading.value" :error="customerList.error.value" @more="customerList.more()" />
        </section>
      </template>

      <template v-else-if="mode === 'edit-customer'">
        <form class="panel padded edit-panel stack" @submit.prevent="saveCustomer">
          <div class="fields"><label>{{ t('Customer name') }} <input v-model.trim="draft.name" required maxlength="150" /></label><label>{{ t('Phone') }} <input v-model.trim="draft.phone" type="tel" maxlength="50" placeholder="+62 812-3456-7890" /></label></div>
          <label>{{ t('Address') }} <textarea v-model="draft.address" rows="2" maxlength="500" autocomplete="street-address" :aria-describedby="'customer-address-hint'"></textarea><small id="customer-address-hint" class="hint">{{ t('Printed on invoices.') }}</small></label>
          <label>{{ t('Customer code') }} <input v-model.trim="draft.code" maxlength="16" autocapitalize="characters" :placeholder="draft.id ? 'PLG-' + String(draft.id).padStart(4, '0') : 'PLG-0000'" aria-describedby="customer-code-hint" /><small id="customer-code-hint" class="hint">{{ t('Optional. Leave empty to use PLG and the customer number.') }}</small></label>
          <label>{{ t('Notes') }} <textarea v-model="draft.notes" rows="3" maxlength="1000"></textarea></label>
          <fieldset v-if="!draft.id" class="login-fields">
            <legend>{{ t('Hotel login') }}</legend>
            <div class="fields">
              <label>{{ t('Username') }} <input v-model.trim="draft.username" maxlength="64" pattern="[a-zA-Z0-9][a-zA-Z0-9._\-]{2,63}" autocapitalize="none" spellcheck="false" autocomplete="off" @input="draft.usernameEdited = true" /><small class="hint">{{ t('Suggested from the name; you can change it. Leave empty to add the login later.') }}</small></label>
              <label>{{ t('Password') }} <input v-model="draft.password" type="password" autocomplete="new-password" minlength="12" maxlength="72" :required="!!draft.username" /><small class="hint">{{ t('At least 12 characters.') }}</small></label>
            </div>
            <label>{{ t('Email (optional)') }} <input v-model.trim="draft.email" type="email" maxlength="190" autocomplete="off" /></label>
          </fieldset>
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
          <TableWrap :list="productList" v-if="productList.items.value.length || (isDesktop && productList.loading.value)">
            <table class="dt t-products" :class="{ 'is-loading': productList.loading.value && productList.items.value.length }" :aria-label="t('Product list')">
              <thead><tr>
                <th scope="col"><span class="th-lbl">{{ t('Product') }}</span></th>
                <th scope="col" class="c-sku wide"><span class="th-lbl">{{ t('SKU') }}</span></th>
                <th scope="col" class="c-unit wide"><span class="th-lbl">{{ t('Unit') }}</span></th>
                <th scope="col" class="num c-money"><span class="th-lbl">{{ t('Base price') }}</span></th>
                <th scope="col" class="num c-stock"><span class="th-lbl">{{ t('Stock') }}</span></th>
                <th scope="col" class="c-status-s"><span class="th-lbl">{{ t('Status') }}</span></th>
                <th scope="col" class="c-act"><span class="sr-only">{{ t('Open details') }}</span></th>
              </tr></thead>
              <tbody v-if="productList.items.value.length">
                <tr v-for="p in productList.items.value" :key="p.id">
                  <td><a class="row-link" :href="detailHref('product', p.id)" :aria-disabled="busy || undefined" :aria-label="t('Open product {name}', { name: p.name })" @click="rowOpen($event, () => editProduct(p))"><span class="ell strong" :title="p.name">{{ p.name }}</span></a><span class="sub not-wide" :title="productMeta(p)">{{ productMeta(p) }}</span></td>
                  <td class="c-sku wide"><span v-if="p.sku" class="ell mono" :title="p.sku">{{ p.sku }}</span><template v-else><span class="muted" aria-hidden="true">—</span><span class="sr-only">{{ t('No SKU') }}</span></template></td>
                  <td class="c-unit wide"><span class="ell" :title="unitNames(p)">{{ p.units?.[0]?.unit }}</span><span v-if="p.units?.length > 1" class="sub" :title="unitNames(p)">{{ t('+{n} more', { n: p.units.length - 1 }) }}</span></td>
                  <td class="num c-money"><span class="money strong">{{ money(p.units?.[0]?.price) }}</span><span v-if="p.units?.length > 1" class="sub" :title="unitPrices(p)">{{ t('per {unit}', { unit: p.units[0].unit }) }}</span></td>
                  <td class="num c-stock tnum"><StockText :stock="p.units?.[0]?.stock" /></td>
                  <td class="c-status-s"><span class="badge" :class="p.active === false ? 'b-inactive' : 'b-active'">{{ p.active === false ? t('Inactive') : t('Active') }}</span></td>
                  <td class="c-act" aria-hidden="true"><Icon name="arrow" :size="18" /></td>
                </tr>
              </tbody>
              <tbody v-else><SkeletonRows :cols="['', 'wide', 'wide', 'num', 'num', 'c-status-s', 'c-act']" /></tbody>
            </table>
            <Pager v-if="productList.total.value" :page="productList.page.value" :per="productList.per.value" :total="productList.total.value" :loading="productList.loading.value" :label="t('Product pages')" @go="productList.goTo" />
          </TableWrap>
          <div v-if="productList.items.value.length" class="list mobile-list">
            <button v-for="p in productList.items.value" :key="p.id" class="row-item" type="button" :disabled="busy" @click="editProduct(p)">
              <span class="row"><span class="pname">{{ p.name }}</span><span class="badge" :class="p.active === false ? 'b-cancelled' : 'b-active'">{{ p.active === false ? t('Inactive') : t('Active') }}</span></span>
              <span class="row"><span class="meta sku">{{ p.sku || t('No SKU') }}</span></span>
              <span class="unit-list"><span v-for="u in p.units" :key="u.unit" class="unit-chip">{{ money(u.price) }} / {{ u.unit }}<template v-if="u.stock != null"> · {{ t('{n} in stock', { n: quantity(u.stock) }) }}</template></span></span>
            </button>
          </div>
          <div v-else-if="productList.loading.value" class="skeleton mobile-only" aria-hidden="true"><div v-for="n in 3" :key="n" class="sk-row"><span class="sk w60"></span><span class="sk w30"></span></div></div>
          <div v-if="!productList.items.value.length && productList.loaded.value && !productList.loading.value" class="empty"><div class="empty-icon"><Icon name="products" :size="34" /></div><h2>{{ productChips[0].count || search ? t('No matching products') : t('No products yet') }}</h2><p>{{ productChips[0].count || search ? t('Try another search or filter.') : t('Add a product and set its first selling unit and price.') }}</p><button v-if="productFilter !== 'all' || search.trim()" class="secondary" type="button" :disabled="busy" @click="clearFilters">{{ t('Clear filters') }}</button></div>
          <ListFooter v-if="productList.items.value.length" :appended="productList.appended.value" :count="productList.items.value.length" :has-more="productList.hasMore.value" :total="productList.total.value" :loading="productList.loading.value" :error="productList.error.value" @more="productList.more()" />
        </section>
      </template>

      <form v-else-if="mode === 'edit-product'" class="panel padded edit-panel stack" @submit.prevent="saveProduct">
        <div class="fields"><label>{{ t('Product name') }} <input v-model.trim="draft.name" required maxlength="150" /></label><label>{{ t('Product code') }} <input v-model.trim="draft.sku" maxlength="64" autocapitalize="characters" :placeholder="nextProductCode" aria-describedby="product-code-hint" /><small id="product-code-hint" class="hint" :class="{ 'warn-text': (draft.sku || '').length > 14 }">{{ (draft.sku || '').length > 14 ? t('Longer than 14 characters: the invoice will wrap it onto a second line.') : t('Optional. Up to 14 characters fit on the invoice. Leave empty for the next code, e.g. {code}.', { code: nextProductCode }) }}</small><small v-if="draft.legacySku" class="legacy-sku">{{ t('Old code: {code}', { code: draft.legacySku }) }} · {{ t('still found by search') }}</small></label></div>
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
          <TableWrap :list="priceList">
            <table class="dt t-prices" :class="{ 'is-loading': priceList.loading.value }" :aria-label="t('Custom prices')">
              <thead><tr>
                <th scope="col"><span class="th-lbl">{{ t('Product') }}</span></th>
                <th scope="col" class="c-unit"><span class="th-lbl">{{ t('Unit') }}</span></th>
                <th scope="col" class="num c-money"><span class="th-lbl">{{ t('Base price') }}</span></th>
                <th scope="col" class="num c-money"><span class="th-lbl">{{ t('Customer price') }}</span></th>
                <th scope="col" class="num c-actions"><span class="th-lbl">{{ t('Actions') }}</span></th>
              </tr></thead>
              <tbody>
                <tr v-for="p in priceList.items.value" :key="p.productId + ':' + p.unit" class="static">
                  <td><span class="ell strong" :title="p.productName">{{ p.productName }}</span></td>
                  <td class="c-unit"><span class="ell" :title="p.unit">{{ p.unit }}</span></td>
                  <td class="num c-money"><span v-if="p.basePrice == null" class="muted">—</span><span v-else class="money muted-text">{{ money(p.basePrice) }}</span></td>
                  <td class="num c-money"><span class="money strong">{{ money(p.price) }}</span></td>
                  <td class="num c-actions"><span class="row-actions"><button class="chip small" :disabled="busy" type="button" :aria-label="t('Edit price for {product}, {unit}', { product: p.productName, unit: p.unit })" @click="editPrice(p)">{{ t('Edit') }}</button><button class="chip small danger-text" :disabled="busy" type="button" :aria-label="t('Remove price for {product}, {unit}', { product: p.productName, unit: p.unit })" @click="removePrice(p)">{{ t('Remove') }}</button></span></td>
                </tr>
              </tbody>
            </table>
            <Pager :page="priceList.page.value" :per="priceList.per.value" :total="priceList.total.value" :loading="priceList.loading.value" :label="t('Price pages')" @go="priceList.goTo" />
          </TableWrap>
          <div class="list mobile-list">
            <div v-for="p in priceList.items.value" :key="p.productId + ':' + p.unit" class="row-item static">
              <span class="row"><span class="pname">{{ p.productName }}</span><span class="amt">{{ money(p.price) }}</span></span>
              <span class="row"><span class="meta">{{ t('per {unit}', { unit: p.unit }) }}</span><span class="row-actions"><button class="chip small" :disabled="busy" type="button" :aria-label="t('Edit price for {product}, {unit}', { product: p.productName, unit: p.unit })" @click="editPrice(p)">{{ t('Edit') }}</button><button class="chip small danger-text" :disabled="busy" type="button" :aria-label="t('Remove price for {product}, {unit}', { product: p.productName, unit: p.unit })" @click="removePrice(p)">{{ t('Remove') }}</button></span></span>
            </div>
          </div>
          <ListFooter :appended="priceList.appended.value" :count="priceList.items.value.length" :has-more="priceList.hasMore.value" :total="priceList.total.value" :loading="priceList.loading.value" :error="priceList.error.value" @more="priceList.more()" />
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
        <p v-if="isBilled(orderDraft)" class="hint invoice-edit-note">{{ t('This order is invoiced. Saving updates the invoice total, balance and payment status.') }}</p>
        <p v-if="isBilled(orderDraft) && orderDraft.paidTotal > 0 && orderDraft.items.length && estimatedTotal < orderDraft.paidTotal" class="alert warn" role="note">{{ t('The new total is below the {paid} already received. The difference will show as overpaid credit.', { paid: money(orderDraft.paidTotal) }) }}</p>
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
            <MoneyInput v-model="item.unitPrice" />
            <small v-if="item.productId && !hasPrice(item)" class="hint">{{ t('Type the price for this order. It is needed before Send invoice.') }}</small>
          </label>
          <div class="line-card-total"><span>{{ t('Line total') }}</span><strong>{{ hasPrice(item) ? money(lineAmount(item)) : '—' }}</strong></div>
        </div>
        <p v-if="!products.some(p => p.active !== false)" class="hint">{{ t('Add an active product in Products before entering an order.') }}</p>
        <button class="secondary block" type="button" @click="addLine"><Icon name="plus" /> {{ t('Add item') }}</button>
      </form>
      <template #footer>
        <div class="foot-sum"><span>{{ plural(orderDraft?.items.length || 0, 'item') }}</span><b>{{ money(estimatedTotal) }}</b></div>
        <p v-if="orderDraft && !canSaveOrder" class="hint foot-hint">{{ orderDraft.customerId === '' ? t('Choose a customer to save.') : !orderDraft.items.length ? t('Add at least one item to save.') : (isBilled(orderDraft) ? t('Complete each item, with its price, to save.') : t('Complete each item to save.')) }}</p>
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
