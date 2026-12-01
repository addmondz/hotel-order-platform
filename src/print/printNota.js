import './nota.css'
import { ref } from 'vue'
import { locale } from '../i18n'
import { business, currency, timeZone, timeZoneLabel } from '../settings'
import { DEFAULT_PAPER, notaFormat, PAGE_RULES, PAPERS, renderNota } from './nota'

// Paper choice (PRINT-SPEC §2.4), remembered on this browser. Continuous form is the
// default (SKT prints on CF); A4 and half page stay in the menu.
const STORE = 'orderdesk.printPaper'
const stored = (() => { try { return localStorage.getItem(STORE) } catch { return null } })()
export const printPaper = ref(PAPERS.includes(stored) ? stored : DEFAULT_PAPER)
export function setPrintPaper(paper) {
  if (!PAPERS.includes(paper)) return
  printPaper.value = paper
  try { localStorage.setItem(STORE, paper) } catch { /* private mode */ }
}

let fontsReady = null
// Measure with the real font, never the fallback, or page breaks come out wrong.
export function loadNotaFonts() {
  fontsReady ??= document.fonts
    ? Promise.all(['400', '600', '700', 'italic 400'].map(w => document.fonts.load(w + ' 9pt "OD Plex Mono"', 'Rp 0 NOTA Āā'))).catch(() => {}).then(() => document.fonts.ready)
    : Promise.resolve()
  return fontsReady
}

function root() {
  let r = document.getElementById('print-root')
  if (!r) {
    r = document.createElement('div')
    r.id = 'print-root'
    r.setAttribute('aria-hidden', 'true')
    document.body.append(r)
  }
  return r
}

let active = null // () => { doc, printedBy } for Ctrl+P on an open invoice
let rendered = false

function render(source, paper) {
  const html = document.documentElement
  html.dataset.paper = paper
  const r = root()
  r.classList.add('n-measuring')
  const report = renderNota(r, source.doc, {
    paper,
    lang: locale.value === 'en' ? 'en' : 'id',
    seller: business.value,
    printedBy: source.printedBy,
    printedAt: new Date(),
    format: notaFormat({ currency: currency.value, timeZone: timeZone.value, zoneLabel: timeZoneLabel() }),
  })
  r.classList.remove('n-measuring')
  let style = document.getElementById('print-page')
  if (!style) {
    style = document.createElement('style')
    style.id = 'print-page'
    style.media = 'print'
    document.head.append(style)
  }
  style.textContent = PAGE_RULES[paper]
  html.classList.add('printing-nota')
  rendered = true
  window.__notaReport = report
  return report
}

function cleanup() {
  if (!rendered) return
  rendered = false
  document.documentElement.classList.remove('printing-nota')
  document.getElementById('print-page')?.remove()
}

/** The open invoice that Ctrl+P / the browser menu should print (null to clear). */
export function setActiveNota(getSource) {
  active = getSource
  if (getSource) loadNotaFonts()
}

/** Print an invoice. source: { doc: order payload with items and payments, printedBy } */
export async function printNota(source, paper = printPaper.value) {
  if (!PAPERS.includes(paper)) paper = DEFAULT_PAPER
  await loadNotaFonts()
  render(source, paper)
  window.print()
}

if (typeof window !== 'undefined') {
  window.addEventListener('beforeprint', () => {
    // Ctrl+P on an open invoice prints the nota too; the printed-at time is taken now.
    const source = !rendered && active ? active() : null
    if (source) render(source, printPaper.value)
  })
  window.addEventListener('afterprint', cleanup)
}
