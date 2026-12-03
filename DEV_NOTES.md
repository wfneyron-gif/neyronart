# DEV_NOTES

- Стек: Vite + React + TS (публичная часть), PHP 7.4+ без БД (admin/), данные в `data/content.php` (JSON за PHP-замком).
- Поток данных: админка сохраняет `data/content.php`, затем `generate_public()` пишет `content.json`, `sitemap.xml`, `robots.txt` и `index.html` из `index.template.html` (маркер `<!--SEO_HEAD-->`). Сайт читает только `/content.json`.
- Домен `localhost` даёт noindex и без canonical/og:url; боевой домен включает индексацию автоматически.
- `npm run package` собирает `release.zip` (первая установка, пароль печатается один раз; `ADMIN_PASSWORD=...` задаёт свой) и `release-update.zip` (только код).
- Обновление кода на хостинге: после заливки нажать «Пересобрать страницу» в админке (хеши бандлов меняются).
- Хрупко: `uploads/.htaccess` и `.htaccess` используют Options/RemoveHandler; на хостинге без AllowOverride дадут 500 (см. README-DEPLOY.txt).
- Скриншоты кейсов: `node scripts/shoot.mjs [сайт...]`, сайт splegal берётся с локального php -S :8098 или `SPLEGAL_URL`.
- Аварийный сброс пароля: файл `data/reset-admin.txt` (от 12 символов).
- Показ клиентов в портфолио: разрешение клиентов получено (со слов владельца).
- Safari: расширения тёмного режима (Noir, Dark Reader) перекрашивают полупрозрачные подложки и рамки. Перед поиском «бага WebKit» проверить сайт в приватном окне.
- SEO: head, JSON-LD и статический контент для ботов генерирует php/admin/lib.php (seo_block, seo_body). seo_body повторяет разметку src/App.tsx и src/Mockup.tsx: при изменении вёрстки править оба места. Перед релизом вызывать агента seo-specialist.
- GitHub Pages: пуш в main запускает .github/workflows/deploy.yml (npm ci, npm run build, деплой dist). Адрес и индексация задаются там же: SITE_URL и ALLOW_INDEX. Пока ALLOW_INDEX=false, стоит noindex и нет canonical, JSON-LD, sitemap.
- Свой домен: SITE_URL=https://domain.ru/, ALLOW_INDEX=true, файл public/CNAME, Custom domain в Settings -> Pages.
- При сборке под Pages SEO и статический контент генерирует scripts/seo.mjs. Это порт php/admin/lib.php: логику менять в обоих местах (и в src/App.tsx, если меняется разметка).
- Админка на Pages не публикуется. Локально: php -S localhost:8080 -t release, правки в /admin, затем npm run sync (release -> public), коммит и пуш.
- npm run package пересоздаёт release/ из сида: несинхронизированные правки локальной админки пропадут. Сначала npm run sync.
- Пути к файлам из public: в React через src/asset.ts, в fonts.css относительные. Абсолютные от корня ломают сайт в подкаталоге.
