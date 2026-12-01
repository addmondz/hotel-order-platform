<script setup>
import { ref } from 'vue'
import Icon from '../Icon.vue'
import { t } from '../i18n'

// White search bar with a clear (×) button that has a 44px hit area.
defineProps({ label: String, placeholder: String })
const value = defineModel({ default: '' })
const input = ref(null)
function clear() {
  value.value = ''
  input.value?.focus()
}
defineExpose({ focus: () => input.value?.focus() })
</script>

<template>
  <div class="search">
    <Icon name="search" :size="20" />
    <input ref="input" v-model="value" type="search" :aria-label="label" :placeholder="placeholder" enterkeyhint="search" autocomplete="off" @keydown.esc="value && (clear(), $event.stopPropagation())" />
    <button v-if="value" class="search-clear" type="button" :aria-label="t('Clear search')" @click="clear"><Icon name="close" :size="18" /></button>
  </div>
</template>
