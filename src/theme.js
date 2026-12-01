import { ref } from 'vue'

// Appearance: 'light' (default), 'dark' or 'system'. index.html applies the
// saved choice before first paint; this module keeps it in sync afterwards.
const KEY = 'orderdesk-theme'
const CHOICES = ['light', 'dark', 'system']
const read = () => { try { const v = localStorage.getItem(KEY); return CHOICES.includes(v) ? v : 'light' } catch { return 'light' } }
const media = typeof window !== 'undefined' && window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null

export const theme = ref(read())

function apply() {
  const dark = theme.value === 'dark' || (theme.value === 'system' && !!media?.matches)
  document.documentElement.setAttribute('data-theme', dark ? 'dark' : 'light')
}

export function setTheme(value) {
  theme.value = CHOICES.includes(value) ? value : 'light'
  try { localStorage.setItem(KEY, theme.value) } catch { /* private mode: still applies for this visit */ }
  apply()
}

media?.addEventListener?.('change', () => { if (theme.value === 'system') apply() })
window.addEventListener('storage', e => { if (e.key === KEY) { theme.value = read(); apply() } })
apply()
