<script setup>
import { quantity } from '../format'
import { t } from '../i18n'

defineProps({ stock: { type: [Number, String], default: null } })
</script>

<template>
  <span v-if="stock == null" class="muted">{{ t('Not tracked') }}</span>
  <span v-else-if="Number(stock) <= 0" class="danger-text">{{ t('Out of stock') }}</span>
  <span v-else>{{ quantity(stock) }}</span>
</template>
