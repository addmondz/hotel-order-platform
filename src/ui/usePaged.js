import { onBeforeUnmount, ref, shallowRef } from 'vue'

// Server-side paging for one list.
// Phones: infinite scroll in pages of 10 (with a Load more fallback).
// Desktop (640px and up): numbered pages of 10/25/50/100 rows (default 10), synced to ?page=&per=.
// Optional `filters` ({ get, set }) keeps status/q/from/to in the URL too, so a
// filtered list survives a reload and can be shared. Empty and 'all' values are left out.
// Rows are de-duplicated by `key` when pages are appended (new rows arriving
// between pages shift the offsets). The next page is asked for at the server
// offset (rows received so far), never at the de-duplicated count, and an empty
// page ends the list, so a shifted list can't re-request the same offset forever.
export const PER_PAGE_OPTIONS = [10, 25, 50, 100]
export const DEFAULT_PER = 10
export const MOBILE_PAGE = 10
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
  const per = ref(DEFAULT_PER)
  const hasMore = ref(false)
  // Rows added by the last scroll load (phones), for the "10 more loaded" cue.
  const appended = ref(0)
  let request = 0
  let active = false
  let nextOffset = 0

  // `reset` (back/forward): filters missing from the URL go back to their defaults.
  function readUrl({ reset = false } = {}) {
    const q = new URLSearchParams(window.location.search)
    const p = Number(q.get('page'))
    const n = Number(q.get('per'))
    page.value = Number.isInteger(p) && p > 0 ? p : 1
    per.value = PER_PAGE_OPTIONS.includes(n) ? n : DEFAULT_PER
    if (filters) {
      const values = {}
      for (const name of Object.keys(filters.get())) {
        if (q.has(name)) values[name] = q.get(name)
        else if (reset) values[name] = name === 'status' ? 'all' : ''
      }
      if (Object.keys(values).length) filters.set(values)
    }
  }
  // `push`: a user change (filter, search, page, rows per page) gets its own history entry,
  // so Back/Forward step through list states; loads and returns from a detail replace.
  function writeUrl(push = false) {
    if (!urlSync || !active) return
    const q = new URLSearchParams(window.location.search)
    if (isDesktop.value && (page.value > 1 || per.value !== DEFAULT_PER)) { q.set('page', String(page.value)); q.set('per', String(per.value)) }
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
    if (url === window.location.pathname + window.location.search) return
    if (push) window.history.pushState(null, '', url)
    else window.history.replaceState(window.history.state, '', url)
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
        const fresh = rows.filter(r => !seen.has(r[key]))
        items.value = [...items.value, ...fresh]
        appended.value = fresh.length
      } else {
        items.value = rows
        appended.value = 0
      }
      total.value = Math.max(Number(data?.total ?? rows.length), append ? items.value.length : 0)
      nextOffset = offset + rows.length
      hasMore.value = rows.length > 0 && nextOffset < total.value
      extra.value = data ?? {}
      loaded.value = true
      // End of an appended list with fewer rows than the total: rows were added at the top
      // while scrolling (newest first), which shifted the offsets. Fetch the head once and
      // put the new rows in front, so the counter and the list agree again.
      if (append && !hasMore.value && items.value.length < total.value) {
        const head = await fetchPage({ limit: Math.min(100, total.value - items.value.length + MOBILE_PAGE), offset: 0 })
        if (id !== request) return
        const seen = new Set(items.value.map(r => r[key]))
        const fresh = (head?.items ?? []).filter(r => !seen.has(r[key]))
        items.value = [...fresh, ...items.value]
        total.value = Number(head?.total ?? total.value)
        nextOffset = items.value.length
        hasMore.value = items.value.length < total.value
      }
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

  // Desktop: one page. Phone: the first 10 rows.
  function reload({ keepPage = false, push = false } = {}) {
    active = true
    if (!keepPage) page.value = 1
    writeUrl(push)
    if (isDesktop.value) return fetchInto((page.value - 1) * per.value, per.value, false)
    return fetchInto(0, MOBILE_PAGE, false)
  }
  // First visit to a list (or Back/Forward to it): honour ?page=&per= and the filters in the URL.
  function start({ reset = false } = {}) {
    active = true
    readUrl({ reset })
    return reload({ keepPage: true })
  }
  function more() {
    if (loading.value || !hasMore.value) return
    return fetchInto(nextOffset, MOBILE_PAGE, true)
  }
  function goTo(n) {
    const last = Math.max(1, Math.ceil(total.value / per.value))
    page.value = Math.min(Math.max(1, n), last)
    return reload({ keepPage: true, push: true })
  }
  function setPer(n) {
    per.value = PER_PAGE_OPTIONS.includes(Number(n)) ? Number(n) : DEFAULT_PER
    page.value = 1
    return reload({ keepPage: true, push: true })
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
    hasMore.value = false
    nextOffset = 0
  }
  onBeforeUnmount(() => { request++ })

  return { items, total, extra, loading, loaded, error, page, per, hasMore, appended, reload, start, more, goTo, setPer, patch, leave, resume, clear, writeUrl }
}
