<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue'

// Frame for a desktop <table class="dt">. Hidden columns turn into second lines, so the
// table normally fits; sideways scrolling (.is-scroll) is only a last resort when the
// frame is narrower than the table's min-width (e.g. tablets between 640 and 1023px).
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
  <div ref="el" class="tbl-wrap desktop-only"><slot /></div>
</template>
