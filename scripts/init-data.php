<?php
// Использование: php scripts/init-data.php <outDir> <пароль|->
// Создаёт data/ и uploads/ в outDir и публикует content.json, sitemap.xml, robots.txt, index.html.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
define('NART_ADMIN', true);
$proj = dirname(__DIR__);
require $proj . '/php/admin/lib.php';

if ($argc < 3) { fwrite(STDERR, "Использование: php scripts/init-data.php <outDir> <пароль|->\n"); exit(1); }
$out = rtrim($argv[1], '/\\');
$pw = $argv[2];
$generated = false;
if ($pw === '-') {
    $alphabet = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $pw = '';
    for ($i = 0; $i < 16; $i++) $pw .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    $generated = true;
} elseif (strlen($pw) < 12) {
    fwrite(STDERR, "Пароль должен быть не короче 12 символов.\n");
    exit(1);
}

$seed = json_decode((string)file_get_contents($proj . '/php/seed-content.json'), true);
if (!is_array($seed)) { fwrite(STDERR, "Не удалось прочитать php/seed-content.json.\n"); exit(1); }

if (!is_dir($out) && !mkdir($out, 0755, true)) { fwrite(STDERR, "Не удалось создать $out.\n"); exit(1); }
$cfgFile = $out . '/admin/config.php';
na_init($out, is_file($cfgFile) ? (array)include $cfgFile : array());
foreach (array(na('data'), na('uploads')) as $d) {
    if (!is_dir($d) && !mkdir($d, 0755, true)) { fwrite(STDERR, "Не удалось создать $d.\n"); exit(1); }
}
copy($proj . '/php/data.htaccess', na('data') . '/.htaccess');
copy($proj . '/php/uploads.htaccess', na('uploads') . '/.htaccess');

try {
    write_guarded(auth_file(), array('hash' => password_hash($pw, PASSWORD_DEFAULT)));
    write_guarded(content_file(), $seed);
} catch (RuntimeException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
foreach (generate_public(na('root')) as $e) fwrite(STDERR, "Предупреждение: $e\n");
echo "Готово: " . na('root') . "\n";
if ($generated) echo "Пароль администратора (показан один раз): $pw\n";
