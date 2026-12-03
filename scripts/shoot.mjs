// Usage: node scripts/shoot.mjs [splegal|zs-stroy|stl ...]
// splegal: local copy of ../splegal/release at 127.0.0.1:8098 (php -S router.php), fallback https://splegal.ru
import { chromium } from 'playwright';
import sharp from 'sharp';
import { mkdirSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import path from 'node:path';

const OUT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../public/uploads');
mkdirSync(OUT, { recursive: true });

const SITES = {
  splegal: process.env.SPLEGAL_URL || 'http://127.0.0.1:8098/',
  'zs-stroy': 'https://zs-stroy.ru',
  stl: 'https://stl.spb.ru',
};
const STITCH = new Set(['zs-stroy']);
const CAPS = { 'zs-stroy-desktop': 6380, 'zs-stroy-mobile': 5760 };
const MODES = {
  desktop: { w: 1440, h: 900, max: 6500, ctx: {} },
  mobile: {
    w: 375, h: 812, max: 6000,
    ctx: { isMobile: true, hasTouch: true,
      userAgent: 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1' },
  },
};
const HIDE_CSS = `
*,*::before,*::after{scroll-behavior:auto!important}
.t-slds__item,.t-carousel{transition:none!important}
[class*="cookie" i],[id*="cookie" i],[class*="consent" i],[id*="consent" i],[class*="gdpr" i],
[class*="chat" i],[id*="chat" i],[class*="jivo" i],[id*="jivo" i],[class*="callback" i],[class*="popup" i],
[class*="t-popup"],.t-zoomer__wrapper,.t706__cartwin,.t-feed__post-popup,#tildacopy,.t-tildalabel,
iframe[src*="jivo"],iframe[src*="callback"],iframe[src*="chat"],[class*="widget" i][style*="fixed"]{display:none!important}`;

async function shoot(browser, site, url, mode) {
  const m = MODES[mode];
  const ctx = await browser.newContext({ viewport: { width: m.w, height: m.h }, deviceScaleFactor: 1, ...m.ctx });
  const page = await ctx.newPage();
  await page.goto(url, { waitUntil: 'networkidle', timeout: 60000 }).catch(() => {});
  await page.addStyleTag({ content: HIDE_CSS });
  // slow scroll for lazy-load
  await page.evaluate(async () => {
    const step = Math.round(innerHeight * 0.6);
    for (let y = 0; y < document.documentElement.scrollHeight; y += step) {
      scrollTo(0, y); await new Promise(r => setTimeout(r, 400));
    }
    scrollTo(0, document.documentElement.scrollHeight);
    await new Promise(r => setTimeout(r, 800));
  });
  await page.waitForLoadState('networkidle').catch(() => {});
  // force reveal: lazy images, Tilda/AOS-style hidden elements
  await page.evaluate(() => {
    document.querySelectorAll('img[data-original]').forEach(i => { if (!i.src || i.src.startsWith('data:')) i.src = i.dataset.original; });
    document.querySelectorAll('img[loading=lazy]').forEach(i => (i.loading = 'eager'));
    document.querySelectorAll('.t-animate,[data-animate-sbs-event],[data-animate-style],[data-animate-sbs-opts],[data-aos],.reveal,.fade-in,[class*="animate"]').forEach(e => {
      e.style.setProperty('opacity', '1', 'important'); e.style.setProperty('transform', 'none', 'important');
      e.style.setProperty('visibility', 'visible', 'important');
    });
    // hide fixed/sticky overlays that are not the header (cookie bars, chat buttons)
    document.querySelectorAll('body *').forEach(e => {
      const s = getComputedStyle(e);
      if (s.position === 'fixed' && e.getBoundingClientRect().top > 100 &&
          (e.getBoundingClientRect().height < 400 || /cookie|chat|popup|consent/i.test(e.className + e.id)))
        e.style.setProperty('display', 'none', 'important');
    });
    scrollTo(0, 0);
  });
  await page.evaluate(() => document.fonts.ready);
  await page.waitForTimeout(1000);
  const full = await page.evaluate(() => Math.max(document.documentElement.scrollHeight, document.body.scrollHeight));
  const h = Math.min(full, CAPS[`${site}-${mode}`] || m.max); // CAPS: manual cut on a section boundary
  let png;
  if (STITCH.has(site)) {
    // Tilda "sbs" blocks vanish in fullPage mode (viewport resize) -> stitch viewport shots while scrolling
    const tiles = [];
    for (let y = 0; y < h; y += m.h) {
      await page.evaluate(yy => scrollTo(0, yy), y);
      await page.waitForTimeout(900);
      if (y > 0) {
        await page.evaluate(() => {
          if (!document.getElementById('__shoot')) {
            const st = document.createElement('style'); st.id = '__shoot';
            st.textContent = '[data-shoot-hide]{display:none!important}'; document.head.append(st);
          }
          document.querySelectorAll('body *').forEach(e => {
            if (['fixed', 'sticky'].includes(getComputedStyle(e).position)) e.setAttribute('data-shoot-hide', '');
          });
        });
        await page.waitForTimeout(500);
      }
      const hh = Math.min(m.h, h - y);
      tiles.push({ input: await page.screenshot({ clip: { x: 0, y: 0, width: m.w, height: hh } }), top: y, left: 0 });
    }
    png = await sharp({ create: { width: m.w, height: h, channels: 3, background: '#fff' } }).composite(tiles).png().toBuffer();
  } else png = await page.screenshot({ fullPage: true, clip: { x: 0, y: 0, width: m.w, height: h } });
  await ctx.close();
  let q = 80, buf;
  for (;;) {
    buf = await sharp(png).webp({ quality: q, effort: 5 }).toBuffer();
    if (buf.length <= 600 * 1024 || q <= 60) break;
    q = q === 80 ? 70 : q - 5;
  }
  const file = path.join(OUT, `${site}-${mode}.webp`);
  await sharp(buf).toFile(file);
  console.log(`${site}-${mode}.webp ${m.w}x${h} (page ${full}) ${(buf.length / 1024).toFixed(0)}KB q${q}`);
}

const want = process.argv.slice(2);
const browser = await chromium.launch();
for (const [site, url] of Object.entries(SITES)) {
  if (want.length && !want.includes(site)) continue;
  for (const mode of Object.keys(MODES)) {
    try { await shoot(browser, site, url, mode); } catch (e) { console.error(site, mode, 'FAIL', e.message); }
  }
}
await browser.close();
