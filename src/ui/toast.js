import { ref } from 'vue'

// One short confirmation at a time ("Bahasa diubah" / "Language changed").
export const toastMessage = ref('')
let timer = null
export function toast(message) {
  toastMessage.value = ''
  clearTimeout(timer)
  requestAnimationFrame(() => { toastMessage.value = message })
  timer = setTimeout(() => { toastMessage.value = '' }, 2400)
}
