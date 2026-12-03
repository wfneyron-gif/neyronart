/**
 * Порт SEO-логики php/admin/lib.php (seo_block, seo_body, seo_jsonld, robots_txt, sitemap) на Node для статической сборки (GitHub Pages).
 * Разметка seo_body повторяет src/App.tsx, src/Mockup.tsx и PHP: при изменении вёрстки править все три места.
 */

import { existsSync, readFileSync } from 'node:fs'
import { resolve } from 'node:path'

// Размеры og:image из файла в public/ (аналог getimagesize в PHP): webp, png, jpeg; при неудаче теги width/height не выводятся.
export function imageSize(p, root = process.cwd()) {
  try {
    const f = resolve(root, 'public', '.' + p)
    if (!existsSync(f)) return null
    const b = readFileSync(f)
    if (b.toString('latin1', 0, 4) === 'RIFF' && b.toString('latin1', 8, 12) === 'WEBP') {
      const t = b.toString('latin1', 12, 16)
      if (t === 'VP8X') return [1 + b.readUIntLE(24, 3), 1 + b.readUIntLE(27, 3)]
      if (t === 'VP8L') { const v = b.readUInt32LE(21); return [(v & 0x3fff) + 1, ((v >> 14) & 0x3fff) + 1] }
      if (t === 'VP8 ') return [b.readUInt16LE(26) & 0x3fff, b.readUInt16LE(28) & 0x3fff]
    }
    if (b.readUInt32BE(0) === 0x89504e47) return [b.readUInt32BE(16), b.readUInt32BE(20)]
    if (b[0] === 0xff && b[1] === 0xd8) {
      let i = 2
      while (i + 9 < b.length) {
        if (b[i] !== 0xff) { i++; continue }
        const mk = b[i + 1]
        if (mk >= 0xc0 && mk <= 0xcf && ![0xc4, 0xc8, 0xcc].includes(mk)) return [b.readUInt16BE(i + 7), b.readUInt16BE(i + 5)]
        i += 2 + b.readUInt16BE(i + 2)
      }
    }
  } catch { /* размеры необязательны */ }
  return null
}

export function resolveEnv(env = process.env) {
  let raw = (env.SITE_URL || '').trim()
  let siteUrl = ''
  let base = '/'
  if (raw) {
    if (!raw.endsWith('/')) raw += '/'
    const u = new URL(raw)
    siteUrl = u.origin + u.pathname
    base = u.pathname
  }
  return { siteUrl, base, allowIndex: env.ALLOW_INDEX === 'true' && siteUrl !== '' }
}

// Та же логика, что в src/asset.ts: только пути от корня сайта получают base, внешние адреса не трогаем.
export function assetUrl(base, p) {
  if (typeof p !== 'string' || !p.startsWith('/') || p.startsWith('//')) return p
  return base + p.slice(1)
}

const h = (s) =>
  String(s ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#039;')

// Эквивалент JSON_HEX_TAG | JSON_HEX_AMP: последовательность </script> в данных невозможна.
const ldJson = (data) =>
  JSON.stringify(data).replace(/</g, '\\u003C').replace(/>/g, '\\u003E').replace(/&/g, '\\u0026')

const host = (url) => {
  try {
    return new URL(url).host
  } catch {
    return url
  }
}

const visibleCases = (c) => (c.cases || []).filter((cs) => !('visible' in cs) || cs.visible)
const pad2 = (n) => String(n).padStart(2, '0')

export function normalizeContent(raw) {
  const c = { ...raw }
  c.settings = { siteTitle: '', siteDescription: '', ogImage: '', ...(raw.settings || {}) }
  c.hero = { eyebrow: '', title: '', positioning: '', lead: '', cta: '', ...(raw.hero || {}) }
  c.contact = { title: '', text: '', email: '', ...(raw.contact || {}) }
  c.casesTitle ||= ''
  c.competenciesTitle ||= ''
  c.competencies = Array.isArray(raw.competencies) ? raw.competencies : []
  c.cases = visibleCases({ cases: Array.isArray(raw.cases) ? raw.cases : [] }).map((cs) => ({
    id: '', title: '', kind: '', description: '', tags: [], url: '', desktop: '', mobile: '', ...cs,
  }))
  return c
}

function jsonLd(c, env, img) {
  const { siteUrl, base } = env
  const s = c.settings
  const name = c.hero.title !== '' ? c.hero.title : s.siteTitle
  const svc = {
    '@type': 'ProfessionalService',
    '@id': siteUrl + '#service',
    name,
    url: siteUrl,
    description: s.siteDescription,
    areaServed: 'RU',
  }
  if (c.contact.email) svc.email = c.contact.email
  if (img) svc.image = img
  const know = c.competencies.map((k) => k.title)
  if (know.length) svc.knowsAbout = know
  const graph = [
    svc,
    { '@type': 'WebSite', '@id': siteUrl + '#website', url: siteUrl, name, inLanguage: 'ru-RU', publisher: { '@id': siteUrl + '#service' } },
  ]
  const items = c.cases.map((cs, i) => {
    const w = { '@type': 'CreativeWork', name: cs.title, url: cs.url, description: cs.description }
    if (cs.desktop) w.image = siteUrl + assetUrl(base, cs.desktop).slice(base.length)
    return { '@type': 'ListItem', position: i + 1, item: w }
  })
  if (items.length) graph.push({ '@type': 'ItemList', '@id': siteUrl + '#works', name: c.casesTitle, itemListElement: items })
  return '<script type="application/ld+json">' + ldJson({ '@context': 'https://schema.org', '@graph': graph }) + '</script>'
}

/**
 * Без ALLOW_INDEX: noindex, без canonical и JSON-LD (как localhost в PHP: сайт не должен попасть в выдачу и объявлять себя каноническим),
 * но og:url и og:image остаются, чтобы работали превью ссылок.
 */
export function seoHead(raw, env) {
  const c = normalizeContent(raw)
  const { siteUrl, base, allowIndex } = env
  const s = c.settings
  const title = s.siteTitle !== '' ? s.siteTitle : c.hero.title
  const desc = s.siteDescription
  const site = c.hero.title !== '' ? c.hero.title : title
  const img = siteUrl && s.ogImage ? siteUrl + assetUrl(base, s.ogImage).slice(base.length) : null
  const m = (attr, name, val) => `<meta ${attr}="${name}" content="${h(val)}">`
  const l = [`<title>${h(title)}</title>`, m('name', 'description', desc)]
  l.push(m('name', 'robots', allowIndex ? 'index, follow' : 'noindex, nofollow'))
  if (allowIndex) l.push(`<link rel="canonical" href="${h(siteUrl)}">`)
  l.push(m('property', 'og:type', 'website'), m('property', 'og:title', title), m('property', 'og:description', desc))
  if (siteUrl) l.push(m('property', 'og:url', siteUrl))
  l.push(m('property', 'og:locale', 'ru_RU'), m('property', 'og:site_name', site))
  if (img) {
    l.push(m('property', 'og:image', img))
    const dim = imageSize(s.ogImage)
    if (dim && dim[0] > 0 && dim[1] > 0) l.push(m('property', 'og:image:width', String(dim[0])), m('property', 'og:image:height', String(dim[1])))
    l.push(m('property', 'og:image:alt', `${site}: ${c.hero.positioning}`))
  }
  l.push(m('name', 'twitter:card', img ? 'summary_large_image' : 'summary'), m('name', 'twitter:title', title), m('name', 'twitter:description', desc))
  if (img) l.push(m('name', 'twitter:image', img))
  if (allowIndex) l.push(jsonLd(c, env, img))
  return l.join('\n  ')
}

export function seoBody(raw, env, year = new Date().getUTCFullYear()) {
  const c = normalizeContent(raw)
  const { base } = env
  const e = c.contact.email
  const o = ['<div><div class="bg" aria-hidden="true"></div>']
  o.push('<header class="top"><a class="mark" href="#top" aria-label="NeyronArt, в начало">NeyronArt</a><nav aria-label="Основная навигация"><a href="#works">Работы</a><a href="#skills">Компетенции</a><a href="#contact">Связь</a></nav></header>')
  o.push(`<main id="top"><section class="hero"><p class="eyebrow">${h(c.hero.eyebrow)}</p><h1>${h(c.hero.title)}</h1><p class="positioning">${h(c.hero.positioning)}</p><p class="lead">${h(c.hero.lead)}</p><a class="btn" href="#works">${h(c.hero.cta)}</a></section>`)
  o.push(`<section id="works" class="section"><h2 class="section-title"><span class="idx">01</span>${h(c.casesTitle)}</h2><div class="cases">`)
  c.cases.forEach((cs, n) => {
    const tags = (cs.tags || []).map((t) => `<li>${h(t)}</li>`).join('')
    let mock = `<div class="mock" tabindex="0" role="group" aria-label="${h(`Превью сайта ${cs.title}: наведите курсор или нажмите, чтобы прокрутить страницу`)}"><div class="laptop"><div class="laptop-screen"><div class="bar"><span>${h(host(cs.url))}</span></div><div class="shot"><img src="${h(assetUrl(base, cs.desktop))}" alt="${h(`Скриншот десктопной версии сайта ${cs.title}`)}" loading="lazy" decoding="async"></div></div><div class="laptop-base"></div></div>`
    if (cs.mobile !== '') mock += `<div class="phone"><div class="phone-notch"></div><div class="shot"><img src="${h(assetUrl(base, cs.mobile))}" alt="${h(`Скриншот мобильной версии сайта ${cs.title}`)}" loading="lazy" decoding="async"></div></div>`
    mock += '</div>'
    o.push(`<article class="case${n % 2 ? ' flip' : ''}"><div class="case-text"><p class="meta">${pad2(n + 1)} / ${h(cs.kind)}</p><h3>${h(cs.title)}</h3><p>${h(cs.description)}</p><ul class="tags">${tags}</ul><a class="link" href="${h(cs.url)}" target="_blank" rel="noopener noreferrer">Открыть сайт</a></div>${mock}</article>`)
  })
  o.push(`</div></section><section id="skills" class="section"><h2 class="section-title"><span class="idx">02</span>${h(c.competenciesTitle)}</h2><ul class="skills">`)
  c.competencies.forEach((sk, k) => {
    o.push(`<li><span class="meta">${pad2(k + 1)}</span><h3>${h(sk.title)}</h3><p>${h(sk.text)}</p></li>`)
  })
  o.push(`</ul></section><section id="contact" class="section contact"><h2 class="section-title"><span class="idx">03</span>${h(c.contact.title)}</h2><p class="contact-text">${h(c.contact.text)}</p><p class="email" id="email-text">${h(e)}</p><div class="actions"><a class="btn" href="mailto:${h(e)}">Написать на почту</a><button type="button" class="btn btn-ghost">Скопировать email</button></div></section></main>`)
  o.push(`<footer class="foot"><span class="mark">NeyronArt</span><span>${year}. Персональные данные не собираются, cookie не используются.</span></footer></div>`)
  return o.join('')
}

export function robotsTxt(env) {
  if (!env.allowIndex) return 'User-agent: *\nDisallow: /\n'
  return `User-agent: *\nAllow: /\nDisallow: /admin\nDisallow: /data\nClean-param: utm_source&utm_medium&utm_campaign&utm_content&utm_term&yclid&fbclid /\n\nSitemap: ${env.siteUrl}sitemap.xml\n`
}

export function sitemapXml(env, date = new Date().toISOString().slice(0, 10)) {
  return `<?xml version="1.0" encoding="UTF-8"?>\n<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">\n  <url><loc>${h(env.siteUrl)}</loc><lastmod>${date}</lastmod></url>\n</urlset>\n`
}

// Публичный content.json не должен содержать скрытых кейсов и служебного поля visible (как generate_public в PHP).
export function publicContent(raw) {
  const out = { ...raw }
  out.cases = (raw.cases || []).filter((cs) => !('visible' in cs) || cs.visible).map(({ visible, ...rest }) => rest)
  return out
}
