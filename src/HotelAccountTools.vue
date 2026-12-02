<script setup>
import { t } from './i18n'
import { ref, watch } from 'vue'
import { api } from './api'
import TransactionHistory from './TransactionHistory.vue'

const props = defineProps({ hotel: { type: Object, required: true } })
const emit = defineEmits(['sign-in-needed', 'open-order'])
const account = ref(null)
const username = ref('')
const password = ref('')
const email = ref('')
const loading = ref(true)
const saving = ref(false)
const editing = ref(false)
const error = ref('')
const notice = ref('')
let requestId = 0

async function refresh(id) {
  const request = ++requestId
  account.value = null
  editing.value = false
  password.value = ''
  error.value = ''
  notice.value = ''
  loading.value = true
  try {
    const result = await api('/customers/' + id + '/portal-account')
    if (request !== requestId) return
    account.value = result.account
  } catch (e) {
    if (request !== requestId) return
    if (e.status === 401) emit('sign-in-needed')
    else error.value = e.message
  } finally {
    if (request === requestId) loading.value = false
  }
}
watch(() => props.hotel.id, refresh, { immediate: true })

async function edit() {
  username.value = account.value?.username || ''
  email.value = account.value?.email || ''
  password.value = ''
  error.value = ''
  notice.value = ''
  editing.value = true
  // New login: suggest a free username from the hotel name (hotelwtc, hotelwtc2 …); it stays editable.
  if (!account.value) {
    try {
      const s = await api('/customers/username-suggestion?name=' + encodeURIComponent(props.hotel.name || ''))
      if (editing.value && !username.value) username.value = s.username
    } catch { /* typing it by hand still works */ }
  }
}
function close() {
  password.value = ''
  editing.value = false
  error.value = ''
}
async function save() {
  if (saving.value) return
  const id = props.hotel.id
  const request = requestId
  saving.value = true
  error.value = ''
  notice.value = ''
  try {
    const result = await api('/customers/' + id + '/portal-account', 'PUT', { username: username.value.trim().toLowerCase(), ...(password.value ? { password: password.value } : {}), ...(email.value ? { email: email.value.trim() } : {}) })
    if (request !== requestId) return
    account.value = result.account
    close()
    notice.value = t('Customer portal login saved.')
  } catch (e) {
    if (request !== requestId) return
    if (e.status === 401) emit('sign-in-needed')
    else error.value = e.message
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <div class="hotel-tools">
    <section class="panel padded" aria-labelledby="hotel-owner-access">
      <header class="section-row">
        <div>
          <h2 id="hotel-owner-access">{{ t('Customer portal access') }}</h2>
          <p class="hint">{{ t('Optional login for this customer. They sign in on the home page.') }}</p>
        </div>
        <button v-if="!loading && !editing && !error" type="button" class="secondary" @click="edit">
          {{ account ? t('Change login or password') : t('Create owner login') }}
        </button>
      </header>
      <p v-if="loading" class="hint" role="status">{{ t('Checking portal access…') }}</p>
      <p v-else-if="account && !editing" class="account-login"><span class="hint">{{ t('Login:') }}</span> <strong>{{ account.username }}</strong></p>
      <p v-else-if="!editing && !error" class="hint">{{ t('No owner login yet.') }}</p>
      <div v-if="error" class="alert error" role="alert">
        {{ error }} <button v-if="!editing" class="text-button" type="button" @click="refresh(hotel.id)">{{ t('Retry') }}</button>
      </div>
      <div v-if="notice" class="alert success" role="status">{{ notice }}</div>
      <form v-if="editing" class="stack access-form" autocomplete="off" @submit.prevent="save">
        <div class="access-fields">
          <label>{{ t('Username') }} <input v-model.trim="username" maxlength="64" minlength="3" pattern="[a-zA-Z0-9][a-zA-Z0-9._\-]{2,63}" autocapitalize="none" spellcheck="false" autocomplete="off" required :disabled="saving" /><small class="hint">{{ t('Letters, numbers, dot, dash or underscore. The hotel signs in with it.') }}</small></label>
          <label>{{ account ? t('New password') : t('Password') }} <input v-model="password" type="password" autocomplete="new-password" minlength="12" maxlength="72" :required="!account" :disabled="saving" /><small class="hint">{{ account ? t('Leave empty to keep the current password.') : t('At least 12 characters.') }}</small></label>
          <label>{{ t('Email (optional)') }} <input v-model.trim="email" type="email" maxlength="190" autocomplete="off" :disabled="saving" /></label>
        </div>
        <div class="actions">
          <button class="secondary" type="button" :disabled="saving" @click="close">{{ t('Cancel') }}</button>
          <button class="primary" type="submit" :disabled="saving">{{ saving ? t('Saving…') : t('Save login') }}</button>
        </div>
      </form>
    </section>
    <TransactionHistory :hotel-id="hotel.id" :link-orders="true" @sign-in-needed="emit('sign-in-needed')" @open-order="emit('open-order', $event)" />
  </div>
</template>

<style scoped>
.hotel-tools { display: grid; gap: 1rem; }
.access-form { margin-top: 1rem; }
.access-fields { display: grid; grid-template-columns: repeat(2,minmax(0,1fr)); gap: 1rem; }
.account-login { margin-top: .7rem; overflow-wrap: anywhere; }
@media (max-width: 650px) { .access-fields { grid-template-columns: minmax(0,1fr); } }
</style>
