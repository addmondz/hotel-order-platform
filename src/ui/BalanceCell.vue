<script setup>
import { computed } from 'vue'
import { balanceInfo, money } from '../format'
import { t } from '../i18n'

// Desktop tables (spec §6): the "Balance due" column (as="cell", shown from 1280px) and its
// second line under Total below 1280px (as="sub"). Nothing due shows a muted dash.
const props = defineProps({ order: Object, as: { type: String, default: 'cell' } })
const info = computed(() => balanceInfo(props.order))
</script>

<template>
  <template v-if="as === 'cell'">
    <template v-if="info.kind === 'due'"><span class="money due">{{ money(info.amount) }}</span><span class="sr-only"> {{ t('due') }}</span></template>
    <template v-else-if="info.kind === 'credit'"><span class="money credit">{{ money(info.amount) }}</span><span class="sub">{{ t('Overpaid') }}</span></template>
    <template v-else><span class="muted" aria-hidden="true">—</span><span class="sr-only">{{ t('None') }}</span></template>
  </template>
  <template v-else>
    <span v-if="info.kind === 'due'" class="sub sub-amount only-narrow" :title="t('Due') + ' ' + money(info.amount)">{{ t('Due') }} <span class="due">{{ money(info.amount) }}</span></span>
    <span v-else-if="info.kind === 'credit'" class="sub sub-amount only-narrow credit" :title="t('Overpaid {amount}', { amount: money(info.amount) })">{{ t('Over {amount}', { amount: money(info.amount) }) }}</span>
  </template>
</template>
