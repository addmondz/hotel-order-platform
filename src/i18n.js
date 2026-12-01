import { ref } from 'vue'
import id from './locales/id.js'

// UI language. Bahasa Indonesia is the default; English is the alternative.
// Strings are written in English in the code and looked up in the Indonesian
// dictionary, so English needs no separate file. Placeholders use {name}.
const KEY = 'orderdesk-lang'
export const LOCALES = ['id', 'en']
const dictionaries = { id }
const read = () => { try { const v = localStorage.getItem(KEY); return LOCALES.includes(v) ? v : null } catch { return null } }

export const locale = ref(read() || 'id')
export const hasOwnChoice = () => !!read()

function apply() {
  document.documentElement.lang = locale.value
}

export function setLocale(value, { remember = true } = {}) {
  locale.value = LOCALES.includes(value) ? value : 'id'
  if (remember) { try { localStorage.setItem(KEY, locale.value) } catch { /* private mode */ } }
  apply()
}

// Use the business default language when this browser has no choice yet.
export function useDefaultLocale(value) {
  if (!hasOwnChoice() && LOCALES.includes(value)) setLocale(value, { remember: false })
}

const missing = new Set()
export function t(text, params) {
  let out = text
  if (locale.value !== 'en') {
    const hit = dictionaries[locale.value]?.[text]
    if (hit != null) out = hit
    else if (import.meta.env.DEV && !missing.has(text)) { missing.add(text); console.warn('[i18n] missing', locale.value, JSON.stringify(text)) }
  }
  if (params) out = out.replace(/\{(\w+)\}/g, (m, k) => (params[k] ?? m))
  return out
}

// Count + noun. English plural by default ("1 order", "3 orders"); Indonesian has no plural form.
export function tn(n, one, other = one + 's') {
  const shown = Number(n).toLocaleString(locale.value === 'id' ? 'id-ID' : 'en-GB')
  return t(n === 1 ? '{n} ' + one : '{n} ' + other, { n: shown })
}

export const intlLocale = () => (locale.value === 'id' ? 'id-ID' : 'en-GB')

window.addEventListener('storage', e => { if (e.key === KEY) { locale.value = read() || 'id'; apply() } })
apply()
