import { useRef, useState } from 'react'
import { createPortal } from 'react-dom'
import { ImmersiveField } from './ImmersiveField'
import { Mockup } from './Mockup'
import type { Content } from './types'

// Фолбэк для http и старых WebKit: iOS копирует только из реального textarea с setSelectionRange.
function legacyCopy(text: string) {
  const ta = document.createElement('textarea')
  ta.value = text
  ta.readOnly = true
  ta.setAttribute('aria-hidden', 'true')
  ta.style.cssText = 'position:fixed;top:0;left:0;width:1px;height:1px;opacity:0;font-size:16px'
  document.body.appendChild(ta)
  ta.select()
  ta.setSelectionRange(0, text.length)
  let ok = false
  try { ok = document.execCommand('copy') } catch { ok = false }
  document.body.removeChild(ta)
  return ok
}

// Явный скролл вместо нативного перехода по хэшу: срабатывает при каждом клике, в том числе по уже активному якорю.
function onAnchor(e: React.MouseEvent<HTMLElement>) {
  const a = (e.target as HTMLElement).closest('a[href^="#"]')
  if (!a || e.metaKey || e.ctrlKey || e.shiftKey || e.button !== 0) return
  const id = a.getAttribute('href')!.slice(1)
  const el = id === 'top' ? null : document.getElementById(id)
  if (id !== 'top' && !el) return
  e.preventDefault()
  const behavior: ScrollBehavior = window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth'
  const pad = parseFloat(getComputedStyle(document.documentElement).scrollPaddingTop) || 0
  const top = el ? el.getBoundingClientRect().top + window.scrollY - pad : 0
  window.scrollTo({ top, behavior })
  history.replaceState(null, '', '#' + id)
}

function CopyEmail({ email }: { email: string }) {
  const [notice, setNotice] = useState('')
  const timer = useRef<number>(0)
  const say = (m: string) => {
    setNotice(m)
    window.clearTimeout(timer.current)
    timer.current = window.setTimeout(() => setNotice(''), 2600)
  }
  const copy = async () => {
    const done = 'Адрес скопирован в буфер обмена'
    if (navigator.clipboard && window.isSecureContext) {
      try {
        await navigator.clipboard.writeText(email)
        say(done)
        return
      } catch { /* запрет разрешений или потеря жеста: уходим в фолбэк */ }
    }
    say(legacyCopy(email) ? done : 'Выделите адрес и скопируйте вручную')
  }
  return (
    <>
      <button type="button" className="btn btn-ghost" onClick={copy}>Скопировать email</button>
      {createPortal(
        <div className={'toast' + (notice ? ' is-on' : '')} role="status" aria-live="polite">{notice}</div>,
        document.body,
      )}
    </>
  )
}

// Данные загружает main.tsx до монтирования: статический контент из index.html не заменяется пустым состоянием.
export function App({ data }: { data: Content | null }) {
  const error = data === null
  const year = new Date().getFullYear()

  return (
    <div onClick={onAnchor}>
      <div className="bg" aria-hidden="true" />
      <ImmersiveField />
      <header className="top">
        <a className="mark" href="#top" aria-label="NeyronArt, в начало">NeyronArt</a>
        <nav aria-label="Основная навигация">
          <a href="#works">Работы</a>
          <a href="#skills">Компетенции</a>
          <a href="#contact">Связь</a>
        </nav>
      </header>

      {error && <main className="state"><p>Не удалось загрузить содержимое. Обновите страницу.</p></main>}

      {data && (
        <main id="top">
          <section className="hero">
            <p className="eyebrow">{data.hero.eyebrow}</p>
            <h1>{data.hero.title}</h1>
            <p className="positioning">{data.hero.positioning}</p>
            <p className="lead">{data.hero.lead}</p>
            <a className="btn" href="#works">{data.hero.cta}</a>
          </section>

          <section id="works" className="section">
            <h2 className="section-title"><span className="idx">01</span>{data.casesTitle}</h2>
            <div className="cases">
              {data.cases.map((c, n) => (
                <article key={c.id} className={'case' + (n % 2 ? ' flip' : '')}>
                  <div className="case-text">
                    <p className="meta">{String(n + 1).padStart(2, '0')} / {c.kind}</p>
                    <h3>{c.title}</h3>
                    <p>{c.description}</p>
                    <ul className="tags">{c.tags.map((t) => <li key={t}>{t}</li>)}</ul>
                    <a className="link" href={c.url} target="_blank" rel="noopener noreferrer">Открыть сайт</a>
                  </div>
                  <Mockup item={c} />
                </article>
              ))}
            </div>
          </section>

          <section id="skills" className="section">
            <h2 className="section-title"><span className="idx">02</span>{data.competenciesTitle}</h2>
            <ul className="skills">
              {data.competencies.map((s, n) => (
                <li key={s.title}>
                  <span className="meta">{String(n + 1).padStart(2, '0')}</span>
                  <h3>{s.title}</h3>
                  <p>{s.text}</p>
                </li>
              ))}
            </ul>
          </section>

          <section id="contact" className="section contact">
            <h2 className="section-title"><span className="idx">03</span>{data.contact.title}</h2>
            <p className="contact-text">{data.contact.text}</p>
            <p className="email" id="email-text">{data.contact.email}</p>
            <div className="actions">
              <a className="btn" href={`mailto:${data.contact.email}`}>Написать на почту</a>
              <CopyEmail email={data.contact.email} />
            </div>
          </section>
        </main>
      )}

      <footer className="foot">
        <span className="mark">NeyronArt</span>
        <span>{year}. Персональные данные не собираются, cookie не используются.</span>
      </footer>
    </div>
  )
}
