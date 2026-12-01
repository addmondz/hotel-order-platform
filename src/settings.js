import { ref } from 'vue'

// Business-wide settings from the server. Customers only read them.
export const currency = ref('IDR')
export const businessLanguage = ref('id')
export function applySettings(data) {
  if (data?.currency === 'IDR' || data?.currency === 'MYR') currency.value = data.currency
  if (data?.language === 'id' || data?.language === 'en') businessLanguage.value = data.language
}
export const moneyPlaces = () => (currency.value === 'IDR' ? 0 : 2)
export const moneyFactor = () => 10 ** moneyPlaces()
export const currencySymbol = () => (currency.value === 'IDR' ? 'Rp' : 'RM')
