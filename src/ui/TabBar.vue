<script setup>
import { computed } from 'vue'
import Icon from '../Icon.vue'

// Floating frosted pill tab bar for phones. Icons only; labels are for screen readers.
const props = defineProps({ tabs: Array, current: String, disabled: Boolean, fab: String, fabLabel: String })
const emit = defineEmits(['select', 'fab'])
const index = computed(() => Math.max(0, props.tabs.findIndex(t => t.key === props.current)))
</script>

<template>
  <div class="tabbar-wrap" :class="{ 'with-fab': fab }">
    <nav class="tabbar" aria-label="Main">
      <div class="tabs" :style="{ '--n': tabs.length, '--i': index }">
        <span class="bubble" aria-hidden="true"></span>
        <button v-for="t in tabs" :key="t.key" class="tab" type="button" :aria-current="t.key === current ? 'page' : undefined" :disabled="disabled" @click="emit('select', t.key)">
          <span class="ico">
            <span v-if="t.avatar" class="tab-avatar" aria-hidden="true">{{ t.avatar }}</span>
            <Icon v-else :name="t.icon" :size="26" />
            <span v-if="t.badge" class="count" aria-hidden="true">{{ t.badge > 99 ? '99+' : t.badge }}</span>
            <span v-else-if="t.dot" class="dot" aria-hidden="true"></span>
          </span>
          <span class="sr-only">{{ t.label }}<template v-if="t.badge">, {{ t.badge }} {{ t.badgeLabel || 'new' }}</template></span>
        </button>
      </div>
    </nav>
    <button v-if="fab" class="fab" type="button" :aria-label="fabLabel" :disabled="disabled" @click="emit('fab')"><Icon :name="fab" :size="26" /></button>
  </div>
</template>
