import { execFileSync } from 'node:child_process'
import { cpSync, rmSync, mkdirSync, renameSync, copyFileSync, writeFileSync, existsSync } from 'node:fs'
import { randomBytes } from 'node:crypto'
import { resolve, join } from 'node:path'

const root = resolve(import.meta.dirname, '..')
const php = process.env.PHP_BIN || (existsSync('/opt/homebrew/bin/php') ? '/opt/homebrew/bin/php' : 'php')
const release = join(root, 'release')
const password = process.env.ADMIN_PASSWORD || randomBytes(12).toString('base64url')
const run = (cmd, args, opts = {}) => execFileSync(cmd, args, { cwd: root, stdio: 'inherit', ...opts })

run('npx', ['vite', 'build', '--mode', 'php'])
rmSync(release, { recursive: true, force: true })
mkdirSync(release)
cpSync(join(root, 'dist'), release, {
  recursive: true,
  filter: (src) => !/\/dist\/(index\.html|content\.json)$/.test(src),
})
copyFileSync(join(root, 'dist/index.html'), join(release, 'index.template.html'))
cpSync(join(root, 'php/admin'), join(release, 'admin'), { recursive: true, filter: (s) => !s.endsWith('config.php') })
copyFileSync(join(root, 'php/root.htaccess'), join(release, '.htaccess'))
copyFileSync(join(root, 'scripts/README-DEPLOY.txt'), join(release, 'README-DEPLOY.txt'))
run(php, ['scripts/init-data.php', release, password], { stdio: ['ignore', 'ignore', 'inherit'] })

rmSync(join(root, 'release.zip'), { force: true })
run('zip', ['-r', '-X', '-q', '../release.zip', '.', '-x', '*.DS_Store', '-x', '__MACOSX/*'], { cwd: release })
rmSync(join(root, 'release-update.zip'), { force: true })
run('zip', ['-r', '-X', '-q', '../release-update.zip', 'assets', 'fonts', 'favicon.svg', 'index.template.html', 'admin', 'README-DEPLOY.txt', '-x', '*.DS_Store'], { cwd: release })
console.log(`\nrelease.zip (первая установка) и release-update.zip (только код) собраны. Пароль админки (показан один раз): ${password}`)
