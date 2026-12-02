<script setup>
import Icon from '../Icon.vue'
import QtyStepper from '../ui/QtyStepper.vue'
import { t } from '../i18n'
import { cart, removeLine, setQuantity } from './store'

// Cart rows (Revisi 3–5): name (16/600, 2 lines), code · unit, a small × at the top right
// inside the padding, and the large stepper. Used by the cart page and the desktop side cart.
const emit = defineEmits(['removed'])
function remove(line) {
  const index = removeLine(line)
  emit('removed', { line, index })
}
</script>

<template>
  <ul class="pt-lines" style="list-style:none;margin:0;padding:0">
    <li v-for="line in cart" :key="line.productId + '|' + line.unit" class="pt-cl" :class="{ bad: line.unavailable }">
      <div class="nm"><b :title="line.name">{{ line.name }}</b><small>{{ [line.sku, line.unit].filter(Boolean).join(' · ') }}</small></div>
      <p v-if="line.unavailable" class="cwarn" role="alert">{{ t('No longer offered. Remove it to continue.') }}</p>
      <QtyStepper size="lg" :label="line.name + ' (' + line.unit + ')'" :model-value="line.quantity" @update:model-value="setQuantity(line, $event)" />
      <button class="pt-rmv" type="button" :aria-label="t('Remove {name} from the cart', { name: line.name })" @click="remove(line)"><Icon name="close" :size="16" /></button>
    </li>
  </ul>
</template>
