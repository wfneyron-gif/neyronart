import { createRoot } from 'react-dom/client'
import { App } from './App'
import type { Content } from './types'
import './styles.css'

// createRoot (не hydrate): статический блок из index.html целиком заменяется React-деревом. Контент грузим до монтирования, чтобы не было пустого кадра.
fetch(import.meta.env.BASE_URL + 'content.json', { cache: 'no-cache' })
  .then((r) => (r.ok ? (r.json() as Promise<Content>) : Promise.reject(r.status)))
  .catch(() => null)
  .then((data) => createRoot(document.getElementById('root')!).render(<App data={data} />))
