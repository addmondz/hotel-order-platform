import { date, money, orderCode, orderState } from './format'

const statusText = { open: 'Open (not invoiced yet)', invoiced: 'Invoiced, unpaid', partial: 'Partly paid', paid: 'Paid in full', cancelled: 'Cancelled' }
const qty = q => String(Number(q)) // 10.000 -> 10, 2.5 -> 2.5
const plain = s => String(s ?? '').replace(/\u00a0/g, ' ').replace(/[*_~`]/g, '') // keep WhatsApp markup ours only

// Plain-text order summary with WhatsApp markup (*bold*).
export function orderShareText(order, { from } = {}) {
  const state = orderState(order)
  const lines = [`*Order ${orderCode(order.id)}*`]
  if (order.invoiceNumber) lines.push(`Invoice: ${order.invoiceNumber}`)
  lines.push(`Customer: ${plain(order.customerName)}`)
  lines.push(`Date: ${date(order.createdAt)}`)
  lines.push(`Status: ${statusText[state] || state}`)
  lines.push('', 'Items:')
  for (const l of order.items ?? []) lines.push(`• ${qty(l.quantity)} × ${plain(l.productName)} (${plain(l.unit)}) — ${plain(money(l.lineTotal))}`)
  lines.push('', `*Total: ${plain(money(order.total))}*`)
  if (order.status === 'invoiced') {
    lines.push(`Paid: ${plain(money(order.paidTotal ?? 0))}`)
    lines.push(`Balance due: ${plain(money(order.balance ?? order.total))}`)
  }
  if (from) lines.push('', `— ${plain(from)}`)
  return lines.join('\n')
}

// Malaysian numbers to wa.me format (60…). Returns null when it can't be a phone number.
export function waPhone(raw) {
  if (!raw) return null
  const hasPlus = String(raw).trim().startsWith('+')
  let d = String(raw).replace(/\D/g, '')
  if (d.startsWith('00')) d = d.slice(2)
  else if (!hasPlus) {
    if (d.startsWith('60')) { /* already international */ }
    else if (d.startsWith('0')) d = '6' + d // 012-345 6789 -> 60123456789
    else if (/^1\d{7,9}$/.test(d)) d = '60' + d // 12-345 6789 -> 60123456789
  }
  if (d.startsWith('60')) return /^60\d{8,10}$/.test(d) ? d : null
  return d.length >= 8 && d.length <= 15 ? d : null
}

export const waLink = (text, phone) => 'https://wa.me/' + (phone || '') + '?text=' + encodeURIComponent(text)
