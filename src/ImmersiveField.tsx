import { useEffect, useRef } from 'react'

// Решётка точек реагирует на курсор. Цикл кадров работает только пока что-то движется:
// в покое, на скрытой вкладке и при prefers-reduced-motion CPU не расходуется.
export function ImmersiveField() {
  const ref = useRef<HTMLCanvasElement>(null)

  useEffect(() => {
    const canvas = ref.current
    const ctx = canvas?.getContext('2d')
    if (!canvas || !ctx) return

    const reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches
    let w = 0, h = 0, dpr = 1, gap = 48, radius = 190
    let cols = 0, rows = 0, offX = 0, offY = 0
    let dx = new Float32Array(0), dy = new Float32Array(0)
    const target = { x: 0, y: 0 }
    const light = { x: 0, y: 0 }
    let hasPointer = false
    let raf = 0

    const layout = (): boolean => {
      dpr = Math.min(window.devicePixelRatio || 1, 2)
      // Высота берётся с запасом: на мобильных вьюпорт при скролле выше начального innerHeight (адресная строка сворачивается).
      w = canvas.clientWidth
      h = Math.max(window.innerHeight, document.documentElement.clientHeight, window.screen?.height || 0)
      canvas.style.height = `${h}px`
      if (!w || !h) return false
      canvas.width = Math.round(w * dpr)
      canvas.height = Math.round(h * dpr)
      ctx.setTransform(dpr, 0, 0, dpr, 0, 0)
      gap = w < 700 ? 40 : 48
      radius = w < 700 ? 130 : 190
      cols = Math.ceil(w / gap) + 2
      rows = Math.ceil(h / gap) + 2
      offX = (w - (cols - 1) * gap) / 2
      offY = (h - (rows - 1) * gap) / 2
      dx = new Float32Array(cols * rows)
      dy = new Float32Array(cols * rows)
      if (!hasPointer) {
        target.x = w * 0.72
        target.y = h * 0.3
        light.x = target.x
        light.y = target.y
      }
      return true
    }

    const draw = (): boolean => {
      if (!w || !h) return false
      ctx.clearRect(0, 0, w, h)
      const g = ctx.createRadialGradient(light.x, light.y, 0, light.x, light.y, radius * 2.4)
      g.addColorStop(0, 'rgba(130,150,235,0.18)')
      g.addColorStop(1, 'rgba(130,150,235,0)')
      ctx.fillStyle = g
      ctx.fillRect(0, 0, w, h)

      let moving = Math.abs(light.x - target.x) > 0.4 || Math.abs(light.y - target.y) > 0.4
      light.x += (target.x - light.x) * 0.1
      light.y += (target.y - light.y) * 0.1

      const px = (i: number, j: number) => offX + i * gap + dx[j * cols + i]
      const py = (i: number, j: number) => offY + j * gap + dy[j * cols + i]

      for (let j = 0; j < rows; j++) {
        for (let i = 0; i < cols; i++) {
          const k = j * cols + i
          const bx = offX + i * gap
          const by = offY + j * gap
          const vx = bx - light.x
          const vy = by - light.y
          const d = Math.hypot(vx, vy)
          let tx = 0, ty = 0
          if (d < radius && d > 0.01) {
            const f = (1 - d / radius) ** 2 * 20
            tx = (vx / d) * f
            ty = (vy / d) * f
          }
          const ex = tx - dx[k]
          const ey = ty - dy[k]
          if (Math.abs(ex) > 0.02 || Math.abs(ey) > 0.02) {
            dx[k] += ex * 0.14
            dy[k] += ey * 0.14
            moving = true
          }
        }
      }

      for (let j = 0; j < rows; j++) {
        for (let i = 0; i < cols; i++) {
          const x = px(i, j)
          const y = py(i, j)
          const near = Math.max(0, 1 - Math.hypot(x - light.x, y - light.y) / (radius * 1.5))
          ctx.fillStyle = `rgba(185,200,228,${0.24 + near * 0.5})`
          const s = 1 + near * 0.9
          ctx.fillRect(x - s / 2, y - s / 2, s, s)
          if (near > 0.02) {
            ctx.strokeStyle = `rgba(150,172,210,${near * 0.2})`
            ctx.lineWidth = 1
            ctx.beginPath()
            if (i + 1 < cols) { ctx.moveTo(x, y); ctx.lineTo(px(i + 1, j), py(i + 1, j)) }
            if (j + 1 < rows) { ctx.moveTo(x, y); ctx.lineTo(px(i, j + 1), py(i, j + 1)) }
            ctx.stroke()
          }
        }
      }
      return moving
    }

    const frame = () => {
      raf = draw() ? requestAnimationFrame(frame) : 0
    }
    const wake = () => {
      if (!raf && !document.hidden && !reduce) raf = requestAnimationFrame(frame)
    }
    const onPointer = (e: PointerEvent) => {
      hasPointer = true
      target.x = e.clientX
      target.y = e.clientY
      wake()
    }
    const onResize = () => {
      if (w && w === canvas.clientWidth && dpr === Math.min(window.devicePixelRatio || 1, 2)) return
      if (!layout()) return
      draw()
      wake()
    }
    const onVisibility = () => {
      if (document.hidden) { cancelAnimationFrame(raf); raf = 0 } else wake()
    }

    if (layout()) draw()
    const ro = typeof ResizeObserver === 'undefined' ? null : new ResizeObserver(onResize)
    ro?.observe(canvas)
    window.addEventListener('pointermove', onPointer, { passive: true })
    window.addEventListener('pointerdown', onPointer, { passive: true })
    window.addEventListener('resize', onResize)
    document.addEventListener('visibilitychange', onVisibility)
    return () => {
      ro?.disconnect()
      cancelAnimationFrame(raf)
      window.removeEventListener('pointermove', onPointer)
      window.removeEventListener('pointerdown', onPointer)
      window.removeEventListener('resize', onResize)
      document.removeEventListener('visibilitychange', onVisibility)
    }
  }, [])

  return <canvas ref={ref} className="field" aria-hidden="true" />
}
