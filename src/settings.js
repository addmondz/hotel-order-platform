import { ref } from 'vue'

// Business-wide settings from the server. Customers only read them.
export const currency = ref('IDR')
export const businessLanguage = ref('id')
export function applySettings(data) {
  if (data?.currency === 'IDR' || data?.currency === 'MYR') currency.value = data.currency
  if (data?.language === 'id' || data?.language === 'en') businessLanguage.value = data.language
}
// Decimals typed and validated: whole rupiah, ringgit with sen.
export const moneyPlaces = () => (currency.value === 'IDR' ? 0 : 2)
// Amounts are stored in hundredths for both currencies, so switching the
// currency changes only the symbol and format, never the numbers.
export const MONEY_SCALE = 100
export const toMinor = v => Math.round(Number(v) * MONEY_SCALE)
// Same rounding as the server (Money::lineTotal): half-up to the sen, and to
// whole rupiah when the currency is IDR. Returns hundredths.
export function lineMinorOf(unitPrice, qty) {
  const line = Math.round(toMinor(unitPrice) * Math.round(Number(qty) * 1000) / 1000)
  return currency.value === 'IDR' ? Math.round(line / MONEY_SCALE) * MONEY_SCALE : line
}
export const currencySymbol = () => (currency.value === 'IDR' ? 'Rp' : 'RM')
