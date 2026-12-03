<?php
define('NART_ADMIN', true);
require __DIR__ . '/lib.php';
@ini_set('display_errors', '0');

$cfg = is_file(__DIR__ . '/config.php') ? include __DIR__ . '/config.php' : array();
na_init(dirname(__DIR__), is_array($cfg) ? $cfg : array());

$BASE = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/');
$TABS = array('cases' => 'Кейсы', 'texts' => 'Тексты', 'seo' => 'Домен и SEO', 'password' => 'Пароль');

/* ---------- заголовки и сессия ---------- */

function send_headers()
{
    header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'self'; frame-ancestors 'none'; form-action 'self'; base-uri 'none'");
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header('X-Robots-Tag: noindex, nofollow');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('Pragma: no-cache');
    header('Content-Type: text/html; charset=utf-8');
}

function start_session()
{
    global $BASE;
    $dir = na('data') . '/sessions';
    if (!is_dir($dir)) @mkdir($dir, 0700);
    if (is_dir($dir) && is_writable($dir)) {
        session_save_path($dir);
        if (mt_rand(1, 20) === 1) {
            foreach (glob($dir . '/sess_*') ?: array() as $f) if (filemtime($f) < time() - NA_IDLE * 2) @unlink($f);
        }
    }
    session_name('nart_sid');
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.gc_maxlifetime', (string)(NA_IDLE * 2));
    session_set_cookie_params(array('lifetime' => 0, 'path' => $BASE === '' ? '/' : $BASE . '/', 'secure' => is_https(), 'httponly' => true, 'samesite' => 'Strict'));
    session_start();
}

function csrf_token()
{
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}
function csrf_field() { return '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">'; }

function flash($type, $msg) { $_SESSION['flash'][] = array($type, $msg); }

function url($tab = null, $q = array())
{
    global $BASE;
    if ($tab !== null) $q = array_merge(array('tab' => $tab), $q);
    return $BASE . '/' . ($q ? '?' . http_build_query($q) : '');
}
function redirect($tab = null, $q = array())
{
    header('Location: ' . url($tab, $q), true, 303);
    exit;
}

function session_authed()
{
    if (empty($_SESSION['ok'])) return false;
    if (time() - (int)$_SESSION['last'] > NA_IDLE) {
        $_SESSION = array();
        session_regenerate_id(true);
        flash('err', 'Сеанс завершён из-за бездействия. Войдите снова.');
        return false;
    }
    try {
        $a = load_auth();
    } catch (RuntimeException $e) {
        return false;
    }
    if (!isset($_SESSION['fp']) || !hash_equals($_SESSION['fp'], pw_fingerprint($a['hash']))) {
        $_SESSION = array();
        session_regenerate_id(true);
        return false;
    }
    $_SESSION['last'] = time();
    return true;
}

function plain_screen($code, $title, $text)
{
    http_response_code($code);
    if ($code === 429) header('Retry-After: ' . NA_BAN_WINDOW);
    shell_open($title, false);
    echo '<main class="login"><section class="card"><h1 class="brand-title">' . h($title) . '</h1><p>' . h($text) . '</p><p><a class="btn" href="' . h(url()) . '">Назад</a></p></section></main>';
    shell_close();
    exit;
}

/* ---------- обработчики POST ---------- */

function post_str($k) { return isset($_POST[$k]) && is_string($_POST[$k]) ? $_POST[$k] : ''; }

// Введённые значения хранятся в сессии до следующего показа формы, чтобы не терять набранное при ошибке валидации.
function stash_old($key, $checkboxes = array())
{
    $d = array();
    foreach ($_POST as $k => $v) {
        if ($k === 'csrf' || $k === 'action' || stripos($k, 'password') !== false) continue;
        if (is_array($v)) { $d[$k] = array_map(function ($x) { return is_string($x) ? substr($x, 0, 5000) : ''; }, array_slice($v, 0, 30)); }
        elseif (is_string($v)) $d[$k] = substr($v, 0, 5000);
    }
    foreach ($checkboxes as $cb) if (!isset($d[$cb])) $d[$cb] = '';
    $_SESSION['old'] = array('key' => $key, 'data' => $d);
}

function report($res, $okMsg)
{
    list($err, $pubErrs) = $res;
    if ($err !== null) { flash('err', $err); return false; }
    flash('ok', $okMsg);
    foreach ($pubErrs as $e) flash('err', 'Данные сохранены, но публикация не завершена: ' . $e);
    return true;
}

function drop_files($paths) { foreach ($paths as $p) if ($p && preg_match(NA_UPLOAD_RE, $p)) @unlink(na('uploads') . '/' . basename($p)); }

function find_case($c, $id)
{
    foreach ($c['cases'] as $i => $cs) if ($cs['id'] === $id) return $i;
    return -1;
}

function act_login()
{
    $ip = client_ip();
    if (rate_blocked($ip)) plain_screen(429, 'Слишком много попыток', 'Вход временно заблокирован. Повторите через 15 минут.');
    apply_reset();
    try {
        $a = load_auth();
    } catch (RuntimeException $e) {
        plain_screen(500, 'Ошибка', $e->getMessage());
    }
    $pw = post_str('password');
    if (strlen($pw) > 1024) $pw = '';
    if ($pw === '' || !password_verify($pw, $a['hash'])) {
        rate_update($ip, true);
        usleep(600000);
        flash('err', 'Неверный пароль.');
        redirect();
    }
    rate_update($ip, false);
    session_regenerate_id(true);
    $_SESSION = array('ok' => true, 'last' => time(), 'fp' => pw_fingerprint($a['hash']), 'csrf' => bin2hex(random_bytes(32)));
    if (password_needs_rehash($a['hash'], PASSWORD_DEFAULT)) {
        $h = lock_open();
        try { $a['hash'] = password_hash($pw, PASSWORD_DEFAULT); write_guarded(auth_file(), $a); $_SESSION['fp'] = pw_fingerprint($a['hash']); } catch (RuntimeException $e) {} finally { lock_close($h); }
    }
    redirect('cases');
}

function act_logout()
{
    $_SESSION = array();
    session_destroy();
    session_start();
    session_regenerate_id(true);
    redirect();
}

function act_case_save()
{
    $id = post_str('id');
    $errs = array();
    $title = field($_POST, 'title', 'Название', 120, false, true, $errs);
    $kind = field($_POST, 'kind', 'Тип проекта', 160, false, false, $errs);
    $desc = field($_POST, 'description', 'Описание', 800, true, false, $errs);
    $tags = parse_tags(post_str('tags'), $errs);
    $url = field($_POST, 'url', 'Ссылка на сайт', 300, false, false, $errs);
    if ($url !== '' && !valid_url($url)) $errs[] = '«Ссылка на сайт»: допустим только корректный адрес http:// или https://.';
    $visible = !empty($_POST['visible']);

    $new = array('desktop' => '', 'mobile' => '');
    foreach (array('desktop' => 'Десктоп', 'mobile' => 'Мобильный') as $k => $label) {
        try {
            $new[$k] = process_upload(isset($_FILES[$k]) ? $_FILES[$k] : null, 'case-%s-' . $k, 2400);
        } catch (RuntimeException $e) {
            $errs[] = 'Скриншот «' . $label . '»: ' . $e->getMessage();
        }
    }
    $back = $id === '' ? array('new' => 1) : array('edit' => $id);
    if ($errs) {
        drop_files($new);
        foreach ($errs as $e) flash('err', $e);
        stash_old('case:' . $id, array('visible'));
        redirect('cases', $back);
    }

    $res = mutate_content(function (&$c) use ($id, $title, $kind, $desc, $tags, $url, $visible, $new) {
        if ($id === '') {
            $cs = array('id' => make_slug($title, array_column($c['cases'], 'id')), 'desktop' => '', 'mobile' => '');
            $i = count($c['cases']);
        } else {
            $i = find_case($c, $id);
            if ($i < 0) return 'Кейс не найден.';
            $cs = $c['cases'][$i];
        }
        foreach (array('desktop', 'mobile') as $k) if ($new[$k] !== '') $cs[$k] = $new[$k];
        if ($visible && $cs['desktop'] === '') return 'Чтобы показать кейс на сайте, загрузите десктопный скриншот.';
        $cs = array('id' => $cs['id'], 'title' => $title, 'kind' => $kind, 'description' => $desc, 'tags' => $tags, 'url' => $url, 'desktop' => $cs['desktop'], 'mobile' => $cs['mobile'], 'visible' => $visible);
        $c['cases'][$i] = $cs;
        return null;
    });
    if (!report($res, 'Кейс сохранён.')) {
        drop_files($new);
        stash_old('case:' . $id, array('visible'));
        redirect('cases', $back);
    }
    redirect('cases');
}

function act_case_op($op)
{
    $id = post_str('id');
    $dir = post_str('dir') === 'up' ? -1 : 1;
    $res = mutate_content(function (&$c) use ($op, $id, $dir) {
        $i = find_case($c, $id);
        if ($i < 0) return 'Кейс не найден.';
        if ($op === 'move') {
            $j = $i + $dir;
            if ($j < 0 || $j >= count($c['cases'])) return null;
            $t = $c['cases'][$i]; $c['cases'][$i] = $c['cases'][$j]; $c['cases'][$j] = $t;
        } elseif ($op === 'toggle') {
            if (empty($c['cases'][$i]['visible']) && $c['cases'][$i]['desktop'] === '') return 'Для показа нужен десктопный скриншот.';
            $c['cases'][$i]['visible'] = empty($c['cases'][$i]['visible']);
        } else {
            array_splice($c['cases'], $i, 1);
        }
        return null;
    });
    report($res, $op === 'delete' ? 'Кейс удалён.' : 'Изменения сохранены.');
    redirect('cases');
}

function act_texts_save()
{
    $e = array();
    $hero = array(
        'eyebrow' => field($_POST, 'hero_eyebrow', 'Hero: метка', 60, false, false, $e),
        'title' => field($_POST, 'hero_title', 'Hero: заголовок', 120, false, true, $e),
        'positioning' => field($_POST, 'hero_positioning', 'Hero: позиционирование', 300, true, false, $e),
        'lead' => field($_POST, 'hero_lead', 'Hero: вводный текст', 600, true, false, $e),
        'cta' => field($_POST, 'hero_cta', 'Hero: текст кнопки', 60, false, false, $e),
    );
    $casesTitle = field($_POST, 'casesTitle', 'Заголовок раздела кейсов', 120, false, false, $e);
    $compTitle = field($_POST, 'competenciesTitle', 'Заголовок раздела компетенций', 120, false, false, $e);
    $contact = array(
        'title' => field($_POST, 'contact_title', 'Контакты: заголовок', 120, false, false, $e),
        'text' => field($_POST, 'contact_text', 'Контакты: текст', 600, true, false, $e),
        'email' => field($_POST, 'contact_email', 'Контакты: email', 120, false, true, $e),
    );
    if ($contact['email'] !== '' && !filter_var($contact['email'], FILTER_VALIDATE_EMAIL)) $e[] = '«Контакты: email»: некорректный адрес.';

    $comps = array();
    $ts = isset($_POST['comp_title']) && is_array($_POST['comp_title']) ? array_values($_POST['comp_title']) : array();
    $xs = isset($_POST['comp_text']) && is_array($_POST['comp_text']) ? array_values($_POST['comp_text']) : array();
    for ($i = 0; $i < count($ts); $i++) {
        $n = $i + 1;
        $t = clean_str($ts[$i], 120, false);
        $x = clean_str(isset($xs[$i]) ? $xs[$i] : '', 600, true);
        if ($t === false || $x === false) { $e[] = 'Компетенция ' . $n . ': недопустимые символы или слишком длинный текст.'; continue; }
        if ($t === '' && $x === '') continue;
        if ($t === '' || $x === '') { $e[] = 'Компетенция ' . $n . ': заполните и заголовок, и текст.'; continue; }
        $comps[] = array('title' => $t, 'text' => $x);
    }
    if (count($comps) > 12) $e[] = 'Компетенций не больше 12.';
    if ($e) {
        foreach ($e as $m) flash('err', $m);
        stash_old('texts');
        redirect('texts');
    }
    $res = mutate_content(function (&$c) use ($hero, $casesTitle, $compTitle, $contact, $comps) {
        $c['hero'] = $hero; $c['casesTitle'] = $casesTitle; $c['competenciesTitle'] = $compTitle;
        $c['contact'] = $contact; $c['competencies'] = $comps;
        return null;
    });
    if (!report($res, 'Тексты сохранены.')) stash_old('texts');
    redirect('texts');
}

function act_seo_save()
{
    $e = array();
    $domain = normalize_domain(post_str('domain'), $derr);
    if ($domain === null) $e[] = $derr;
    $title = field($_POST, 'siteTitle', 'Заголовок сайта (title)', 120, false, true, $e);
    $desc = field($_POST, 'siteDescription', 'Описание сайта (description)', 320, true, false, $e);
    $og = '';
    try {
        $og = process_upload(isset($_FILES['ogImage']) ? $_FILES['ogImage'] : null, 'og-%s', 1600);
    } catch (RuntimeException $x) {
        $e[] = 'OG-изображение: ' . $x->getMessage();
    }
    if ($e) {
        drop_files(array($og));
        foreach ($e as $m) flash('err', $m);
        stash_old('seo', array('remove_og'));
        redirect('seo');
    }
    $remove = !empty($_POST['remove_og']);
    $res = mutate_content(function (&$c) use ($domain, $title, $desc, $og, $remove) {
        $c['settings']['domain'] = $domain;
        $c['settings']['siteTitle'] = $title;
        $c['settings']['siteDescription'] = $desc;
        if ($og !== '') $c['settings']['ogImage'] = $og;
        elseif ($remove) $c['settings']['ogImage'] = '';
        return null;
    });
    if (!report($res, 'Настройки домена и SEO сохранены.')) { drop_files(array($og)); stash_old('seo', array('remove_og')); }
    redirect('seo');
}

function act_rebuild()
{
    $h = lock_open();
    $errs = generate_public(na('root'));
    lock_close($h);
    if ($errs) foreach ($errs as $m) flash('err', $m);
    else flash('ok', 'Страница и служебные файлы пересобраны.');
    redirect('seo');
}

function act_password()
{
    $ip = client_ip();
    if (rate_blocked($ip)) plain_screen(429, 'Слишком много попыток', 'Операция временно заблокирована. Повторите через 15 минут.');
    $cur = post_str('current');
    $new = post_str('new');
    $rep = post_str('repeat');
    try {
        $a = load_auth();
    } catch (RuntimeException $e) {
        flash('err', $e->getMessage());
        redirect('password');
    }
    if (strlen($cur) > 1024 || !password_verify($cur, $a['hash'])) {
        rate_update($ip, true);
        usleep(600000);
        flash('err', 'Текущий пароль указан неверно.');
        redirect('password');
    }
    if (ulen($new) < 12 || strlen($new) > 1024) flash('err', 'Новый пароль: от 12 символов.');
    elseif ($new !== $rep) flash('err', 'Новый пароль и повтор не совпадают.');
    elseif ($new === $cur) flash('err', 'Новый пароль должен отличаться от текущего.');
    else {
        $h = lock_open();
        try {
            $a = load_auth();
            $a['hash'] = password_hash($new, PASSWORD_DEFAULT);
            write_guarded(auth_file(), $a);
            session_regenerate_id(true);
            $_SESSION['fp'] = pw_fingerprint($a['hash']);
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
            flash('ok', 'Пароль изменён.');
        } catch (RuntimeException $e) {
            flash('err', $e->getMessage());
        } finally {
            lock_close($h);
        }
    }
    redirect('password');
}

/* ---------- разметка ---------- */

function shell_open($title, $authed, $tab = '')
{
    global $BASE, $TABS;
    $v = function ($f) { $p = __DIR__ . '/' . $f; return is_file($p) ? '?v=' . filemtime($p) : ''; };
    echo '<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex, nofollow"><title>' . h($title) . ' — NeyronArt</title>'
        . '<link rel="stylesheet" href="/fonts/fonts.css"><link rel="stylesheet" href="' . h($BASE) . '/admin.css' . $v('admin.css') . '">'
        . '<script src="' . h($BASE) . '/admin.js' . $v('admin.js') . '" defer></script></head><body>';
    if (!$authed) return;
    echo '<header class="top"><div class="wrap top-in"><div class="brand">NeyronArt <span class="mono">админка</span></div><div class="top-actions">'
        . '<a class="btn btn-ghost" href="/" target="_blank" rel="noopener">Открыть сайт</a>'
        . '<form method="post" action="' . h(url()) . '">' . csrf_field() . '<input type="hidden" name="action" value="logout"><button class="btn btn-ghost" type="submit">Выйти</button></form>'
        . '</div></div></header><div class="wrap"><nav class="tabs" aria-label="Разделы">';
    foreach ($TABS as $k => $label) echo '<a class="tab' . ($k === $tab ? ' is-active' : '') . '" href="' . h(url($k)) . '"' . ($k === $tab ? ' aria-current="page"' : '') . '>' . h($label) . '</a>';
    echo '</nav>';
    echo '<main>';
    foreach (isset($_SESSION['flash']) ? $_SESSION['flash'] : array() as $f) echo '<div class="flash ' . ($f[0] === 'ok' ? 'ok' : 'err') . '" role="status">' . h($f[1]) . '</div>';
    unset($_SESSION['flash']);
}
function shell_close($authed = false) { echo $authed ? '</main></div></body></html>' : '</body></html>'; }

function old_for($key)
{
    $o = isset($_SESSION['old']) ? $_SESSION['old'] : null;
    unset($_SESSION['old']);
    return ($o && $o['key'] === $key) ? $o['data'] : array();
}

function f_text($name, $label, $val, $max, $opt = array())
{
    $type = isset($opt['type']) ? $opt['type'] : 'text';
    echo '<label class="field' . (!empty($opt['wide']) ? ' wide' : '') . '"><span class="lbl">' . h($label) . '</span>'
        . '<input type="' . h($type) . '" name="' . h($name) . '" value="' . h($val) . '" maxlength="' . (int)$max . '"'
        . (isset($opt['ph']) ? ' placeholder="' . h($opt['ph']) . '"' : '') . (isset($opt['ac']) ? ' autocomplete="' . h($opt['ac']) . '"' : '') . '>'
        . (isset($opt['hint']) ? '<span class="hint">' . h($opt['hint']) . '</span>' : '') . '</label>';
}
function f_area($name, $label, $val, $max, $rows = 3)
{
    echo '<label class="field wide"><span class="lbl">' . h($label) . '</span><textarea name="' . h($name) . '" rows="' . (int)$rows . '" maxlength="' . (int)$max . '">' . h($val) . '</textarea></label>';
}
function f_file($name, $label, $current, $variant)
{
    echo '<div class="field"><span class="lbl">' . h($label) . '</span><div class="preview ' . h($variant) . '" data-preview-box>';
    echo $current ? '<img src="' . h($current) . '" alt="Текущий скриншот: ' . h($label) . '" data-preview-img>' : '<span class="muted" data-preview-empty>Не загружено</span><img src="data:," alt="" hidden data-preview-img>';
    echo '</div><input type="file" name="' . h($name) . '" accept="image/jpeg,image/png,image/webp" data-preview data-max="' . NA_MAX_BYTES . '"><span class="hint">JPEG, PNG или WebP до 8 МБ. Будет преобразован в WebP.</span></div>';
}
function f_form_open($action, $multipart = false)
{
    echo '<form method="post" action="' . h(url()) . '"' . ($multipart ? ' enctype="multipart/form-data"' : '') . ' class="form">' . csrf_field() . '<input type="hidden" name="action" value="' . h($action) . '">';
}
function mini_form($action, $id, $label, $extra = array(), $cls = 'btn btn-sm', $confirm = '')
{
    echo '<form method="post" action="' . h(url()) . '"' . ($confirm !== '' ? ' data-confirm="' . h($confirm) . '"' : '') . '>' . csrf_field()
        . '<input type="hidden" name="action" value="' . h($action) . '"><input type="hidden" name="id" value="' . h($id) . '">';
    foreach ($extra as $k => $v) echo '<input type="hidden" name="' . h($k) . '" value="' . h($v) . '">';
    echo '<button class="' . h($cls) . '" type="submit">' . h($label) . '</button></form>';
}

/* ---------- экраны ---------- */

function view_login()
{
    shell_open('Вход', false);
    echo '<main class="login"><section class="card"><div class="brand brand-lg">NeyronArt <span class="mono">админка</span></div>';
    foreach (isset($_SESSION['flash']) ? $_SESSION['flash'] : array() as $f) echo '<div class="flash ' . ($f[0] === 'ok' ? 'ok' : 'err') . '" role="status">' . h($f[1]) . '</div>';
    unset($_SESSION['flash']);
    f_form_open('login');
    echo '<label class="field"><span class="lbl">Пароль</span><input type="password" name="password" autocomplete="current-password" required autofocus></label>'
        . '<button class="btn btn-primary" type="submit">Войти</button></form></section></main>';
    shell_close();
}

function view_cases($c)
{
    $edit = isset($_GET['edit']) && is_string($_GET['edit']) ? $_GET['edit'] : null;
    $isNew = isset($_GET['new']);
    if ($edit !== null || $isNew) return view_case_form($c, $edit);
    shell_open('Кейсы', true, 'cases');
    echo '<section class="card"><div class="card-head"><h1>Кейсы</h1><a class="btn btn-primary" href="' . h(url('cases', array('new' => 1))) . '">Добавить кейс</a></div>';
    if (!$c['cases']) echo '<p class="muted">Кейсов пока нет.</p>';
    $n = count($c['cases']);
    foreach ($c['cases'] as $i => $cs) {
        $vis = !empty($cs['visible']);
        echo '<article class="case"><div class="thumb">' . ($cs['desktop'] && preg_match(NA_UPLOAD_RE, $cs['desktop']) ? '<img src="' . h($cs['desktop']) . '" alt="" loading="lazy">' : '<span class="muted">Нет</span>') . '</div>'
            . '<div class="case-info"><h2>' . h($cs['title']) . '</h2><p class="muted">' . h($cs['kind']) . '</p><span class="badge ' . ($vis ? 'on' : 'off') . '">' . ($vis ? 'Показан' : 'Скрыт') . '</span></div>'
            . '<div class="case-actions">';
        if ($i > 0) mini_form('case_move', $cs['id'], 'Вверх', array('dir' => 'up'));
        if ($i < $n - 1) mini_form('case_move', $cs['id'], 'Вниз', array('dir' => 'down'));
        mini_form('case_toggle', $cs['id'], $vis ? 'Скрыть' : 'Показать');
        echo '<a class="btn btn-sm" href="' . h(url('cases', array('edit' => $cs['id']))) . '">Редактировать</a>';
        mini_form('case_delete', $cs['id'], 'Удалить', array(), 'btn btn-sm btn-danger', 'Удалить кейс «' . $cs['title'] . '»? Действие необратимо.');
        echo '</div></article>';
    }
    echo '</section>';
    shell_close(true);
}

function view_case_form($c, $id)
{
    $cs = null;
    if ($id !== null) {
        $i = find_case($c, $id);
        if ($i < 0) { flash('err', 'Кейс не найден.'); redirect('cases'); }
        $cs = $c['cases'][$i];
    }
    $v = array_merge(array(
        'title' => $cs ? $cs['title'] : '', 'kind' => $cs ? $cs['kind'] : '', 'description' => $cs ? $cs['description'] : '',
        'tags' => $cs ? implode(', ', (array)$cs['tags']) : '', 'url' => $cs ? $cs['url'] : '', 'visible' => $cs ? ($cs['visible'] ? '1' : '') : '1',
    ), old_for('case:' . ($id === null ? '' : $id)));
    shell_open($cs ? 'Редактирование кейса' : 'Новый кейс', true, 'cases');
    echo '<section class="card"><div class="card-head"><h1>' . ($cs ? 'Редактирование кейса' : 'Новый кейс') . '</h1><a class="btn btn-ghost" href="' . h(url('cases')) . '">К списку</a></div>';
    f_form_open('case_save', true);
    echo '<input type="hidden" name="id" value="' . h($cs ? $cs['id'] : '') . '"><div class="grid">';
    f_text('title', 'Название', $v['title'], 120);
    f_text('kind', 'Тип проекта', $v['kind'], 160, array('ph' => 'Например: корпоративный сайт'));
    f_area('description', 'Описание', $v['description'], 800, 5);
    f_text('tags', 'Теги через запятую', $v['tags'], 400, array('ph' => 'React, PHP, Админка'));
    f_text('url', 'Ссылка на сайт', $v['url'], 300, array('type' => 'url', 'ph' => 'https://example.ru'));
    f_file('desktop', 'Скриншот «Десктоп»', $cs ? $cs['desktop'] : '', 'desktop');
    f_file('mobile', 'Скриншот «Мобильный»', $cs ? $cs['mobile'] : '', 'mobile');
    echo '<label class="check wide"><input type="checkbox" name="visible" value="1"' . ($v['visible'] ? ' checked' : '') . '><span>Показывать на сайте</span></label></div>'
        . '<div class="actions"><button class="btn btn-primary" type="submit">Сохранить</button><a class="btn btn-ghost" href="' . h(url('cases')) . '">Отмена</a></div></form></section>';
    shell_close(true);
}

function comp_block($t, $x)
{
    echo '<div class="comp" data-comp><div class="comp-head"><span class="mono" data-comp-num></span><div class="comp-tools">'
        . '<button class="btn btn-sm" type="button" data-comp-act="up">Вверх</button><button class="btn btn-sm" type="button" data-comp-act="down">Вниз</button>'
        . '<button class="btn btn-sm btn-danger" type="button" data-comp-act="del">Удалить</button></div></div>'
        . '<label class="field"><span class="lbl">Заголовок</span><input type="text" name="comp_title[]" value="' . h($t) . '" maxlength="120"></label>'
        . '<label class="field"><span class="lbl">Текст</span><textarea name="comp_text[]" rows="3" maxlength="600">' . h($x) . '</textarea></label></div>';
}

function view_texts($c)
{
    $d = array(
        'hero_eyebrow' => $c['hero']['eyebrow'], 'hero_title' => $c['hero']['title'], 'hero_positioning' => $c['hero']['positioning'],
        'hero_lead' => $c['hero']['lead'], 'hero_cta' => $c['hero']['cta'], 'casesTitle' => $c['casesTitle'], 'competenciesTitle' => $c['competenciesTitle'],
        'contact_title' => $c['contact']['title'], 'contact_text' => $c['contact']['text'], 'contact_email' => $c['contact']['email'],
        'comp_title' => array_column($c['competencies'], 'title'), 'comp_text' => array_column($c['competencies'], 'text'),
    );
    $v = array_merge($d, old_for('texts'));
    shell_open('Тексты', true, 'texts');
    f_form_open('texts_save');
    echo '<section class="card"><h2 class="sec">Hero</h2><div class="grid">';
    f_text('hero_eyebrow', 'Метка над заголовком', $v['hero_eyebrow'], 60);
    f_text('hero_title', 'Заголовок', $v['hero_title'], 120);
    f_area('hero_positioning', 'Позиционирование', $v['hero_positioning'], 300, 2);
    f_area('hero_lead', 'Вводный текст', $v['hero_lead'], 600, 3);
    f_text('hero_cta', 'Текст кнопки', $v['hero_cta'], 60);
    echo '</div></section><section class="card"><h2 class="sec">Заголовки разделов</h2><div class="grid">';
    f_text('casesTitle', 'Раздел кейсов', $v['casesTitle'], 120);
    f_text('competenciesTitle', 'Раздел компетенций', $v['competenciesTitle'], 120);
    echo '</div></section><section class="card"><h2 class="sec">Компетенции</h2><div class="comps" data-comps>';
    $ts = (array)$v['comp_title'];
    $xs = (array)$v['comp_text'];
    foreach ($ts as $i => $t) comp_block($t, isset($xs[$i]) ? $xs[$i] : '');
    echo '</div><template id="comp-tpl">';
    comp_block('', '');
    echo '</template><button class="btn" type="button" data-comp-add>Добавить блок</button></section>'
        . '<section class="card"><h2 class="sec">Контакты</h2><div class="grid">';
    f_text('contact_title', 'Заголовок', $v['contact_title'], 120);
    f_text('contact_email', 'Email', $v['contact_email'], 120, array('type' => 'email', 'ac' => 'off'));
    f_area('contact_text', 'Текст', $v['contact_text'], 600, 3);
    echo '</div></section><div class="actions sticky"><button class="btn btn-primary" type="submit">Сохранить тексты</button></div></form>';
    shell_close(true);
}

function view_seo($c)
{
    $s = $c['settings'];
    $v = array_merge(array('domain' => $s['domain'], 'siteTitle' => $s['siteTitle'], 'siteDescription' => $s['siteDescription'], 'remove_og' => ''), old_for('seo'));
    $origin = site_origin($s['domain']);
    shell_open('Домен и SEO', true, 'seo');
    echo '<section class="card"><h1>Домен и SEO</h1>';
    f_form_open('seo_save', true);
    echo '<div class="grid">';
    f_text('domain', 'Боевой домен', $v['domain'], 253, array('ph' => 'example.ru', 'hint' => 'Хост без http:// и слэшей. По умолчанию localhost: страница закрыта от индексации. При смене домена автоматически обновятся canonical, sitemap.xml, OpenGraph и robots.txt.', 'wide' => true));
    f_text('siteTitle', 'Заголовок сайта (title)', $v['siteTitle'], 120, array('wide' => true));
    f_area('siteDescription', 'Описание сайта (description)', $v['siteDescription'], 320, 3);
    echo '<div class="field wide"><span class="lbl">OG-изображение</span><div class="preview og" data-preview-box>';
    echo $s['ogImage'] && preg_match(NA_UPLOAD_RE, $s['ogImage']) ? '<img src="' . h($s['ogImage']) . '" alt="Текущее OG-изображение" data-preview-img>' : '<span class="muted" data-preview-empty>Не загружено</span><img src="data:," alt="" hidden data-preview-img>';
    echo '</div><input type="file" name="ogImage" accept="image/jpeg,image/png,image/webp" data-preview data-max="' . NA_MAX_BYTES . '"><span class="hint">Рекомендуемый размер 1200x630 px. JPEG, PNG или WebP до 8 МБ.</span>'
        . '<label class="check"><input type="checkbox" name="remove_og" value="1"' . ($v['remove_og'] ? ' checked' : '') . '><span>Удалить текущее изображение</span></label></div></div>'
        . '<div class="actions"><button class="btn btn-primary" type="submit">Сохранить</button></div></form></section>';
    echo '<section class="card"><h2 class="sec">Публикация</h2><dl class="kv">'
        . '<dt class="mono">Canonical</dt><dd>' . ($origin ? h($origin . '/') : '<span class="muted">не выводится (домен localhost)</span>') . '</dd>'
        . '<dt class="mono">Индексация</dt><dd>' . ($origin ? 'index, follow' : 'noindex, nofollow') . '</dd>'
        . '<dt class="mono">Файлы</dt><dd><a href="/sitemap.xml" target="_blank" rel="noopener">sitemap.xml</a>, <a href="/robots.txt" target="_blank" rel="noopener">robots.txt</a></dd></dl>';
    f_form_open('rebuild');
    echo '<button class="btn" type="submit">Пересобрать страницу</button></form></section>';
    shell_close(true);
}

function view_password()
{
    shell_open('Пароль', true, 'password');
    echo '<section class="card narrow"><h1>Смена пароля</h1>';
    f_form_open('password');
    echo '<div class="grid one">';
    f_text('current', 'Текущий пароль', '', 1024, array('type' => 'password', 'ac' => 'current-password'));
    f_text('new', 'Новый пароль (от 12 символов)', '', 1024, array('type' => 'password', 'ac' => 'new-password'));
    f_text('repeat', 'Повтор нового пароля', '', 1024, array('type' => 'password', 'ac' => 'new-password'));
    echo '</div><div class="actions"><button class="btn btn-primary" type="submit">Сменить пароль</button></div></form></section>';
    shell_close(true);
}

/* ---------- маршрутизация ---------- */

send_headers();
if (!is_file(auth_file()) || !is_file(content_file())) {
    http_response_code(500);
    echo 'Админка не инициализирована: запустите scripts/init-data.php.';
    exit;
}
start_session();
$authed = session_authed();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $given = post_str('csrf');
    if (empty($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $given)) {
        plain_screen(403, 'Запрос отклонён', 'Сессия устарела или токен безопасности неверен. Обновите страницу и повторите действие.');
    }
    $action = post_str('action');
    if (!$authed) {
        if ($action === 'login') act_login();
        redirect();
    }
    try {
        switch ($action) {
            case 'logout': act_logout(); break;
            case 'case_save': act_case_save(); break;
            case 'case_move': act_case_op('move'); break;
            case 'case_toggle': act_case_op('toggle'); break;
            case 'case_delete': act_case_op('delete'); break;
            case 'texts_save': act_texts_save(); break;
            case 'seo_save': act_seo_save(); break;
            case 'rebuild': act_rebuild(); break;
            case 'password': act_password(); break;
        }
    } catch (Throwable $e) {
        error_log('nart-admin: ' . $e->getMessage());
        flash('err', 'Внутренняя ошибка сервера. Данные не изменены.');
    }
    redirect(isset($TABS[post_str('tab')]) ? post_str('tab') : 'cases');
}

if (!$authed) { view_login(); exit; }

try {
    $c = load_content();
} catch (RuntimeException $e) {
    plain_screen(500, 'Ошибка данных', $e->getMessage());
}
$tab = isset($_GET['tab']) && is_string($_GET['tab']) && isset($TABS[$_GET['tab']]) ? $_GET['tab'] : 'cases';
switch ($tab) {
    case 'texts': view_texts($c); break;
    case 'seo': view_seo($c); break;
    case 'password': view_password(); break;
    default: view_cases($c);
}
