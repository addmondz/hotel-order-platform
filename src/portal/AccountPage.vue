<script setup>
import { computed } from 'vue'
import Icon from '../Icon.vue'
import SettingsGroups from '../ui/SettingsGroups.vue'
import { intlLocale, t } from '../i18n'
import { money, zoned } from '../format'
import { cartCount, go, summary } from './store'

// Akun, the Shopee "Me" page (SPEC §5.1): header band, "Pesanan Saya" and "Tagihan Saya"
// cards with status shortcuts and counts, "Sisa tagihan", settings, contact and sign out.
const props = defineProps({ username: String, busy: Boolean })
const emit = defineEmits(['sign-out', 'sign-in-needed'])
const supplierContact = import.meta.env.VITE_SUPPLIER_CONTACT || ''
const name = computed(() => summary.value?.hotel?.name || props.username)
const since = computed(() => summary.value?.since ? zoned(intlLocale(), { month: 'short', year: 'numeric' }).format(new Date(summary.value.since)).replace(/\./g, '') : '')
const o = computed(() => summary.value?.orders ?? {})
const inv = computed(() => summary.value?.invoices ?? {})
const orderShorts = computed(() => [
  { key: 'pending', icon: 'clock', label: t('Waiting'), n: o.value.pending },
  { key: 'processing', icon: 'box', label: t('Processing'), n: o.value.processing },
  { key: 'shipped', icon: 'truck', label: t('Shipped'), n: o.value.shipped },
  { key: 'completed', icon: 'checkCircle', label: t('Completed'), n: 0 },
])
const billShorts = computed(() => [
  { to: '/customer/invoices?state=due', icon: 'file', label: t('Unpaid'), n: inv.value.unpaid, red: true },
  { to: '/customer/invoices?state=partial', icon: 'wallet', label: t('Partially paid'), n: inv.value.partial },
  { to: '/customer/invoices?state=paid', icon: 'checkCircle', label: t('Paid'), n: 0 },
  { to: '/customer/transactions', icon: 'calendar', label: t('Statement'), n: 0 },
])
</script>

<template>
  <div class="pt-acc-wrap">
    <section class="pt-hero pt-m-only">
      <div class="pt-hero-top">
        <button class="pt-icon-btn" type="button" :aria-label="t('Cart')" @click="go('/customer/cart')"><Icon name="cart" :size="24" /><span v-if="cartCount" class="cnt" aria-hidden="true">{{ cartCount }}</span></button>
      </div>
      <div class="pt-hero-id">
        <span class="pt-avatar" aria-hidden="true">{{ (name || 'H')[0].toUpperCase() }}</span>
        <div><h1>{{ name }}</h1><p>{{ username }}</p><span v-if="since" class="tag">{{ t('Customer since {date}', { date: since }) }}</span></div>
      </div>
    </section>
    <div class="pt-acc">
      <div class="col">
        <section class="pt-hero pt-d-only">
          <div class="pt-hero-id">
            <span class="pt-avatar" aria-hidden="true">{{ (name || 'H')[0].toUpperCase() }}</span>
            <div><h1>{{ name }}</h1><p>{{ username }}</p><span v-if="since" class="tag">{{ t('Customer since {date}', { date: since }) }}</span></div>
          </div>
        </section>
        <section class="pt-pc" aria-labelledby="pt-my-orders">
          <div class="ch"><h2 id="pt-my-orders">{{ t('My orders') }}</h2><button class="pt-btn link" type="button" @click="go('/customer/orders')">{{ t('View history') }} <Icon name="arrow" :size="16" /></button></div>
          <div class="pt-shorts">
            <button v-for="s in orderShorts" :key="s.key" class="pt-short" type="button" @click="go('/customer/orders?group=' + s.key)">
              <span class="ico"><Icon :name="s.icon" :size="28" /><span v-if="s.n" class="n" aria-hidden="true">{{ s.n }}</span></span>{{ s.label }}<span v-if="s.n" class="sr-only">, {{ s.n }}</span>
            </button>
          </div>
        </section>
        <section class="pt-pc" aria-labelledby="pt-my-bills">
          <div class="ch"><h2 id="pt-my-bills">{{ t('My bills') }}</h2><button class="pt-btn link" type="button" @click="go('/customer/invoices')">{{ t('View all') }} <Icon name="arrow" :size="16" /></button></div>
          <div class="pt-shorts">
            <button v-for="s in billShorts" :key="s.to" class="pt-short" type="button" @click="go(s.to)">
              <span class="ico"><Icon :name="s.icon" :size="28" /><span v-if="s.n" class="n" :class="{ red: s.red }" aria-hidden="true">{{ s.n }}</span></span>{{ s.label }}<span v-if="s.n" class="sr-only">, {{ s.n }}</span>
            </button>
          </div>
          <div v-if="summary" class="pt-strip">
            <div><small>{{ t('Outstanding · {n} invoices', { n: summary.outstandingCount }) }}</small><b class="money">{{ money(summary.outstanding) }}</b></div>
            <button class="pt-btn" type="button" @click="go('/customer/invoices?state=due')">{{ t('View') }}</button>
          </div>
        </section>
      </div>
      <div class="col">
        <section class="pt-pc" aria-labelledby="pt-settings">
          <div class="ch"><h2 id="pt-settings">{{ t('Settings') }}</h2></div>
          <SettingsGroups @sign-in-needed="emit('sign-in-needed')" />
          <ul class="pt-menu">
            <li><div class="row"><Icon name="help" /><span class="tx">{{ t('Contact supplier') }}<small>{{ supplierContact || t('Contact your supplier directly for help or a password reset.') }}</small></span></div></li>
            <li><button class="row danger" type="button" :disabled="busy" @click="emit('sign-out')"><Icon name="logout" /><span class="tx">{{ t('Sign out') }}</span></button></li>
          </ul>
        </section>
      </div>
    </div>
  </div>
</template>
