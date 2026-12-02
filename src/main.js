import { createApp } from 'vue'
import App from './App.vue'
import PublicOrder from './PublicOrder.vue'
import './style.css'
import './theme'

// /o/<token> is the public packing page (no sign in); everything else is the app.
const isPublicOrder = /^\/o\/[A-Za-z0-9]{8,16}\/?$/.test(window.location.pathname)
if (isPublicOrder) {
  // The packing page must not be indexed or leak its URL (SPEC §3.4); the server sends the same headers.
  for (const [name, content] of [['robots', 'noindex,nofollow,noarchive'], ['referrer', 'no-referrer']]) {
    const meta = document.createElement('meta')
    meta.name = name
    meta.content = content
    document.head.appendChild(meta)
  }
}
createApp(isPublicOrder ? PublicOrder : App).mount('#app')
