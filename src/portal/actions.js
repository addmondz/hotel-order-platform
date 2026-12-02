import { api } from '../api'
import { orderCode } from '../format'
import { t, tn } from '../i18n'
import { toast } from '../ui/toast'
import { addToCart, cart, cartNotes, cartShape, editing, go, saveCart } from './store'

// "Pesan lagi": put the order's lines in the cart when the product is still offered.
export async function orderAgain(order) {
  const data = await api('/portal/catalog')
  const offered = new Map((data.products ?? []).flatMap(p => (p.units ?? []).map(u => [p.id + '|' + u.unit, p])))
  const skipped = []
  let added = 0
  for (const line of order.items ?? []) {
    const product = offered.get(line.productId + '|' + line.unit)
    if (!product) { skipped.push(line.productName); continue }
    addToCart(product, line.unit, Number(line.quantity))
    added++
  }
  const msg = tn(added, 'item') + ' ' + t('added to the cart')
  toast(skipped.length ? msg + '. ' + t('No longer offered: {names}', { names: skipped.join(', ') }) : msg)
  if (added) go('/customer/cart')
}

// "Ubah pesanan": the order's lines go into the cart; saving sends PUT and returns it to Menunggu.
export function editOrder(order) {
  cart.value = (order.items ?? []).map(l => ({ productId: l.productId, unit: l.unit, name: l.productName, sku: l.productSku || '', quantity: Number(l.quantity) }))
  cartNotes.value = order.notes || ''
  editing.value = { id: order.id, revision: order.revision, code: orderCode(order.id), deliveryDate: order.deliveryDate || '', base: cartShape(order.deliveryDate || '') }
  saveCart()
  go('/customer/cart')
}
