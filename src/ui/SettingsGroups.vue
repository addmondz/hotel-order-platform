<script setup>
import { computed, nextTick, onBeforeUnmount, ref, useId } from 'vue'
import Icon from '../Icon.vue'
import Sheet from './Sheet.vue'
import { isDesktop } from './usePaged'
import { toast } from './toast'
import { locale, setLocale, t } from '../i18n'
import { setTheme, theme } from '../theme'
import { api } from '../api'
import { applySettings, currency } from '../settings'

// Settings rows (52px, value + chevron). Phones: bottom sheet with a radio list.
// Desktop: a popover under the row. "Preferences" is personal (this browser);
// "Business" is shared by the whole business and only shown to staff.
const props = defineProps({ business: Boolean })
const emit = defineEmits(['currency-changed', 'sign-in-needed'])
const uid = useId()
const openKey = ref('')
const saving = ref(false)
const error = ref('')

const settings = computed(() => {
  const list = [
    { key: 'theme', group: 'prefs', label: t('Appearance'), icon: 'sun', value: theme.value, options: [
      { value: 'light', label: t('Light') }, { value: 'dark', label: t('Dark') }, { value: 'system', label: t('System'), hint: t('Follows your device setting.') }] },
    { key: 'language', group: 'prefs', label: t('Language'), icon: 'globe', value: locale.value, options: [
      { value: 'id', label: 'Bahasa Indonesia', lang: 'id' }, { value: 'en', label: 'English', lang: 'en' }] },
  ]
  if (props.business) list.push({ key: 'currency', group: 'business', label: t('Currency'), icon: 'wallet', value: currency.value, note: t('Amounts are not converted: the numbers stay the same and only the currency changes.'), options: [
    { value: 'IDR', label: t('Indonesian rupiah (Rp)'), hint: 'Rp 1.250.000' }, { value: 'MYR', label: t('Malaysian ringgit (RM)'), hint: 'RM 1,250.00' }] })
  return list
})
const current = computed(() => settings.value.find(s => s.key === openKey.value))
const valueLabel = s => s.options.find(o => o.value === s.value)?.label ?? s.value

function open(key) {
  error.value = ''
  openKey.value = openKey.value === key ? '' : key
  if (openKey.value && isDesktop.value) nextTick(() => document.querySelector('#' + CSS.escape(uid + '-pop') + ' input:checked, #' + CSS.escape(uid + '-pop') + ' input')?.focus())
}
function close() { if (!saving.value) openKey.value = '' }
async function choose(s, value) {
  if (value === s.value) { close(); return }
  error.value = ''
  if (s.key === 'theme') { setTheme(value); toast(t('Appearance changed')) }
  else if (s.key === 'language') { setLocale(value); toast(t('Language changed')) }
  else if (s.key === 'currency') {
    saving.value = true
    try {
      applySettings(await api('/settings', 'PUT', { currency: value }))
      toast(t('Currency changed'))
      emit('currency-changed')
    } catch (e) {
      if (e.status === 401) emit('sign-in-needed')
      error.value = e.message
      return
    } finally { saving.value = false }
  }
  close()
}
function outside(e) {
  if (!openKey.value || !isDesktop.value) return
  if (!e.target.closest?.('.settings-row-wrap')) close()
}
document.addEventListener('pointerdown', outside)
onBeforeUnmount(() => document.removeEventListener('pointerdown', outside))
</script>

<template>
  <section v-for="group in (business ? ['prefs', 'business'] : ['prefs'])" :key="group" class="settings-group" :aria-labelledby="uid + group">
    <h2 :id="uid + group" class="settings-caption">{{ group === 'prefs' ? t('Preferences') : t('Business') }}</h2>
    <div class="menu">
      <div v-for="s in settings.filter(x => x.group === group)" :key="s.key" class="settings-row-wrap" @keydown.esc.stop="close">
        <button class="menu-row settings-row" type="button" :aria-expanded="openKey === s.key" aria-haspopup="dialog" :disabled="saving" @click="open(s.key)">
          <span class="ic"><Icon :name="s.icon" /></span>
          <span class="tx">{{ s.label }}</span>
          <span class="settings-value" :lang="s.key === 'language' ? s.value : undefined">{{ valueLabel(s) }}</span>
          <Icon class="chev" name="arrow" />
        </button>
        <div v-if="isDesktop && openKey === s.key" :id="uid + '-pop'" class="popover" role="dialog" :aria-label="s.label">
          <fieldset class="radio-list">
            <legend class="sr-only">{{ s.label }}</legend>
            <label v-for="o in s.options" :key="o.value" class="radio-row">
              <input type="radio" :name="uid + s.key" :value="o.value" :checked="o.value === s.value" :disabled="saving" @change="choose(s, o.value)" @keydown.enter.prevent="choose(s, o.value)" />
              <span class="radio-text" :lang="o.lang">{{ o.label }}<small v-if="o.hint">{{ o.hint }}</small></span>
            </label>
          </fieldset>
          <p v-if="s.note" class="hint">{{ s.note }}</p>
          <p v-if="error" class="alert error" role="alert">{{ error }}</p>
        </div>
      </div>
    </div>
  </section>
  <Sheet v-if="!isDesktop" :open="!!current" :title="current?.label" :busy="saving" @close="close">
    <fieldset v-if="current" class="radio-list sheet-radio">
      <legend class="sr-only">{{ current.label }}</legend>
      <label v-for="o in current.options" :key="o.value" class="radio-row">
        <input type="radio" :name="uid + 'sheet' + current.key" :value="o.value" :checked="o.value === current.value" :disabled="saving" @change="choose(current, o.value)" />
        <span class="radio-text" :lang="o.lang">{{ o.label }}<small v-if="o.hint">{{ o.hint }}</small></span>
      </label>
    </fieldset>
    <p v-if="current?.note" class="hint">{{ current.note }}</p>
    <p v-if="error" class="alert error" role="alert">{{ error }}</p>
  </Sheet>
</template>
