<script setup>
import { icons } from './icons'
defineProps({ name: String, size: { type: [Number, String], default: 20 } })
</script>
<template>
  <svg class="icon" viewBox="0 0 24 24" :width="size" :height="size" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false" v-html="icons[name]"></svg>
</template>
