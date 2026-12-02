<script setup>
import { ref } from 'vue'
import { api } from '../api'
import { dateTime, day, money, quantity, stateLabel } from '../format'
import { t } from '../i18n'

// Change history for one order: who did what and when, and for edits the
// fields that changed with their before and after values. Loaded on open.
const props = defineProps({ orderId: { type: Number, required: true } })
const emit = defineEmits(['sign-in-needed'])
const rows = ref(null)
const loading = ref(false)
const error = ref('')
const actions = { created: 'Created', edited: 'Edited', invoiced: 'Invoice issued', cancelled: 'Cancelled', voided: 'Invoice voided', payment_recorded: 'Payment recorded', payment_voided: 'Payment voided', shipped: 'Marked shipped', refunded: 'Marked refunded' }
// Automatic moves (packing ticks, payments after shipping) read "Status: Packed".
const title = row => row.changes?.automatic ? t('Status: {status}', { status: stateLabel(row.changes.to) }) : t(actions[row.action] || row.action)

async function load() {
  if (loading.value || rows.value) return
  loading.value = true
  error.value = ''
  try {
    rows.value = await api('/orders/' + props.orderId + '/history')
  } catch (e) {
    if (e.status === 401) emit('sign-in-needed')
    error.value = e.message
  } finally {
    loading.value = false
  }
}
const toggled = e => { if (e.target.open) load() }

const lineText = l => `${quantity(l.quantity)} ${l.unit} × ${l.unitPrice == null ? '—' : money(l.unitPrice)}`
// Turn one edit's changes into readable lines: "Total: Rp 504.000 → Rp 360.000".
function describe(changes) {
  if (!changes) return []
  const out = []
  if (changes.customer) out.push({ label: t('Customer'), before: changes.customer.before, after: changes.customer.after })
  if (changes.status && changes.status.before !== undefined) out.push({ label: t('Status'), before: stateLabel(changes.status.before), after: stateLabel(changes.status.after) })
  if (changes.notes) out.push({ label: t('Notes'), before: changes.notes.before || '—', after: changes.notes.after || '—' })
  if (changes.items) {
    const key = l => l.product + '\u0000' + l.unit
    const before = new Map(changes.items.before.map(l => [key(l), l]))
    const after = new Map(changes.items.after.map(l => [key(l), l]))
    for (const [k, l] of after) {
      const old = before.get(k)
      if (!old) out.push({ label: t('Added {item}', { item: l.product }), before: '—', after: lineText(l) })
      else if (old.quantity !== l.quantity || old.unitPrice !== l.unitPrice) out.push({ label: l.product, before: lineText(old), after: lineText(l) })
    }
    for (const [k, l] of before) if (!after.has(k)) out.push({ label: t('Removed {item}', { item: l.product }), before: lineText(l), after: '—' })
  }
  if (changes.total) out.push({ label: t('Total'), before: money(changes.total.before), after: money(changes.total.after) })
  return out
}
// Payment and void entries: one line of facts (amount, date, reference, reason).
function facts(row) {
  const c = row.changes
  if (!c || !['payment_recorded', 'payment_voided', 'voided'].includes(row.action)) return []
  const out = []
  if (c.amount !== undefined) out.push({ label: t('Amount'), value: money(c.amount) })
  if (c.paidOn) out.push({ label: t('Date received'), value: day(c.paidOn) })
  if (c.reference) out.push({ label: t('Reference'), value: c.reference })
  if (c.reason) out.push({ label: t('Reason'), value: c.reason })
  return out
}
</script>

<template>
  <details class="panel order-history no-print" @toggle="toggled">
    <summary><h2>{{ t('Change history') }}</h2></summary>
    <p v-if="loading" class="hint" role="status">{{ t('Loading history…') }}</p>
    <div v-else-if="error" class="alert error" role="alert">{{ error }}</div>
    <ol v-else-if="rows" class="history-list">
      <li v-for="(row, i) in rows" :key="i">
        <p class="history-head"><strong>{{ title(row) }}</strong> · {{ row.username || (row.changes?.automatic ? t('Automatic') : t('Packing link')) }} · <time :datetime="row.happenedAt">{{ dateTime(row.happenedAt) }}</time>
          <span v-if="row.changes?.invoiceNumber && row.action === 'edited'" class="muted"> · {{ t('after invoice {number}', { number: row.changes.invoiceNumber }) }}</span></p>
        <dl v-if="facts(row).length" class="history-changes">
          <div v-for="(f, j) in facts(row)" :key="j"><dt>{{ f.label }}</dt><dd>{{ f.value }}</dd></div>
        </dl>
        <dl v-else-if="describe(row.changes).length" class="history-changes">
          <div v-for="(c, j) in describe(row.changes)" :key="j"><dt>{{ c.label }}</dt><dd><span class="before">{{ c.before }}</span> <span aria-hidden="true">→</span><span class="sr-only">{{ t('to') }}</span> <span class="after">{{ c.after }}</span></dd></div>
        </dl>
        <p v-else-if="row.action === 'edited'" class="hint">{{ t('Saved without changes.') }}</p>
      </li>
    </ol>
  </details>
</template>
