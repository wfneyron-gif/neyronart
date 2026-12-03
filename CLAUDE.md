# NeyronArt — портфолио

Vite + React + TypeScript (публичная часть, только тёмная тема) и PHP-админка без БД (`php/`, хранилище JSON в `data/`). Весь интерфейс на русском (168-ФЗ), бренды и названия технологий латиницей. Внешних запросов нет, шрифты локальные (`public/fonts`), форм ввода на публичной части нет, email в `content.json`.

- `npm run dev` — Vite; `npm run build` — сборка в `dist/`; `npm run package` — `release/` и `release.zip` для Sprinthost.
- Источник правды: `data/content.php` (JSON за PHP-замком). Админка при сохранении генерирует публичные `content.json`, `sitemap.xml`, `robots.txt`, `index.html` (из `index.template.html`).
- PHP 8: `/opt/homebrew/bin/php`. Образец админки: `../splegal/php`.
- Без эмодзи, без шаблонных анимаций появления блоков, комментарии в коде только архитектурные.
