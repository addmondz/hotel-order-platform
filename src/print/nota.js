// Printed invoice (NOTA) renderer and paginator. Builds one .n-sheet per paper
// page inside #print-root, measuring real row heights so every page gets the
// header, customer block, column header and "Hal k/n" (PRINT-SPEC §5).
// DOM is built with textContent only; order data never goes through innerHTML.

export const PAPERS = ['a4', 'half', 'cf']
// Plain @page per paper for browsers without named pages (older Safari/Firefox).
export const PAGE_RULES = {
  a4: '@page{size:210mm 297mm;margin:12mm}',
  half: '@page{size:8.5in 5.5in;margin:6mm 7.95mm}',
  cf: '@page{size:9.5in 5.5in;margin:6mm 20.65mm}',
}

const LABELS = {
  id: {
    invoiceNo: 'No. Faktur', date: 'Tanggal', page: 'Hal', revised: 'DIREVISI', revisedOn: 'Direvisi', customer: 'Pelanggan', address: 'Alamat',
    no: 'No', code: 'Kode', item: 'Nama Barang', qtyUnit: 'Kuantiti Satuan', price: 'Harga Net', amount: 'Jumlah',
    subtotal: 'Subtotal halaman', continued: (k, n) => 'Bersambung ke Hal ' + k + '/' + n + ' …',
    revisedNote: ' — nota ini menggantikan cetakan sebelumnya.', payments: 'Pembayaran: ', morePayments: n => '(+' + n + ' pembayaran lain)',
    overpaid: 'LEBIH BAYAR ', overpaidNote: ' — dikembalikan ke pelanggan atau dikreditkan ke nota berikutnya.', notes: 'Keterangan: ',
    prepared: 'Dibuat oleh,', delivered: 'Diserahkan oleh,', received: 'Diterima oleh,',
    total: 'Total Nota', paid: 'Diterima', balance: 'Sisa tagihan', overpaidRow: 'Lebih bayar', printedBy: 'Dicetak oleh ', phone: 'Telp. ',
    sheet: (k, n) => 'Halaman ' + k + ' dari ' + n,
  },
  en: {
    invoiceNo: 'Invoice No.', date: 'Date', page: 'Page', revised: 'REVISED', revisedOn: 'Revised', customer: 'Customer', address: 'Address',
    no: 'No', code: 'Code', item: 'Item', qtyUnit: 'Qty Unit', price: 'Net Price', amount: 'Amount',
    subtotal: 'Page subtotal', continued: (k, n) => 'Continued on page ' + k + '/' + n + ' …',
    revisedNote: ' — this invoice replaces earlier printouts.', payments: 'Payments: ', morePayments: n => '(+' + n + ' more payments)',
    overpaid: 'OVERPAID ', overpaidNote: ' — refunded to the customer or credited to the next invoice.', notes: 'Notes: ',
    prepared: 'Prepared by,', delivered: 'Delivered by,', received: 'Received by,',
    total: 'Invoice total', paid: 'Received', balance: 'Balance due', overpaidRow: 'Overpaid', printedBy: 'Printed by ', phone: 'Tel. ',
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
 * Formatting for paper: numeric dates dd/mm/yyyy in the business zone, amounts
 * without "Rp" in cells (id-ID grouping), "Rp 1.250.000" in totals and notes.
 */
export function notaFormat({ currency = 'IDR', timeZone = 'Asia/Jakarta', zoneLabel = 'WIB' } = {}) {
  const idr = currency !== 'MYR'
  const nf = idr ? new Intl.NumberFormat('id-ID', { maximumFractionDigits: 0 }) : new Intl.NumberFormat('en-MY', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
  const qf = new Intl.NumberFormat(idr ? 'id-ID' : 'en-MY', { maximumFractionDigits: 3 })
  const parts = new Intl.DateTimeFormat('en-GB', { timeZone, year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' })
  const p = v => Object.fromEntries(parts.formatToParts(v instanceof Date ? v : new Date(v)).map(x => [x.type, x.value]))
  const amt = v => {
    const n = Number(v ?? 0)
    return (n < 0 ? '−' : '') + nf.format(idr ? Math.round(Math.abs(n)) : Math.abs(n))
  }
  return {
    amt,
    rp: v => (idr ? 'Rp' : 'RM') + '\u00a0' + amt(v),
    qty: q => qf.format(Number(q)),
    dmy: v => { if (!v) return '-'; const x = p(v); return `${x.day}/${x.month}/${x.year}` },
    dmyt: v => { if (!v) return '-'; const x = p(v); return `${x.day}/${x.month}/${x.year} ${x.hour}.${x.minute} ${zoneLabel}` },
    // Calendar day (YYYY-MM-DD) with no zone shift.
    day: v => (typeof v === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(v)) ? v.slice(8, 10) + '/' + v.slice(5, 7) + '/' + v.slice(0, 4) : '-',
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
  const payments = [...(doc.payments || [])].sort((a, b) => String(a.paidOn).localeCompare(String(b.paidOn)) || (a.id ?? 0) - (b.id ?? 0))
  const paidTotal = Number(doc.paidTotal ?? payments.reduce((s, x) => s + Number(x.amount), 0))
  const total = Number(doc.total ?? 0)
  const overpaid = Number(doc.overpaid ?? Math.max(0, paidTotal - total))
  const balance = Number(doc.balance ?? Math.max(0, total - paidTotal))

  function header() {
    const meta = el('dl', { class: 'n-meta' })
    const row = (dt, kids) => meta.append(el('dt', { text: dt }), el('span', { class: 'n-c', text: ':', 'aria-hidden': 'true' }), el('dd', {}, ...kids))
    row(L.invoiceNo, [doc.invoiceNumber || '-', doc.revisedAt ? el('span', { class: 'n-rev', text: L.revised }) : null])
    row(L.date, [f.dmy(doc.issuedAt)])
    const hal = el('span', { class: 'n-hal', text: '1/1' })
    row(L.page, [hal])
    if (doc.revisedAt) meta.append(el('div', { class: 'n-revline', text: L.revisedOn + ' ' + f.dmyt(doc.revisedAt) }))
    const head = el('header', { class: 'n-head' },
      el('div', { class: 'n-seller' },
        el('div', { class: 'n-co', text: seller.name || 'OrderDesk' }),
        seller.phone ? el('div', { text: L.phone + seller.phone }) : null,
        seller.address ? el('div', { text: seller.address.replace(/\s*\n\s*/g, ', ') }) : null),
      el('p', { class: 'n-title', text: 'NOTA' }), meta)
    const cust = el('dl', { class: 'n-cust' },
      el('dt', { text: L.customer }), el('span', { text: ':', 'aria-hidden': 'true' }),
      el('dd', {}, el('span', { text: (doc.customerCode || '-') + '  ' }), el('span', { class: 'n-nm', text: doc.customerName || '' }), doc.customerPhone ? el('span', { text: '  · ' + doc.customerPhone }) : null),
      el('dt', { text: L.address }), el('span', { text: ':', 'aria-hidden': 'true' }),
      el('dd', { class: 'n-addr', text: (doc.customerAddress || '').trim() || '-' }))
    return { head, cust, hal }
  }
  function itemsTable() {
    const t = el('table', { class: 'n-items' })
    const cg = el('colgroup')
    for (const c of ['n-c-no', 'n-c-code', 'n-c-name', 'n-c-qty', 'n-c-unit', 'n-c-price', 'n-c-total']) cg.append(el('col', { class: c }))
    t.append(cg, el('thead', {}, el('tr', {},
      el('th', { class: 'n-r', scope: 'col', text: L.no }), el('th', { scope: 'col', text: L.code }), el('th', { scope: 'col', text: L.item }),
      el('th', { colspan: '2', scope: 'col', text: L.qtyUnit }), el('th', { class: 'n-r', scope: 'col', text: L.price }), el('th', { class: 'n-r', scope: 'col', text: L.amount }))), el('tbody'))
    return t
  }
  const itemRow = (l, n) => el('tr', {},
    el('td', { class: 'n-num', text: n + '.' }),
    el('td', { class: 'n-code', text: l.productSku || '-' }),
    el('td', {}, el('div', { class: 'n-nama', text: l.productName || '' })),
    el('td', { class: 'n-num', text: f.qty(l.quantity) }),
    el('td', { class: 'n-unit', text: l.unit || '' }),
    el('td', { class: 'n-num n-money', text: f.amt(l.unitPrice) }),
    el('td', { class: 'n-num n-money', text: f.amt(l.lineTotal) }))
  function contFooter() {
    const sub = el('b', { class: 'n-money' })
    const nxt = el('span', { class: 'n-more' })
    return Object.assign(el('div', { class: 'n-cont' }, el('span', { class: 'n-sub' }, el('span', { text: L.subtotal }), sub), nxt), { sub, nxt })
  }
  function finalFooter() {
    const notes = []
    if (doc.revisedAt) notes.push(el('p', {}, el('span', { class: 'n-flag', text: L.revised + ' ' }), el('span', { text: f.dmyt(doc.revisedAt) + L.revisedNote })))
    if (payments.length) {
      const shown = payments.length > 4 ? payments.slice(-3) : payments
      const text = shown.map(x => f.day(x.paidOn) + ' ' + f.rp(x.amount) + (x.reference ? ' (' + x.reference + ')' : '')).join('; ')
      notes.push(el('p', { text: L.payments + text + (payments.length > 4 ? ' ' + L.morePayments(payments.length - 3) : '') }))
    }
    if (overpaid > 0) notes.push(el('p', {}, el('span', { class: 'n-flag', text: L.overpaid + f.rp(overpaid) }), el('span', { text: L.overpaidNote })))
    if (doc.notes) notes.push(el('p', { text: L.notes + doc.notes }))
    const totals = el('table', { class: 'n-totals' }, el('colgroup', {}, el('col', { class: 'n-tl' }), el('col')))
    const tr = (label, v, cls) => totals.append(el('tr', { class: cls }, el('th', { scope: 'row', text: label }), el('td', { class: 'n-num n-money', text: v })))
    tr(L.total, f.rp(total), 'n-grand')
    if (paidTotal > 0) { tr(L.paid, f.rp(paidTotal)); tr(overpaid > 0 ? L.overpaidRow : L.balance, f.rp(overpaid > 0 ? overpaid : balance)) }
    const sig = (lbl, name) => el('div', {}, el('div', { class: 'n-lbl', text: lbl }), el('div', { class: 'n-space' }), el('div', { class: 'n-line', text: name ? '( ' + name + ' )' : '(' + '\u00a0'.repeat(14) + ')' }))
    return el('div', { class: 'n-final' }, notes.length ? el('div', { class: 'n-notes', role: 'note' }, ...notes) : null,
      el('div', { class: 'n-band' }, el('div', { class: 'n-sigs' }, sig(L.prepared, doc.createdBy), sig(L.delivered), sig(L.received)), totals))
  }
  function pageFooter() {
    const hal = el('span')
    const who = L.printedBy + (opts.printedBy || '-') + ' · ' + printedAt
    return Object.assign(el('footer', { class: 'n-pfoot' }, el('span', { class: 'n-who', text: who }), el('span', {}, (doc.invoiceNumber || '') + ' · ' + L.page + ' ', hal)), { hal })
  }
  function makeSheet(final) {
    const s = el('section', { class: 'n-sheet' })
    const { head, cust, hal } = header()
    const t = itemsTable()
    const body = el('div', { class: 'n-body' }, t)
    const foot = final ? finalFooter() : contFooter()
    const pf = pageFooter()
    s.append(head, cust, body, foot, pf)
    return Object.assign(s, { _t: t, _body: body, _foot: foot, _pf: pf, _hal: hal })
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
    s._hal.textContent = (k + 1) + '/' + count
    s._pf.hal.textContent = (k + 1) + '/' + count
    s.setAttribute('aria-label', L.sheet(k + 1, count))
    if (s._foot.sub) {
      s._foot.sub.textContent = f.rp(s._items.reduce((a, l) => a + Number(l.lineTotal), 0))
      s._foot.nxt.textContent = L.continued(k + 2, count)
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
