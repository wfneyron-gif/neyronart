/// <reference types="vite/client" />
// Дублирует assetUrl из scripts/seo.mjs: пути вида /uploads/... из content.json получают base сборки (подкаталог GitHub Pages).
export function assetUrl(p: string): string {
  if (!p.startsWith('/') || p.startsWith('//')) return p
  return import.meta.env.BASE_URL + p.slice(1)
}
