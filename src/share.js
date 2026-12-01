import { orderCode, quantity } from './format'
import { t } from './i18n'

const plain = s => String(s ?? '').replace(/\u00a0/g, ' ').replace(/[*_~`]/g, '') // keep WhatsApp markup ours only

// Short WhatsApp message: the order number in bold, then one line per item.
//   *Pesanan #0009*
//   • 3 × Sarung Bantal Katun (pcs)
export function orderShareText(order) {
  const lines = ['*' + t('Order {code}', { code: orderCode(order.id) }) + '*']
  for (const l of order.items ?? []) lines.push(`• ${quantity(l.quantity)} × ${plain(l.productName)} (${plain(l.unit)})`)
  return lines.join('\n')
}

export const waLink = text => 'https://wa.me/?text=' + encodeURIComponent(text)
