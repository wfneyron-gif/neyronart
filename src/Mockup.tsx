import { useCallback, useEffect, useRef, useState } from 'react'
import { assetUrl } from './asset'
import type { Case } from './types'

// Высота длинного скриншота известна только после загрузки: дистанцию прокрутки и длительность
// считаем в px/сек и отдаём в CSS через переменные --dist и --dur.
function Shot({ src, alt }: { src: string; alt: string }) {
  const frame = useRef<HTMLDivElement>(null)
  const img = useRef<HTMLImageElement>(null)
  const [failed, setFailed] = useState(false)

  const measure = useCallback(() => {
    const f = frame.current
    const i = img.current
    if (!f || !i) return
    const dist = Math.max(0, i.offsetHeight - f.clientHeight)
    f.style.setProperty('--dist', dist + 'px')
    f.style.setProperty('--dur', Math.min(Math.max(dist / 260, 2), 18).toFixed(1) + 's')
  }, [])

  useEffect(() => {
    const f = frame.current
    if (!f) return
    measure()
    if (typeof ResizeObserver === 'undefined') return
    const ro = new ResizeObserver(measure)
    ro.observe(f)
    return () => ro.disconnect()
  }, [measure])

  return (
    <div ref={frame} className="shot">
      {failed ? null : (
        <img ref={img} src={assetUrl(src)} alt={alt} loading="lazy" decoding="async" onLoad={measure} onError={() => setFailed(true)} />
      )}
    </div>
  )
}

function host(url: string) {
  try { return new URL(url).host } catch { return url }
}

export function Mockup({ item }: { item: Case }) {
  const [playing, setPlaying] = useState(false)
  const toggle = () => {
    if (window.matchMedia('(hover: none)').matches) setPlaying((p) => !p)
  }

  return (
    <div
      className={'mock' + (playing ? ' is-playing' : '')}
      tabIndex={0}
      role="group"
      aria-label={`Превью сайта ${item.title}: наведите курсор или нажмите, чтобы прокрутить страницу`}
      onClick={toggle}
      onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); setPlaying((p) => !p) } }}
    >
      <div className="laptop">
        <div className="laptop-screen">
          <div className="bar"><span>{host(item.url)}</span></div>
          <Shot src={item.desktop} alt={`Скриншот десктопной версии сайта ${item.title}`} />
        </div>
        <div className="laptop-base" />
      </div>
      {item.mobile && (
        <div className="phone">
          <div className="phone-notch" />
          <Shot src={item.mobile} alt={`Скриншот мобильной версии сайта ${item.title}`} />
        </div>
      )}
    </div>
  )
}
