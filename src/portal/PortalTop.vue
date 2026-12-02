<script setup>
import Icon from '../Icon.vue'
import { t } from '../i18n'

// Mobile header (below 900px): back arrow or logo, title and a small subtitle.
defineProps({ title: String, sub: String, back: Boolean, backLabel: String })
const emit = defineEmits(['back'])
</script>

<template>
  <header class="pt-top pt-m-only">
    <button v-if="back" class="pt-icon-btn pt-back" type="button" :aria-label="backLabel || t('Back')" @click="emit('back')"><Icon name="back" :size="24" /></button>
    <span v-else class="pt-logo" aria-hidden="true">OD</span>
    <div class="ttl"><b>{{ title }}</b><small v-if="sub">{{ sub }}</small></div>
    <slot />
  </header>
</template>
