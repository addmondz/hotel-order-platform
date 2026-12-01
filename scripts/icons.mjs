// Generates the OrderDesk brand icons (favicon.ico, PNG touch icons, SVG favicon,
// web manifest) into backend/public/dist after `vite build`. Pure Node, no binaries in git.
import { mkdirSync, writeFileSync } from 'node:fs'
import { deflateSync, crc32 } from 'node:zlib'

const OUT = new URL('../backend/public/dist/', import.meta.url)
const BRAND = [15, 76, 69]

// Rounded square (optional) with a bold italic "O" ring, 4x4 supersampled.
function render(size, { rounded = true } = {}) {
  const px = new Uint8Array(size * size * 4)
  const r = rounded ? size * 0.22 : 0
  const inBox = (x, y) => {
    const cx = Math.min(Math.max(x, r), size - r), cy = Math.min(Math.max(y, r), size - r)
    return (x - cx) ** 2 + (y - cy) ** 2 <= r * r
  }
  const inO = (x, y) => {
    const u = x / size - 0.5 + 0.17 * (y / size - 0.5), v = y / size - 0.5 // italic skew
    const outer = (u / 0.235) ** 2 + (v / 0.305) ** 2 <= 1
    const inner = (u / 0.115) ** 2 + (v / 0.19) ** 2 <= 1
    return outer && !inner
  }
  const N = 4
  for (let y = 0; y < size; y++) for (let x = 0; x < size; x++) {
    let box = 0, o = 0
    for (let j = 0; j < N; j++) for (let i = 0; i < N; i++) {
      const sx = x + (i + 0.5) / N, sy = y + (j + 0.5) / N
      if (inBox(sx, sy)) { box++; if (inO(sx, sy)) o++ }
    }
    const a = box / (N * N), w = box ? o / box : 0, k = (y * size + x) * 4
    for (let c = 0; c < 3; c++) px[k + c] = Math.round(BRAND[c] * (1 - w) + 255 * w)
    px[k + 3] = Math.round(a * 255)
  }
  return px
}

function png(size, opts) {
  const px = render(size, opts)
  const raw = Buffer.alloc((size * 4 + 1) * size)
  for (let y = 0; y < size; y++) { raw[y * (size * 4 + 1)] = 0; Buffer.from(px.buffer, y * size * 4, size * 4).copy(raw, y * (size * 4 + 1) + 1) }
  const chunk = (type, data) => {
    const len = Buffer.alloc(4); len.writeUInt32BE(data.length)
    const td = Buffer.concat([Buffer.from(type, 'ascii'), data])
    const crc = Buffer.alloc(4); crc.writeUInt32BE(crc32(td) >>> 0)
    return Buffer.concat([len, td, crc])
  }
  const ihdr = Buffer.alloc(13); ihdr.writeUInt32BE(size, 0); ihdr.writeUInt32BE(size, 4); ihdr[8] = 8; ihdr[9] = 6
  return Buffer.concat([Buffer.from([137, 80, 78, 71, 13, 10, 26, 10]), chunk('IHDR', ihdr), chunk('IDAT', deflateSync(raw, { level: 9 })), chunk('IEND', Buffer.alloc(0))])
}

function ico(sizes) {
  const images = sizes.map(s => png(s))
  const head = Buffer.alloc(6 + 16 * sizes.length)
  head.writeUInt16LE(0, 0); head.writeUInt16LE(1, 2); head.writeUInt16LE(sizes.length, 4)
  let offset = head.length
  sizes.forEach((s, i) => {
    const e = 6 + 16 * i
    head[e] = s >= 256 ? 0 : s; head[e + 1] = s >= 256 ? 0 : s
    head.writeUInt16LE(1, e + 4); head.writeUInt16LE(32, e + 6)
    head.writeUInt32LE(images[i].length, e + 8); head.writeUInt32LE(offset, e + 12)
    offset += images[i].length
  })
  return Buffer.concat([head, ...images])
}

mkdirSync(OUT, { recursive: true })
const write = (name, data) => writeFileSync(new URL(name, OUT), data)
write('favicon.ico', ico([16, 32, 48]))
write('apple-touch-icon.png', png(180, { rounded: false })) // iOS rounds the corners itself
write('icon-192.png', png(192))
write('icon-512.png', png(512))
write('favicon.svg', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64"><rect width="64" height="64" rx="14" fill="#0f4c45"/><g transform="translate(32 32) skewX(-9.6)"><ellipse rx="11.4" ry="15.6" fill="none" stroke="#fff" stroke-width="7.6"/></g></svg>\n')
write('site.webmanifest', JSON.stringify({ name: 'OrderDesk', short_name: 'OrderDesk', start_url: '/', display: 'standalone', background_color: '#ffffff', theme_color: '#0f4c45', icons: [{ src: '/dist/icon-192.png', sizes: '192x192', type: 'image/png' }, { src: '/dist/icon-512.png', sizes: '512x512', type: 'image/png' }] }) + '\n')
console.log('icons written to backend/public/dist')
