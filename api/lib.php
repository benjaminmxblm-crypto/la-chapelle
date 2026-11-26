<?php
// Outils communs aux scripts du site (calendrier et formulaire). Ce fichier n'est pas accessible depuis le web (voir .htaccess).

function cfg(): array {
    static $c = null;
    if ($c === null) {
        $f = __DIR__ . '/config.php';
        if (!is_file($f)) { http_response_code(503); header('Content-Type: text/plain; charset=utf-8'); exit('config.php manquant'); }
        $c = require $f;
    }
    return $c;
}

function json_out($data, int $code = 200, int $maxAge = 0): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header($maxAge ? "Cache-Control: public, max-age=$maxAge" : 'Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function esc($s): string { return htmlspecialchars((string)($s ?? ''), ENT_QUOTES, 'UTF-8'); }
function is_date($s): bool { return is_string($s) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) && checkdate((int)substr($s, 5, 2), (int)substr($s, 8, 2), (int)substr($s, 0, 4)); }
function is_mail($s): bool { return is_string($s) && (bool)filter_var($s, FILTER_VALIDATE_EMAIL); }
function mail_list($v): array {
    $items = is_array($v) ? $v : explode(',', (string)$v);
    return array_values(array_filter(array_map('trim', $items), 'is_mail'));
}
function nights(string $a, string $b): int { return (int)round((strtotime($b . ' 12:00 UTC') - strtotime($a . ' 12:00 UTC')) / 86400); }
function clip($s, int $n): string { return mb_substr(trim((string)($s ?? '')), 0, $n); }

function long_date(string $iso, string $lang = 'fr'): string {
    $t = strtotime($iso . ' 12:00 UTC');
    $d = (int)gmdate('j', $t); $m = (int)gmdate('n', $t) - 1; $w = (int)gmdate('w', $t); $y = gmdate('Y', $t);
    if ($lang === 'en') {
        $W = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
        $M = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
        return "{$W[$w]} $d {$M[$m]} $y";
    }
    $W = ['dimanche', 'lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi'];
    $M = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
    return $W[$w] . ' ' . ($d === 1 ? '1er' : $d) . " {$M[$m]} $y";
}

$GLOBALS['http_diag'] = [];
function http_get(string $url): ?string {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0 Safari/537.36',
        CURLOPT_HTTPHEADER => ['Accept: text/calendar,text/plain,*/*', 'Accept-Language: fr-FR,fr;q=0.9'],
        CURLOPT_ENCODING => '',
    ]);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $GLOBALS['http_diag'][] = ['code' => $code, 'err' => curl_error($ch), 'len' => is_string($body) ? strlen($body) : 0, 'debut' => is_string($body) ? substr($body, 0, 60) : ''];
    curl_close($ch);
    return ($body !== false && $code >= 200 && $code < 300) ? $body : null;
}

// Lit les calendriers iCal et renvoie les séjours réservés [[arrivée, départ], …] (départ exclu).
function read_busy(array $urls): ?array {
    $busy = []; $ok = false;
    foreach ($urls as $url) {
        $text = http_get($url);
        if ($text === null) continue;
        $ok = true;
        $text = preg_replace('/\r?\n[ \t]/', '', $text);
        foreach (array_slice(explode('BEGIN:VEVENT', $text), 1) as $ev) {
            if (preg_match('/DTSTART[^:\r\n]*:(\d{8})/', $ev, $s) && preg_match('/DTEND[^:\r\n]*:(\d{8})/', $ev, $e)) {
                $iso = fn($v) => substr($v, 0, 4) . '-' . substr($v, 4, 2) . '-' . substr($v, 6, 2);
                $busy[] = [$iso($s[1]), $iso($e[1])];
            }
        }
    }
    return $ok ? $busy : null;
}

// Calendrier avec cache de 15 minutes (et ancienne version si Airbnb ne répond pas).
function dispo_endpoint(): void {
    $c = cfg();
    $urls = array_values(array_filter(array_map('trim', (array)($c['ical_urls'] ?? []))));
    if (!$urls) json_out(['error' => 'ical_urls manquant'], 503);
    $dir = __DIR__ . '/cache';
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $file = $dir . '/dispo.json';
    if (($_GET['k'] ?? '') === 'c86c69f4c4440c3266c28428') {
        $busy = read_busy($urls);
        json_out(['diag' => $GLOBALS['http_diag'], 'nb' => $busy === null ? null : count($busy), 'cache' => is_file($file) ? gmdate('c', filemtime($file)) : null, 'ecriture' => is_writable($dir)]);
    }
    if (is_file($file) && time() - filemtime($file) < 900) {
        header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: public, max-age=900');
        readfile($file); exit;
    }
    $busy = read_busy($urls);
    if ($busy === null) {
        if (is_file($file)) { header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store'); readfile($file); exit; }
        json_out(['error' => 'calendrier indisponible'], 502);
    }
    $json = json_encode(['busy' => $busy, 'updated' => gmdate('c')], JSON_UNESCAPED_SLASHES);
    @file_put_contents($file, $json, LOCK_EX);
    header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: public, max-age=900');
    echo $json; exit;
}

// Données envoyées par le formulaire : JSON (JavaScript) ou formulaire classique.
function read_request(): array {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') json_out(['success' => false, 'error' => 'méthode'], 405);
    $isJson = strpos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== false;
    if ($isJson) {
        $d = json_decode(file_get_contents('php://input') ?: '', true);
        if (!is_array($d)) json_out(['success' => false, 'error' => 'requête invalide'], 400);
    } else $d = $_POST;
    return [$d, $isJson];
}

function to_text(string $html): string {
    $t = preg_replace(['/<style[\s\S]*?<\/style>/', '/<\/(p|tr|div)>/', '/<br\s*\/?>/', '/<\/td><td[^>]*>/'], ['', "\n", "\n", ' : '], $html);
    $t = html_entity_decode(strip_tags($t), ENT_QUOTES, 'UTF-8');
    return implode("\n", array_filter(array_map('trim', explode("\n", $t)), 'strlen'));
}

function enc_header(string $s): string { return '=?UTF-8?B?' . base64_encode($s) . '?='; }
function addr_header(string $from): string {
    // « Nom <adresse> » -> nom encodé + adresse
    if (preg_match('/^\s*(.*?)\s*<([^>]+)>\s*$/', $from, $m)) return ($m[1] !== '' ? enc_header($m[1]) . ' ' : '') . '<' . $m[2] . '>';
    return $from;
}
function bare_addr(string $from): string { return preg_match('/<([^>]+)>/', $from, $m) ? $m[1] : trim($from); }

// Envoi d'un e-mail HTML : par Resend si une clé est configurée, sinon par le serveur d'e-mails de l'hébergement (OVH).
function send_mail(array $to, array $cc, string $replyTo, string $subject, string $html): bool {
    $c = cfg();
    $from = (string)($c['mail_from'] ?? '');
    $text = to_text($html);
    if (empty($c['resend_api_key']) && is_file(__DIR__ . '/cache/resend.key')) $c['resend_api_key'] = trim((string)file_get_contents(__DIR__ . '/cache/resend.key'));
    if (!empty($c['resend_api_key'])) {
        $payload = ['from' => $from, 'to' => $to, 'subject' => $subject, 'html' => $html, 'text' => $text];
        if ($cc) $payload['cc'] = $cc;
        if ($replyTo) $payload['reply_to'] = $replyTo;
        $ch = curl_init('https://api.resend.com/emails');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $c['resend_api_key'], 'Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode($payload)]);
        $res = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        @file_put_contents(__DIR__ . '/cache/mail.log', date('c') . " resend $code to=" . implode(',', $to) . ' subj=' . mb_substr($subject, 0, 60) . "\n", FILE_APPEND | LOCK_EX);
        if ($code >= 200 && $code < 300) return true;
        error_log("Resend $code: $res");
        return false;
    }
    $b = 'b' . bin2hex(random_bytes(8));
    $headers = ['MIME-Version: 1.0', 'From: ' . addr_header($from), 'Content-Type: multipart/alternative; boundary="' . $b . '"'];
    if ($cc) $headers[] = 'Cc: ' . implode(', ', $cc);
    if ($replyTo) $headers[] = 'Reply-To: ' . $replyTo;
    $body = "--$b\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($text))
          . "--$b\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($html))
          . "--$b--\r\n";
    $ok = @mail(implode(', ', $to), enc_header($subject), $body, implode("\r\n", $headers), '-f' . bare_addr($from));
    @file_put_contents(__DIR__ . '/cache/mail.log', date('c') . ' mail() ' . ($ok ? 'OK' : 'ECHEC') . ' to=' . implode(',', $to) . ' cc=' . implode(',', $cc) . ' subj=' . mb_substr($subject, 0, 60) . "\n", FILE_APPEND | LOCK_EX);
    if (!$ok) error_log('mail() a échoué');
    return $ok;
}

// ---------- Protection anti-robots du formulaire ----------
function secret_key(): string {
    $f = __DIR__ . '/cache/secret.key';
    if (!is_file($f)) { @file_put_contents($f, bin2hex(random_bytes(32)), LOCK_EX); @chmod($f, 0600); }
    return (string)@file_get_contents($f);
}
// Jeton remis à la page au chargement : prouve que le formulaire a été rempli depuis le site.
function form_token(): string { $t = (string)time(); return $t . '.' . hash_hmac('sha256', $t, secret_key()); }
function token_ok($tok): bool {
    if (!is_string($tok) || !preg_match('/^(\d{10})\.([a-f0-9]{64})$/', $tok, $m)) return false;
    if (!hash_equals(hash_hmac('sha256', $m[1], secret_key()), $m[2])) return false;
    $age = time() - (int)$m[1];
    return $age >= 2 && $age <= 3 * 3600;
}
// Au plus 5 demandes par heure et par adresse IP.
function rate_ok(int $max = 5): bool {
    $f = __DIR__ . '/cache/ratelimit.json';
    $ip = hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '') . secret_key());
    $now = time();
    $d = is_file($f) ? (json_decode((string)@file_get_contents($f), true) ?: []) : [];
    foreach ($d as $k => $times) { $d[$k] = array_values(array_filter((array)$times, fn($t) => $now - $t < 3600)); if (!$d[$k]) unset($d[$k]); }
    $ok = count($d[$ip] ?? []) < $max;
    if ($ok) $d[$ip][] = $now;
    @file_put_contents($f, json_encode($d), LOCK_EX);
    return $ok;
}
// Domaines que les voyageurs citent normalement (« trouvé sur Booking.com », « mon e-mail est …@gmail.com »).
const OK_DOMAINS = ['gmail.com', 'hotmail.com', 'hotmail.fr', 'outlook.com', 'outlook.fr', 'live.fr', 'live.com', 'yahoo.com', 'yahoo.fr',
    'orange.fr', 'free.fr', 'sfr.fr', 'laposte.net', 'wanadoo.fr', 'icloud.com', 'me.com', 'gmx.de', 'gmx.fr', 'web.de', 'proton.me', 'protonmail.com',
    'airbnb.fr', 'airbnb.com', 'booking.com', 'abritel.fr', 'gites-de-france.com', 'google.com', 'carcassonne.org'];
// Démarchage commercial (catalogues, SEO, « partenariats »…) : un voyageur n'écrit jamais ça.
const SPAM_WORDS = ['lachapelle-carcassonne', 'touristroam', 'catalogue of travel', 'travel catalog', 'no commission', 'zero commission',
    'sans commission', 'register yourself', 'send "yes"', 'envoyez « oui »', 'seo', 'backlink', 'guest post', 'first page of google',
    'première page de google', 'partnership', 'partenariat', 'listing your property', 'list your property', 'unsubscribe',
    'stop writing', 'crypto', 'bitcoin'];
// Contenu typique des robots et du démarchage : liens, noms de domaine, mots commerciaux, dates absurdes.
function looks_like_spam(array $fields, string $arr, string $dep, string $email = ''): bool {
    foreach ($fields as $v) {
        $v = mb_strtolower((string)$v);
        if (preg_match('~(https?:|://|www\.|\.workers\.dev|<a\s)~i', $v)) return true;
        foreach (SPAM_WORDS as $w) { if (preg_match('~(?<![a-z])' . preg_quote($w, '~') . '(?![a-z])~u', $v)) return true; }
        // nom de domaine écrit sans http (ex. « touristroam.com »)
        if (preg_match_all('~\b((?:[a-z0-9-]+\.)+(?:com|net|org|io|info|biz|site|online|xyz|top|shop|store|ro|ru|fr|eu))\b~u', $v, $m)) {
            foreach ($m[1] as $dom) { if (!in_array(preg_replace('~^.*?([a-z0-9-]+\.[a-z]+)$~', '$1', $dom), OK_DOMAINS, true) && !in_array($dom, OK_DOMAINS, true)) return true; }
        }
    }
    $edom = mb_strtolower(substr(strrchr($email, '@') ?: '', 1));
    foreach (['touristroam.com'] as $bad) { if ($edom === $bad || str_ends_with($edom, '.' . $bad)) return true; }
    $today = gmdate('Y-m-d');
    if ($arr < $today || $arr > gmdate('Y-m-d', strtotime('+2 years'))) return true;
    if (nights($arr, $dep) > 60) return true;
    return false;
}
function spam_log(string $why): void {
    @file_put_contents(__DIR__ . '/cache/spam.log', date('c') . " $why\n", FILE_APPEND | LOCK_EX);
}
