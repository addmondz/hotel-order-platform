import { quantity } from './format'

const plain = s => String(s ?? '').replace(/\u00a0/g, ' ').replace(/[*_~`]/g, '') // keep WhatsApp markup out

// Public packing link for an order: /o/<token> on this site (round 9).
export const shareUrl = order => order?.shareToken ? window.location.origin + '/o/' + order.shareToken : ''

// WhatsApp message (round 9 spec): the hotel name, one line per item "name qty unit",
// then the packing link.
//   Hotel WTC
//   Air mineral 1 dus
//   https://…/o/Ab12Cd34
export function orderShareText(order) {
  const lines = [plain(order.customerName ?? order.hotel)]
  for (const l of order.items ?? []) lines.push(`${plain(l.productName)} ${quantity(l.quantity)} ${plain(l.unit)}`)
  const url = shareUrl(order)
  if (url) lines.push('', url)
  return lines.join('\n')
}

export const waLink = text => 'https://wa.me/?text=' + encodeURIComponent(text)

// Packing link (admin PackingLinkCard, SPEC §3.4): absolute URL for a token or path.
export const packingUrl = path => path ? window.location.origin + path : ''

// WhatsApp text for the packing link:
//   *Daftar kemas Pesanan #0042*
//   Hotel Kenanga Jakarta
//   5/12 sudah dikemas
//   https://…/o/Ab12Cd34
export function packingShareText({ title, hotel, progress, url }) {
  return [`*${plain(title)}*`, plain(hotel), plain(progress), url].filter(Boolean).join('\n')
}

function legacyCopy(value) {
  // Plain-HTTP fallback (and when the clipboard API is refused).
  const area = document.createElement('textarea')
  area.value = value
  area.setAttribute('readonly', '')
  area.style.cssText = 'position:fixed;top:0;left:0;opacity:0'
  document.body.appendChild(area)
  area.select()
  const ok = document.execCommand('copy')
  area.remove()
  return ok
}
export async function copyText(value) {
  if (window.isSecureContext && navigator.clipboard?.writeText) {
    try { await navigator.clipboard.writeText(value); return true } catch { /* fall back */ }
  }
  try { return legacyCopy(value) } catch { return false }
}
