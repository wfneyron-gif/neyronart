<?php
/**
 * Ядро админки NeyronArt: пути, JSON-хранилище за PHP-замком, валидация, загрузка изображений, публикация.
 * Файл только определяет функции и ничего не выводит. Совместимость: PHP 7.4+.
 */
if (!defined('NART_ADMIN')) { http_response_code(403); exit; }

const NA_GUARD = "<?php http_response_code(403); exit; ?>\n";
const NA_UPLOAD_RE = '#^/uploads/(?!\.)(?!.*\.\.)[A-Za-z0-9._-]{1,120}$#';
const NA_MAX_BYTES = 8388608;
const NA_IDLE = 7200;
const NA_BAN_WINDOW = 900;
const NA_BAN_LIMIT = 5;

function na_init($root, $cfg = array())
{
    $root = rtrim($root, '/\\');
    $GLOBALS['NA'] = array(
        'root' => $root,
        'data' => isset($cfg['data']) ? rtrim($cfg['data'], '/\\') : $root . '/data',
        'uploads' => isset($cfg['uploads']) ? rtrim($cfg['uploads'], '/\\') : $root . '/uploads',
    );
}
function na($k) { return $GLOBALS['NA'][$k]; }
function content_file() { return na('data') . '/content.php'; }
function auth_file() { return na('data') . '/auth.php'; }
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

function is_https()
{
    if (!empty($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) !== 'off') return true;
    if (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443) return true;
    return isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https';
}

/* ---------- хранилище ---------- */

function read_guarded($file)
{
    if (!is_file($file)) return null;
    $s = @file_get_contents($file);
    if ($s === false) return null;
    $p = strpos($s, "\n");
    if ($p === false) return null;
    $j = json_decode(substr($s, $p + 1), true);
    return is_array($j) ? $j : null;
}

function atomic_write($file, $bytes, $mode = 0644)
{
    $tmp = $file . '.tmp';
    if (@file_put_contents($tmp, $bytes, LOCK_EX) === false) { @unlink($tmp); return false; }
    if (!@rename($tmp, $file)) {
        @unlink($file);
        if (!@rename($tmp, $file)) { @unlink($tmp); return false; }
    }
    @chmod($file, $mode);
    return true;
}

function lock_open()
{
    $h = @fopen(na('data') . '/.lock', 'c');
    if ($h) flock($h, LOCK_EX);
    return $h;
}
function lock_close($h) { if ($h) { flock($h, LOCK_UN); fclose($h); } }

function backup_content()
{
    $src = content_file();
    if (!is_file($src)) return;
    $dir = na('data') . '/backups';
    if (!is_dir($dir) && !@mkdir($dir, 0755)) throw new RuntimeException('Не удалось создать папку резервных копий.');
    $name = $dir . '/content-' . gmdate('Ymd-His') . '-' . substr(sprintf('%.6f', microtime(true)), -6) . '.php';
    if (!@copy($src, $name)) throw new RuntimeException('Не удалось создать резервную копию, данные не изменены.');
    @chmod($name, 0600);
    $all = glob($dir . '/content-*.php');
    if ($all && count($all) > 20) {
        sort($all);
        foreach (array_slice($all, 0, count($all) - 20) as $old) @unlink($old);
    }
}

// Пустой или неэнкодируемый JSON не пишем: обнулённый content.php ломает весь сайт.
function write_guarded($file, $data, $allowEmpty = false)
{
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false || $json === 'null' || (!$allowEmpty && ($json === '[]' || $json === '{}'))) {
        throw new RuntimeException('Данные не удалось закодировать, сохранение отменено.');
    }
    if ($file === content_file()) backup_content();
    if (!atomic_write($file, NA_GUARD . $json, 0600)) throw new RuntimeException('Не удалось записать файл данных (проверьте права на папку data).');
}

function load_content()
{
    if (!is_file(content_file())) throw new RuntimeException('Файл данных data/content.php отсутствует.');
    $c = read_guarded(content_file());
    if ($c === null) throw new RuntimeException('Файл данных повреждён, изменения не внесены.');
    $c['settings'] = array_merge(array('domain' => 'localhost', 'siteTitle' => '', 'siteDescription' => '', 'ogImage' => ''), isset($c['settings']) && is_array($c['settings']) ? $c['settings'] : array());
    $c['hero'] = array_merge(array('eyebrow' => '', 'title' => '', 'positioning' => '', 'lead' => '', 'cta' => ''), isset($c['hero']) && is_array($c['hero']) ? $c['hero'] : array());
    $c['contact'] = array_merge(array('title' => '', 'text' => '', 'email' => ''), isset($c['contact']) && is_array($c['contact']) ? $c['contact'] : array());
    foreach (array('casesTitle', 'competenciesTitle') as $k) if (!isset($c[$k]) || !is_string($c[$k])) $c[$k] = '';
    foreach (array('cases', 'competencies') as $k) $c[$k] = isset($c[$k]) && is_array($c[$k]) ? array_values($c[$k]) : array();
    foreach ($c['cases'] as $i => $cs) {
        $c['cases'][$i] = array_merge(array('id' => '', 'title' => '', 'kind' => '', 'description' => '', 'tags' => array(), 'url' => '', 'desktop' => '', 'mobile' => '', 'visible' => false), is_array($cs) ? $cs : array());
    }
    return $c;
}

function upload_paths($c)
{
    $set = array();
    foreach ($c['cases'] as $cs) foreach (array('desktop', 'mobile') as $k) if (!empty($cs[$k])) $set[$cs[$k]] = true;
    if (!empty($c['settings']['ogImage'])) $set[$c['settings']['ogImage']] = true;
    return $set;
}

/**
 * Единая точка изменения контента: замок -> загрузка -> правка колбэком -> бэкап и запись -> публикация.
 * Файлы из /uploads/, исчезнувшие из контента, удаляются здесь же (после успешной записи).
 * Колбэк получает массив по ссылке и возвращает строку ошибки или null.
 * Результат: array(ошибка_сохранения|null, ошибки_публикации[]).
 */
function mutate_content($fn)
{
    $h = lock_open();
    try {
        $c = load_content();
        $before = upload_paths($c);
        $err = $fn($c);
        if ($err !== null) return array($err, array());
        write_guarded(content_file(), $c);
        foreach (array_keys(array_diff_key($before, upload_paths($c))) as $p) {
            if (preg_match(NA_UPLOAD_RE, $p)) @unlink(na('uploads') . '/' . basename($p));
        }
        return array(null, generate_public(na('root')));
    } catch (RuntimeException $e) {
        return array($e->getMessage(), array());
    } finally {
        lock_close($h);
    }
}

/* ---------- авторизация ---------- */

function load_auth()
{
    $a = read_guarded(auth_file());
    if (!$a || empty($a['hash'])) throw new RuntimeException('Пароль не настроен: запустите scripts/init-data.php.');
    return $a;
}

function client_ip() { return isset($_SERVER['REMOTE_ADDR']) ? (string)$_SERVER['REMOTE_ADDR'] : '0'; }

function attempts_prune($att, $now)
{
    $out = array();
    foreach ($att as $ip => $list) {
        $keep = array();
        foreach ((array)$list as $t) if ($now - (int)$t < NA_BAN_WINDOW) $keep[] = (int)$t;
        if ($keep) $out[$ip] = $keep;
    }
    return $out;
}
function rate_blocked($ip)
{
    $att = read_guarded(na('data') . '/attempts.php');
    $att = attempts_prune(is_array($att) ? $att : array(), time());
    return isset($att[$ip]) && count($att[$ip]) >= NA_BAN_LIMIT;
}
function rate_update($ip, $fail)
{
    $h = lock_open();
    try {
        $att = read_guarded(na('data') . '/attempts.php');
        $att = attempts_prune(is_array($att) ? $att : array(), time());
        if ($fail) $att[$ip][] = time(); else unset($att[$ip]);
        write_guarded(na('data') . '/attempts.php', $att ? $att : new stdClass(), true);
    } catch (RuntimeException $e) {
    } finally {
        lock_close($h);
    }
}

// Аварийный сброс: data/reset-admin.txt с новым паролем (от 12 символов), после применения файл удаляется.
function apply_reset()
{
    $f = na('data') . '/reset-admin.txt';
    if (!is_file($f)) return;
    $np = trim((string)@file_get_contents($f));
    if (ulen($np) < 12) return;
    $h = lock_open();
    try {
        $a = load_auth();
        $a['hash'] = password_hash($np, PASSWORD_DEFAULT);
        write_guarded(auth_file(), $a);
        @unlink($f);
    } catch (RuntimeException $e) {
    } finally {
        lock_close($h);
    }
}

function pw_fingerprint($hash) { return substr(hash('sha256', 'nart|' . $hash), 0, 24); }

/* ---------- валидация ---------- */

function ulen($s) { return function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : (int)preg_match_all('/./su', $s); }

function clean_str($v, $max, $multi)
{
    if (!is_string($v) || !preg_match('//u', $v)) return false;
    $v = str_replace(array("\r\n", "\r", "\t"), array("\n", "\n", ' '), $v);
    $v = $multi ? preg_replace('/[^\P{C}\n]+/u', '', $v) : preg_replace('/\s*\p{C}+\s*/u', ' ', $v);
    if ($v === null) return false;
    if ($multi) $v = preg_replace("/\n{3,}/", "\n\n", $v);
    $v = trim($v);
    return ulen($v) > $max ? false : $v;
}

function field($src, $key, $label, $max, $multi, $required, &$errs)
{
    $v = clean_str(isset($src[$key]) ? $src[$key] : '', $max, $multi);
    if ($v === false) { $errs[] = '«' . $label . '»: недопустимые символы или длина больше ' . $max . '.'; return ''; }
    if ($required && $v === '') $errs[] = '«' . $label . '»: заполните поле.';
    return $v;
}

function valid_url($u)
{
    if ($u === '' || strlen($u) > 300 || preg_match('/\s/', $u)) return false;
    if (!filter_var($u, FILTER_VALIDATE_URL)) return false;
    $p = parse_url($u);
    return $p && isset($p['scheme'], $p['host']) && in_array(strtolower($p['scheme']), array('http', 'https'), true);
}

function parse_tags($raw, &$errs)
{
    $out = array();
    foreach (explode(',', is_string($raw) ? $raw : '') as $t) {
        $t = clean_str($t, 40, false);
        if ($t === false) { $errs[] = '«Теги»: тег длиннее 40 символов или с недопустимыми символами.'; return array(); }
        if ($t !== '' && !in_array($t, $out, true)) $out[] = $t;
    }
    if (count($out) > 10) { $errs[] = '«Теги»: не более 10.'; return array_slice($out, 0, 10); }
    return $out;
}

function translit($s)
{
    $s = function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : $s;
    $map = array('а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'g', 'д' => 'd', 'е' => 'e', 'ё' => 'e', 'ж' => 'zh', 'з' => 'z', 'и' => 'i', 'й' => 'y', 'к' => 'k', 'л' => 'l', 'м' => 'm', 'н' => 'n', 'о' => 'o', 'п' => 'p', 'р' => 'r', 'с' => 's', 'т' => 't', 'у' => 'u', 'ф' => 'f', 'х' => 'h', 'ц' => 'ts', 'ч' => 'ch', 'ш' => 'sh', 'щ' => 'sch', 'ъ' => '', 'ы' => 'y', 'ь' => '', 'э' => 'e', 'ю' => 'yu', 'я' => 'ya');
    return strtr($s, $map);
}
function make_slug($title, $taken)
{
    $s = trim(preg_replace('/[^a-z0-9]+/', '-', translit($title)), '-');
    $s = trim(substr($s, 0, 50), '-');
    if ($s === '') $s = 'case';
    $id = $s;
    for ($i = 2; in_array($id, $taken, true); $i++) $id = $s . '-' . $i;
    return $id;
}

function normalize_domain($raw, &$err)
{
    $d = trim((string)$raw);
    $d = preg_replace('#^https?://#i', '', $d);
    $parts = preg_split('#[/?\#]#', $d, 2);
    $d = trim($parts[0], " .\t");
    $d = function_exists('mb_strtolower') ? mb_strtolower($d, 'UTF-8') : strtolower($d);
    if ($d === '') return 'localhost';
    if (preg_match('/[\s:@]/', $d)) { $err = 'Домен: укажите только имя хоста без порта и логина.'; return null; }
    if (preg_match('/[^\x20-\x7e]/', $d)) {
        if (!function_exists('idn_to_ascii')) { $err = 'Домен: введите кириллический домен в виде punycode (xn--...).'; return null; }
        $a = idn_to_ascii($d, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);
        if ($a === false || $a === '') { $err = 'Домен: некорректное международное имя.'; return null; }
        $d = $a;
    }
    if ($d === 'localhost') return $d;
    if (!preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{1,62}$/', $d)) {
        $err = 'Домен: некорректное имя хоста (пример: example.ru).';
        return null;
    }
    return $d;
}

function site_origin($domain)
{
    $domain = (string)$domain;
    return ($domain === '' || $domain === 'localhost') ? null : 'https://' . $domain;
}

/* ---------- изображения ---------- */

function bytes_ini($v)
{
    $v = trim((string)$v);
    if ($v === '-1') return -1;
    $n = (int)$v;
    switch (strtolower(substr($v, -1))) {
        case 'g': $n *= 1073741824; break;
        case 'm': $n *= 1048576; break;
        case 'k': $n *= 1024; break;
    }
    return $n;
}

/**
 * Принимает элемент $_FILES, перекодирует через GD (это убирает метаданные и любую "начинку"),
 * кладёт в uploads/ под случайным именем. '' — файл не выбран; иначе путь вида /uploads/... или RuntimeException.
 */
function process_upload($f, $stemPattern, $maxW)
{
    if ($f === null) return '';
    if (!is_array($f) || !isset($f['error']) || is_array($f['error'])) throw new RuntimeException('Некорректная загрузка файла.');
    if ($f['error'] === UPLOAD_ERR_NO_FILE) return '';
    if ($f['error'] === UPLOAD_ERR_INI_SIZE || $f['error'] === UPLOAD_ERR_FORM_SIZE) throw new RuntimeException('Файл больше 8 МБ.');
    if ($f['error'] !== UPLOAD_ERR_OK) throw new RuntimeException('Ошибка загрузки файла (код ' . (int)$f['error'] . ').');
    $tmp = $f['tmp_name'];
    if (!is_uploaded_file($tmp)) throw new RuntimeException('Некорректная загрузка файла.');
    $size = filesize($tmp);
    if ($size === false || $size < 1 || $size > NA_MAX_BYTES) throw new RuntimeException('Файл пустой или больше 8 МБ.');

    $info = @getimagesize($tmp);
    $types = array(IMAGETYPE_JPEG => 'image/jpeg', IMAGETYPE_PNG => 'image/png', IMAGETYPE_WEBP => 'image/webp');
    if (!$info || !isset($types[$info[2]])) throw new RuntimeException('Допустимы только изображения JPEG, PNG и WebP.');
    $mime = $types[$info[2]];
    if (function_exists('finfo_open')) {
        $fi = finfo_open(FILEINFO_MIME_TYPE);
        $real = $fi ? finfo_file($fi, $tmp) : $mime;
        if ($fi) finfo_close($fi);
        if ($real !== $mime) throw new RuntimeException('Содержимое файла не соответствует изображению.');
    }
    $w = (int)$info[0];
    $hgt = (int)$info[1];
    if ($w < 1 || $hgt < 1 || $hgt > 20000 || $w * $hgt > 50000000) throw new RuntimeException('Изображение слишком большое: высота до 20000 px, не более 50 Мпикс.');

    $tw = min($w, $maxW);
    $th = (int)max(1, round($hgt * $tw / $w));
    $need = $w * $hgt * 5 + $tw * $th * 4;
    $limit = bytes_ini(ini_get('memory_limit'));
    if ($limit !== -1 && $limit < 536870912) { @ini_set('memory_limit', '512M'); $limit = bytes_ini(ini_get('memory_limit')); }
    if ($limit !== -1 && $need + memory_get_usage() > $limit * 0.9) throw new RuntimeException('Изображение слишком большое для обработки на сервере, уменьшите разрешение.');

    $create = array(IMAGETYPE_JPEG => 'imagecreatefromjpeg', IMAGETYPE_PNG => 'imagecreatefrompng', IMAGETYPE_WEBP => 'imagecreatefromwebp');
    $fn = $create[$info[2]];
    if (!function_exists($fn)) throw new RuntimeException('На сервере не поддерживается этот формат изображений.');
    $im = @$fn($tmp);
    if (!$im) throw new RuntimeException('Не удалось прочитать изображение (повреждено или анимированный WebP).');
    if (!imageistruecolor($im)) imagepalettetotruecolor($im);

    if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
        $ex = @exif_read_data($tmp);
        $o = is_array($ex) && isset($ex['Orientation']) ? (int)$ex['Orientation'] : 1;
        $angle = $o === 3 ? 180 : ($o === 6 ? -90 : ($o === 8 ? 90 : 0));
        if ($angle) {
            $rot = imagerotate($im, $angle, 0);
            if ($rot) { imagedestroy($im); $im = $rot; $w = imagesx($im); $hgt = imagesy($im); $tw = min($w, $maxW); $th = (int)max(1, round($hgt * $tw / $w)); }
        }
    }
    if ($w > $maxW) {
        $dst = imagecreatetruecolor($tw, $th);
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
        imagecopyresampled($dst, $im, 0, 0, 0, 0, $tw, $th, $w, $hgt);
        imagedestroy($im);
        $im = $dst;
    }
    imagesavealpha($im, true);

    if (function_exists('imagewebp')) $ext = 'webp';
    else $ext = $info[2] === IMAGETYPE_JPEG ? 'jpg' : 'png';
    $dir = na('uploads');
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) { imagedestroy($im); throw new RuntimeException('Не удалось создать папку uploads.'); }
    $name = sprintf($stemPattern, bin2hex(random_bytes(6))) . '.' . $ext;
    $dest = $dir . '/' . $name;
    if ($ext === 'webp') $ok = @imagewebp($im, $dest, 82);
    elseif ($ext === 'jpg') $ok = @imagejpeg($im, $dest, 85);
    else $ok = @imagepng($im, $dest, 7);
    imagedestroy($im);
    if (!$ok || !is_file($dest) || filesize($dest) < 1) { @unlink($dest); throw new RuntimeException('Не удалось сохранить изображение (проверьте права на папку uploads).'); }
    @chmod($dest, 0644);
    return '/uploads/' . $name;
}

/* ---------- публикация ---------- */

/** Абсолютный URL загруженного изображения или null (на localhost всегда null). */
function abs_upload($origin, $path)
{
    return ($origin && preg_match(NA_UPLOAD_RE, (string)$path)) ? $origin . $path : null;
}

/** JSON для вставки внутрь <script>: < > & экранируются, поэтому </script> в данных невозможен. */
function ld_json($data)
{
    $j = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
    return $j === false ? '' : $j;
}

/** JSON-LD одним @graph. На localhost не выводится: адресов нет, а ссылки на localhost в разметке были бы мусором. */
function seo_jsonld($c, $origin, $img)
{
    if (!$origin) return '';
    $s = $c['settings'];
    $name = $c['hero']['title'] !== '' ? $c['hero']['title'] : $s['siteTitle'];
    $svc = array(
        '@type' => 'ProfessionalService',
        '@id' => $origin . '/#service',
        'name' => $name,
        'url' => $origin . '/',
        'description' => $s['siteDescription'],
        'areaServed' => 'RU',
    );
    if ($c['contact']['email'] !== '') $svc['email'] = $c['contact']['email'];
    if ($img) $svc['image'] = $img;
    $know = array();
    foreach ($c['competencies'] as $k) $know[] = $k['title'];
    if ($know) $svc['knowsAbout'] = $know;
    $graph = array($svc, array(
        '@type' => 'WebSite',
        '@id' => $origin . '/#website',
        'url' => $origin . '/',
        'name' => $name,
        'inLanguage' => 'ru-RU',
        'publisher' => array('@id' => $origin . '/#service'),
    ));
    $items = array();
    foreach ($c['cases'] as $cs) {
        if (empty($cs['visible'])) continue;
        $w = array('@type' => 'CreativeWork', 'name' => $cs['title'], 'url' => $cs['url'], 'description' => $cs['description']);
        $ci = abs_upload($origin, $cs['desktop']);
        if ($ci) $w['image'] = $ci;
        $items[] = array('@type' => 'ListItem', 'position' => count($items) + 1, 'item' => $w);
    }
    if ($items) {
        $graph[] = array('@type' => 'ItemList', '@id' => $origin . '/#works', 'name' => $c['casesTitle'], 'itemListElement' => $items);
    }
    return '<script type="application/ld+json">' . ld_json(array('@context' => 'https://schema.org', '@graph' => $graph)) . '</script>';
}

function seo_block($c)
{
    $s = $c['settings'];
    $origin = site_origin($s['domain']);
    $title = $s['siteTitle'] !== '' ? $s['siteTitle'] : $c['hero']['title'];
    $desc = $s['siteDescription'];
    $site = $c['hero']['title'] !== '' ? $c['hero']['title'] : $title;
    $img = abs_upload($origin, $s['ogImage']);
    $m = function ($attr, $name, $val) { return '<meta ' . $attr . '="' . $name . '" content="' . h($val) . '">'; };
    $l = array('<title>' . h($title) . '</title>');
    $l[] = $m('name', 'description', $desc);
    $l[] = $m('name', 'robots', $origin ? 'index, follow' : 'noindex, nofollow');
    if ($origin) $l[] = '<link rel="canonical" href="' . h($origin . '/') . '">';
    $l[] = $m('property', 'og:type', 'website');
    $l[] = $m('property', 'og:title', $title);
    $l[] = $m('property', 'og:description', $desc);
    if ($origin) $l[] = $m('property', 'og:url', $origin . '/');
    $l[] = $m('property', 'og:locale', 'ru_RU');
    $l[] = $m('property', 'og:site_name', $site);
    if ($img) {
        $l[] = $m('property', 'og:image', $img);
        $f = na('uploads') . substr($s['ogImage'], strlen('/uploads'));
        $dim = is_file($f) ? @getimagesize($f) : false;
        if ($dim && $dim[0] > 0 && $dim[1] > 0) {
            $l[] = $m('property', 'og:image:width', (string)$dim[0]);
            $l[] = $m('property', 'og:image:height', (string)$dim[1]);
        }
        $l[] = $m('property', 'og:image:alt', $site . ': ' . $c['hero']['positioning']);
    }
    $l[] = $m('name', 'twitter:card', $img ? 'summary_large_image' : 'summary');
    $l[] = $m('name', 'twitter:title', $title);
    $l[] = $m('name', 'twitter:description', $desc);
    if ($img) $l[] = $m('name', 'twitter:image', $img);
    $ld = seo_jsonld($c, $origin, $img);
    if ($ld !== '') $l[] = $ld;
    return implode("\n    ", $l);
}

function seo_host($url)
{
    $p = @parse_url($url, PHP_URL_HOST);
    return $p ? $p : $url;
}

/**
 * Статическая копия страницы для ботов и первого кадра. Разметка и классы повторяют src/App.tsx и src/Mockup.tsx:
 * при изменении React-вёрстки править здесь тоже. React создаётся через createRoot и просто заменяет содержимое #root.
 */
function seo_body($c)
{
    $e = $c['contact']['email'];
    $o = array('<div><div class="bg" aria-hidden="true"></div>');
    $o[] = '<header class="top"><a class="mark" href="#top" aria-label="NeyronArt, в начало">NeyronArt</a><nav aria-label="Основная навигация"><a href="#works">Работы</a><a href="#skills">Компетенции</a><a href="#contact">Связь</a></nav></header>';
    $o[] = '<main id="top"><section class="hero"><p class="eyebrow">' . h($c['hero']['eyebrow']) . '</p><h1>' . h($c['hero']['title']) . '</h1><p class="positioning">' . h($c['hero']['positioning']) . '</p><p class="lead">' . h($c['hero']['lead']) . '</p><a class="btn" href="#works">' . h($c['hero']['cta']) . '</a></section>';
    $o[] = '<section id="works" class="section"><h2 class="section-title"><span class="idx">01</span>' . h($c['casesTitle']) . '</h2><div class="cases">';
    $n = 0;
    foreach ($c['cases'] as $cs) {
        if (empty($cs['visible'])) continue;
        $tags = '';
        foreach ($cs['tags'] as $t) $tags .= '<li>' . h($t) . '</li>';
        $mock = '<div class="mock" tabindex="0" role="group" aria-label="' . h('Превью сайта ' . $cs['title'] . ': наведите курсор или нажмите, чтобы прокрутить страницу') . '"><div class="laptop"><div class="laptop-screen"><div class="bar"><span>' . h(seo_host($cs['url'])) . '</span></div><div class="shot"><img src="' . h($cs['desktop']) . '" alt="' . h('Скриншот десктопной версии сайта ' . $cs['title']) . '" loading="lazy" decoding="async"></div></div><div class="laptop-base"></div></div>';
        if ($cs['mobile'] !== '') $mock .= '<div class="phone"><div class="phone-notch"></div><div class="shot"><img src="' . h($cs['mobile']) . '" alt="' . h('Скриншот мобильной версии сайта ' . $cs['title']) . '" loading="lazy" decoding="async"></div></div>';
        $mock .= '</div>';
        $o[] = '<article class="case' . ($n % 2 ? ' flip' : '') . '"><div class="case-text"><p class="meta">' . sprintf('%02d', $n + 1) . ' / ' . h($cs['kind']) . '</p><h3>' . h($cs['title']) . '</h3><p>' . h($cs['description']) . '</p><ul class="tags">' . $tags . '</ul><a class="link" href="' . h($cs['url']) . '" target="_blank" rel="noopener noreferrer">Открыть сайт</a></div>' . $mock . '</article>';
        $n++;
    }
    $o[] = '</div></section><section id="skills" class="section"><h2 class="section-title"><span class="idx">02</span>' . h($c['competenciesTitle']) . '</h2><ul class="skills">';
    $k = 0;
    foreach ($c['competencies'] as $sk) {
        $k++;
        $o[] = '<li><span class="meta">' . sprintf('%02d', $k) . '</span><h3>' . h($sk['title']) . '</h3><p>' . h($sk['text']) . '</p></li>';
    }
    $o[] = '</ul></section><section id="contact" class="section contact"><h2 class="section-title"><span class="idx">03</span>' . h($c['contact']['title']) . '</h2><p class="contact-text">' . h($c['contact']['text']) . '</p><p class="email" id="email-text">' . h($e) . '</p><div class="actions"><a class="btn" href="mailto:' . h($e) . '">Написать на почту</a><button type="button" class="btn btn-ghost">Скопировать email</button></div></section></main>';
    $o[] = '<footer class="foot"><span class="mark">NeyronArt</span><span>' . gmdate('Y') . '. Персональные данные не собираются, cookie не используются.</span></footer></div>';
    return implode('', $o);
}

function robots_txt($origin)
{
    if (!$origin) return "User-agent: *\nDisallow: /\n";
    return "User-agent: *\nAllow: /\nDisallow: /admin\nDisallow: /data\nClean-param: utm_source&utm_medium&utm_campaign&utm_content&utm_term&yclid&fbclid /\n\nSitemap: " . $origin . "/sitemap.xml\n";
}

/** Пишет в корень сайта content.json, sitemap.xml, robots.txt, index.html. Возвращает список ошибок. */
function generate_public($root)
{
    $errs = array();
    $root = rtrim($root, '/\\');
    try {
        $c = load_content();
    } catch (RuntimeException $e) {
        return array($e->getMessage());
    }
    $pub = array(
        'settings' => $c['settings'],
        'hero' => $c['hero'],
        'casesTitle' => $c['casesTitle'],
        'cases' => array(),
        'competenciesTitle' => $c['competenciesTitle'],
        'competencies' => $c['competencies'],
        'contact' => $c['contact'],
    );
    foreach ($c['cases'] as $cs) {
        if (empty($cs['visible'])) continue;
        unset($cs['visible']);
        $pub['cases'][] = $cs;
    }
    $json = json_encode($pub, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) $errs[] = 'Не удалось сформировать content.json.';
    elseif (!atomic_write($root . '/content.json', $json)) $errs[] = 'Не удалось записать content.json.';

    $origin = site_origin($c['settings']['domain']);
    $loc = ($origin ? $origin : 'http://localhost') . '/';
    $sitemap = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n  <url><loc>" . h($loc) . '</loc><lastmod>' . gmdate('Y-m-d') . "</lastmod></url>\n</urlset>\n";
    if (!atomic_write($root . '/sitemap.xml', $sitemap)) $errs[] = 'Не удалось записать sitemap.xml.';
    if (!atomic_write($root . '/robots.txt', robots_txt($origin))) $errs[] = 'Не удалось записать robots.txt.';

    $tpl = @file_get_contents($root . '/index.template.html');
    if ($tpl === false) $errs[] = 'Не найден index.template.html: страница index.html не пересобрана.';
    elseif (substr_count($tpl, '<!--SEO_HEAD-->') !== 1 || substr_count($tpl, '<!--SEO_BODY-->') !== 1) $errs[] = 'В index.template.html должно быть по одному маркеру <!--SEO_HEAD--> и <!--SEO_BODY-->: загрузите актуальный index.template.html из release-update.zip.';
    elseif (!atomic_write($root . '/index.html', strtr($tpl, array('<!--SEO_HEAD-->' => seo_block($c), '<!--SEO_BODY-->' => seo_body($c))))) $errs[] = 'Не удалось записать index.html.';
    return $errs;
}
