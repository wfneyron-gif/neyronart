export interface Case {
  id: string
  title: string
  kind: string
  description: string
  tags: string[]
  url: string
  desktop: string
  mobile: string
}
export interface Content {
  settings: { siteTitle: string }
  hero: { eyebrow: string; title: string; positioning: string; lead: string; cta: string }
  casesTitle: string
  cases: Case[]
  competenciesTitle: string
  competencies: { title: string; text: string }[]
  contact: { title: string; text: string; email: string }
}
