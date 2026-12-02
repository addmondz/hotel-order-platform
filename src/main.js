import { createApp } from 'vue'
import App from './App.vue'
import PublicOrder from './PublicOrder.vue'
import './style.css'
import './theme'

// /o/<token> is the public packing page (no sign in); everything else is the app.
const isPublicOrder = /^\/o\/[A-Za-z0-9]{8,16}\/?$/.test(window.location.pathname)
createApp(isPublicOrder ? PublicOrder : App).mount('#app')
