import { intlLocale, locale, t } from './i18n'
import { currency } from './settings'

const NBSP = '\u00a0'
const cache = new Map()
const nf = (loc, opts) => {
  const key = loc + JSON.stringify(opts)
  if (!cache.has(key)) cache.set(key, new Intl.NumberFormat(loc, opts))
  return cache.get(key)
}

// IDR: "Rp 1.250.000" (id-ID grouping, no decimals). MYR: "RM 1,250.00" (en-MY).
// A rupiah amount with sen (saved while the business used MYR) shows them,
// "Rp 12,75", instead of being silently rounded.
// A no-break space follows the symbol; negatives use a real minus: "−Rp 50.000".
export function money(value) {
  const n = Number(value ?? 0)
  const idr = currency.value === 'IDR'
  const body = idr
    ? (Math.round(Math.abs(n) * 100) % 100 === 0
        ? nf('id-ID', { maximumFractionDigits: 0, minimumFractionDigits: 0 }).format(Math.round(Math.abs(n)))
        : nf('id-ID', { maximumFractionDigits: 2, minimumFractionDigits: 2 }).format(Math.abs(n)))
    : nf('en-MY', { maximumFractionDigits: 2, minimumFractionDigits: 2 }).format(Math.abs(n))
  return (n < 0 ? '\u2212' : '') + (idr ? 'Rp' : 'RM') + NBSP + body
}

// Short form for tiles and charts only: "Rp 850 rb", "Rp 1,25 jt", "Rp 3,4 M", "Rp 1,2 T".
// Lists, detail, invoices, cart, forms and share text always use money().
export function moneyShort(value) {
  const n = Number(value ?? 0)
  const abs = Math.abs(n)
  if (currency.value !== 'IDR' || abs < 1000) return money(n)
  const id = locale.value === 'id'
  const steps = id
    ? [[1e12, 'T'], [1e9, 'M'], [1e6, 'jt'], [1e3, 'rb']]
    : [[1e12, 'T'], [1e9, 'B'], [1e6, 'M'], [1e3, 'K']]
  const [size, suffix] = steps.find(([s]) => abs >= s)
  const scaled = abs / size
  const digits = scaled >= 100 ? 0 : scaled >= 10 ? 1 : 2
  const body = nf(id ? 'id-ID' : 'en-GB', { maximumFractionDigits: digits }).format(Math.floor(scaled * 10 ** digits) / 10 ** digits)
  return (n < 0 ? '\u2212' : '') + 'Rp' + NBSP + body + (id ? NBSP : '') + suffix
}

const dates = new Map()
const dateFormat = () => {
  const loc = intlLocale()
  if (!dates.has(loc)) dates.set(loc, new Intl.DateTimeFormat(loc, { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'Asia/Kuala_Lumpur' }))
  return dates.get(loc)
}
const dateKeyFormat = new Intl.DateTimeFormat('sv-SE', { year: 'numeric', month: '2-digit', day: '2-digit', timeZone: 'Asia/Kuala_Lumpur' })

const stamps = new Map()
// id: "1 Des 2026 18.05", en: "1 Dec 2026, 18:05" (business time zone).
export const dateTime = value => {
  if (!value) return '—'
  const loc = intlLocale()
  if (!stamps.has(loc)) stamps.set(loc, new Intl.DateTimeFormat(loc, { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit', hourCycle: 'h23', timeZone: 'Asia/Kuala_Lumpur' }))
  return stamps.get(loc).format(new Date(value)).replace(/(\p{L})\./gu, '$1')
}

// id: "1 Des 2026", en: "1 Dec 2026".
export const date = value => value ? dateFormat().format(new Date(value)).replace(/\./g, '') : '—'
// Calendar day (YYYY-MM-DD) shown the same way.
export const day = value => (typeof value === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(value)) ? date(value + 'T04:00:00Z') : '—'
export const dateKey = value => value ? dateKeyFormat.format(new Date(value)) : ''
export const orderCode = id => '#' + String(id).padStart(4, '0')
export const quantity = q => Number(q).toLocaleString(intlLocale(), { maximumFractionDigits: 3 })

// Display state for an order. "Paid" and "Partially paid" are derived from the
// invoice payment totals; the stored order status stays open/invoiced/cancelled.
export function orderState(order) {
  if (!order) return 'open'
  if (order.status !== 'invoiced') return order.status
  const balance = Number(order.balance ?? order.total)
  const paid = Number(order.paidTotal ?? 0)
  if (order.balance != null && balance <= 0) return 'paid'
  if (paid > 0) return 'partial'
  return 'invoiced'
}
const stateLabels = { open: 'Open', invoiced: 'Invoiced', partial: 'Partially paid', paid: 'Paid', cancelled: 'Cancelled' }
export const stateLabel = state => t(stateLabels[state] || state)
export { tn as plural } from './i18n'
