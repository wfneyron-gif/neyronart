import { mkdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { defineConfig, type Plugin } from 'vite'
import react from '@vitejs/plugin-react'
import { publicContent, resolveEnv, robotsTxt, seoBody, seoHead, sitemapXml } from './scripts/seo.mjs'

// dev: маркеры заменяются заглушкой, тело рендерит React.
const devSeoHead = (): Plugin => ({
  name: 'dev-seo-head',
  apply: 'serve',
  transformIndexHtml: (html) =>
    html
      .replace('<!--SEO_HEAD-->', '<title>NeyronArt</title><meta name="robots" content="noindex">')
      .replace('<!--SEO_BODY-->', ''),
})

// Статическая сборка (GitHub Pages): маркеры заполняются здесь, а не PHP. Режим `php` оставляет их нетронутыми для admin/lib.php.
// order: 'post' нужен, чтобы Vite не переписал уже префиксованные base пути картинок в статическом теле.
const staticSeo = (env: ReturnType<typeof resolveEnv>): Plugin => {
  let outDir = ''
  let content: Record<string, unknown> | null = null
  const load = () => (content ??= JSON.parse(readFileSync(resolve(__dirname, 'public/content.json'), 'utf8')))
  return {
    name: 'static-seo',
    apply: 'build',
    configResolved: (cfg) => { outDir = resolve(cfg.root, cfg.build.outDir) },
    transformIndexHtml: {
      order: 'post',
      handler: (html) => html.replace('<!--SEO_HEAD-->', () => seoHead(load(), env)).replace('<!--SEO_BODY-->', () => seoBody(load(), env)),
    },
    closeBundle() {
      mkdirSync(outDir, { recursive: true })
      writeFileSync(resolve(outDir, 'content.json'), JSON.stringify(publicContent(load())))
      writeFileSync(resolve(outDir, 'robots.txt'), robotsTxt(env))
      const sitemap = resolve(outDir, 'sitemap.xml')
      if (env.allowIndex) writeFileSync(sitemap, sitemapXml(env))
      else rmSync(sitemap, { force: true })
    },
  }
}

export default defineConfig(({ mode }) => {
  const php = mode === 'php'
  const env = resolveEnv(php ? {} : process.env)
  return {
    base: env.base,
    plugins: [react(), devSeoHead(), ...(php ? [] : [staticSeo(env)])],
    build: { target: 'es2020', cssCodeSplit: false, assetsInlineLimit: 0 },
  }
})
