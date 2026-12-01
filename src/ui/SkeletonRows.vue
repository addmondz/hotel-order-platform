<script setup>
// Loading state for a desktop table (spec §11): 8 rows at the real row height.
defineProps({ cols: { type: Array, required: true }, rows: { type: Number, default: 8 } })
const widths = ['70%', '55%', '80%', '62%']
</script>

<template>
  <tr v-for="n in rows" :key="n" class="static skel" aria-hidden="true">
    <td v-for="(cls, i) in cols" :key="i" :class="cls"><i v-if="cls !== 'c-act'" :style="{ width: cls.includes('num') ? '88px' : widths[(n + i) % widths.length] }"></i></td>
  </tr>
</template>
