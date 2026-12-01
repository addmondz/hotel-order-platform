const currency = new Intl.NumberFormat('en-MY', { style: 'currency', currency: 'MYR', currencyDisplay: 'narrowSymbol' })
const dateFormat = new Intl.DateTimeFormat('en-MY', { dateStyle: 'medium', timeZone: 'Asia/Kuala_Lumpur' })
const dateKeyFormat = new Intl.DateTimeFormat('sv-SE', { year: 'numeric', month: '2-digit', day: '2-digit', timeZone: 'Asia/Kuala_Lumpur' })

export const money = value => currency.format(Number(value ?? 0))
export const date = value => value ? dateFormat.format(new Date(value)) : '—'
export const dateKey = value => value ? dateKeyFormat.format(new Date(value)) : ''
export const orderCode = id => '#' + String(id).padStart(4, '0')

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
export const stateLabels = { open: 'Open', invoiced: 'Invoiced', partial: 'Partially paid', paid: 'Paid', cancelled: 'Cancelled' }
export const stateLabel = state => stateLabels[state] || state
const compactCurrency = new Intl.NumberFormat('en-MY', { style: 'currency', currency: 'MYR', currencyDisplay: 'narrowSymbol', maximumFractionDigits: 0 })
// Whole-ringgit amounts for the small summary tiles.
export const moneyShort = value => compactCurrency.format(Math.round(Number(value ?? 0)))
