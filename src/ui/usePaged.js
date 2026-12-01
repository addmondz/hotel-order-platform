import { onBeforeUnmount, ref, shallowRef } from 'vue'

// Server-side paging for one list.
// Phones: infinite scroll in pages of 20 (with a Load more fallback).
// Desktop (640px and up): numbered pages of 25/50/100 rows, synced to ?page=&per=.
// Optional `filters` ({ get, set }) keeps status/q/from/to in the URL too, so a
// filtered list survives a reload and can be shared. Empty and 'all' values are left out.
// Rows are de-duplicated by `key` when pages are appended (new rows arriving
// between pages shift the offsets).
export const PER_PAGE_OPTIONS = [25, 50, 100]
export const MOBILE_PAGE = 20
const desktopQuery = typeof window !== 'undefined' && window.matchMedia ? window.matchMedia('(min-width: 640px)') : null
export const isDesktop = ref(!!desktopQuery?.matches)
desktopQuery?.addEventListener?.('change', e => { isDesktop.value = e.matches })

export function usePaged(fetchPage, { urlSync = true, filters = null, key = 'id' } = {}) {
  const items = shallowRef([])
  const total = ref(0)
  const extra = shallowRef({})
  const loading = ref(false)
  const loaded = ref(false)
  const error = ref('')
  const page = ref(1)
  const per = ref(25)
  let request = 0
  let active = false

  function readUrl() {
    const q = new URLSearchParams(window.location.search)
    const p = Number(q.get('page'))
    const n = Number(q.get('per'))
    page.value = Number.isInteger(p) && p > 0 ? p : 1
    per.value = PER_PAGE_OPTIONS.includes(n) ? n : 25
    if (filters) {
      const values = {}
      for (const name of Object.keys(filters.get())) if (q.has(name)) values[name] = q.get(name)
      if (Object.keys(values).length) filters.set(values)
    }
  }
  function writeUrl() {
    if (!urlSync || !active) return
    const q = new URLSearchParams(window.location.search)
    if (isDesktop.value && (page.value > 1 || per.value !== 25)) { q.set('page', String(page.value)); q.set('per', String(per.value)) }
    else { q.delete('page'); q.delete('per') }
    if (filters) {
      for (const [name, value] of Object.entries(filters.get())) {
        const v = value == null ? '' : String(value).trim()
        if (v && v !== 'all') q.set(name, v)
        else q.delete(name)
      }
    }
    const search = q.toString()
    const url = window.location.pathname + (search ? '?' + search : '')
    if (url !== window.location.pathname + window.location.search) window.history.replaceState(window.history.state, '', url)
  }

  async function fetchInto(offset, limit, append) {
    const id = ++request
    loading.value = true
    error.value = ''
    try {
      const data = await fetchPage({ limit, offset })
      if (id !== request) return
      const rows = data?.items ?? []
      if (append) {
        const seen = new Set(items.value.map(r => r[key]))
        items.value = [...items.value, ...rows.filter(r => !seen.has(r[key]))]
      } else {
        items.value = rows
      }
      total.value = Math.max(Number(data?.total ?? rows.length), append ? items.value.length : 0)
      extra.value = data ?? {}
      loaded.value = true
      // A page past the end (?page=99, or rows deleted meanwhile): go to the last page.
      if (!append && !rows.length && total.value > 0 && offset >= total.value && limit === per.value) {
        page.value = Math.max(1, Math.ceil(total.value / per.value))
        writeUrl()
        return fetchInto((page.value - 1) * per.value, per.value, false)
      }
    } catch (e) {
      if (id !== request) return
      error.value = e.message
      if (e.status === 401) throw e
    } finally {
      if (id === request) loading.value = false
    }
  }

  // Desktop: one page. Phone: the first 20 rows.
  function reload({ keepPage = false } = {}) {
    active = true
    if (!keepPage) page.value = 1
    if (isDesktop.value) {
      writeUrl()
      return fetchInto((page.value - 1) * per.value, per.value, false)
    }
    writeUrl()
    return fetchInto(0, MOBILE_PAGE, false)
  }
  // First visit to a list: honour ?page=&per= from the URL.
  function start() {
    active = true
    readUrl()
    return reload({ keepPage: true })
  }
  function more() {
    if (loading.value || items.value.length >= total.value) return
    return fetchInto(items.value.length, MOBILE_PAGE, true)
  }
  function goTo(n) {
    const last = Math.max(1, Math.ceil(total.value / per.value))
    page.value = Math.min(Math.max(1, n), last)
    return reload({ keepPage: true })
  }
  function setPer(n) {
    per.value = PER_PAGE_OPTIONS.includes(Number(n)) ? Number(n) : 25
    page.value = 1
    return reload({ keepPage: true })
  }
  // Replace one row in place after an edit, without losing the loaded pages.
  function patch(row, key = 'id') {
    if (!row) return
    items.value = items.value.map(r => (r[key] === row[key] ? { ...r, ...row } : r))
  }
  // Back on the list after a detail view: keep loaded rows and put ?page= back.
  function resume() {
    active = true
    writeUrl()
  }
  function leave() {
    active = false
    request++
  }
  function clear() {
    leave()
    items.value = []
    total.value = 0
    loaded.value = false
  }
  onBeforeUnmount(() => { request++ })

  return { items, total, extra, loading, loaded, error, page, per, reload, start, more, goTo, setPer, patch, leave, resume, clear, writeUrl }
}
