<script setup>
import { useId } from 'vue'
import Icon from '../Icon.vue'
import { setTheme, theme } from '../theme'

const id = useId()
const options = [
  { value: 'light', label: 'Light', icon: 'sun' },
  { value: 'dark', label: 'Dark', icon: 'moon' },
  { value: 'system', label: 'System', icon: 'monitor' },
]
</script>

<template>
  <section class="settings-block" :aria-labelledby="id">
    <h2 :id="id">Appearance</h2>
    <fieldset class="segmented" :aria-describedby="id + '-hint'">
      <legend class="sr-only">Appearance</legend>
      <label v-for="o in options" :key="o.value">
        <input type="radio" :name="id + '-theme'" :value="o.value" :checked="theme === o.value" @change="setTheme(o.value)" />
        <Icon :name="o.icon" :size="18" /> {{ o.label }}
      </label>
    </fieldset>
    <p :id="id + '-hint'" class="hint">Light is the default. System follows your device setting.</p>
  </section>
</template>
