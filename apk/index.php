<?php
declare(strict_types=1);

/* ===== PROTEÇÃO ANTI-IFRAME (feita no PHP, não no HTML) ===== */
// Bloqueia acesso direto — só carrega dentro de iframe
$referer = $_SERVER['HTTP_REFERER'] ?? '';
$allowed_hosts = ['playmoz.xyz','golplay.site', 'www.playmoz.xyz'];
$is_from_allowed = false;
foreach ($allowed_hosts as $h) {
    if (stripos($referer, $h) !== false) { $is_from_allowed = true; break; }
}
// Se quiser testar localhost, adicione 'localhost' à lista acima ou comente o bloco abaixo:
if (!$is_from_allowed && ($_SERVER['HTTP_HOST'] ?? '') !== 'localhost' && ($_SERVER['HTTP_HOST'] ?? '') !== 'localhost:8080') {
    header('Location: https://playmoz.xyz', true, 302);
    exit;
}

/* ===== INICIALIZAÇÃO SEGURA ===== */
session_start();
ini_set('display_errors', '0');
ini_set('html_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);
if (!ob_get_level()) ob_start();

/* ===== CONFIGURAÇÕES ===== */
const ADMIN_WHATSAPP = '258855641710'; // Seu número (formato internacional, sem +)
const WHATSAPP_DISPLAY = '+258 85 564 1710';
const API_BASE = 'https://mgeb.lat/player_api.php';
const API_USER = 'Feljo';
const API_PASS = '22109f3c5de3aa6c';
const CACHE_DIR = __DIR__ . '/.cinevs-cache';
const CACHE_TTL = 240;
const CATALOG_FILE = __DIR__ . '/r.json';
const DB_FILE = __DIR__ . '/.cinevs-db.json';
const APP_UA = 'Mozilla/5.0 (Linux; Android 10; Mobile) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Mobile Safari/537.36 ShortPlay/5.0';
const FREE_EPISODES = 15;

$categories = [
    '21511728' => 'Lançamentos',
    '22684705' => 'Séries Dubladas',
    '21089634' => 'Histórias da Ásia',
    '25271815' => 'Gênero Masculino',
    '22114813' => 'Lobisomem & Vampiro',
    '23445999' => 'Amor à Primeira Vista',
    '21447172' => 'Identidade Escondida'
];

/* ===== CSRF TOKEN ===== */
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf_token = $_SESSION['csrf_token'];

/* ===== HELPERS ===== */
function json_out($data, int $status=200): void {
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false) { $status = 500; $json = '{"error":"Falha JSON."}'; }
    while (ob_get_level() > 0) @ob_end_clean();
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    echo $json; exit;
}
function h($value): string { return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function clean_id($value): string { return preg_match('/^\d{1,12}$/', (string)$value) ? (string)$value : ''; }
function cover_url($cover): string {
    $cover = trim((string)$cover);
    if ($cover === '') return '';
    if (strpos($cover, '//') === 0) return 'https:' . $cover;
    if (preg_match('~^https?://~i', $cover)) return $cover;
    return 'https://mgeb.lat/' . ltrim($cover, '/');
}

/* ===== BANCO DE DADOS JSON ===== */
function db_load(): array {
    if (!is_file(DB_FILE)) return ['vip_keys' => [], 'sessions' => []];
    $raw = @file_get_contents(DB_FILE);
    if (!is_string($raw) || $raw === '') return ['vip_keys' => [], 'sessions' => []];
    $data = json_decode($raw, true);
    if (!is_array($data)) return ['vip_keys' => [], 'sessions' => []];
    if (!isset($data['vip_keys'])) $data['vip_keys'] = [];
    if (!isset($data['sessions'])) $data['sessions'] = [];
    return $data;
}
function db_save(array $data): bool {
    return @file_put_contents(DB_FILE, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX) !== false;
}
function client_ip(): string {
    return $_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
}
function current_device_id(): string {
    if (!empty($_COOKIE['sp_device'])) {
        $d = preg_replace('/[^a-f0-9]/i', '', (string)$_COOKIE['sp_device']);
        if (strlen($d) === 32) return $d;
    }
    $d = bin2hex(random_bytes(16));
    setcookie('sp_device', $d, time() + (86400 * 3650), '/', '', isset($_SERVER['HTTPS']), true);
    $_COOKIE['sp_device'] = $d;
    return $d;
}

/* ===== SESSÃO VIP ===== */
function vip_status(): array {
    $device = current_device_id();
    $db = db_load();
    if (!isset($db['sessions'][$device])) return ['active' => false, 'expires' => 0, 'key' => null];
    $s = $db['sessions'][$device];
    $exp = (int)($s['expires'] ?? 0);
    if ($exp > time()) return ['active' => true, 'expires' => $exp, 'key' => $s['key'] ?? null];
    unset($db['sessions'][$device]);
    db_save($db);
    return ['active' => false, 'expires' => 0, 'key' => null];
}
function vip_activate(string $key): array {
    $key = strtoupper(preg_replace('/[^A-Z0-9]/i', '', $key));
    if (strlen($key) !== 12) return ['error' => 'A chave deve ter 12 caracteres alfanuméricos.'];
    $db = db_load();
    if (!isset($db['vip_keys'][$key])) return ['error' => 'Chave inválida ou inexistente.'];
    $k = $db['vip_keys'][$key];
    if (!empty($k['used_by'])) return ['error' => 'Esta chave já foi utilizada.'];
    if (($k['expires'] ?? 0) > 0 && (int)$k['expires'] < time()) return ['error' => 'Esta chave expirou.'];
    $days = max(1, (int)($k['days'] ?? 30));
    $exp = time() + ($days * 86400);
    $device = current_device_id();
    $db['vip_keys'][$key]['used_by'] = $device;
    $db['vip_keys'][$key]['used_at'] = time();
    $db['sessions'][$device] = [
        'key' => $key, 'expires' => $exp, 'days' => $days,
        'activated_at' => time(), 'ip' => client_ip()
    ];
    if (!db_save($db)) return ['error' => 'Falha ao gravar. Tente novamente.'];
    return ['success' => true, 'expires' => $exp, 'days' => $days];
}

/* ===== AÇÕES POST ===== */
if (isset($_POST['action'])) {
    $action = $_POST['action'];
    if ($action === 'activate_vip') {
        $res = vip_activate(trim((string)($_POST['key'] ?? '')));
        if (isset($res['error'])) json_out($res, 400);
        json_out($res);
    }
    if ($action === 'vip_status') json_out(vip_status());
    if ($action === 'sync_history') {
        $sid = clean_id($_POST['id'] ?? '');
        if ($sid) {
            $_SESSION['history'] = $_SESSION['history'] ?? [];
            $_SESSION['history'][$sid] = time();
            arsort($_SESSION['history']);
            $_SESSION['history'] = array_slice($_SESSION['history'], 0, 50, true);
        }
        json_out(['success' => true]);
    }
}

/* ===== PROXY API ===== */
if (isset($_GET['api'])) {
    try {
        $seriesId = clean_id($_GET['id'] ?? '');
        if ($seriesId === '') json_out(['error' => 'ID inválido.'], 400);
        $catalogItem = find_series($seriesId);
        if (!$catalogItem) json_out(['error' => 'Série não encontrada.'], 404);
        $vip = vip_status();
        $isVip = $vip['active'];
        $data = api_get($seriesId);
        if (isset($data['_error'])) json_out(['error' => (string)$data['_error']], 502);
        $episodes = [];
        foreach (flatten_episodes($data) as $episode) {
            $episodeInfo = (isset($episode['info']) && is_array($episode['info'])) ? $episode['info'] : [];
            $sources = (isset($episode['sources']) && is_array($episode['sources'])) ? $episode['sources'] : [];
            $stream = '';
            foreach ($sources as $source) {
                if (is_array($source) && isset($source['url']) && is_string($source['url']) && trim($source['url']) !== '') {
                    $stream = trim($source['url']); break;
                }
            }
            if ($stream === '' && isset($episode['direct_source']) && is_string($episode['direct_source'])) $stream = trim($episode['direct_source']);
            if ($stream !== '' && !preg_match('~^https?://~i', $stream)) $stream = '';
            $epNumber = (int)($episode['episode_num'] ?? 0);
            $locked = ($epNumber > FREE_EPISODES && !$isVip);
            if ($locked) $stream = '';
            $episodes[] = [
                'id' => (string)($episode['id'] ?? ''),
                'title' => (string)($episode['title'] ?? $episodeInfo['name'] ?? 'Episódio'),
                'number' => $epNumber,
                'season' => (string)($episode['_season'] ?? '1'),
                'image' => cover_url($episodeInfo['still_path'] ?? $episodeInfo['movie_image'] ?? ''),
                'stream' => $stream,
                'is_locked' => $locked
            ];
        }
        $apiInfo = (isset($data['info']) && is_array($data['info'])) ? $data['info'] : [];
        json_out([
            'name' => (string)($apiInfo['name'] ?? $catalogItem['name'] ?? ''),
            'cover' => cover_url($apiInfo['cover'] ?? $catalogItem['cover'] ?? ''),
            'plot' => (string)($apiInfo['plot'] ?? $apiInfo['description'] ?? $catalogItem['plot'] ?? $catalogItem['description'] ?? ''),
            'seasons' => (isset($data['seasons']) && is_array($data['seasons'])) ? $data['seasons'] : [],
            'episodes' => $episodes, 'is_vip' => $isVip,
            'free_limit' => FREE_EPISODES, 'vip_expires' => $vip['expires']
        ]);
    } catch (Throwable $e) {
        error_log('API Exception: ' . $e->getMessage());
        json_out(['error' => 'Erro interno.'], 500);
    }
}

function catalog(): array {
    if (!is_file(CATALOG_FILE)) return [];
    $raw = @file_get_contents(CATALOG_FILE);
    if (!is_string($raw) || $raw === '') return [];
    $data = json_decode($raw, true);
    return (json_last_error() === JSON_ERROR_NONE && is_array($data)) ? $data : [];
}
function find_series(string $id): ?array {
    static $cache = null;
    if ($cache === null) $cache = catalog();
    foreach ($cache as $item) {
        if (is_array($item) && (string)($item['series_id'] ?? '') === $id) return $item;
    }
    return null;
}
function api_get(string $seriesId): array {
    if (!is_dir(CACHE_DIR)) @mkdir(CACHE_DIR, 0755, true);
    $cacheFile = CACHE_DIR . '/series_' . $seriesId . '.json';
    if (is_file($cacheFile)) {
        $age = time() - (int)@filemtime($cacheFile);
        if ($age >= 0 && $age < CACHE_TTL) {
            $cached = json_decode(@file_get_contents($cacheFile), true);
            if (is_array($cached) && isset($cached['episodes'])) return $cached;
        }
    }
    if (!function_exists('curl_init')) return ['_error' => 'cURL indisponível.'];
    $url = API_BASE . '?' . http_build_query([
        'username' => API_USER, 'password' => API_PASS,
        'action' => 'get_series_info', 'series_id' => $seriesId
    ]);
    $ch = @curl_init($url);
    @curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 4,
        CURLOPT_CONNECTTIMEOUT => 12, CURLOPT_TIMEOUT => 25, CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_USERAGENT => APP_UA,
        CURLOPT_HTTPHEADER => ['Accept: application/json']
    ]);
    $body = @curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    @curl_close($ch);
    if (!is_string($body) || $code < 200 || $code >= 300) return ['_error' => 'Servidor indisponível.'];
    $data = json_decode($body, true);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($data)) return ['_error' => 'Erro ao processar.'];
    if (is_dir(CACHE_DIR) && is_writable(CACHE_DIR)) @file_put_contents($cacheFile, $body, LOCK_EX);
    return $data;
}
function flatten_episodes(array $info): array {
    $result = [];
    foreach (($info['episodes'] ?? []) as $k => $eps) {
        if (!is_array($eps)) continue;
        foreach ($eps as $e) {
            if (!is_array($e)) continue;
            $e['_season'] = (string)($e['season'] ?? $k);
            $result[] = $e;
        }
    }
    usort($result, fn($a,$b) => ((int)($a['_season']??0) <=> (int)($b['_season']??0)) ?: ((int)($a['episode_num']??0) <=> (int)($b['episode_num']??0)));
    return $result;
}

/* ===== ROTEAMENTO ===== */
$items = catalog();
$page = (string)($_GET['page'] ?? 'home');
$id = clean_id($_GET['id'] ?? '');
$selected = $id ? find_series($id) : null;
if (!in_array($page, ['home', 'history', 'search', 'player', 'account'], true)) $page = 'home';
if ($page === 'player' && !$selected) $page = 'home';

$vip = vip_status();
$is_vip = $vip['active'];
$vip_expires = $vip['expires'];

$user_history_ids = [];
if (!empty($_SESSION['history']) && is_array($_SESSION['history'])) {
    $hist = $_SESSION['history'];
    arsort($hist);
    foreach ($hist as $sid => $ts) $user_history_ids[] = ['id' => (string)$sid, 'time' => (int)$ts];
}

function icon(string $name): string {
    $paths = [
        'home' => '<path d="m3 10 9-7 9 7v10a1 1 0 0 1-1 1h-5v-7H9v7H4a1 1 0 0 1-1-1z"/>',
        'history' => '<path d="M3 12a9 9 0 1 0 2.6-6.4L3 8"/><path d="M3 3v5h5M12 7v5l3 2"/>',
        'search' => '<circle cx="10.8" cy="10.8" r="7.2"/><path d="m16.2 16.2 4.3 4.3"/>',
        'account' => '<circle cx="12" cy="8" r="4"/><path d="M4 20c0-4 3.6-7 8-7s8 3 8 7"/>',
        'back' => '<path d="m15 18-6-6 6-6"/>',
        'play' => '<path d="m8 5 11 7-11 7z" fill="currentColor" stroke="none"/>',
        'close' => '<path d="m18 6-12 12M6 6l12 12"/>',
        'grid' => '<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/>',
        'refresh' => '<path d="M21 12a9 9 0 1 1-9-9c2.52 0 4.93 1 6.74 2.74L21 8"/><path d="M21 3v5h-5"/>',
        'lock' => '<rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect><path d="M7 11V7a5 5 0 0 1 10 0v4"></path>',
        'popcorn' => '<path d="M12 2C9 2 7 4 7 7h10c0-3-2-5-5-5zm-5 5a3 3 0 0 0-3 3v1h16v-1a3 3 0 0 0-3-3H7zm-3 5v8a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-8H4z"/>',
        'cinema' => '<rect x="2" y="4" width="20" height="16" rx="2"/><path d="M7 4v16M17 4v16M2 9h5M2 15h5M17 9h5M17 15h5"/>',
        'key' => '<circle cx="8" cy="15" r="4"/><path d="m10.85 12.15 8.4-8.4M18 5l2 2M15 8l2 2"/>',
        'crown' => '<path d="M3 7l4 4 5-7 5 7 4-4-2 12H5L3 7z" fill="currentColor" stroke="none"/><circle cx="12" cy="17" r="1.5" fill="#000" stroke="none"/>',
        'shield' => '<path d="M12 2 4 5v6c0 5 3.5 9.5 8 11 4.5-1.5 8-6 8-11V5l-8-3z"/>',
        'check' => '<path d="M20 6 9 17l-5-5"/>',
        'whatsapp' => '<path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347m-5.421 7.403h-.004a9.87 9.87 0 01-5.031-1.378l-.361-.214-3.741.982.998-3.648-.235-.374a9.86 9.86 0 01-1.51-5.26c.001-5.45 4.436-9.884 9.888-9.884 2.64 0 5.122 1.03 6.988 2.898a9.825 9.825 0 012.893 6.994c-.003 5.45-4.437 9.884-9.885 9.884m8.413-18.297A11.815 11.815 0 0012.05 0C5.495 0 .16 5.335.157 11.892c0 2.096.547 4.142 1.588 5.945L.057 24l6.305-1.654a11.882 11.882 0 005.683 1.448h.005c6.554 0 11.89-5.335 11.893-11.893a11.821 11.821 0 00-3.48-8.413z"/>'
    ];
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'.$paths[$name].'</svg>';
}
function whatsapp_icon(string $cls = ''): string {
    return '<svg class="'.$cls.'" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347m-5.421 7.403h-.004a9.87 9.87 0 01-5.031-1.378l-.361-.214-3.741.982.998-3.648-.235-.374a9.86 9.86 0 01-1.51-5.26c.001-5.45 4.436-9.884 9.888-9.884 2.64 0 5.122 1.03 6.988 2.898a9.825 9.825 0 012.893 6.994c-.003 5.45-4.437 9.884-9.885 9.884m8.413-18.297A11.815 11.815 0 0012.05 0C5.495 0 .16 5.335.157 11.892c0 2.096.547 4.142 1.588 5.945L.057 24l6.305-1.654a11.882 11.882 0 005.683 1.448h.005c6.554 0 11.89-5.335 11.893-11.893a11.821 11.821 0 00-3.48-8.413z"/></svg>';
}
function vip_icon(): string {
    return '<svg viewBox="0 0 32 32" fill="none" aria-hidden="true"><defs><linearGradient id="vipGrad" x1="0" y1="0" x2="0" y2="1"><stop offset="0%" stop-color="#ffe066"/><stop offset="50%" stop-color="#ffb800"/><stop offset="100%" stop-color="#ff8c00"/></linearGradient></defs><path d="M4 9l6 5 6-9 6 9 6-5-2.5 15h-19L4 9z" fill="url(#vipGrad)" stroke="#c47f00" stroke-width="0.8"/><circle cx="16" cy="20.5" r="1.8" fill="#7a4a00"/><path d="M8 11l-1.5 2.5M24 11l1.5 2.5" stroke="#fff8d6" stroke-width="1" stroke-linecap="round"/></svg>';
}
function card_html(array $item): string {
    $sid = h($item['series_id'] ?? '');
    $name = h($item['name'] ?? 'Sem título');
    $cover = h(cover_url($item['cover'] ?? ''));
    $genre = h($item['genre'] ?? 'Reel');
    $cat = h($item['category_id'] ?? '');
    return '<a class="reel-card" href="?page=player&id='.$sid.'" data-name="'.$name.'" data-category="'.$cat.'"><div class="poster skeleton"><img loading="lazy" src="'.$cover.'" alt="'.$name.'" onload="this.parentElement.classList.remove(\'skeleton\');this.style.opacity=1" onerror="this.style.opacity=.12;this.parentElement.classList.remove(\'skeleton\')"><span class="poster-play">'.icon('play').'</span></div><div class="reel-name">'.$name.'</div><div class="reel-meta">'.$genre.'</div></a>';
}
$carouselItems = $items;
shuffle($carouselItems);
$carouselItems = array_slice($carouselItems, 0, 5);
?>
<!doctype html>
<html lang="pt">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="theme-color" content="#08090d">
<meta name="robots" content="noindex, nofollow, noarchive">
<title>Short Play</title>
<link rel="icon" type="image/svg+xml" href="/icon.svg">
<style>
:root{color-scheme:dark;--bg:#07080c;--line:rgba(255,255,255,.09);--muted:#9b9eaa;--blue:#2452f0;--white:#f7f8fc;--gold:#ffb800;--gold-2:#ffd84d;--purple:#6a3cff;--green:#25D366;--green-2:#128C7E}
*{box-sizing:border-box}html,body{margin:0;padding:0;background:var(--bg);color:var(--white);font:14px/1.45 Inter,system-ui,-apple-system,"Segoe UI",sans-serif;min-height:100dvh}body{background:radial-gradient(ellipse at 50% -18%,#1b2440 0,transparent 45%),var(--bg)}button,input,select{font:inherit}button{color:inherit;border:0;cursor:pointer}a{color:inherit;text-decoration:none}
@keyframes fadeUp{from{opacity:0;transform:translateY(15px)}to{opacity:1;transform:translateY(0)}}.fade-up{animation:fadeUp .5s ease forwards}
.skeleton{position:relative;overflow:hidden;background-color:#171922!important}.skeleton::after{content:"";position:absolute;top:0;left:-100%;width:100%;height:100%;background:linear-gradient(90deg,transparent,rgba(255,255,255,.08),transparent);animation:shimmer 1.5s infinite}@keyframes shimmer{100%{left:100%}}
.empty{text-align:center;padding:40px 20px;color:var(--muted);font-size:13px}

/* APP */
.app{max-width:560px;margin:auto;min-height:100dvh;position:relative;padding-bottom:calc(92px + env(safe-area-inset-bottom))}
.topbar{height:60px;display:flex;align-items:center;justify-content:space-between;padding:0 17px;position:sticky;top:0;z-index:12;background:rgba(8,9,13,.76);backdrop-filter:blur(24px);border-bottom:1px solid var(--line)}
.brand{font-size:20px;font-weight:900;letter-spacing:-.7px;display:flex;align-items:center;gap:6px}.brand svg{width:24px;height:24px;color:var(--gold)}.brand span{color:#91a6ff}
.top-action{width:38px;height:38px;border-radius:13px;background:rgba(255,255,255,.075);display:grid;place-items:center;transition:.2s;position:relative}.top-action:hover{background:rgba(255,255,255,.15)}.top-action svg{width:21px;height:21px}
.top-action.vip-active{background:linear-gradient(135deg,rgba(255,184,0,.25),rgba(255,140,0,.15));border:1px solid rgba(255,184,0,.5);box-shadow:0 0 12px rgba(255,184,0,.3)}
.top-action.vip-active svg{width:22px;height:22px}
main{padding:14px 15px 24px}
.hero-carousel{height:220px;position:relative;overflow:hidden;border-radius:22px;border:1px solid rgba(255,255,255,.1);background:#0a0b10;box-shadow:0 20px 50px rgba(0,0,0,.6);margin-bottom:24px}
.hero-slide{position:absolute;inset:0;opacity:0;pointer-events:none;transition:opacity .7s ease}.hero-slide.active{opacity:1;pointer-events:auto}
.hero-slide img{width:100%;height:100%;object-fit:cover;filter:brightness(.6)}.hero-slide:after{content:"";position:absolute;inset:0;background:linear-gradient(90deg,rgba(0,0,0,.85),rgba(0,0,0,.2) 85%),linear-gradient(0deg,rgba(7,8,12,.9),transparent 65%)}
.hero-copy{position:absolute;z-index:2;left:18px;right:20px;bottom:20px}
.hero-kicker{font-size:9px;font-weight:900;letter-spacing:1.7px;color:#aebcff;text-transform:uppercase}
.hero-copy h2{font-size:22px;line-height:1.15;margin:5px 0 12px;max-width:85%;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;font-weight:850}
.hero-cta{display:inline-flex;align-items:center;gap:7px;background:linear-gradient(135deg,var(--blue),var(--purple));padding:10px 18px;border-radius:12px;font-size:11px;font-weight:800;box-shadow:0 6px 20px rgba(36,82,240,.5);border:1px solid rgba(255,255,255,.2)}
.hero-cta svg{width:14px;height:14px;fill:white;stroke:none}
.hero-dots{position:absolute;z-index:3;right:14px;top:14px;display:flex;gap:5px}.hero-dot{width:6px;height:6px;border-radius:10px;background:#ffffff50;transition:.3s}.hero-dot.active{width:18px;background:white}
.section{margin:20px 0 23px}.section-head{display:flex;align-items:center;justify-content:space-between;margin:0 2px 11px}.section-head h2{font-size:16px;margin:0;font-weight:850;letter-spacing:-.3px}.section-head a{color:#969baa;font-size:11px}
.reel-rail{display:flex;gap:10px;overflow-x:auto;overflow-y:hidden;padding:1px 1px 7px;scroll-snap-type:x mandatory;scrollbar-width:none}.reel-rail::-webkit-scrollbar{display:none}.reel-rail .reel-card{flex:0 0 112px;scroll-snap-align:start}
.reel-card{min-width:0;display:block;transition:transform .2s}.reel-card:hover{transform:scale(1.02)}
.poster{aspect-ratio:3/4.15;border-radius:12px;overflow:hidden;position:relative;background:linear-gradient(135deg,#242938,#11131a);border:1px solid rgba(255,255,255,.09);box-shadow:0 7px 18px #0005}
.poster img{width:100%;height:100%;object-fit:cover;display:block;opacity:0;transition:opacity .4s}
.poster:after{content:"";position:absolute;inset:48% 0 0;background:linear-gradient(transparent,rgba(0,0,0,.3))}
.poster-play{position:absolute;z-index:2;right:7px;bottom:7px;width:27px;height:27px;border-radius:50%;display:grid;place-items:center;background:rgba(0,0,0,.56);backdrop-filter:blur(8px)}.poster-play svg{width:14px;height:14px;fill:white;stroke:none}
.reel-name{font-size:11px;font-weight:760;line-height:1.25;margin:7px 1px 3px;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;min-height:27px}
.reel-meta{font-size:9px;color:var(--muted);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;margin-left:1px}
.searchbox{display:flex;align-items:center;gap:10px;border:1px solid var(--line);background:rgba(255,255,255,.07);border-radius:15px;padding:0 14px;height:48px;margin:8px 0 17px}.searchbox svg{width:19px;height:19px;stroke:#aab0c0}.searchbox input{background:none;border:0;outline:0;color:white;width:100%;font-size:14px}
.search-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:15px 9px}
.welcome{margin:8px 0 16px}.eyebrow{font-size:10px;font-weight:800;letter-spacing:1.4px;text-transform:uppercase;color:#8f9bd1}.welcome h1{font-size:24px;font-weight:900;letter-spacing:-.6px;margin:4px 0}.welcome p{color:var(--muted);font-size:12px;margin:0}
.floating-nav{position:fixed;z-index:25;bottom:calc(12px + env(safe-area-inset-bottom));left:50%;transform:translateX(-50%);width:min(280px,calc(100% - 42px));height:60px;padding:7px 10px;display:grid;grid-template-columns:repeat(4,1fr);align-items:center;background:rgba(28,30,39,.85);border:1px solid rgba(255,255,255,.15);border-radius:22px;box-shadow:0 12px 36px #0009,inset 0 1px rgba(255,255,255,.1);backdrop-filter:blur(26px)}
.nav-item{height:44px;width:100%;display:grid;place-items:center;color:#858b9a;border-radius:15px;position:relative;transition:.2s}.nav-item svg{width:22px;height:22px}.nav-item.active{color:#fff;background:rgba(66,100,255,.24)}.nav-item.active:after{content:"";position:absolute;bottom:1px;width:4px;height:4px;border-radius:50%;background:#8da5ff}

/* ===== PÁGINA CONTA (REDESENHADA) ===== */
.account-page{padding-bottom:40px}
.account-hero{position:relative;text-align:center;padding:32px 20px 24px;background:linear-gradient(180deg,rgba(255,184,0,.08) 0%,transparent 100%);border-radius:0 0 28px 28px;margin-bottom:20px;overflow:hidden}
.account-hero::before{content:"";position:absolute;top:-40%;left:-20%;width:140%;height:140%;background:radial-gradient(circle at 50% 30%,rgba(255,184,0,.12),transparent 60%);pointer-events:none}
.account-hero::after{content:"";position:absolute;top:0;left:0;right:0;height:1px;background:linear-gradient(90deg,transparent,rgba(255,184,0,.5),transparent)}
.account-avatar{width:96px;height:96px;border-radius:50%;background:linear-gradient(145deg,#1c1e26,#0e0f14);border:3px solid rgba(255,255,255,.08);display:grid;place-items:center;margin:0 auto 16px;position:relative;color:#5a5f70;box-shadow:0 10px 30px rgba(0,0,0,.5)}
.account-avatar svg{width:48px;height:48px}
.account-avatar.vip{border-color:rgba(255,184,0,.6);box-shadow:0 0 0 4px rgba(255,184,0,.12),0 10px 30px rgba(255,184,0,.3)}
.account-avatar .vip-crown{position:absolute;bottom:-6px;right:-6px;width:36px;height:36px;background:linear-gradient(135deg,#ffe066,#ffb800 60%,#ff8c00);border-radius:50%;display:grid;place-items:center;border:3px solid #0e0f14;box-shadow:0 4px 16px rgba(255,184,0,.6);animation:pulse 2.5s ease-in-out infinite}
.account-avatar .vip-crown svg{width:20px;height:20px}
@keyframes pulse{0%,100%{transform:scale(1);box-shadow:0 4px 16px rgba(255,184,0,.6)}50%{transform:scale(1.08);box-shadow:0 4px 24px rgba(255,184,0,.9)}}
.account-title{font-size:24px;font-weight:900;letter-spacing:-.6px;margin:0 0 4px}
.account-subtitle{font-size:12px;color:var(--muted);margin:0 0 18px}
.account-device{display:inline-flex;align-items:center;gap:6px;background:rgba(255,255,255,.05);border:1px solid var(--line);border-radius:10px;padding:6px 12px;font-size:10.5px;color:#8f93a3;font-family:ui-monospace,monospace;max-width:100%}
.account-device svg{width:12px;height:12px;flex:none;stroke:#6b7183}
.account-device span{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.status-badge{display:inline-flex;align-items:center;gap:6px;padding:6px 14px;border-radius:20px;font-size:11px;font-weight:800;text-transform:uppercase;letter-spacing:.8px;margin-top:16px}
.status-badge.free{background:rgba(255,255,255,.08);color:#c8cad4;border:1px solid var(--line)}
.status-badge.vip{background:linear-gradient(135deg,#ffe066,#ffb800);color:#3a2200;box-shadow:0 4px 16px rgba(255,184,0,.4)}
.status-badge svg{width:14px;height:14px}

.account-card{background:rgba(255,255,255,.03);border:1px solid var(--line);border-radius:20px;padding:20px;margin-bottom:14px;position:relative;overflow:hidden}
.account-card.vip-glow{border-color:rgba(255,184,0,.3);background:linear-gradient(135deg,rgba(255,184,0,.06),rgba(255,140,0,.02))}
.account-card.vip-glow::before{content:"";position:absolute;top:-50%;right:-20%;width:200px;height:200px;background:radial-gradient(circle,rgba(255,184,0,.15),transparent 70%);pointer-events:none}
.card-header{display:flex;align-items:center;gap:10px;margin-bottom:14px;position:relative;z-index:1}
.card-icon{width:36px;height:36px;border-radius:11px;display:grid;place-items:center;background:rgba(255,184,0,.12);border:1px solid rgba(255,184,0,.25);color:var(--gold-2);flex:none}
.card-icon.green{background:rgba(37,211,102,.12);border-color:rgba(37,211,102,.3);color:var(--green)}
.card-icon svg{width:18px;height:18px}
.card-title{font-size:15px;font-weight:850;margin:0;letter-spacing:-.2px}
.card-desc{font-size:11.5px;color:#8f93a3;margin:6px 0 14px;line-height:1.5}

.key-field{display:flex;align-items:center;background:rgba(0,0,0,.35);border:1.5px solid rgba(255,184,0,.22);border-radius:14px;padding:0 14px;transition:.25s;height:52px;position:relative;z-index:1}
.key-field:focus-within{border-color:var(--gold);box-shadow:0 0 0 4px rgba(255,184,0,.12),0 0 20px rgba(255,184,0,.1);background:rgba(255,184,0,.04)}
.key-field svg{width:18px;height:18px;stroke:#8f93a3;flex:none;margin-right:10px;transition:.2s}
.key-field:focus-within svg{stroke:var(--gold-2)}
.key-field input{background:none;border:0;outline:0;color:#fff;font-size:16px;font-weight:800;letter-spacing:3px;font-variant-numeric:tabular-nums;text-transform:uppercase;width:100%;font-family:ui-monospace,monospace;padding:0;height:100%}
.key-field input::placeholder{color:#4a4f5e;letter-spacing:3px;font-weight:600}
.btn-activate{background:linear-gradient(135deg,#ffd84d,#ffb800 45%,#ff8c00);color:#3a2200;font-weight:900;width:100%;padding:15px;border-radius:13px;font-size:14px;display:flex;justify-content:center;align-items:center;gap:8px;box-shadow:0 6px 20px rgba(255,150,0,.3);transition:.2s;border:0;margin-top:12px;letter-spacing:.2px;position:relative;z-index:1}
.btn-activate:hover{transform:translateY(-2px);box-shadow:0 10px 28px rgba(255,150,0,.45)}
.btn-activate:active{transform:translateY(0) scale(.98)}
.btn-activate:disabled{opacity:.55;cursor:not-allowed;transform:none}
.btn-activate svg{width:18px;height:18px;stroke:#3a2200}

.whatsapp-btn{display:flex;align-items:center;gap:12px;padding:16px;background:linear-gradient(135deg,rgba(37,211,102,.15),rgba(18,140,126,.08));border:1.5px solid rgba(37,211,102,.35);border-radius:16px;transition:.25s;text-decoration:none;color:inherit;position:relative;overflow:hidden;z-index:1}
.whatsapp-btn:hover{transform:translateY(-2px);border-color:var(--green);box-shadow:0 8px 24px rgba(37,211,102,.25);background:linear-gradient(135deg,rgba(37,211,102,.22),rgba(18,140,126,.12))}
.whatsapp-btn-icon{width:46px;height:46px;border-radius:50%;background:linear-gradient(135deg,#25D366,#128C7E);display:grid;place-items:center;flex:none;box-shadow:0 4px 14px rgba(37,211,102,.5)}
.whatsapp-btn-icon svg{width:24px;height:24px;fill:white}
.whatsapp-btn-copy{flex:1;min-width:0}
.whatsapp-btn-copy h4{font-size:14px;font-weight:850;margin:0 0 3px;color:#fff}
.whatsapp-btn-copy p{font-size:11.5px;color:#a5a8b2;margin:0}
.whatsapp-btn-arrow{color:var(--green);width:20px;height:20px;flex:none;opacity:.7}

.vip-info-row{display:flex;justify-content:space-between;padding:10px 0;border-bottom:1px solid rgba(255,255,255,.06);font-size:12.5px;position:relative;z-index:1}
.vip-info-row:last-child{border-bottom:0}
.vip-info-row span:first-child{color:#8f93a3}
.vip-info-row span:last-child{color:#fff;font-weight:700}
.vip-info-row.highlight span:last-child{color:var(--gold-2)}

/* ===== PLAYER ===== */
.player-app{max-width:560px;margin:auto;min-height:100dvh;background:#000;position:relative;padding-bottom:0;overflow:hidden}
.player-page{height:100dvh;min-height:500px;position:relative;background:#000}
.player-stage{position:absolute;inset:0;background:#000;display:flex;align-items:center;justify-content:center}
.player-stage video{width:100%;height:100%;object-fit:contain;background:#000}
.player-loader{position:absolute;z-index:3;inset:0;display:grid;place-items:center;background:rgba(0,0,0,.4);pointer-events:none;opacity:0;transition:opacity .3s}.player-loader.active{opacity:1}
.spinner{width:40px;height:40px;border:3px solid rgba(255,255,255,.2);border-top-color:#fff;border-radius:50%;animation:spin 1s linear infinite}@keyframes spin{100%{transform:rotate(360deg)}}
.player-top{position:absolute;z-index:5;top:0;left:0;right:0;padding:calc(13px + env(safe-area-inset-top)) 17px 45px;display:flex;align-items:center;gap:12px;background:linear-gradient(rgba(0,0,0,.52),transparent);transition:opacity .3s}
.back-btn{width:35px;height:35px;display:grid;place-items:center;background:rgba(0,0,0,.25);border-radius:50%;backdrop-filter:blur(5px)}.back-btn svg{width:24px;height:24px}
.ep-label{font-size:15px;font-weight:650;text-shadow:0 1px 6px #000}.player-top .spacer{flex:1}
.btn-refresh{width:38px;height:38px;border-radius:50%;background:rgba(0,0,0,.35);display:grid;place-items:center;backdrop-filter:blur(10px);border:1px solid rgba(255,255,255,.15);transition:transform .3s ease,background .3s}.btn-refresh:hover{background:rgba(255,255,255,.2);transform:rotate(45deg)}.btn-refresh:active{transform:scale(.9)}.btn-refresh svg{width:20px;height:20px;color:#fff}
.video-overlay{position:absolute;inset:0;display:grid;place-items:center;pointer-events:none;transition:opacity .3s}
.big-play{width:82px;height:82px;border-radius:50%;display:grid;place-items:center;background:rgba(20,20,20,.65);backdrop-filter:blur(10px);pointer-events:auto;border:1px solid rgba(255,255,255,.1);transition:transform .2s}.big-play:hover{transform:scale(1.05)}.big-play:active{transform:scale(.95)}.big-play svg{width:37px;height:37px;fill:white;stroke:none;margin-left:5px}
.video-bottom{position:absolute;z-index:4;left:0;right:0;bottom:0;padding:50px 15px calc(18px + env(safe-area-inset-bottom));background:linear-gradient(transparent,rgba(0,0,0,.8));display:flex;align-items:center;gap:11px;color:#eee;font-size:11px;transition:opacity .3s}
.video-bottom input[type=range]{flex:1;min-width:0;-webkit-appearance:none;background:rgba(255,255,255,.3);height:4px;border-radius:2px;outline:none;cursor:pointer}
.video-bottom input[type=range]::-webkit-slider-thumb{-webkit-appearance:none;width:12px;height:12px;border-radius:50%;background:#fff;box-shadow:0 0 4px rgba(0,0,0,.5)}
.video-bottom input[type=range]::-moz-range-thumb{width:12px;height:12px;border-radius:50%;background:#fff;border:none}
.video-bottom button{background:none;padding:5px;display:grid;place-items:center;transition:transform .2s}.video-bottom button:active{transform:scale(.9)}
.video-bottom button svg{width:24px;height:24px;fill:none;stroke:white;stroke-width:1.8;stroke-linecap:round;stroke-linejoin:round}
.video-bottom .time{white-space:nowrap;font-variant-numeric:tabular-nums;font-weight:500}
.player-page.hide-ui .player-top,.player-page.hide-ui .video-bottom{opacity:0;pointer-events:none}

/* ===== BADGE VIP ===== */
.badge-vip{background:linear-gradient(135deg,var(--gold-2),var(--gold));color:#4a2c00;font-size:10px;font-weight:900;padding:3px 10px;border-radius:12px;text-transform:uppercase;letter-spacing:1px;display:inline-flex;align-items:center;gap:5px;box-shadow:0 3px 12px rgba(255,184,0,.4);border:1px solid rgba(255,255,255,.3)}
.badge-vip svg{width:14px;height:14px}

/* ===== MODAL VIP ===== */
.modal-overlay{position:fixed;z-index:100;inset:0;background:rgba(0,0,0,.82);backdrop-filter:blur(8px);display:none;align-items:center;justify-content:center;padding:20px;animation:fadeIn .25s ease}
.modal-overlay.open{display:flex}
@keyframes fadeIn{from{opacity:0}to{opacity:1}}
.modal-content{background:linear-gradient(160deg,#181a24 0%,#0e0f16 60%,#120e08 100%);border:1px solid rgba(255,184,0,.25);width:100%;max-width:400px;border-radius:28px;padding:0;box-shadow:0 30px 80px rgba(0,0,0,.9),0 0 0 1px rgba(255,255,255,.04) inset,0 1px 0 rgba(255,255,255,.08) inset;position:relative;overflow:hidden;animation:modalPop .4s cubic-bezier(.34,1.56,.64,1) forwards;max-height:90vh;display:flex;flex-direction:column}
@keyframes modalPop{from{opacity:0;transform:scale(.85) translateY(20px)}to{opacity:1;transform:scale(1) translateY(0)}}
.modal-glow{position:absolute;top:-60px;left:50%;transform:translateX(-50%);width:200px;height:140px;background:radial-gradient(ellipse,rgba(255,184,0,.45),transparent 70%);pointer-events:none;filter:blur(20px)}
.modal-close{position:absolute;right:14px;top:14px;background:rgba(255,255,255,.08);width:34px;height:34px;border-radius:50%;display:grid;place-items:center;color:white;z-index:3;transition:.2s;border:1px solid rgba(255,255,255,.08)}
.modal-close:hover{background:rgba(255,255,255,.16);transform:rotate(90deg)}
.modal-close svg{width:18px;height:18px}
.modal-hero{text-align:center;padding:34px 24px 18px;position:relative;flex:none}
.modal-hero .crown-wrap{width:74px;height:74px;margin:0 auto 14px;background:linear-gradient(145deg,rgba(255,184,0,.2),rgba(255,140,0,.05));border-radius:50%;display:grid;place-items:center;border:1px solid rgba(255,184,0,.35);box-shadow:0 0 30px rgba(255,184,0,.25),inset 0 1px 0 rgba(255,255,255,.15);position:relative}
.modal-hero .crown-wrap::before{content:"";position:absolute;inset:-4px;border-radius:50%;border:1px dashed rgba(255,184,0,.25);animation:spinSlow 18s linear infinite}
@keyframes spinSlow{to{transform:rotate(360deg)}}
.modal-hero .crown-wrap svg{width:42px;height:42px;filter:drop-shadow(0 4px 10px rgba(255,184,0,.5))}
.modal-hero h2{font-size:23px;font-weight:900;letter-spacing:-.5px;margin:0 0 6px;background:linear-gradient(135deg,#ffe9a8,#ffb800 60%,#ff8c00);-webkit-background-clip:text;background-clip:text;-webkit-text-fill-color:transparent}
.modal-hero p{font-size:12.5px;color:#a5a8b2;margin:0;line-height:1.5}
.modal-body{padding:4px 22px 24px;overflow-y:auto;flex:1}
.feature-row{display:flex;gap:8px;justify-content:center;margin-bottom:18px;flex-wrap:wrap}
.feature-pill{display:inline-flex;align-items:center;gap:5px;background:rgba(255,255,255,.06);border:1px solid rgba(255,255,255,.08);border-radius:20px;padding:6px 11px;font-size:10.5px;color:#c8cad4;font-weight:600}
.feature-pill svg{width:13px;height:13px;stroke:var(--gold-2)}
.key-input-wrap{position:relative;margin-bottom:12px}
.key-input-wrap label{display:block;font-size:10px;font-weight:800;color:#8f93a3;text-transform:uppercase;letter-spacing:1.4px;margin-bottom:7px;padding-left:3px}
.btn-activate svg{width:19px;height:19px;stroke:#3a2200}
.vip-active-box{background:linear-gradient(135deg,rgba(255,184,0,.14),rgba(255,140,0,.06));border:1.5px solid rgba(255,184,0,.4);border-radius:16px;padding:20px;text-align:center;margin-bottom:16px}
.vip-active-box .status-icon{width:52px;height:52px;margin:0 auto 10px;background:linear-gradient(145deg,rgba(255,184,0,.3),rgba(255,140,0,.1));border-radius:50%;display:grid;place-items:center;border:1px solid rgba(255,184,0,.5)}
.vip-active-box .status-icon svg{width:28px;height:28px}
.vip-active-box h3{font-size:17px;font-weight:900;margin:0 0 4px;color:var(--gold-2)}
.vip-active-box .exp-date{font-size:12.5px;color:#c8cad4;margin:0 0 4px}
.vip-active-box .exp-count{font-size:11px;color:#8f93a3;margin:0}
.plan-link{text-align:center;margin-top:14px;font-size:11px;color:#8f93a3}
.plan-link a{color:var(--gold-2);font-weight:700;text-decoration:none}
.toast{position:fixed;z-index:120;left:50%;bottom:24px;transform:translateX(-50%);background:#252833;border:1px solid var(--line);border-radius:12px;padding:10px 14px;font-size:12px;display:none;max-width:90%;text-align:center;color:white;box-shadow:0 10px 30px rgba(0,0,0,.6)}
.toast.error{border-color:rgba(255,80,80,.4);background:#2a1a1d}

/* ===== SHEET EPISÓDIOS ===== */
.sheet{position:fixed;z-index:40;inset:0;background:rgba(0,0,0,.6);display:none;align-items:flex-end;justify-content:center;backdrop-filter:blur(4px)}.sheet.open{display:flex}
.sheet-panel{width:min(100%,560px);max-height:78dvh;overflow:auto;background:rgba(16,17,22,.98);border:1px solid rgba(255,255,255,.1);border-bottom:0;border-radius:25px 25px 0 0;padding:10px 15px calc(19px + env(safe-area-inset-bottom));box-shadow:0 -18px 55px #0009}
.sheet-handle{height:4px;width:43px;border-radius:9px;background:#393939;margin:0 auto 14px}
.sheet-head{display:flex;gap:13px;align-items:flex-start;margin-bottom:20px}
.sheet-cover{width:88px;height:122px;object-fit:cover;border-radius:10px;background:#171922;flex:none}
.sheet-copy{min-width:0;flex:1;padding-top:3px}
.sheet-copy h3{font-size:17px;line-height:1.2;margin:0 0 8px;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}
.sheet-copy p{font-size:12px;color:#a5a8b2;line-height:1.48;margin:0;display:-webkit-box;-webkit-line-clamp:3;-webkit-box-orient:vertical;overflow:hidden}
.sheet-close{width:29px;height:29px;background:none;display:grid;place-items:center;flex:none;color:white}.sheet-close svg{width:24px;height:24px}
.episodes-title{font-size:15px;font-weight:850;margin:10px 0 14px}
.episode-grid{display:grid;grid-template-columns:repeat(6,minmax(0,1fr));gap:9px}
.episode{aspect-ratio:1;border-radius:14px;background:#111214;border:1px solid rgba(255,255,255,.025);font-weight:800;font-size:14px;transition:.2s;position:relative;display:flex;align-items:center;justify-content:center;color:white}
.episode.active{background:#204be7;border:2px solid #5478ff;box-shadow:0 0 0 2px #214be555}
.episode.locked{background:rgba(255,184,0,.1);color:var(--gold);border:1px solid rgba(255,184,0,.3)}
.episode.locked svg{width:16px;height:16px;position:absolute;top:4px;right:4px;fill:currentColor}
.episode .free-badge{position:absolute;bottom:3px;font-size:7px;font-weight:900;color:#8fd19e;letter-spacing:.5px}
.toast{position:fixed;z-index:120;left:50%;bottom:24px;transform:translateX(-50%);background:#252833;border:1px solid var(--line);border-radius:12px;padding:10px 14px;font-size:12px;display:none;max-width:90%;text-align:center;color:white}
@media(min-width:520px){main{padding-left:20px;padding-right:20px}.reel-rail .reel-card{flex-basis:126px}.hero-carousel{height:250px}}
</style>
</head>
<body>

<?php if ($page === 'account'): ?>
<div class="app">
<header class="topbar"><div class="brand"><?=icon('popcorn')?> Short <span>Play</span></div></header>
<main class="account-page">
    <div class="account-hero fade-up">
        <div class="account-avatar <?=$is_vip?'vip':''?>">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><circle cx="12" cy="8" r="4"/><path d="M4 20c0-4 3.6-7 8-7s8 3 8 7"/></svg>
            <?php if ($is_vip): ?><div class="vip-crown"><?=vip_icon()?></div><?php endif; ?>
        </div>
        <h1 class="account-title">O Meu Dispositivo</h1>
        <p class="account-subtitle"><?=$is_vip ? 'Acesso VIP desbloqueado' : 'Plano gratuito — ' . FREE_EPISODES . ' episódios por série'?></p>
        <div class="account-device">
            <?=icon('shield')?>
            <span>ID: <?=h(substr(current_device_id(), 0, 16))?>…</span>
        </div>
        <div>
            <?php if ($is_vip): ?>
            <span class="status-badge vip"><?=vip_icon()?> VIP Ativo</span>
            <?php else: ?>
            <span class="status-badge free"><?=icon('lock')?> Plano Gratuito</span>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($is_vip): ?>
    <div class="account-card vip-glow fade-up">
        <div class="card-header">
            <div class="card-icon"><?=vip_icon()?></div>
            <h3 class="card-title">Detalhes do VIP</h3>
        </div>
        <div class="vip-info-row"><span>Status</span><span style="color:var(--gold-2)">✓ Ativo</span></div>
        <div class="vip-info-row"><span>Expira em</span><span><?=date('d/m/Y \à\s H:i', $vip_expires)?></span></div>
        <div class="vip-info-row highlight"><span>Dias restantes</span><span><?=max(0, (int)ceil(($vip_expires - time()) / 86400))?> dias</span></div>
        <div class="vip-info-row"><span>Episódios</span><span>Todos desbloqueados</span></div>
    </div>
    <?php else: ?>
    <div class="account-card fade-up">
        <div class="card-header">
            <div class="card-icon"><?=icon('key')?></div>
            <h3 class="card-title">Ativar chave VIP</h3>
        </div>
        <p class="card-desc">Insira a chave de 12 dígitos para desbloquear <b>todos os episódios</b> de todas as séries. O acesso expira automaticamente no fim do período.</p>
        <div class="key-field">
            <?=icon('key')?>
            <input type="text" id="quickKey" maxlength="12" placeholder="XXXXXXXXXXXX" autocomplete="off" autocapitalize="characters" spellcheck="false" inputmode="text">
        </div>
        <button class="btn-activate" onclick="quickActivate()"><?=icon('shield')?> Ativar agora</button>
    </div>
    <?php endif; ?>

    <div class="account-card fade-up" style="animation-delay:.1s">
        <div class="card-header">
            <div class="card-icon green"><?=whatsapp_icon()?></div>
            <h3 class="card-title">Suporte & Compras</h3>
        </div>
        <p class="card-desc">Precisa de uma chave VIP? Fale connosco pelo WhatsApp. Respondemos rapidamente.</p>
        <a href="https://wa.me/<?=ADMIN_WHATSAPP?>?text=<?=urlencode('Olá! Quero comprar uma chave VIP para o Short Play.')?>" target="_blank" rel="noopener" class="whatsapp-btn">
            <div class="whatsapp-btn-icon"><?=whatsapp_icon()?></div>
            <div class="whatsapp-btn-copy">
                <h4>Falar no WhatsApp</h4>
                <p><?=h(WHATSAPP_DISPLAY)?></p>
            </div>
            <svg class="whatsapp-btn-arrow" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="m9 18 6-6-6-6"/></svg>
        </a>
    </div>

    <div class="account-card fade-up" style="animation-delay:.2s">
        <div class="card-header">
            <div class="card-icon"><?=icon('cinema')?></div>
            <h3 class="card-title">Sobre</h3>
        </div>
        <div class="vip-info-row"><span>Aplicação</span><span>Short Play</span></div>
        <div class="vip-info-row"><span>Versão</span><span>v2.0</span></div>
        <div class="vip-info-row"><span>Episódios grátis</span><span><?=FREE_EPISODES?> por série</span></div>
        <div class="vip-info-row"><span>Suporte</span><span><?=h(WHATSAPP_DISPLAY)?></span></div>
    </div>
</main>
<nav class="floating-nav">
    <a class="nav-item" href="?page=home"><?=icon('home')?></a>
    <a class="nav-item" href="?page=history"><?=icon('history')?></a>
    <a class="nav-item" href="?page=search"><?=icon('search')?></a>
    <a class="nav-item active" href="?page=account"><?=icon('account')?></a>
</nav>
</div>

<?php elseif ($page === 'player'): ?>
<div class="player-app">
<section class="player-page" id="playerPage">
    <div class="player-stage" id="playerStage">
        <video id="video" playsinline webkit-playsinline preload="metadata"></video>
        <div class="player-loader" id="playerLoader"><div class="spinner"></div></div>
        <div class="video-overlay" id="videoOverlay" style="display:none;"><button class="big-play" onclick="startPlayback(event)" aria-label="Reproduzir"><?=icon('play')?></button></div>
        <div class="video-bottom">
            <span class="time" id="currentTime">0:00</span>
            <input id="seek" type="range" min="0" max="100" value="0" aria-label="Progresso">
            <span class="time" id="duration">0:00</span>
            <button onclick="openEpisodes(event)" aria-label="Lista de episódios"><?=icon('grid')?></button>
        </div>
    </div>
    <div class="player-top">
        <a class="back-btn" href="?page=home" aria-label="Voltar"><?=icon('back')?></a>
        <span class="ep-label" id="epLabel">Ep 1</span>
        <span class="spacer"></span>
        <button class="btn-refresh" onclick="location.reload()" aria-label="Actualizar"><?=icon('refresh')?></button>
    </div>
</section>
</div>
<div class="sheet" id="episodeSheet" onclick="if(event.target===this)closeEpisodes()">
    <div class="sheet-panel">
        <div class="sheet-handle"></div>
        <div class="sheet-head">
            <img class="sheet-cover skeleton" id="detailCover" src="<?=h(cover_url($selected['cover'] ?? ''))?>" alt="" onload="this.classList.remove('skeleton')">
            <div class="sheet-copy">
                <h3 id="detailTitle" class="skeleton sk-text" style="height:20px;width:70%;margin-top:4px;">&nbsp;</h3>
                <p id="detailPlot" class="skeleton sk-text" style="height:40px;">&nbsp;</p>
            </div>
            <button class="sheet-close" onclick="closeEpisodes()" aria-label="Fechar"><?=icon('close')?></button>
        </div>
        <div class="episodes-title">Episódios</div>
        <div class="episode-grid" id="episodeGrid">
            <div class="skeleton" style="aspect-ratio:1;border-radius:14px;"></div>
            <div class="skeleton" style="aspect-ratio:1;border-radius:14px;"></div>
            <div class="skeleton" style="aspect-ratio:1;border-radius:14px;"></div>
            <div class="skeleton" style="aspect-ratio:1;border-radius:14px;"></div>
            <div class="skeleton" style="aspect-ratio:1;border-radius:14px;"></div>
            <div class="skeleton" style="aspect-ratio:1;border-radius:14px;"></div>
        </div>
    </div>
</div>

<?php else: ?>
<div class="app">
<header class="topbar">
    <div class="brand"><?=icon('cinema')?> Short <span>Play</span></div>
    <button class="top-action <?=$is_vip?'vip-active':''?>" onclick="openVIP()" style="color:var(--gold);background:rgba(255,184,0,.1);border:1px solid rgba(255,184,0,.3);" aria-label="VIP"><?=vip_icon()?></button>
</header>
<?php if ($page === 'history'): ?>
<main>
    <div class="welcome"><div class="eyebrow">A tua biblioteca</div><h1>Histórico</h1><p>Continua de onde paraste.</p></div>
    <div class="search-grid" id="historyGrid"></div>
    <div class="empty" id="historyEmpty" style="display:none">Ainda não tens reels no histórico.</div>
</main>
<?php elseif ($page === 'search'): ?>
<main>
    <div class="welcome"><div class="eyebrow">Descobrir</div><h1>Pesquisa</h1><p>Encontra a tua próxima história.</p></div>
    <label class="searchbox"><?=icon('search')?><input id="searchInput" type="search" placeholder="Pesquisar reels…" autocomplete="off"></label>
    <div class="search-grid" id="searchGrid">
    <?php foreach ($items as $item) echo card_html($item); ?>
    </div>
    <div class="empty" id="searchEmpty" style="display:none">Nenhum resultado encontrado.</div>
</main>
<?php else: ?>
<main>
    <section class="section" style="margin-top:0;">
        <div class="hero-carousel skeleton" id="heroCarousel">
            <?php foreach ($carouselItems as $i => $item): ?>
            <a class="hero-slide <?=$i===0?'active':''?>" href="?page=player&id=<?=h($item['series_id'] ?? '')?>">
                <img src="<?=h(cover_url($item['cover'] ?? ''))?>" alt="" loading="<?=$i===0?'eager':'lazy'?>" onload="this.parentElement.parentElement.classList.remove('skeleton')">
                <div class="hero-copy"><div class="hero-kicker">Destaque Short Play</div><h2><?=h($item['name'] ?? 'História')?></h2><span class="hero-cta"><?=icon('play')?> Assistir agora</span></div>
            </a>
            <?php endforeach; ?>
            <div class="hero-dots"><?php foreach ($carouselItems as $i => $_): ?><span class="hero-dot <?=$i===0?'active':''?>"></span><?php endforeach; ?></div>
        </div>
    </section>
    <?php foreach ($categories as $categoryId => $label):
        $filtered = array_values(array_filter($items, static fn($item) => (string)($item['category_id'] ?? '') === (string)$categoryId));
        if (!$filtered) continue;
    ?>
    <section class="section">
        <div class="section-head"><h2><?=h($label)?></h2><a href="?page=search&category=<?=h($categoryId)?>">Ver todos　›</a></div>
        <div class="reel-rail">
        <?php foreach (array_slice($filtered, 0, 30) as $item) echo card_html($item); ?>
        </div>
    </section>
    <?php endforeach; ?>
</main>
<?php endif; ?>
<nav class="floating-nav" aria-label="Navegação principal">
    <a class="nav-item <?=$page==='home'?'active':''?>" href="?page=home"><?=icon('home')?></a>
    <a class="nav-item <?=$page==='history'?'active':''?>" href="?page=history"><?=icon('history')?></a>
    <a class="nav-item <?=$page==='search'?'active':''?>" href="?page=search"><?=icon('search')?></a>
    <a class="nav-item <?=$page==='account'?'active':''?>" href="?page=account"><?=icon('account')?></a>
</nav>
</div>
<?php endif; ?>

<div class="modal-overlay" id="vipModal" onclick="if(event.target===this)closeVIP()">
    <div class="modal-content">
        <div class="modal-glow"></div>
        <button class="modal-close" onclick="closeVIP()"><?=icon('close')?></button>
        <div class="modal-hero">
            <div class="crown-wrap"><?=vip_icon()?></div>
            <h2>Torna-te VIP</h2>
            <p>Desbloqueia todos os episódios e séries sem limites.</p>
        </div>
        <div class="modal-body">
            <div class="feature-row">
                <span class="feature-pill"><?=icon('shield')?> Todos episódios</span>
                <span class="feature-pill"><?=icon('crown')?> Sem anúncios</span>
                <span class="feature-pill"><?=icon('key')?> Acesso por chave</span>
            </div>
            <?php if ($is_vip): ?>
            <div class="vip-active-box">
                <div class="status-icon"><?=vip_icon()?></div>
                <h3>VIP Ativo</h3>
                <p class="exp-date">Válido até <?=date('d/m/Y \à\s H:i', $vip_expires)?></p>
                <p class="exp-count"><?=max(0, (int)ceil(($vip_expires - time()) / 86400))?> dias restantes</p>
            </div>
            <?php else: ?>
            <div class="key-input-wrap">
                <label>Chave de acesso</label>
                <div class="key-field">
                    <?=icon('key')?>
                    <input type="text" id="vipKeyInput" maxlength="12" placeholder="XXXXXXXXXXXX" autocomplete="off" autocapitalize="characters" spellcheck="false" inputmode="text">
                </div>
            </div>
            <button class="btn-activate" id="btnActivateVip" onclick="activateVip()"><?=icon('shield')?> Ativar VIP</button>
            <div class="plan-link" style="margin-top:16px;">
                <a href="https://wa.me/<?=ADMIN_WHATSAPP?>?text=<?=urlencode('Olá! Quero comprar uma chave VIP para o Short Play.')?>" target="_blank" rel="noopener" style="display:inline-flex;align-items:center;gap:6px;padding:10px 16px;border-radius:12px;background:rgba(37,211,102,.12);border:1px solid rgba(37,211,102,.35);color:var(--green);font-weight:800;">
                    <?=whatsapp_icon('wa-icon-inline')?> Comprar chave no WhatsApp
                </a>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<div class="toast" id="toast"></div>
<script src="https://cdn.jsdelivr.net/npm/hls.js@1.5.17/dist/hls.min.js"></script>
<script>
const SERIES_ID = <?=json_encode($id)?>;
const PAGE = <?=json_encode($page)?>;
const CSRF_TOKEN = <?=json_encode($csrf_token)?>;
const USER_HISTORY = <?=json_encode($user_history_ids)?>;
const IS_VIP = <?=$is_vip ? 'true' : 'false'?>;
const FREE_EPISODES = <?=FREE_EPISODES?>;
const VIP_EXPIRES = <?=json_encode($vip_expires)?>;
const CATALOG = <?=json_encode(array_map(fn($i) => ['id'=>(string)($i['series_id']??''),'name'=>(string)($i['name']??''),'cover'=>cover_url($i['cover']??''),'genre'=>(string)($i['genre']??''),'category'=>(string)($i['category_id']??'')], $items), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)?>;
const $ = s => document.querySelector(s);
function esc(v) { return String(v||'').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c])); }
function toast(m, isError) { const e = $('#toast'); if (!e) return; e.textContent = m; e.style.display = 'block'; e.classList.toggle('error', !!isError); clearTimeout(window.__t); window.__t = setTimeout(() => e.style.display='none', 2800); }
function openVIP() { $('#vipModal').classList.add('open'); }
function closeVIP() { $('#vipModal').classList.remove('open'); }

async function activateVip(key) {
    const input = $('#vipKeyInput');
    const quick = $('#quickKey');
    const k = key || (input ? input.value : '') || (quick ? quick.value : '');
    const cleanKey = String(k).toUpperCase().replace(/[^A-Z0-9]/g, '');
    if (cleanKey.length !== 12) { toast('A chave deve ter 12 caracteres.', true); return; }
    const btn = $('#btnActivateVip');
    if (btn) { btn.disabled = true; }
    try {
        const fd = new URLSearchParams({ action: 'activate_vip', key: cleanKey });
        const res = await fetch('', { method: 'POST', body: fd, headers: {'X-CineVS-Token': CSRF_TOKEN} });
        const data = await res.json();
        if (data.success) {
            toast('VIP ativado! ' + data.days + ' dias.');
            setTimeout(() => location.reload(), 900);
        } else {
            toast(data.error || 'Chave inválida.', true);
            if (btn) btn.disabled = false;
        }
    } catch (e) { toast('Erro de conexão.', true); if (btn) btn.disabled = false; }
}
function quickActivate() { activateVip($('#quickKey').value); }
if ($('#quickKey')) {
    $('#quickKey').addEventListener('input', function() {
        this.value = this.value.toUpperCase().replace(/[^A-Z0-9]/g, '').slice(0,12);
    });
    $('#quickKey').addEventListener('keydown', e => { if (e.key === 'Enter') quickActivate(); });
}
if ($('#vipKeyInput')) {
    $('#vipKeyInput').addEventListener('input', function() {
        this.value = this.value.toUpperCase().replace(/[^A-Z0-9]/g, '').slice(0,12);
    });
    $('#vipKeyInput').addEventListener('keydown', e => { if (e.key === 'Enter') activateVip(); });
}

function renderHistory() {
    const grid = $('#historyGrid'); if (!grid) return;
    if (!USER_HISTORY || USER_HISTORY.length === 0) { $('#historyEmpty').style.display = 'block'; return; }
    grid.innerHTML = USER_HISTORY.map(h => {
        const item = CATALOG.find(c => c.id === h.id); if (!item) return '';
        return `<a class="reel-card" href="?page=player&id=${encodeURIComponent(item.id)}"><div class="poster skeleton"><img loading="lazy" src="${esc(item.cover)}" alt="" onload="this.parentElement.classList.remove('skeleton');this.style.opacity=1"><span class="poster-play"><svg viewBox="0 0 24 24"><path d="m8 5 11 7-11 7z" fill="white"/></svg></span></div><div class="reel-name">${esc(item.name)}</div><div class="reel-meta">Visto recentemente</div></a>`;
    }).join('');
    $('#historyEmpty').style.display = 'none';
}
if (PAGE === 'history') renderHistory();

const searchInput = $('#searchInput');
if (searchInput) {
    const categoryFilter = new URLSearchParams(location.search).get('category') || '';
    const grid = $('#searchGrid');
    const cards = [...grid.querySelectorAll('.reel-card')];
    let visibleCount = 0;
    const filterCards = () => {
        const q = searchInput.value.trim().toLocaleLowerCase('pt');
        visibleCount = 0;
        cards.forEach(card => {
            const cm = !categoryFilter || card.dataset.category === categoryFilter;
            const tm = (card.dataset.name || '').toLocaleLowerCase('pt').includes(q);
            const v = cm && tm;
            card.style.display = v ? '' : 'none';
            if (v) visibleCount++;
        });
        $('#searchEmpty').style.display = visibleCount ? 'none' : 'block';
    };
    filterCards();
    searchInput.addEventListener('input', filterCards);
}

const heroSlides = [...document.querySelectorAll('.hero-slide')];
const heroDots = [...document.querySelectorAll('.hero-dot')];
if (heroSlides.length > 1) {
    let hi = 0;
    setInterval(() => {
        heroSlides[hi].classList.remove('active'); heroDots[hi]?.classList.remove('active');
        hi = (hi + 1) % heroSlides.length;
        heroSlides[hi].classList.add('active'); heroDots[hi]?.classList.add('active');
    }, 4000);
}

let episodeData = [], currentIndex = 0, hlsInstance = null;
async function loadSeries() {
    const grid = $('#episodeGrid'); if (!grid) return;
    try {
        const apiUrl = new URL(window.location.href);
        apiUrl.search = ''; apiUrl.searchParams.set('api','1'); apiUrl.searchParams.set('id', SERIES_ID);
        const response = await fetch(apiUrl.toString(), { method: 'GET', credentials: 'same-origin', cache: 'no-store', headers: { 'Accept': 'application/json', 'X-CineVS-Token': CSRF_TOKEN } });
        const raw = await response.text();
        let data; try { data = JSON.parse(raw); } catch { throw new Error('Erro no servidor.'); }
        if (!response.ok || data.error) throw new Error(data.error || `Erro ${response.status}.`);
        const tn = $('#detailTitle'), pn = $('#detailPlot'), cn = $('#detailCover');
        if (tn) { tn.textContent = data.name || 'Série'; tn.classList.remove('skeleton','sk-text'); tn.style.cssText=''; }
        if (pn) { pn.textContent = data.plot || 'Sem descrição.'; pn.classList.remove('skeleton','sk-text'); pn.style.cssText=''; }
        if (cn && data.cover) cn.src = data.cover;
        episodeData = Array.isArray(data.episodes) ? data.episodes : [];
        if (!episodeData.length) { grid.innerHTML = '<div class="empty">Sem episódios.</div>'; return; }
        grid.innerHTML = episodeData.map((ep, i) => {
            const locked = ep.is_locked;
            const freeBadge = (!locked && ep.number > 0 && ep.number <= FREE_EPISODES && !IS_VIP) ? '<span class="free-badge">FREE</span>' : '';
            return `<button class="episode ${i===0?'active':''} ${locked?'locked':''}" onclick="playEpisode(${i})">${locked ? iconLock() : (ep.number || i+1)}${freeBadge}</button>`;
        }).join('');
        fetch('', { method: 'POST', body: new URLSearchParams({ action: 'sync_history', id: SERIES_ID }), headers: {'X-CineVS-Token': CSRF_TOKEN} });
        playEpisode(0);
    } catch (e) { grid.innerHTML = `<div class="empty">${esc(e.message)}</div>`; toast(e.message, true); }
}
function iconLock() { return `<svg viewBox="0 0 24 24" fill="currentColor"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect><path d="M7 11V7a5 5 0 0 1 10 0v4"></path></svg>`; }
function openEpisodes(e) { if (e) e.stopPropagation(); $('#episodeSheet')?.classList.add('open'); }
function closeEpisodes() { $('#episodeSheet')?.classList.remove('open'); }
function playEpisode(index) {
    const ep = episodeData[index]; if (!ep) return;
    if (ep.is_locked) { openVIP(); return; }
    if (!ep.stream) { toast('Fonte indisponível.', true); return; }
    currentIndex = index;
    document.querySelectorAll('.episode').forEach((b, n) => b.classList.toggle('active', n === index));
    $('#epLabel').textContent = 'Ep ' + (ep.number || index + 1);
    closeEpisodes();
    const video = $('#video');
    if (hlsInstance) { hlsInstance.destroy(); hlsInstance = null; }
    video.pause(); video.removeAttribute('src'); video.load();
    $('#playerLoader').classList.add('active'); $('#videoOverlay').style.display = 'none';
    const url = ep.stream;
    if (video.canPlayType('application/vnd.apple.mpegurl')) video.src = url;
    else if (window.Hls && Hls.isSupported()) { hlsInstance = new Hls({enableWorker:true, lowLatencyMode:false, maxBufferLength:30}); hlsInstance.loadSource(url); hlsInstance.attachMedia(video); }
    else video.src = url;
    video.muted = false;
    video.play().then(() => { $('#playerLoader').classList.remove('active'); $('#videoOverlay').style.display = 'none'; })
        .catch(() => { $('#playerLoader').classList.remove('active'); video.muted = true; video.play().then(() => { $('#videoOverlay').style.display = 'none'; }).catch(() => { $('#videoOverlay').style.display = 'grid'; }); });
    history.replaceState(null, '', `?page=player&id=${SERIES_ID}&ep=${index+1}`);
}
function startPlayback(e) { if (e) e.stopPropagation(); const v = $('#video'); v.muted = false; v.play().then(() => $('#videoOverlay').style.display = 'none').catch(() => toast('Toque novamente.', true)); }
function formatTime(s) { if (!isFinite(s)) return '0:00'; return Math.floor(s/60) + ':' + String(Math.floor(s%60)).padStart(2,'0'); }
const videoElement = $('#video');
if (videoElement) {
    const pageElement = $('#playerPage');
    videoElement.addEventListener('click', () => { if (videoElement.paused) return; pageElement.classList.toggle('hide-ui'); });
    videoElement.addEventListener('waiting', () => $('#playerLoader').classList.add('active'));
    videoElement.addEventListener('playing', () => $('#playerLoader').classList.remove('active'));
    videoElement.addEventListener('canplay', () => $('#playerLoader').classList.remove('active'));
    videoElement.addEventListener('timeupdate', () => {
        if (!videoElement.duration) return;
        $('#seek').value = (videoElement.currentTime / videoElement.duration) * 100;
        $('#currentTime').textContent = formatTime(videoElement.currentTime);
        $('#duration').textContent = formatTime(videoElement.duration);
    });
    $('#seek').addEventListener('input', ev => { if (videoElement.duration) videoElement.currentTime = Number(ev.target.value)/100 * videoElement.duration; });
    videoElement.addEventListener('play', () => $('#videoOverlay').style.display = 'none');
    videoElement.addEventListener('pause', () => { if (!videoElement.ended) { $('#videoOverlay').style.display = 'grid'; pageElement.classList.remove('hide-ui'); } });
    videoElement.addEventListener('ended', () => {
        if (currentIndex + 1 < episodeData.length) {
            if (episodeData[currentIndex+1].is_locked) openVIP();
            else playEpisode(currentIndex + 1);
        }
    });
    loadSeries();
}
</script>
</body>
</html>