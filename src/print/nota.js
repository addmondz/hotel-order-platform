// Printed invoice (NOTA) renderer and paginator. Builds one .n-sheet per paper
// page inside #print-root, measuring real row heights so every page gets the
// header (seller, customer, NOTA, "Hal : 01") and the column header.
// Layout follows Edmond's SKT dot-matrix reference (1 Dec 2026, skt-reference.png):
// solid rules only, no boxes, no payment/notes lines; signatures and "Total Nota" at
// the foot. Rows sit at 6 lines per inch like the dot-matrix, so a 21-line nota with
// its totals fits on one half or continuous-form sheet, as in the reference.
// Kode, quantity, unit and amount columns are sized to the longest value on the
// invoice, so old product codes and amounts at the cap are never cut off.
// DOM is built with textContent only; order data never goes through innerHTML.

export const PAPERS = ['a4', 'half', 'cf']
export const DEFAULT_PAPER = 'cf'
// Plain @page per paper for browsers without named pages (older Safari/Firefox).
export const PAGE_RULES = {
  a4: '@page{size:210mm 297mm;margin:12mm}',
  half: '@page{size:8.5in 5.5in;margin:4.85mm 6.95mm}',
  cf: '@page{size:9.5in 5.5in;margin:4.85mm 8.15mm}',
}

const LABELS = {
  id: {
    invoiceNo: 'No.Faktur', date: 'Tanggal', page: 'Hal', revised: 'DIREVISI', voided: 'BATAL', voidedOn: d => 'Dibatalkan ' + d, customer: 'Pelanggan:',
    no: 'No.', code: 'Kode', item: 'Nama Barang', qtyUnit: 'Kwantiti Satuan', price: 'Harga Net', amount: 'Jumlah',
    subtotal: 'Subtotal halaman', continued: k => 'Bersambung ke Hal : ' + k + ' …',
    prepared: 'Dibuat oleh,', delivered: 'Diserahkan oleh,', received: 'Diterima oleh,',
    total: 'Total Nota', printedBy: 'Dicetak Oleh : ',
    sheet: (k, n) => 'Halaman ' + k + ' dari ' + n,
  },
  en: {
    invoiceNo: 'Invoice No.', date: 'Date', page: 'Page', revised: 'REVISED', voided: 'VOID', voidedOn: d => 'Voided ' + d, customer: 'Customer:',
    no: 'No.', code: 'Code', item: 'Item', qtyUnit: 'Quantity Unit', price: 'Net Price', amount: 'Amount',
    subtotal: 'Page subtotal', continued: k => 'Continued on page ' + k + ' …',
    prepared: 'Prepared by,', delivered: 'Delivered by,', received: 'Received by,',
    total: 'Invoice total', printedBy: 'Printed by : ',
    sheet: (k, n) => 'Page ' + k + ' of ' + n,
  },
}

function el(tag, attrs = {}, ...kids) {
  const e = document.createElement(tag)
  for (const [k, v] of Object.entries(attrs)) {
    if (v == null) continue
    if (k === 'class') e.className = v
    else if (k === 'text') e.textContent = v
    else e.setAttribute(k, v)
  }
  for (const k of kids) if (k != null) e.append(k)
  return e
}

/**
 * Formatting for paper, as on the business's dot-matrix notas (SKT reference, Edmond 1 Dec 2026):
 * dates dd-mm-yyyy in the business zone, amounts without "Rp" with comma thousands
 * (667,600; MYR keeps two decimals), quantities with two decimals (0.50).
 */
export function notaFormat({ currency = 'IDR', timeZone = 'Asia/Jakarta' } = {}) {
  const idr = currency !== 'MYR'
  const nf = idr ? new Intl.NumberFormat('en-US', { maximumFractionDigits: 0 }) : new Intl.NumberFormat('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
  const qf = new Intl.NumberFormat('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 3 })
  const parts = new Intl.DateTimeFormat('en-GB', { timeZone, year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23' })
  const p = v => Object.fromEntries(parts.formatToParts(v instanceof Date ? v : new Date(v)).map(x => [x.type, x.value]))
  const amt = v => {
    const n = Number(v ?? 0)
    return (n < 0 ? '−' : '') + nf.format(idr ? Math.round(Math.abs(n)) : Math.abs(n))
  }
  return {
    amt,
    qty: q => qf.format(Number(q)),
    dmy: v => { if (!v) return '-'; const x = p(v); return `${x.day}-${x.month}-${x.year}` },
    dmyt: v => { if (!v) return '-'; const x = p(v); return `${x.day}-${x.month}-${x.year} ${x.hour}:${x.minute}:${x.second}` },
  }
}

/**
 * Render `doc` (order payload + payments) into `root`. Returns a fit report.
 * opts: { paper, lang, seller: {name, phone, address}, printedBy, printedAt, format }
 */
export function renderNota(root, doc, opts) {
  const L = LABELS[opts.lang] || LABELS.id
  const f = opts.format
  const seller = opts.seller || {}
  const printedAt = f.dmyt(opts.printedAt || new Date())
  const items = doc.items || []
  const total = Number(doc.total ?? 0)
  const two = k => String(k).padStart(2, '0')
  // A voided invoice (status cancelled, voidedAt set) prints with a BATAL mark on every sheet.
  const voided = !!doc.voidedAt

  // Seller, invoice number and date on the left; the customer in the middle; NOTA and Hal on the right.
  function header() {
    const meta = el('dl', { class: 'n-meta' })
    const row = (dt, kids) => meta.append(el('dt', { text: dt }), el('dd', {}, ...kids))
    row(L.invoiceNo, [doc.invoiceNumber || '-', voided ? el('span', { class: 'n-rev n-void', text: L.voided }) : doc.revisedAt ? el('span', { class: 'n-rev', text: L.revised }) : null])
    row(L.date, [f.dmy(doc.issuedAt)])
    const hal = el('span', { class: 'n-hal', text: '01' })
    const customer = [doc.customerCode, doc.customerName].filter(Boolean).join('-')
    const head = el('header', { class: 'n-head' },
      el('div', { class: 'n-seller' },
        el('div', { class: 'n-co', text: seller.name || 'OrderDesk' }),
        seller.phone ? el('div', { class: 'n-tel', text: seller.phone }) : null,
        meta),
      el('div', { class: 'n-cust' },
        el('div', { class: 'n-lbl', text: L.customer }),
        el('div', { class: 'n-nm', text: customer || '-' }),
        el('div', { class: 'n-addr', text: (doc.customerAddress || '').trim().replace(/\s*\n\s*/g, ', ') })),
      el('div', { class: 'n-doc' },
        el('p', { class: 'n-title', text: 'NOTA' }),
        el('p', { class: 'n-page' }, el('span', { text: L.page + ' : ' }), hal)))
    return { head, hal }
  }
  // Column widths in characters (the font is monospace), from the longest value on the whole
  // invoice so every page lines up. Codes longer than CODE_MAX wrap instead of being cut.
  const CODE_MAX = 20, UNIT_MAX = 16
  const longest = (vals, min = 0) => vals.reduce((m, v) => Math.max(m, String(v ?? '').length), min)
  const widths = (() => {
    const no = longest([L.no, String(items.length)])
    const code = Math.min(CODE_MAX, longest(items.map(l => l.productSku || '-'), L.code.length))
    const qty = longest(items.map(l => f.qty(l.quantity)), 4)
    let unit = Math.max(3, Math.min(UNIT_MAX, longest(items.map(l => l.unit))))
    const qtyUnitLabel = L.qtyUnit.length + 1
    if (qty + unit + 2 < qtyUnitLabel) unit = qtyUnitLabel - qty - 2
    const price = longest(items.map(l => f.amt(l.unitPrice)), L.price.length)
    const total = longest(items.map(l => f.amt(l.lineTotal)), L.amount.length)
    const w = { 'n-c-no': no + 1, 'n-c-code': Math.max(code, 6) + 2, 'n-c-qty': qty + 1, 'n-c-unit': unit + 1, 'n-c-price': price + 1, 'n-c-total': total + 1 }
    // Breathing room between the amount columns, as on the reference, while Nama Barang keeps 32+ characters.
    const avail = Math.floor(({ a4: 186, half: 202, cf: 225 }[opts.paper] || 186) / 1.905) // 9pt monospace: 0.6em = 1.905 mm
    const used = Object.values(w).reduce((a, b) => a + b, 0)
    if (avail - used - 6 >= 32) { w['n-c-price'] += 3; w['n-c-total'] += 3 }
    return w
  })()
  function itemsTable() {
    const t = el('table', { class: 'n-items' })
    const cg = el('colgroup')
    for (const c of ['n-c-no', 'n-c-code', 'n-c-name', 'n-c-qty', 'n-c-unit', 'n-c-price', 'n-c-total']) cg.append(el('col', { class: c, style: widths[c] ? 'width:' + widths[c] + 'ch' : null }))
    t.append(cg, el('thead', {}, el('tr', {},
      el('th', { scope: 'col', text: L.no }), el('th', { scope: 'col', text: L.code }), el('th', { scope: 'col', text: L.item }),
      el('th', { colspan: '2', scope: 'col', class: 'n-qh', text: L.qtyUnit }), el('th', { class: 'n-r', scope: 'col', text: L.price }), el('th', { class: 'n-r', scope: 'col', text: L.amount }))), el('tbody'))
    return t
  }
  const itemRow = (l, n) => el('tr', {},
    el('td', { class: 'n-no', text: String(n) }),
    el('td', { class: 'n-code', text: l.productSku || '-' }),
    el('td', {}, el('div', { class: 'n-nama', text: l.productName || '' })),
    el('td', { class: 'n-num', text: f.qty(l.quantity) }),
    el('td', { class: 'n-unit', text: l.unit || '', title: l.unit || null }),
    el('td', { class: 'n-num n-money', text: f.amt(l.unitPrice) }),
    el('td', { class: 'n-num n-money', text: f.amt(l.lineTotal) }))
  function contFooter() {
    const sub = el('b', { class: 'n-num n-money' })
    const nxt = el('span', { class: 'n-more' })
    return Object.assign(el('div', { class: 'n-cont' }, nxt, el('span', { class: 'n-sub' }, el('span', { text: L.subtotal }), sub)), { sub, nxt })
  }
  // Signature captions left, "Total Nota" right; brackets under the captions, "Dicetak Oleh" right.
  function finalFooter() {
    const bracket = () => el('div', { class: 'n-br', text: '(' + '_'.repeat(12) + ')' })
    return el('div', { class: 'n-final' },
      el('div', { class: 'n-frow' },
        el('div', { class: 'n-sigs' }, el('div', { text: L.prepared }), el('div', { text: L.delivered }), el('div', { text: L.received })),
        el('div', { class: 'n-total' }, el('span', { text: L.total }), el('b', { class: 'n-num n-money', text: f.amt(total) }))),
      el('div', { class: 'n-frow n-frow2' },
        el('div', { class: 'n-sigs' }, bracket(), bracket(), bracket()),
        el('div', { class: 'n-who', text: L.printedBy + (opts.printedBy || '-') + ' ' + printedAt })))
  }
  function makeSheet(final) {
    const s = el('section', { class: 'n-sheet' + (voided ? ' n-voided' : '') })
    const { head, hal } = header()
    const t = itemsTable()
    const body = el('div', { class: 'n-body' }, t)
    const foot = final ? finalFooter() : contFooter()
    s.append(head, body, foot)
    if (voided) s.append(el('div', { class: 'n-stamp', 'aria-hidden': 'true' }, el('b', { text: L.voided }), el('span', { text: L.voidedOn(f.dmy(doc.voidedAt)) })))
    return Object.assign(s, { _t: t, _body: body, _foot: foot, _hal: hal })
  }
  const fits = s => s._t.offsetHeight <= s._body.clientHeight + 0.5
  const setFooter = (s, final) => { const x = final ? finalFooter() : contFooter(); s._foot.replaceWith(x); s._foot = x }

  root.textContent = ''
  const sheets = []
  const n = items.length
  let i = 0
  do {
    const s = makeSheet(false)
    root.append(s)
    const tb = s._t.tBodies[0]
    const start = i
    while (i < n) { const r = itemRow(items[i], i + 1); tb.append(r); if (!fits(s)) { r.remove(); break } i++ }
    if (i === start && i < n) { tb.append(itemRow(items[i], i + 1)); i++ } // an over-tall row still gets a page
    if (i === n) {
      setFooter(s, true)
      while (!fits(s) && tb.rows.length > 1) { tb.lastElementChild.remove(); i-- }
      if (i < n) setFooter(s, false)
    }
    s._items = items.slice(start, i)
    sheets.push(s)
  } while (i < n)

  const count = sheets.length
  sheets.forEach((s, k) => {
    s._hal.textContent = two(k + 1)
    s.setAttribute('aria-label', L.sheet(k + 1, count))
    if (s._foot.sub) {
      s._foot.sub.textContent = f.amt(s._items.reduce((a, l) => a + Number(l.lineTotal), 0))
      s._foot.nxt.textContent = L.continued(two(k + 2))
    }
  })
  // Fit guard: an amount must never wrap or clip; step down once, then report.
  const overflow = []
  root.querySelectorAll('.n-num').forEach(c => {
    if (c.scrollWidth > c.clientWidth + 0.5) {
      c.classList.add('n-squeeze')
      if (c.scrollWidth > c.clientWidth + 0.5) overflow.push(c.textContent)
    }
  })
  if (overflow.length) console.warn('Invoice print: amounts do not fit', overflow)
  return { pages: count, rows: n, rowsPerPage: sheets.map(s => s._items.length), overflow, squeezed: root.querySelectorAll('.n-squeeze').length }
}
