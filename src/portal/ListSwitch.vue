<script setup>
import { t } from '../i18n'
import { go } from './store'

// "Pesanan / Tagihan" segmented switch on the order and invoice lists.
defineProps({ current: String })
</script>

<template>
  <nav class="pt-seg" :aria-label="t('Orders and invoices')">
    <button type="button" :aria-current="current === 'orders' ? 'page' : undefined" @click="current !== 'orders' && go('/customer/orders')">{{ t('Orders') }}</button>
    <button type="button" :aria-current="current === 'invoices' ? 'page' : undefined" @click="current !== 'invoices' && go('/customer/invoices')">{{ t('Bills') }}</button>
  </nav>
</template>
