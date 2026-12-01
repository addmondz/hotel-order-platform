<script setup>
import { computed, nextTick, onBeforeUnmount, ref, useId } from 'vue'
import Icon from '../Icon.vue'
import Sheet from './Sheet.vue'
import { isDesktop } from './usePaged'
import { toast } from './toast'
import { locale, setLocale, t } from '../i18n'
import { setTheme, theme } from '../theme'
import { api } from '../api'
import { applySettings, business as businessInfo, currency, timeZone } from '../settings'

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
  if (props.business) {
    list.push({ key: 'timezone', group: 'business', label: t('Time zone'), icon: 'calendar', value: timeZone.value, note: t('Used for dates, “today”, monthly statements and the printed invoice.'), options: [
      { value: 'Asia/Jakarta', label: t('WIB (Jakarta)'), hint: t('UTC+7 · Java, Sumatra, West and Central Kalimantan') },
      { value: 'Asia/Makassar', label: t('WITA (Makassar)'), hint: t('UTC+8 · Bali, Nusa Tenggara, Sulawesi, South, East and North Kalimantan') },
      { value: 'Asia/Jayapura', label: t('WIT (Jayapura)'), hint: t('UTC+9 · Maluku and Papua') },
      { value: 'Asia/Kuala_Lumpur', label: t('MYT (Kuala Lumpur)'), hint: t('UTC+8 · Malaysia') }] })
    list.push({ key: 'businessInfo', group: 'business', label: t('Business details'), icon: 'store', form: true, value: businessInfo.value.name, display: businessInfo.value.name || t('Not set'), note: t('Printed at the top of every invoice.') })
  }
  return list
})
const current = computed(() => settings.value.find(s => s.key === openKey.value))
const valueLabel = s => s.form ? s.display : (s.options.find(o => o.value === s.value)?.label ?? s.value)
const form = ref({ name: '', phone: '', address: '' })

function open(key) {
  error.value = ''
  openKey.value = openKey.value === key ? '' : key
  if (openKey.value === 'businessInfo') form.value = { ...businessInfo.value }
  if (openKey.value && isDesktop.value) nextTick(() => document.querySelector('#' + CSS.escape(uid + '-pop') + ' input:checked, #' + CSS.escape(uid + '-pop') + ' input')?.focus())
}
function close() { if (!saving.value) openKey.value = '' }
async function choose(s, value) {
  if (value === s.value) { close(); return }
  error.value = ''
  if (s.key === 'theme') { setTheme(value); toast(t('Appearance changed')) }
  else if (s.key === 'language') { setLocale(value); toast(t('Language changed')) }
  else if (s.key === 'currency' || s.key === 'timezone') {
    saving.value = true
    try {
      applySettings(await api('/settings', 'PUT', { [s.key]: value }))
      if (s.key === 'currency') { toast(t('Currency changed')); emit('currency-changed') } else toast(t('Time zone changed'))
    } catch (e) {
      if (e.status === 401) emit('sign-in-needed')
      error.value = e.message
      return
    } finally { saving.value = false }
  }
  close()
}
async function saveBusiness() {
  if (saving.value) return
  error.value = ''
  saving.value = true
  try {
    applySettings(await api('/settings', 'PUT', { businessName: form.value.name, businessPhone: form.value.phone, businessAddress: form.value.address }))
    toast(t('Business details saved'))
    openKey.value = ''
  } catch (e) {
    if (e.status === 401) emit('sign-in-needed')
    error.value = e.message
  } finally { saving.value = false }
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
        <div v-if="isDesktop && openKey === s.key" :id="uid + '-pop'" class="popover" :class="{ 'business-pop': s.form }" role="dialog" :aria-label="s.label">
          <form v-if="s.form" class="business-form" @submit.prevent="saveBusiness">
            <label>{{ t('Business name') }} <input v-model="form.name" maxlength="120" autocomplete="organization" /></label>
            <label>{{ t('Phone') }} <input v-model="form.phone" maxlength="80" autocomplete="tel" /></label>
            <label>{{ t('Address') }} <textarea v-model="form.address" maxlength="300" rows="2" autocomplete="street-address" /></label>
            <p class="hint">{{ s.note }}</p>
            <p v-if="error" class="alert error" role="alert">{{ error }}</p>
            <div class="business-form-actions"><button class="secondary small" type="button" :disabled="saving" @click="close">{{ t('Cancel') }}</button><button class="primary small" type="submit" :disabled="saving">{{ t('Save') }}</button></div>
          </form>
          <fieldset v-else class="radio-list">
            <legend class="sr-only">{{ s.label }}</legend>
            <label v-for="o in s.options" :key="o.value" class="radio-row">
              <input type="radio" :name="uid + s.key" :value="o.value" :checked="o.value === s.value" :disabled="saving" @change="choose(s, o.value)" @keydown.enter.prevent="choose(s, o.value)" />
              <span class="radio-text" :lang="o.lang">{{ o.label }}<small v-if="o.hint">{{ o.hint }}</small></span>
            </label>
          </fieldset>
          <template v-if="!s.form">
            <p v-if="s.note" class="hint">{{ s.note }}</p>
            <p v-if="error" class="alert error" role="alert">{{ error }}</p>
          </template>
        </div>
      </div>
    </div>
  </section>
  <Sheet v-if="!isDesktop" :open="!!current" :title="current?.label" :busy="saving" @close="close">
    <form v-if="current?.form" class="business-form" @submit.prevent="saveBusiness">
      <label>{{ t('Business name') }} <input v-model="form.name" maxlength="120" autocomplete="organization" /></label>
      <label>{{ t('Phone') }} <input v-model="form.phone" maxlength="80" autocomplete="tel" inputmode="tel" /></label>
      <label>{{ t('Address') }} <textarea v-model="form.address" maxlength="300" rows="3" autocomplete="street-address" /></label>
      <p class="hint">{{ current.note }}</p>
      <p v-if="error" class="alert error" role="alert">{{ error }}</p>
      <button class="primary block" type="submit" :disabled="saving">{{ t('Save') }}</button>
    </form>
    <fieldset v-else-if="current" class="radio-list sheet-radio">
      <legend class="sr-only">{{ current.label }}</legend>
      <label v-for="o in current.options" :key="o.value" class="radio-row">
        <input type="radio" :name="uid + 'sheet' + current.key" :value="o.value" :checked="o.value === current.value" :disabled="saving" @change="choose(current, o.value)" />
        <span class="radio-text" :lang="o.lang">{{ o.label }}<small v-if="o.hint">{{ o.hint }}</small></span>
      </label>
    </fieldset>
    <template v-if="!current?.form">
      <p v-if="current?.note" class="hint">{{ current.note }}</p>
      <p v-if="error" class="alert error" role="alert">{{ error }}</p>
    </template>
  </Sheet>
</template>
