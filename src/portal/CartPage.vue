<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import Icon from '../Icon.vue'
import PortalTop from './PortalTop.vue'
import CartLines from './CartLines.vue'
import { api, resource } from '../api'
import { dateKey, dateTime, orderCode, plural, quantity } from '../format'
import { t } from '../i18n'
import { cart, cartCount, cartNotes, cartShape, clearCart, editing, go, hotel, param, saveCart } from './store'

// Keranjang → Konfirmasi (?step=confirm) → Selesai (SPEC §1.3–1.5). No prices. The cart is
// checked against the catalog when the page opens; lines no longer offered block the order.
const emit = defineEmits(['fail', 'submitted'])
const step = computed(() => param('step') === 'confirm' && cart.value.length ? 'confirm' : (param('step') === 'done' && done.value ? 'done' : 'cart'))
const done = ref(null)
const busy = ref(false)
const error = ref('')
const uncertain = ref(false)
const deliveryDate = ref(editing.value?.deliveryDate || '')
const removed = ref(null)
const successTitle = ref(null)
let undoTimer = 0
// Editing an order: nothing to save until a line, the notes or the delivery date differs from the order as it was.
const unchanged = computed(() => !!editing.value?.base && cartShape(deliveryDate.value) === editing.value.base)
const unavailable = computed(() => cart.value.filter(l => l.unavailable).length)
const today = () => dateKey(new Date())
const shift = (key, days) => { const d = new Date(key + 'T00:00:00Z'); d.setUTCDate(d.getUTCDate() + days); return d.toISOString().slice(0, 10) }
const minDate = computed(() => shift(today(), 1))
const maxDate = computed(() => shift(today(), 90))

async function check() {
  if (!cart.value.length) return
  try {
    const data = await api('/portal/catalog')
    const offered = new Set((data.products ?? []).flatMap(p => (p.units ?? []).map(u => p.id + '|' + u.unit)))
    for (const line of cart.value) line.unavailable = !offered.has(line.productId + '|' + line.unit)
  } catch (e) { emit('fail', e) }
}
onMounted(check)
watch(cartNotes, saveCart)
function onRemoved({ line, index }) {
  removed.value = { line, index }
  clearTimeout(undoTimer)
  undoTimer = setTimeout(() => { removed.value = null }, 6000)
}
function undo() {
  const r = removed.value
  if (!r) return
  cart.value.splice(Math.min(r.index, cart.value.length), 0, r.line)
  saveCart()
  removed.value = null
}
onBeforeUnmount(() => clearTimeout(undoTimer))
function toConfirm() {
  if (!cart.value.length || unavailable.value) return
  go('/customer/cart?step=confirm')
}
async function submit() {
  if (busy.value || uncertain.value || !cart.value.length || unavailable.value || unchanged.value) return
  busy.value = true
  error.value = ''
  const body = {
    items: cart.value.map(({ productId, unit, quantity: q }) => ({ productId, unit, quantity: Number(q) })),
    notes: cartNotes.value.trim(),
    deliveryDate: deliveryDate.value || null,
  }
  try {
    const order = resource(editing.value
      ? await api('/portal/orders/' + editing.value.id, 'PUT', { ...body, revision: editing.value.revision })
      : await api('/portal/orders', 'POST', body), 'order')
    const wasEditing = !!editing.value
    clearCart()
    deliveryDate.value = ''
    done.value = { order, edited: wasEditing }
    emit('submitted', order)
    go('/customer/cart?step=done', { replace: true })
    await nextTick()
    successTitle.value?.focus()
  } catch (e) {
    if (e.status === 401) emit('fail', e)
    else if (!e.status || e.status >= 500) uncertain.value = true
    else { error.value = e.message; if ([400, 409, 422].includes(e.status)) await check() }
  } finally {
    busy.value = false
  }
}
function cancelEditing() { clearCart(); go('/customer/orders') }
</script>

<template>
  <!-- success -->
  <template v-if="step === 'done'">
    <PortalTop :title="done.edited ? t('Order updated') : t('Order sent')" />
    <section class="pt-success" role="status">
      <span class="ok"><Icon name="check" :size="40" /></span>
      <h1 ref="successTitle" tabindex="-1">{{ done.edited ? t('Order updated') : t('Order sent') }}</h1>
      <p>{{ t('Order {code} was received by the supplier on {when}.', { code: orderCode(done.order.id), when: dateTime(done.order.createdAt) }) }}</p>
      <span class="badge b-partial">{{ t('Waiting for confirmation') }}</span>
      <p>{{ t('You will see its status in Orders.') }}</p>
      <div class="acts">
        <button class="pt-btn primary block" type="button" @click="go('/customer/orders?order=' + done.order.id)">{{ t('View order') }}</button>
        <button class="pt-btn block" type="button" @click="go('/customer/catalog')">{{ t('Shop again') }}</button>
      </div>
    </section>
  </template>

  <!-- confirm -->
  <template v-else-if="step === 'confirm'">
    <PortalTop :title="t('Confirm order')" back :back-label="t('Back to the cart')" @back="go('/customer/cart')" />
    <div class="pt-pad pt-cols" :aria-busy="busy">
      <section>
        <h1 class="pt-page-title">{{ t('Confirm order') }}</h1>
        <ol class="pt-steps" :aria-label="t('Order steps')"><li class="done"><span class="d"><Icon name="check" :size="14" /></span>{{ t('Cart') }}</li><li class="sep" aria-hidden="true"></li><li aria-current="step"><span class="d">2</span>{{ t('Confirm') }}</li><li class="sep" aria-hidden="true"></li><li><span class="d">3</span>{{ t('Done') }}</li></ol>
        <div v-if="uncertain" class="alert warn" role="alert">{{ t('We could not confirm that the order was sent. Check your orders before sending it again, so it is not doubled.') }}
          <button class="pt-btn" type="button" @click="go('/customer/orders')">{{ t('Open orders') }}</button><button class="pt-btn" type="button" @click="uncertain = false">{{ t('I have checked') }}</button></div>
        <div v-if="error" class="alert error" role="alert">{{ error }}</div>
        <p v-if="editing" class="alert info" role="note">{{ t('Editing order {code}. Saving sends it back to Waiting.', { code: editing.code }) }}</p>
        <div class="pt-card" style="margin-top:12px">
          <header><h2>{{ t('Delivery') }}</h2></header>
          <div class="pt-card-body">
            <dl class="pt-kv">
              <dt>{{ t('Ordered by') }}</dt><dd>{{ hotel?.name }}</dd>
              <template v-if="hotel?.address"><dt>{{ t('Address') }}</dt><dd>{{ hotel.address }}</dd></template>
              <template v-if="cartNotes.trim()"><dt>{{ t('Notes') }}</dt><dd>{{ cartNotes.trim() }}</dd></template>
            </dl>
            <label class="pt-field">{{ t('Preferred delivery date (optional)') }}
              <input v-model="deliveryDate" type="date" :min="minDate" :max="maxDate" />
            </label>
            <p class="hint">{{ t('The supplier will confirm the delivery date.') }}</p>
          </div>
        </div>
        <div class="pt-card">
          <header><h2>{{ t('Items · {n}', { n: cartCount }) }}</h2><button class="pt-btn" type="button" @click="go('/customer/cart')">{{ t('Change') }}</button></header>
          <ul class="pt-sum"><li v-for="line in cart" :key="line.productId + '|' + line.unit"><span class="n" :title="line.name">{{ line.name }}</span><span class="q">{{ quantity(line.quantity) }} {{ line.unit }}</span></li></ul>
        </div>
      </section>
      <aside class="pt-side pt-d-only">
        <div class="pt-card"><div class="pt-card-body">
          <button class="pt-btn primary block" type="button" :disabled="busy || uncertain || unchanged" @click="submit">{{ busy ? t('Sending…') : (editing ? t('Save changes') : t('Send order')) }}</button>
          <p v-if="unchanged" class="hint">{{ t('Change something to save.') }}</p>
          <p class="hint">{{ t('Quantities are confirmed by the supplier before the invoice is issued.') }}</p>
          <button class="pt-btn block" type="button" style="margin-top:8px" @click="go('/customer/cart')">{{ t('Back to the cart') }}</button>
        </div></div>
      </aside>
    </div>
    <div class="pt-float pt-m-only">
      <button class="pt-btn primary block" type="button" :disabled="busy || uncertain || unchanged" @click="submit">{{ busy ? t('Sending…') : (editing ? t('Save changes') : t('Send order')) }}</button>
      <p v-if="unchanged" class="hint">{{ t('Change something to save.') }}</p>
      <p v-else class="hint">{{ t('Quantities are confirmed by the supplier before the invoice is issued.') }}</p>
    </div>
  </template>

  <!-- cart -->
  <template v-else>
    <PortalTop :title="t('Cart')" :sub="plural(cartCount, 'item')" back :back-label="t('Back to the catalog')" @back="go('/customer/catalog')" />
    <div class="pt-pad pt-cols pt-cart-page">
      <section>
        <h1 class="pt-page-title pt-inline">{{ t('Cart') }}</h1>
        <ol class="pt-steps pt-inline" :aria-label="t('Order steps')"><li aria-current="step"><span class="d">1</span>{{ t('Cart') }}</li><li class="sep" aria-hidden="true"></li><li><span class="d">2</span>{{ t('Confirm') }}</li><li class="sep" aria-hidden="true"></li><li><span class="d">3</span>{{ t('Done') }}</li></ol>
        <p v-if="editing" class="alert info pt-inline" role="note">{{ t('Editing order {code}. Saving sends it back to Waiting.', { code: editing.code }) }} <button class="pt-btn" type="button" @click="cancelEditing">{{ t('Cancel editing') }}</button></p>
        <div v-if="!cart.length" class="pt-empty">
          <span class="ei"><Icon name="cart" :size="34" /></span>
          <h2>{{ t('Your cart is empty') }}</h2>
          <button class="pt-btn primary" type="button" @click="go('/customer/catalog')">{{ t('Open the catalog') }}</button>
        </div>
        <template v-else>
          <div class="pt-card pt-cart">
            <header><div><h2>{{ t('Cart ({n} items)', { n: cartCount }) }}</h2><small v-if="hotel">{{ t('For {hotel}', { hotel: hotel.name }) }}</small></div></header>
            <CartLines @removed="onRemoved" />
          </div>
          <div class="pt-card pt-notes">
            <label for="pt-notes">{{ t('Order notes (optional)') }} <span class="counter">{{ cartNotes.length }}/1000</span></label>
            <textarea id="pt-notes" v-model="cartNotes" maxlength="1000" rows="3" :placeholder="t('Example: deliver before 10.00, call the front desk')"></textarea>
          </div>
        </template>
        <p v-if="unavailable" class="alert error pt-inline" role="alert">{{ t('Remove {n} item(s) that are no longer offered to continue.', { n: unavailable }) }}</p>
      </section>
      <aside v-if="cart.length" class="pt-side pt-d-only">
        <div class="pt-card"><header><h2>{{ t('Summary') }}</h2></header><div class="pt-card-body">
          <dl class="pt-kv"><dt>{{ t('Ordered by') }}</dt><dd>{{ hotel?.name }}</dd><dt>{{ t('Items') }}</dt><dd>{{ plural(cartCount, 'item') }}</dd></dl>
          <button class="pt-btn primary block" type="button" style="margin-top:16px" :disabled="!!unavailable" @click="toConfirm">{{ t('Confirm order') }}</button>
        </div></div>
      </aside>
    </div>
    <div v-if="cart.length || removed" class="pt-float pt-m-only">
      <button v-if="cart.length" class="pt-btn primary block" type="button" :disabled="!!unavailable" @click="toConfirm">{{ t('Confirm order') }}</button>
    </div>
    <div v-if="removed" class="pt-undo" role="status">{{ t('{name} removed', { name: removed.line.name }) }} <button type="button" @click="undo">{{ t('Undo') }}</button></div>
  </template>
</template>
