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
