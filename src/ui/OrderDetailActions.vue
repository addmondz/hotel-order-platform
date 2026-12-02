<script setup>
import { computed } from 'vue'
import Icon from '../Icon.vue'
import PrintButton from '../print/PrintButton.vue'
import { t } from '../i18n'

// Staff order-detail actions. Mobile / narrow card (< 700px container): compact
// 40px short-label row when there are three actions. Desktop (≥ 700px container):
// 48px full labels in the card header, including the print paper chip.
const props = defineProps({
  canEdit: Boolean,
  canSend: Boolean,
  canShip: Boolean,
  printable: Boolean,
  unpriced: { type: Number, default: 0 },
  busy: Boolean,
  printing: Boolean,
})
const emit = defineEmits(['edit', 'invoice', 'ship', 'print'])
const three = computed(() => [props.canEdit, props.canShip, props.printable].filter(Boolean).length >= 3)
const sendOff = computed(() => props.busy || props.unpriced > 0)
</script>

<template>
  <div class="od-acts" :class="{ compact: three, pair: !three }" role="group" :aria-label="t('Order actions')">
    <button v-if="canShip" class="secondary od-ship" type="button" :disabled="busy" @click="emit('ship')">
      <Icon name="arrow" :size="20" />
      <span class="od-lbl-full">{{ t('Mark shipped') }}</span>
      <span class="od-lbl-short">{{ t('Shipped') }}</span>
    </button>
    <button v-if="canEdit" class="secondary od-ubah" type="button" :disabled="busy" @click="emit('edit')">
      <Icon name="edit" :size="20" />
      <span class="od-lbl-full">{{ t('Edit order') }}</span>
      <span class="od-lbl-short">{{ t('Change') }}</span>
    </button>
    <button v-if="canSend" class="primary od-send" type="button" :disabled="sendOff" :aria-disabled="sendOff ? 'true' : undefined" @click="emit('invoice')">
      <Icon name="file" :size="20" /> {{ t('Send invoice') }}
    </button>
    <PrintButton v-if="printable" :compact="three" :short="three" :busy="printing" @print="paper => emit('print', paper)" />
  </div>
</template>
