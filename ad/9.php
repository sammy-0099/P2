<?php
/*
 * PlayMoz · Painel FCM + TMDB (ficheiro único)
 * Requisitos: PHP 8+, cURL, extensão openssl
 * Configure: TMDB_API_KEY e GOOGLE_APPLICATION_CREDENTIALS
 */
declare(strict_types=1);
header_remove('X-Powered-By');

// ============ CONFIGURAÇÃO ============
const TMDB_API_KEY = 'b73f5479e8443355e40462afe494fc52';
const TMDB_BASE = 'https://api.themoviedb.org/3';
const TMDB_IMG = 'https://image.tmdb.org/t/p';
const APP_URL = 'https://playmoz.xyz';

$configPath = __DIR__ . '/firebase-config.json';
$config = is_file($configPath) ? json_decode((string)file_get_contents($configPath), true) : [];
if (!is_array($config)) $config = [];

// ============ HELPERS ============
function h(string $v): string { return htmlspecialchars($v, ENT_QUOTES, 'UTF-8'); }
function b64url(string $d): string { return rtrim(strtr(base64_encode($d), '+/', '-_'), '='); }
function json_out(array $data, int $code=200): never {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    exit;
}
function fail(string $msg, int $code=400): never { json_out(['ok'=>false,'error'=>$msg], $code); }
function tmdb_get(string $path, array $q=[]): array {
    $q['api_key'] = TMDB_API_KEY;
    $q['language'] = $q['language'] ?? 'pt-PT';
    $url = TMDB_BASE.$path.'?'.http_build_query($q);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT=>15,
        CURLOPT_HTTPHEADER=>['Accept: application/json'],
    ]);
    $body = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($code < 200 || $code >= 300) return [];
    $j = json_decode((string)$body, true);
    return is_array($j) ? $j : [];
}
function img(string $path, string $size='w342'): string {
    return $path ? TMDB_IMG.'/'.$size.$path : '';
}

// ============ OAUTH GOOGLE ============
function google_access_token(string $saPath): string {
    if (!is_file($saPath)) fail('Credencial Firebase não encontrada.', 500);
    $sa = json_decode((string)file_get_contents($saPath), true);
    if (!is_array($sa) || empty($sa['client_email']) || empty($sa['private_key']) || empty($sa['token_uri']))
        fail('JSON da conta de serviço inválido.', 500);
    $now = time();
    $hdr = b64url(json_encode(['alg'=>'RS256','typ'=>'JWT']));
    $clm = b64url(json_encode([
        'iss'=>$sa['client_email'],
        'scope'=>'https://www.googleapis.com/auth/firebase.messaging',
        'aud'=>$sa['token_uri'], 'iat'=>$now, 'exp'=>$now+3600,
    ]));
    $unsigned = $hdr.'.'.$clm; $sig = '';
    if (!openssl_sign($unsigned, $sig, $sa['private_key'], OPENSSL_ALGO_SHA256))
        fail('Não foi possível assinar o token OAuth.', 500);
    $jwt = $unsigned.'.'.b64url($sig);
    $ch = curl_init($sa['token_uri']);
    curl_setopt_array($ch, [
        CURLOPT_POST=>true, CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_HTTPHEADER=>['Content-Type: application/x-www-form-urlencoded'],
        CURLOPT_POSTFIELDS=>http_build_query([
            'grant_type'=>'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion'=>$jwt,
        ]),
        CURLOPT_TIMEOUT=>20,
    ]);
    $body = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    $r = json_decode((string)$body, true);
    if ($code < 200 || $code >= 300 || empty($r['access_token'])) fail('Falha token OAuth Google.', 500);
    return (string)$r['access_token'];
}

function send_fcm(array $payload, array $config): array {
    $saPath = getenv('GOOGLE_APPLICATION_CREDENTIALS') ?: ($config['service_account_file'] ?? '');
    if ($saPath && $saPath[0] !== '/') $saPath = __DIR__.'/'.$saPath;
    $token = google_access_token($saPath);
    $project = (string)($config['project_id'] ?? '');
    if ($project === '') fail('project_id não configurado.', 500);
    $url = 'https://fcm.googleapis.com/v1/projects/'.rawurlencode($project).'/messages:send';
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST=>true, CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$token,'Content-Type: application/json'],
        CURLOPT_POSTFIELDS=>json_encode(['message'=>$payload], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
        CURLOPT_TIMEOUT=>25,
    ]);
    $body = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    $r = json_decode((string)$body, true);
    if ($code < 200 || $code >= 300)
        fail('FCM: '.(string)($r['error']['message'] ?? 'HTTP '.$code), 502);
    return ['ok'=>true,'response'=>$r];
}

// ============ ROUTER API ============
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$path = rtrim($path, '/') ?: '/';

// Endpoints AJAX
if ($path === '/api/send' && $_SERVER['REQUEST_METHOD']==='POST') {
    $in = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($in)) $in = $_POST;
    $topic = trim((string)($in['topic'] ?? $config['default_topic'] ?? 'playmoz'));
    $title = trim((string)($in['title'] ?? 'PlayMoz'));
    $desc  = trim((string)($in['description'] ?? 'Tem uma nova atualização para si.'));
    $link  = trim((string)($in['link'] ?? APP_URL.'/'));
    if (!preg_match('/^[A-Za-z0-9_.-]{1,80}$/', $topic)) fail('Tópico inválido.');
    if ($title === '' || mb_strlen($title) > 90) fail('Título inválido.');
    if ($desc === '' || mb_strlen($desc) > 500) fail('Descrição inválida.');
    if (!preg_match('#^https://[^\s]+$#i', $link)) fail('Link deve ser HTTPS.');
    $data = ['title'=>$title,'description'=>$desc,'link'=>$link];
    $image = trim((string)($in['image'] ?? ''));
    if ($image !== '') {
        if (!preg_match('#^https://[^\s]+$#i', $image)) fail('Imagem deve ser HTTPS.');
        $data['image'] = $image;
    }
    send_fcm(['topic'=>$topic,'data'=>$data,'android'=>['priority'=>'high']], $config);
    json_out(['ok'=>true,'message'=>'Notificação enviada.']);
}

if ($path === '/api/search') {
    $q = trim((string)($_GET['q'] ?? ''));
    if ($q === '' || mb_strlen($q) > 120) json_out(['ok'=>true,'results'=>[]]);
    $data = tmdb_get('/search/multi', ['query'=>$q, 'include_adult'=>'false']);
    $results = [];
    foreach (($data['results'] ?? []) as $r) {
        $t = $r['media_type'] ?? '';
        if ($t !== 'movie' && $t !== 'tv') continue;
        $results[] = [
            'id'=>$r['id'], 'type'=>$t,
            'title'=>$r['title'] ?? $r['name'] ?? '',
            'year'=>substr((string)($r['release_date'] ?? $r['first_air_date'] ?? ''), 0, 4),
            'poster'=>img($r['poster_path'] ?? '', 'w342'),
            'rating'=>round((float)($r['vote_average'] ?? 0), 1),
            'overview'=>$r['overview'] ?? '',
        ];
    }
    json_out(['ok'=>true,'results'=>$results]);
}

if ($path === '/api/trending') {
    $type = ($_GET['type'] ?? 'movie') === 'tv' ? 'tv' : 'movie';
    $data = tmdb_get('/trending/'.$type.'/day');
    $items = [];
    foreach (($data['results'] ?? []) as $r) {
        $items[] = [
            'id'=>$r['id'], 'type'=>$type,
            'title'=>$r['title'] ?? $r['name'] ?? '',
            'year'=>substr((string)($r['release_date'] ?? $r['first_air_date'] ?? ''), 0, 4),
            'poster'=>img($r['poster_path'] ?? '', 'w342'),
            'rating'=>round((float)($r['vote_average'] ?? 0), 1),
        ];
    }
    json_out(['ok'=>true,'results'=>$items]);
}

// ============ PÁGINA HTML ============
$page = $_GET['p'] ?? 'notify';
$allowed = ['notify','trending','search'];
if (!in_array($page, $allowed, true)) $page = 'notify';

$defaultTopic = h((string)($config['default_topic'] ?? 'playmoz'));

// Ícones SVG (otimizados, inline)
$icons = [
    'send' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg>',
    'fire' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M8.5 14.5A2.5 2.5 0 0 0 11 12c0-1.38-.5-2-1-3-1.072-2.143-.224-4.054 2-6 .5 2.5 2 4.9 4 6.5 2 1.6 3 3.5 3 5.5a7 7 0 1 1-14 0c0-1.153.433-2.294 1-3a2.5 2.5 0 0 0 2.5 2.5z"/></svg>',
    'search' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>',
    'play' => '<svg viewBox="0 0 24 24" fill="currentColor"><path d="M8 5v14l11-7z"/></svg>',
    'star' => '<svg viewBox="0 0 24 24" fill="currentColor"><path d="M12 17.27L18.18 21l-1.64-7.03L22 9.24l-7.19-.61L12 2 9.19 8.63 2 9.24l5.46 4.73L5.82 21z"/></svg>',
    'external' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/><polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/></svg>',
];
?>
<!doctype html>
<html lang="pt-PT">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="theme-color" content="#0a0d14">
<title>PlayMoz · Painel</title>
<style>
:root{
  --bg0:#060810; --bg1:#0f1420; --glass:rgba(20,26,38,.55);
  --glass-strong:rgba(20,26,38,.75); --line:rgba(255,255,255,.08);
  --line-strong:rgba(255,255,255,.14); --text:#f1f4f9; --muted:#9aa4b8;
  --red:#e50914; --red2:#f53540; --green:#22c55e; --gold:#fbbf24;
  --radius:22px; --shadow:0 18px 60px rgba(0,0,0,.55);
}
*{box-sizing:border-box;-webkit-tap-highlight-color:transparent}
html,body{margin:0;padding:0;min-height:100vh;color:var(--text);
  font:15px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",system-ui,sans-serif;
  background:var(--bg0);overflow-x:hidden}
body::before{content:"";position:fixed;inset:0;z-index:-2;
  background:
    radial-gradient(1000px 600px at 85% -10%,rgba(229,9,20,.22),transparent 60%),
    radial-gradient(800px 500px at -10% 30%,rgba(80,40,160,.16),transparent 55%),
    radial-gradient(700px 700px at 50% 110%,rgba(20,60,120,.18),transparent 60%),
    linear-gradient(180deg,var(--bg0),var(--bg1))}
body::after{content:"";position:fixed;inset:0;z-index:-1;pointer-events:none;
  background-image:radial-gradient(rgba(255,255,255,.04) 1px,transparent 1px);
  background-size:3px 3px;opacity:.4}
a{color:inherit;text-decoration:none}
svg{width:1em;height:1em;display:inline-block;vertical-align:-.15em}

/* Layout */
.wrap{max-width:1180px;margin:0 auto;padding:20px 14px 100px}
.topbar{display:flex;align-items:center;gap:14px;padding:12px 16px;margin-bottom:20px;
  background:var(--glass);backdrop-filter:blur(22px) saturate(160%);
  -webkit-backdrop-filter:blur(22px) saturate(160%);
  border:1px solid var(--line);border-radius:var(--radius);box-shadow:var(--shadow);
  position:sticky;top:12px;z-index:50}
.brand{display:flex;align-items:center;gap:12px;flex:1;min-width:0}
.logo{width:44px;height:44px;border-radius:14px;flex-shrink:0;
  background:linear-gradient(135deg,#ff2d3a,#a10610);display:grid;place-items:center;
  font-size:22px;color:#fff;box-shadow:0 8px 24px rgba(229,9,20,.45),inset 0 1px 0 rgba(255,255,255,.25)}
.brand h1{margin:0;font-size:17px;font-weight:800;letter-spacing:-.3px}
.brand p{margin:2px 0 0;font-size:12px;color:var(--muted)}

/* Nav tabs */
.tabs{display:flex;gap:6px;padding:6px;background:rgba(0,0,0,.28);border-radius:16px;border:1px solid var(--line)}
.tab{display:flex;align-items:center;gap:8px;padding:10px 14px;border-radius:12px;
  font-size:13px;font-weight:700;color:var(--muted);cursor:pointer;border:0;
  background:transparent;transition:all .2s;white-space:nowrap}
.tab svg{width:16px;height:16px}
.tab:hover{color:#fff;background:rgba(255,255,255,.06)}
.tab.active{color:#fff;background:linear-gradient(135deg,rgba(229,9,20,.9),rgba(160,10,18,.9));
  box-shadow:0 6px 20px rgba(229,9,20,.35),inset 0 1px 0 rgba(255,255,255,.2)}
@media(max-width:720px){.tab span{display:none}.tab{padding:10px 12px}}

/* Panels */
.panel{display:none;animation:fadeIn .35s ease}
.panel.active{display:block}
@keyframes fadeIn{from{opacity:0;transform:translateY(8px)}to{opacity:1;transform:none}}

/* Glass card */
.glass{background:var(--glass);backdrop-filter:blur(24px) saturate(170%);
  -webkit-backdrop-filter:blur(24px) saturate(170%);
  border:1px solid var(--line);border-radius:var(--radius);box-shadow:var(--shadow);
  padding:22px}
.glass + .glass{margin-top:18px}

/* Form */
.grid{display:grid;grid-template-columns:1fr 1fr;gap:16px}
@media(max-width:640px){.grid{grid-template-columns:1fr}}
.full{grid-column:1/-1}
label{display:flex;align-items:center;gap:6px;font-size:12px;font-weight:700;
  color:var(--muted);margin-bottom:8px;text-transform:uppercase;letter-spacing:.4px}
input,textarea{width:100%;background:rgba(0,0,0,.35);color:#fff;
  border:1px solid var(--line-strong);border-radius:14px;padding:13px 15px;
  font:inherit;transition:all .2s;outline:none}
input:focus,textarea:focus{border-color:rgba(229,9,20,.6);background:rgba(0,0,0,.5);
  box-shadow:0 0 0 4px rgba(229,9,20,.12)}
textarea{min-height:120px;resize:vertical}
button{font:inherit;cursor:pointer;border:0;outline:none}
.btn{display:flex;align-items:center;justify-content:center;gap:10px;width:100%;
  margin-top:18px;padding:15px;border-radius:14px;
  background:linear-gradient(135deg,#ff2d3a,#a10610);color:#fff;
  font-weight:800;font-size:15px;letter-spacing:.3px;
  box-shadow:0 12px 32px rgba(229,9,20,.4),inset 0 1px 0 rgba(255,255,255,.25);
  transition:transform .15s,box-shadow .2s}
.btn:hover{transform:translateY(-1px);box-shadow:0 16px 40px rgba(229,9,20,.5)}
.btn:active{transform:translateY(1px)}
.btn:disabled{opacity:.6;cursor:not-allowed;transform:none}

/* Status */
.status{display:none;margin-top:16px;padding:14px 16px;border-radius:14px;
  font-size:14px;font-weight:600;border:1px solid transparent;align-items:center;gap:10px}
.status.show{display:flex}
.status.ok{background:rgba(34,197,94,.14);color:#8affb0;border-color:rgba(34,197,94,.3)}
.status.err{background:rgba(239,68,68,.14);color:#ffb0b5;border-color:rgba(239,68,68,.3)}

/* Hint */
.hint{margin:16px 0 0;font-size:12px;color:var(--muted);line-height:1.6}
.hint code{background:rgba(0,0,0,.4);padding:2px 7px;border-radius:6px;
  font-family:ui-monospace,monospace;font-size:11px;border:1px solid var(--line)}

/* Section title */
.stitle{display:flex;align-items:center;gap:10px;margin:0 0 16px;
  font-size:18px;font-weight:800;letter-spacing:-.3px}
.stitle svg{width:20px;height:20px;color:var(--red2)}

/* Search bar */
.searchbar{display:flex;gap:10px;margin-bottom:20px}
.searchbar input{flex:1;padding:14px 18px;border-radius:14px;
  background:rgba(0,0,0,.35);border:1px solid var(--line-strong);color:#fff;font:inherit}
.searchbar .btn{margin:0;width:auto;padding:14px 22px;flex-shrink:0}
.searchbar .btn span{display:none}
@media(max-width:520px){.searchbar .btn span{display:none}}

/* Media grid */
.media{display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:16px}
@media(max-width:480px){.media{grid-template-columns:repeat(2,1fr);gap:12px}}
.card{background:rgba(0,0,0,.35);border:1px solid var(--line);border-radius:16px;
  overflow:hidden;transition:transform .2s,border-color .2s,box-shadow .2s;position:relative}
.card:hover{transform:translateY(-4px);border-color:rgba(229,9,20,.5);
  box-shadow:0 16px 36px rgba(229,9,20,.18)}
.card .poster{position:relative;aspect-ratio:2/3;background:rgba(255,255,255,.03);overflow:hidden}
.card .poster img{width:100%;height:100%;object-fit:cover;display:block;transition:transform .4s}
.card:hover .poster img{transform:scale(1.06)}
.card .poster .noimg{width:100%;height:100%;display:grid;place-items:center;color:var(--muted);font-size:36px}
.card .poster .badge{position:absolute;top:8px;right:8px;
  background:rgba(0,0,0,.75);backdrop-filter:blur(8px);
  padding:4px 8px;border-radius:8px;font-size:11px;font-weight:800;
  display:flex;align-items:center;gap:4px;color:var(--gold);border:1px solid rgba(251,191,36,.3)}
.card .poster .badge svg{width:11px;height:11px}
.card .poster .type{position:absolute;top:8px;left:8px;
  background:rgba(229,9,20,.9);padding:3px 8px;border-radius:8px;
  font-size:10px;font-weight:800;text-transform:uppercase;letter-spacing:.5px}
.card .info{padding:10px 12px 14px}
.card .info h3{margin:0 0 4px;font-size:13px;font-weight:700;line-height:1.3;
  display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}
.card .info p{margin:0;font-size:11px;color:var(--muted)}
.card .playbtn{position:absolute;inset:0;display:grid;place-items:center;
  background:linear-gradient(180deg,transparent,rgba(0,0,0,.7));opacity:0;transition:opacity .2s}
.card:hover .playbtn{opacity:1}
.card .playbtn span{width:52px;height:52px;border-radius:50%;
  background:rgba(229,9,20,.95);display:grid;place-items:center;
  box-shadow:0 8px 24px rgba(229,9,20,.5)}
.card .playbtn svg{width:22px;height:22px;color:#fff;margin-left:2px}

/* Loader */
.loader{display:flex;align-items:center;justify-content:center;gap:12px;
  padding:40px 20px;color:var(--muted);font-size:14px}
.spinner{width:22px;height:22px;border-radius:50%;
  border:2.5px solid rgba(229,9,20,.25);border-top-color:var(--red2);
  animation:spin .8s linear infinite}
@keyframes spin{to{transform:rotate(360deg)}}

/* Empty */
.empty{padding:50px 20px;text-align:center;color:var(--muted)}
.empty svg{width:44px;height:44px;opacity:.4;margin-bottom:12px}
.empty p{margin:0;font-size:14px}

/* Stats */
.stats{display:grid;grid-template-columns:repeat(3,1fr);gap:12px;margin-bottom:18px}
@media(max-width:520px){.stats{grid-template-columns:1fr}}
.stat{background:rgba(0,0,0,.3);border:1px solid var(--line);border-radius:14px;
  padding:14px;display:flex;flex-direction:column;gap:4px}
.stat .lbl{font-size:11px;color:var(--muted);text-transform:uppercase;letter-spacing:.5px;font-weight:700}
.stat .val{font-size:18px;font-weight:800}

/* Subtabs */
.subtabs{display:flex;gap:8px;margin-bottom:18px;flex-wrap:wrap}
.subtab{padding:9px 16px;border-radius:12px;font-size:13px;font-weight:700;
  color:var(--muted);background:rgba(0,0,0,.3);border:1px solid var(--line);
  cursor:pointer;transition:all .2s}
.subtab:hover{color:#fff;border-color:var(--line-strong)}
.subtab.active{color:#fff;background:linear-gradient(135deg,rgba(229,9,20,.9),rgba(160,10,18,.9));
  border-color:transparent;box-shadow:0 6px 18px rgba(229,9,20,.3)}
</style>
</head>
<body>
<main class="wrap">
  <header class="topbar">
    <div class="brand">
      <div class="logo"><?= $icons['play'] ?></div>
      <div>
        <h1>PlayMoz</h1>
        <p>Painel de controlo</p>
      </div>
    </div>
    <nav class="tabs">
      <button class="tab <?= $page==='notify'?'active':'' ?>" data-page="notify">
        <?= $icons['send'] ?><span>Enviar</span>
      </button>
      <button class="tab <?= $page==='trending'?'active':'' ?>" data-page="trending">
        <?= $icons['fire'] ?><span>Populares</span>
      </button>
      <button class="tab <?= $page==='search'?'active':'' ?>" data-page="search">
        <?= $icons['search'] ?><span>Pesquisar</span>
      </button>
    </nav>
  </header>

  <!-- PAINEL: NOTIFICAR -->
  <section class="panel <?= $page==='notify'?'active':'' ?>" id="p-notify">
    <div class="glass">
      <h2 class="stitle"><?= $icons['send'] ?> Enviar notificação FCM</h2>
      <div class="grid">
        <div>
          <label>Tópico</label>
          <input id="f-topic" value="<?= $defaultTopic ?>" placeholder="playmoz">
        </div>
        <div>
          <label>Título</label>
          <input id="f-title" value="Nova novidade no PlayMoz" maxlength="90">
        </div>
        <div class="full">
          <label>Descrição</label>
          <textarea id="f-desc" maxlength="500">Tem uma nova atualização para si.</textarea>
        </div>
        <div class="full">
          <label>Link HTTPS (abre na app)</label>
          <input id="f-link" value="<?= h(APP_URL) ?>/">
        </div>
        <div class="full">
          <label>Imagem HTTPS (opcional)</label>
          <input id="f-image" placeholder="https://exemplo.com/imagem.jpg">
        </div>
      </div>
      <button class="btn" id="btn-send">
        <?= $icons['send'] ?> Enviar notificação
      </button>
      <div class="status" id="send-status"></div>
      <p class="hint">A chave Firebase nunca é exposta. Configure <code>GOOGLE_APPLICATION_CREDENTIALS</code> no servidor.</p>
    </div>
  </section>

  <!-- PAINEL: POPULARES -->
  <section class="panel <?= $page==='trending'?'active':'' ?>" id="p-trending">
    <div class="glass">
      <h2 class="stitle"><?= $icons['fire'] ?> Populares de hoje</h2>
      <div class="subtabs">
        <button class="subtab active" data-type="movie">Filmes</button>
        <button class="subtab" data-type="tv">Séries</button>
      </div>
      <div class="media" id="trending-grid">
        <div class="loader"><div class="spinner"></div> A carregar…</div>
      </div>
    </div>
  </section>

  <!-- PAINEL: PESQUISAR -->
  <section class="panel <?= $page==='search'?'active':'' ?>" id="p-search">
    <div class="glass">
      <h2 class="stitle"><?= $icons['search'] ?> Pesquisar filmes e séries</h2>
      <form class="searchbar" id="search-form" onsubmit="return false">
        <input id="q" placeholder="Ex.: Stranger Things, Inception…" autocomplete="off">
        <button class="btn" type="submit"><?= $icons['search'] ?></button>
      </form>
      <div id="search-results">
        <div class="empty">
          <?= $icons['search'] ?>
          <p>Escreva um título e prima Enter.</p>
        </div>
      </div>
    </div>
  </section>
</main>

<script>
const $ = id => document.getElementById(id);
const TMDB_IMG = '<?= TMDB_IMG ?>';
const APP_URL = '<?= APP_URL ?>';
const SVG = {
  star: <?= json_encode($icons['star']) ?>,
  play: <?= json_encode($icons['play']) ?>,
  external: <?= json_encode($icons['external']) ?>,
  search: <?= json_encode($icons['search']) ?>
};

/* Navegação por abas */
function go(page){
  history.replaceState(null,'', '?p='+page);
  document.querySelectorAll('.panel').forEach(p=>p.classList.remove('active'));
  document.querySelectorAll('.tab').forEach(t=>t.classList.remove('active'));
  $('p-'+page)?.classList.add('active');
  document.querySelector(`.tab[data-page="${page}"]`)?.classList.add('active');
  if(page==='trending' && !$('trending-grid').dataset.loaded) loadTrending('movie');
}
document.querySelectorAll('.tab').forEach(t=>t.onclick=()=>go(t.dataset.page));

/* Enviar notificação */
$('btn-send').onclick = async () => {
  const st = $('send-status'), btn = $('btn-send');
  const body = {
    topic: $('f-topic').value.trim(),
    title: $('f-title').value.trim(),
    description: $('f-desc').value.trim(),
    link: $('f-link').value.trim(),
    image: $('f-image').value.trim()
  };
  btn.disabled = true;
  st.className = 'status show';
  st.textContent = 'A enviar…';
  try{
    const r = await fetch('?p=notify&api=1', {
      method:'POST',
      headers:{'Content-Type':'application/json'},
      body: JSON.stringify(body)
    });
    const j = await r.json();
    if(!r.ok || !j.ok) throw Error(j.error || 'Falha no envio');
    st.className = 'status show ok';
    st.textContent = '✓ ' + (j.message || 'Enviado.');
  }catch(e){
    st.className = 'status show err';
    st.textContent = '✗ ' + e.message;
  }finally{
    btn.disabled = false;
  }
};

/* Card de media */
function mediaCard(item){
  const url = item.type === 'movie'
    ? APP_URL + '/filme/' + item.id
    : APP_URL + '/serie/' + item.id;
  const poster = item.poster
    ? `<img src="${item.poster}" alt="" loading="lazy">`
    : `<div class="noimg">${SVG.play}</div>`;
  const rating = item.rating > 0
    ? `<span class="badge">${SVG.star} ${item.rating}</span>` : '';
  const type = item.type === 'movie' ? 'Filme' : 'Série';
  return `<a class="card" href="${url}" target="_blank" rel="noopener">
    <div class="poster">
      ${poster}
      ${rating}
      <span class="type">${type}</span>
      <div class="playbtn"><span>${SVG.play}</span></div>
    </div>
    <div class="info">
      <h3>${item.title || 'Sem título'}</h3>
      <p>${item.year || '—'}</p>
    </div>
  </a>`;
}

function renderGrid(container, items){
  if(!items.length){
    container.innerHTML = `<div class="empty">${SVG.search}<p>Nenhum resultado.</p></div>`;
    return;
  }
  container.innerHTML = `<div class="media">${items.map(mediaCard).join('')}</div>`;
}

/* Populares */
async function loadTrending(type){
  const grid = $('trending-grid');
  grid.innerHTML = '<div class="loader"><div class="spinner"></div> A carregar…</div>';
  try{
    const r = await fetch('?api=trending&type=' + type);
    const j = await r.json();
    renderGrid(grid, j.results || []);
    grid.dataset.loaded = '1';
  }catch(e){
    grid.innerHTML = `<div class="empty"><p>Erro ao carregar.</p></div>`;
  }
}
document.querySelectorAll('.subtab').forEach(t=>{
  t.onclick = () => {
    document.querySelectorAll('.subtab').forEach(x=>x.classList.remove('active'));
    t.classList.add('active');
    loadTrending(t.dataset.type);
  };
});

/* Pesquisar */
let searchTimer;
$('search-form').onsubmit = doSearch;
$('q').oninput = () => {
  clearTimeout(searchTimer);
  searchTimer = setTimeout(doSearch, 450);
};
async function doSearch(){
  const q = $('q').value.trim();
  const box = $('search-results');
  if(q.length < 2){
    box.innerHTML = `<div class="empty">${SVG.search}<p>Escreva pelo menos 2 caracteres.</p></div>`;
    return;
  }
  box.innerHTML = '<div class="loader"><div class="spinner"></div> A pesquisar…</div>';
  try{
    const r = await fetch('?api=search&q=' + encodeURIComponent(q));
    const j = await r.json();
    renderGrid(box, j.results || []);
  }catch(e){
    box.innerHTML = `<div class="empty"><p>Erro na pesquisa.</p></div>`;
  }
}

/* Inicialização */
if(location.search.includes('p=trending')) loadTrending('movie');
if(location.search.includes('p=search')) $('q').focus();
</script>
</body>
</html>