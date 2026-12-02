<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue'
import { t } from '../i18n'
import { PER_PAGE_OPTIONS } from './usePaged'

// Frame for a desktop <table class="dt">. Hidden columns turn into second lines, so the
// table normally fits; sideways scrolling (.is-scroll) is only a last resort when the
// frame is narrower than the table's min-width (e.g. tablets between 640 and 1023px).
// With `list` (a usePaged list) the rows-per-page select sits above the table, top right.
const props = defineProps({ list: { type: Object, default: null } })
const el = ref(null)
let observer = null
function check() {
  const wrap = el.value
  const table = wrap?.querySelector('table')
  if (!wrap || !table) return
  const min = parseFloat(getComputedStyle(table).minWidth) || 0
  wrap.classList.toggle('is-scroll', wrap.clientWidth < min)
}
onMounted(() => {
  check()
  if (typeof ResizeObserver !== 'undefined') {
    observer = new ResizeObserver(check)
    observer.observe(el.value)
  }
})
onBeforeUnmount(() => observer?.disconnect())
</script>

<template>
  <div v-if="props.list" class="tbl-top desktop-only">
    <label class="pager-per"><span>{{ t('Rows per page') }}</span>
      <select :value="props.list.per.value" :disabled="props.list.loading.value" :aria-label="t('Rows per page')" @change="props.list.setPer(Number($event.target.value))">
        <option v-for="n in PER_PAGE_OPTIONS" :key="n" :value="n">{{ n }}</option>
      </select>
    </label>
  </div>
  <div ref="el" class="tbl-wrap desktop-only"><slot /></div>
</template>
