/**
 * Локальная админка пишет в release/ (content.json, uploads/). Скрипт переносит публичную часть в public/,
 * откуда её берёт сборка для GitHub Pages. release/data (пароль, бэкапы) не затрагивается.
 */
import { copyFileSync, existsSync, mkdirSync, readdirSync, readFileSync, statSync } from 'node:fs'
import { join, resolve } from 'node:path'

const root = resolve(import.meta.dirname, '..')
const release = join(root, 'release')
const pub = join(root, 'public')
const changed = []

const same = (a, b) => existsSync(b) && statSync(a).size === statSync(b).size && readFileSync(a).equals(readFileSync(b))
const copyIfChanged = (src, dst, label) => {
  if (same(src, dst)) return
  copyFileSync(src, dst)
  changed.push(label)
}

if (!existsSync(join(release, 'content.json'))) {
  console.error('release/content.json не найден: сначала соберите release (npm run package).')
  process.exit(1)
}
copyIfChanged(join(release, 'content.json'), join(pub, 'content.json'), 'public/content.json')

const upSrc = join(release, 'uploads')
const upDst = join(pub, 'uploads')
mkdirSync(upDst, { recursive: true })
if (existsSync(upSrc)) {
  for (const name of readdirSync(upSrc)) {
    if (name.startsWith('.')) continue
    const src = join(upSrc, name)
    if (!statSync(src).isFile()) continue
    copyIfChanged(src, join(upDst, name), `public/uploads/${name}`)
  }
}

console.log(changed.length ? 'Обновлено:\n' + changed.map((c) => '  ' + c).join('\n') : 'Изменений нет.')
