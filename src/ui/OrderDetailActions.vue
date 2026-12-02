<script setup>
import { computed } from 'vue'
import Icon from '../Icon.vue'
import PrintButton from '../print/PrintButton.vue'
import { t } from '../i18n'

// Staff order-detail actions (R9c2). On mobile they sit at the bottom of the
// items/invoice card; on desktop they sit in the card header. Two actions use
// the 48px Ubah | primary pair; three (Dikirim, Ubah, Cetak) use one compact row.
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
      <Icon name="arrow" :size="three ? 16 : 20" /> {{ three ? t('Shipped') : t('Mark shipped') }}
    </button>
    <button v-if="canEdit" class="secondary od-ubah" type="button" :disabled="busy" @click="emit('edit')">
      <Icon name="edit" :size="three ? 16 : 20" /> {{ three ? t('Change') : t('Edit order') }}
    </button>
    <button v-if="canSend" class="primary od-send" type="button" :disabled="sendOff" :aria-disabled="sendOff ? 'true' : undefined" @click="emit('invoice')">
      <Icon name="file" :size="20" /> {{ t('Send invoice') }}
    </button>
    <PrintButton v-if="printable" :compact="three" :short="three" :busy="printing" @print="paper => emit('print', paper)" />
  </div>
</template>
