<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import Icon from './Icon.vue'
import TabBar from './ui/TabBar.vue'
import Toast from './ui/Toast.vue'
import TransactionHistory from './TransactionHistory.vue'
import CatalogPage from './portal/CatalogPage.vue'
import CartPage from './portal/CartPage.vue'
import OrdersPage from './portal/OrdersPage.vue'
import InvoicesPage from './portal/InvoicesPage.vue'
import AccountPage from './portal/AccountPage.vue'
import PortalTop from './portal/PortalTop.vue'
import { api } from './api'
import { plural } from './format'
import { t } from './i18n'
import { cartCount, go, loadCart, loc, param, summary, syncLocation } from './portal/store'
import './portal/portal.css'

// Customer portal (round 9, SPEC §1 and §5): Katalog → Keranjang → Konfirmasi → Selesai,
// Pesanan Saya / Tagihan Saya and the Akun page. Customers never see prices on order
// screens; amounts appear only on invoices and the outstanding strip.
const props = defineProps({ session: Object, busy: Boolean, sessionError: String })
const emit = defineEmits(['sign-out', 'sign-in-needed'])
const error = ref('')

const views = { '/customer': 'catalog', '/customer/catalog': 'catalog', '/customer/cart': 'cart', '/customer/orders': 'orders', '/customer/invoices': 'invoices', '/customer/account': 'account', '/customer/transactions': 'transactions' }
const view = computed(() => views[loc.value.path] || 'catalog')
const sentStep = computed(() => view.value === 'cart' && param('step') === 'done')
// The success screen points to Orders, so that tab is the one highlighted there.
const tab = computed(() => sentStep.value ? 'orders' : ({ catalog: 'catalog', cart: 'cart', orders: 'orders', invoices: 'orders', account: 'account', transactions: 'account' })[view.value])
const confirmStep = computed(() => view.value === 'cart' && param('step') === 'confirm')
const tabs = computed(() => [
  { key: 'catalog', label: t('Catalog'), icon: 'store' },
  { key: 'cart', label: t('Cart'), icon: 'cart', badge: cartCount.value, srLabel: cartCount.value ? t('Cart') + ', ' + plural(cartCount.value, 'item') : t('Cart') },
  { key: 'orders', label: t('Orders'), icon: 'orders' },
  { key: 'account', label: t('Account'), icon: 'user' },
])
const paths = { catalog: '/customer/catalog', cart: '/customer/cart', orders: '/customer/orders', account: '/customer/account' }
// A floating action bar sits above the tab bar on these screens (phones).
const hasBar = computed(() => (view.value === 'catalog' && cartCount.value > 0) || (view.value === 'cart' && !sentStep.value) || (view.value === 'invoices' && !!param('invoice')))

function fail(e) {
  if (e?.status === 401) emit('sign-in-needed')
  else if (e) error.value = e.message
}
async function loadSummary() {
  try { summary.value = await api('/portal/summary') } catch (e) { fail(e) }
}
function onPop() { error.value = ''; syncLocation() }
watch(() => loc.value.path + loc.value.query, () => { error.value = '' })
watch(view, v => { if (v === 'account' || v === 'invoices') loadSummary() })
onMounted(() => {
  if (loc.value.path === '/customer' || !views[loc.value.path]) go('/customer/catalog', { replace: true })
  loadCart(props.session?.id ?? 'hotel')
  loadSummary()
  window.addEventListener('popstate', onPop)
})
onBeforeUnmount(() => window.removeEventListener('popstate', onPop))
const onSubmitted = () => loadSummary()
</script>

<template>
  <div class="pt" :class="{ 'has-bar': hasBar, 'no-tabs': confirmStep }">
    <header class="pt-nav">
      <span class="brand"><span class="pt-logo" aria-hidden="true">OD</span>OrderDesk</span>
      <nav :aria-label="t('Hotel portal')">
        <button v-for="item in tabs" :key="item.key" type="button" :aria-current="tab === item.key ? 'page' : undefined" @click="go(paths[item.key])">
          <Icon :name="item.icon" :size="18" />{{ item.label }}<span v-if="item.badge" class="count" aria-hidden="true">{{ item.badge }}</span><span v-if="item.badge" class="sr-only">, {{ plural(item.badge, 'item') }}</span>
        </button>
      </nav>
      <div class="who"><b>{{ summary?.hotel?.name || session.username }}</b>{{ session.username }}</div>
    </header>

    <main class="pt-main">
      <div v-if="error || sessionError" class="alert error pt-global-alert" role="alert">{{ error || sessionError }}</div>
      <CatalogPage v-if="view === 'catalog'" @fail="fail" />
      <CartPage v-else-if="view === 'cart'" @fail="fail" @submitted="onSubmitted" />
      <OrdersPage v-else-if="view === 'orders'" :key="'orders'" @fail="fail" />
      <InvoicesPage v-else-if="view === 'invoices'" :key="'invoices'" @fail="fail" />
      <AccountPage v-else-if="view === 'account'" :username="session.username" :busy="busy" @sign-out="emit('sign-out')" @sign-in-needed="emit('sign-in-needed')" />
      <template v-else-if="view === 'transactions'">
        <PortalTop :title="t('Statement')" back :back-label="t('Back to the account')" @back="go('/customer/account')" />
        <div class="pt-pad"><h1 class="pt-page-title pt-d-only">{{ t('Statement') }}</h1>
          <TransactionHistory :link-orders="true" @open-order="id => go('/customer/orders?order=' + id, { state: { ptBack: true } })" @sign-in-needed="emit('sign-in-needed')" /></div>
      </template>
    </main>

    <div v-if="!confirmStep" class="pt-m-only"><TabBar :tabs="tabs" :current="tab" :disabled="busy" @select="key => go(paths[key])" /></div>
    <Toast />
  </div>
</template>
