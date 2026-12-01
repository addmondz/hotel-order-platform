<script setup>
import { toastMessage } from './toast'
</script>

<template>
  <div class="toast-region" role="status" aria-live="polite"><p v-if="toastMessage" class="toast">{{ toastMessage }}</p></div>
</template>
