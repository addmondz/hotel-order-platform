import { computed, ref } from 'vue'
import { t } from '../i18n'

// Customer portal state shared by its pages: the current location (a tiny router over
// history.pushState), the cart (persisted per user in localStorage) and the account summary.

// ---------- location ----------
const read = () => ({ path: window.location.pathname.replace(/\/+$/, '') || '/', query: new URLSearchParams(window.location.search) })
export const loc = ref(read())
export function go(path, { replace = false, state = null } = {}) {
  if (path === window.location.pathname + window.location.search) { loc.value = read(); return }
  if (replace) window.history.replaceState(state, '', path)
  else window.history.pushState(state, '', path)
  loc.value = read()
  if (!replace) window.scrollTo(0, 0)
}
export const syncLocation = () => { loc.value = read() }
export const param = name => loc.value.query.get(name) || ''
export const idParam = name => { const v = param(name); return /^\d{1,15}$/.test(v) ? v : '' }

// ---------- order groups (SPEC §5.2) ----------
export const GROUPS = ['pending', 'processing', 'shipped', 'completed', 'cancelled']
const groupLabels = { pending: 'Waiting', processing: 'Processing', shipped: 'Shipped', completed: 'Completed', cancelled: 'Cancelled' }
export const groupLabel = g => t(groupLabels[g] || g)
export const groupBadge = g => ({ pending: 'b-partial', processing: 'b-open', shipped: 'b-invoiced', completed: 'b-paid', cancelled: 'b-cancelled' }[g] || 'b-cancelled')
const payLabels = { unpaid: 'Unpaid', partially_paid: 'Partially paid', paid: 'Paid', refunded: 'Refunded' }
export const payLabel = s => t(payLabels[s] || s)
export const payBadge = s => ({ unpaid: 'b-unpaid', partially_paid: 'b-partial', paid: 'b-paid', refunded: 'b-cancelled' }[s] || 'b-cancelled')

// ---------- cart ----------
// Lines are keyed by product + unit; quantities only (customers never see prices).
const VERSION = 1
let cartKey = ''
export const cart = ref([])
export const cartNotes = ref('')
export const editing = ref(null) // { id, revision, code, deliveryDate, base } while an order is edited in the cart
// What an edit is compared with: lines, notes and delivery date. "Save changes" stays off until it differs from `editing.base`.
export const cartShape = deliveryDate => JSON.stringify({ l: cart.value.map(l => [String(l.productId), l.unit, Number(l.quantity)]), n: cartNotes.value.trim(), d: deliveryDate || '' })
export function loadCart(userId) {
  cartKey = 'orderdesk.cart.' + userId
  try {
    const saved = JSON.parse(localStorage.getItem(cartKey) || 'null')
    if (saved?.v === VERSION && Array.isArray(saved.lines)) {
      cart.value = saved.lines.filter(l => l && Number.isInteger(l.productId) && typeof l.unit === 'string' && Number(l.quantity) > 0)
        .map(l => ({ productId: l.productId, unit: l.unit, name: String(l.name ?? ''), sku: String(l.sku ?? ''), quantity: Math.min(10000, Number(l.quantity)) }))
      cartNotes.value = typeof saved.notes === 'string' ? saved.notes.slice(0, 1000) : ''
      editing.value = saved.editing && /^\d+$/.test(String(saved.editing.id)) ? saved.editing : null
    }
  } catch { cart.value = [] }
}
export function saveCart() {
  if (!cartKey) return
  try {
    if (!cart.value.length && !cartNotes.value && !editing.value) localStorage.removeItem(cartKey)
    else localStorage.setItem(cartKey, JSON.stringify({ v: VERSION, lines: cart.value.map(({ unavailable, ...l }) => l), notes: cartNotes.value, editing: editing.value }))
  } catch { /* private mode: the cart lives for this tab only */ }
}
export function clearCart() {
  cart.value = []
  cartNotes.value = ''
  editing.value = null
  saveCart()
}
export const lineFor = (productId, unit) => cart.value.find(l => l.productId === productId && l.unit === unit)
export function addToCart(product, unit, quantity = 1) {
  const line = lineFor(product.id, unit)
  if (line) line.quantity = Math.min(10000, line.quantity + quantity)
  else cart.value.push({ productId: product.id, unit, name: product.name, sku: product.sku || '', quantity })
  saveCart()
}
export function setQuantity(line, quantity) {
  line.quantity = quantity
  saveCart()
}
export function removeLine(line) {
  const i = cart.value.indexOf(line)
  if (i >= 0) cart.value.splice(i, 1)
  saveCart()
  return i
}
// "N barang": the number of lines, never a sum of mixed units.
export const cartCount = computed(() => cart.value.length)

// ---------- account summary ----------
export const summary = ref(null)
export const hotel = computed(() => summary.value?.hotel ?? null)
