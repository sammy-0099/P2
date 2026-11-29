<?php
declare(strict_types=1);

/* ===== SENHA DO PAINEL (altere aqui) ===== */
const PANEL_PASSWORD = 'sp-admin-2024-master';
const DB_FILE = __DIR__ . '/.cinevs-db.json';

if (!is_file(DB_FILE)) file_put_contents(DB_FILE, json_encode(['vip_keys'=>[],'sessions'=>[]]));

$msg = '';
$msgType = '';
$geradas = [];
$logado = !empty($_SESSION['panel_auth']);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['password'])) {
    if (hash_equals(PANEL_PASSWORD, (string)$_POST['password'])) {
        $_SESSION['panel_auth'] = true; $logado = true;
    } else {
        $msg = 'Senha incorreta.'; $msgType = 'error';
    }
}
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
$logado = !empty($_SESSION['panel_auth']);

if ($logado && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $db = json_decode(file_get_contents(DB_FILE), true) ?: ['vip_keys'=>[],'sessions'=>[]];
    
    if ($_POST['action'] === 'generate') {
        $days = max(1, (int)($_POST['days'] ?? 30));
        $count = max(1, min(100, (int)($_POST['count'] ?? 1)));
        for ($i = 0; $i < $count; $i++) {
            do { $key = strtoupper(substr(bin2hex(random_bytes(6)), 0, 12)); }
            while (isset($db['vip_keys'][$key]));
            $db['vip_keys'][$key] = ['days'=>$days,'created_at'=>time(),'expires'=>0,'used_by'=>null];
            $geradas[] = $key;
        }
        file_put_contents(DB_FILE, json_encode($db, JSON_PRETTY_PRINT));
        $msg = count($geradas) . " chave(s) de $days dias gerada(s) com sucesso!"; $msgType = 'success';
    }
    
    if ($_POST['action'] === 'delete_key' && !empty($_POST['key'])) {
        unset($db['vip_keys'][$_POST['key']]);
        file_put_contents(DB_FILE, json_encode($db, JSON_PRETTY_PRINT));
        $msg = 'Chave eliminada.'; $msgType = 'success';
    }
    
    if ($_POST['action'] === 'revoke_device' && !empty($_POST['device'])) {
        unset($db['sessions'][$_POST['device']]);
        file_put_contents(DB_FILE, json_encode($db, JSON_PRETTY_PRINT));
        $msg = 'Acesso revogado.'; $msgType = 'success';
    }
    
    if ($_POST['action'] === 'logout') {
        session_destroy();
        header('Location: a.php'); exit;
    }
    
    $db = json_decode(file_get_contents(DB_FILE), true) ?: ['vip_keys'=>[],'sessions'=>[]];
}

$db = $logado ? (json_decode(@file_get_contents(DB_FILE), true) ?: ['vip_keys'=>[],'sessions'=>[]]) : ['vip_keys'=>[],'sessions'=>[]];
$totalKeys = count($db['vip_keys']);
$usedKeys = count(array_filter($db['vip_keys'], fn($k) => !empty($k['used_by'])));
$activeSessions = count(array_filter($db['sessions'], fn($s) => (int)($s['expires'] ?? 0) > time()));
?>
<!doctype html>
<html lang="pt">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Short Play · Admin</title>
<style>
:root{color-scheme:dark;--bg:#07080c;--line:rgba(255,255,255,.09);--gold:#ffb800;--gold-2:#ffd84d;--blue:#2452f0;--purple:#6a3cff;--green:#25D366;--red:#ff4b4b}
*{box-sizing:border-box}html,body{margin:0;padding:0;background:var(--bg);color:#fff;font:14px/1.5 Inter,system-ui,-apple-system,sans-serif;min-height:100dvh}
body{background:radial-gradient(ellipse at 50% 0%,#1b2440 0,transparent 50%),var(--bg);display:flex;align-items:center;justify-content:center;padding:20px}
button,input{font:inherit}
.login-box{width:100%;max-width:420px;background:rgba(16,17,22,.85);backdrop-filter:blur(24px);border:1px solid rgba(255,255,255,.1);border-radius:28px;padding:40px 32px;box-shadow:0 30px 80px rgba(0,0,0,.8);text-align:center;position:relative;overflow:hidden}
.login-box::before{content:"";position:absolute;top:-50%;left:-30%;width:160%;height:160%;background:radial-gradient(circle at 50% 20%,rgba(255,184,0,.15),transparent 50%);pointer-events:none}
.login-logo{width:80px;height:80px;margin:0 auto 20px;background:linear-gradient(145deg,rgba(255,184,0,.2),rgba(255,140,0,.05));border-radius:50%;display:grid;place-items:center;border:1px solid rgba(255,184,0,.35);box-shadow:0 0 30px rgba(255,184,0,.3);position:relative}
.login-logo svg{width:40px;height:40px}
.login-box h1{font-size:24px;font-weight:900;letter-spacing:-.5px;margin:0 0 6px;background:linear-gradient(135deg,#ffe9a8,#ffb800 60%,#ff8c00);-webkit-background-clip:text;background-clip:text;-webkit-text-fill-color:transparent}
.login-box p{font-size:12px;color:#8f93a3;margin:0 0 26px}
.field{display:flex;align-items:center;background:rgba(0,0,0,.35);border:1.5px solid rgba(255,255,255,.12);border-radius:14px;padding:0 16px;height:52px;transition:.25s;margin-bottom:14px}
.field:focus-within{border-color:var(--gold);box-shadow:0 0 0 4px rgba(255,184,0,.12)}
.field svg{width:18px;height:18px;stroke:#6b7183;flex:none;margin-right:10px}
.field input{background:none;border:0;outline:0;color:#fff;font-size:15px;width:100%;height:100%}
.btn{background:linear-gradient(135deg,#ffd84d,#ffb800 45%,#ff8c00);color:#3a2200;font-weight:900;width:100%;padding:15px;border-radius:13px;font-size:14.5px;border:0;cursor:pointer;box-shadow:0 6px 20px rgba(255,150,0,.35);transition:.2s;display:flex;justify-content:center;align-items:center;gap:8px}
.btn:hover{transform:translateY(-2px);box-shadow:0 10px 28px rgba(255,150,0,.5)}
.msg{padding:10px 14px;border-radius:10px;font-size:12px;margin-bottom:14px}
.msg.error{background:rgba(255,75,75,.12);border:1px solid rgba(255,75,75,.35);color:#ff8080}
.msg.success{background:rgba(37,211,102,.12);border:1px solid rgba(37,211,102,.35);color:#8fd19e}

/* PAINEL */
.panel{width:100%;max-width:900px;margin:0 auto}
.panel-head{display:flex;justify-content:space-between;align-items:center;margin-bottom:24px;flex-wrap:wrap;gap:12px}
.panel-title{display:flex;align-items:center;gap:12px}
.panel-title h1{font-size:22px;font-weight:900;margin:0;letter-spacing:-.5px}
.panel-title h1 span{background:linear-gradient(135deg,#ffe9a8,#ffb800);-webkit-background-clip:text;background-clip:text;-webkit-text-fill-color:transparent}
.btn-logout{background:rgba(255,75,75,.12);border:1px solid rgba(255,75,75,.35);color:#ff8080;padding:9px 16px;border-radius:10px;font-weight:700;font-size:12px;cursor:pointer;transition:.2s}
.btn-logout:hover{background:rgba(255,75,75,.2)}
.stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:12px;margin-bottom:20px}
.stat{background:rgba(255,255,255,.04);border:1px solid var(--line);border-radius:16px;padding:18px;position:relative;overflow:hidden}
.stat::before{content:"";position:absolute;top:0;left:0;width:3px;height:100%;background:linear-gradient(180deg,var(--gold),transparent)}
.stat-label{font-size:10.5px;font-weight:800;text-transform:uppercase;letter-spacing:1.2px;color:#8f93a3;margin-bottom:6px}
.stat-value{font-size:28px;font-weight:900;color:#fff;line-height:1}
.card{background:rgba(255,255,255,.03);border:1px solid var(--line);border-radius:18px;padding:22px;margin-bottom:16px}
.card h2{font-size:15px;font-weight:850;margin:0 0 16px;display:flex;align-items:center;gap:8px}
.card h2 svg{width:18px;height:18px;color:var(--gold-2)}
.form-row{display:flex;gap:12px;align-items:flex-end;flex-wrap:wrap}
.form-row label{flex:1;min-width:100px;font-size:11px;font-weight:700;color:#8f93a3;text-transform:uppercase;letter-spacing:1px}
.form-row label input{display:block;width:100%;margin-top:6px;background:rgba(0,0,0,.35);border:1.5px solid rgba(255,255,255,.12);border-radius:10px;padding:10px 14px;color:#fff;font-size:14px;outline:none;transition:.2s}
.form-row label input:focus{border-color:var(--gold);box-shadow:0 0 0 3px rgba(255,184,0,.12)}
.form-row .btn{width:auto;padding:11px 22px;font-size:13px}
table{width:100%;border-collapse:collapse;font-size:12.5px}
th{text-align:left;padding:10px 8px;border-bottom:1px solid var(--line);font-size:10px;font-weight:800;text-transform:uppercase;letter-spacing:1px;color:#8f93a3}
td{padding:12px 8px;border-bottom:1px solid rgba(255,255,255,.04);vertical-align:middle}
td code{font-family:ui-monospace,monospace;background:rgba(255,184,0,.1);color:var(--gold-2);padding:3px 8px;border-radius:6px;font-size:11.5px;letter-spacing:1px}
.badge{display:inline-block;padding:3px 9px;border-radius:8px;font-size:10px;font-weight:800;text-transform:uppercase;letter-spacing:.5px}
.badge.used{background:rgba(255,75,75,.15);color:#ff8080;border:1px solid rgba(255,75,75,.3)}
.badge.free{background:rgba(37,211,102,.15);color:#8fd19e;border:1px solid rgba(37,211,102,.3)}
.badge.active{background:rgba(37,211,102,.15);color:#8fd19e;border:1px solid rgba(37,211,102,.3)}
.badge.expired{background:rgba(255,255,255,.08);color:#8f93a3;border:1px solid var(--line)}
.btn-sm{background:rgba(255,75,75,.12);border:1px solid rgba(255,75,75,.3);color:#ff8080;padding:5px 10px;border-radius:7px;font-size:10.5px;font-weight:700;cursor:pointer;transition:.2s}
.btn-sm:hover{background:rgba(255,75,75,.25)}
.empty-row{text-align:center;padding:30px 10px;color:#6b7183;font-size:12px}
.generated-box{background:rgba(37,211,102,.08);border:1px solid rgba(37,211,102,.3);border-radius:14px;padding:18px;margin-top:16px}
.generated-box h3{font-size:13px;color:#8fd19e;margin:0 0 12px;font-weight:800}
.generated-list{display:flex;flex-wrap:wrap;gap:8px}
.generated-list code{font-family:ui-monospace,monospace;background:rgba(0,0,0,.4);color:var(--gold-2);padding:8px 14px;border-radius:8px;font-size:13px;letter-spacing:2px;font-weight:800;border:1px solid rgba(255,184,0,.2);cursor:pointer}
.generated-list code:hover{background:rgba(255,184,0,.1)}
@media(max-width:600px){table{font-size:11px}td,th{padding:8px 4px}.stat-value{font-size:22px}}
</style>
</head>
<body>

<?php if (!$logado): ?>
<div class="login-box">
    <div class="login-logo">
        <svg viewBox="0 0 32 32" fill="none"><defs><linearGradient id="lg" x1="0" y1="0" x2="0" y2="1"><stop offset="0%" stop-color="#ffe066"/><stop offset="100%" stop-color="#ff8c00"/></linearGradient></defs><path d="M4 9l6 5 6-9 6 9 6-5-2.5 15h-19L4 9z" fill="url(#lg)" stroke="#c47f00" stroke-width="0.8"/><circle cx="16" cy="20.5" r="1.8" fill="#7a4a00"/></svg>
    </div>
    <h1>Painel Admin</h1>
    <p>Short Play · Gestão de chaves VIP</p>
    <?php if ($msg): ?><div class="msg <?=$msgType?>"><?=h($msg)?></div><?php endif; ?>
    <form method="post">
        <div class="field">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
            <input type="password" name="password" placeholder="Digite a senha" required autofocus>
        </div>
        <button type="submit" class="btn">Entrar no painel</button>
    </form>
</div>
<?php else: ?>

<div class="panel">
    <div class="panel-head">
        <div class="panel-title">
            <div class="login-logo" style="width:52px;height:52px;margin:0"><svg viewBox="0 0 32 32" fill="none" style="width:26px;height:26px"><path d="M4 9l6 5 6-9 6 9 6-5-2.5 15h-19L4 9z" fill="url(#lg)" stroke="#c47f00" stroke-width="0.8"/><circle cx="16" cy="20.5" r="1.8" fill="#7a4a00"/></svg></div>
            <h1>Painel <span>Admin</span></h1>
        </div>
        <form method="post" style="margin:0"><input type="hidden" name="action" value="logout"><button class="btn-logout">Sair</button></form>
    </div>
    
    <?php if ($msg): ?><div class="msg <?=$msgType?>"><?=h($msg)?></div><?php endif; ?>
    
    <div class="stats">
        <div class="stat"><div class="stat-label">Total de chaves</div><div class="stat-value"><?=$totalKeys?></div></div>
        <div class="stat"><div class="stat-label">Chaves usadas</div><div class="stat-value"><?=$usedKeys?></div></div>
        <div class="stat"><div class="stat-label">VIPs ativos</div><div class="stat-value"><?=$activeSessions?></div></div>
    </div>
    
    <div class="card">
        <h2><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><circle cx="8" cy="15" r="4"/><path d="m10.85 12.15 8.4-8.4M18 5l2 2M15 8l2 2"/></svg> Gerar novas chaves</h2>
        <form method="post">
            <input type="hidden" name="action" value="generate">
            <div class="form-row">
                <label>Dias de VIP<input type="number" name="days" value="30" min="1" required></label>
                <label>Quantidade<input type="number" name="count" value="5" min="1" max="100" required></label>
                <button type="submit" class="btn">Gerar</button>
            </div>
        </form>
        <?php if ($geradas): ?>
        <div class="generated-box">
            <h3>✓ Chaves geradas (clique para copiar)</h3>
            <div class="generated-list">
                <?php foreach ($geradas as $g): ?><code onclick="navigator.clipboard.writeText('<?=h($g)?>');this.textContent='Copiado!';setTimeout(()=>this.textContent='<?=h($g)?>',900)"><?=h($g)?></code><?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>
    </div>
    
    <div class="card">
        <h2><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M3 7l4 4 5-7 5 7 4-4-2 12H5L3 7z"/></svg> Chaves VIP (<?=$totalKeys?>)</h2>
        <div style="overflow-x:auto">
        <table>
            <thead><tr><th>Chave</th><th>Dias</th><th>Status</th><th>Criada</th><th></th></tr></thead>
            <tbody>
            <?php if (!$totalKeys): ?><tr><td colspan="5" class="empty-row">Nenhuma chave gerada ainda.</td></tr><?php endif; ?>
            <?php foreach ($db['vip_keys'] as $k => $v): ?>
            <tr>
                <td><code><?=h($k)?></code></td>
                <td><?=h($v['days'] ?? 30)?></td>
                <td><?=!empty($v['used_by']) ? '<span class="badge used">Usada</span>' : '<span class="badge free">Disponível</span>'?></td>
                <td style="font-size:11px;color:#8f93a3"><?=date('d/m/Y H:i', (int)($v['created_at'] ?? 0))?></td>
                <td><form method="post" style="margin:0" onsubmit="return confirm('Eliminar chave?')"><input type="hidden" name="action" value="delete_key"><input type="hidden" name="key" value="<?=h($k)?>"><button class="btn-sm">X</button></form></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    </div>
    
    <div class="card">
        <h2><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="5" y="2" width="14" height="20" rx="2"/><path d="M12 18h.01"/></svg> Dispositivos VIP ativos (<?=$activeSessions?>)</h2>
        <div style="overflow-x:auto">
        <table>
            <thead><tr><th>Device ID</th><th>Chave</th><th>Expira</th><th>Dias restantes</th><th></th></tr></thead>
            <tbody>
            <?php 
            $now = time(); $hasSessions = false;
            foreach ($db['sessions'] as $dev => $s): 
                $exp = (int)($s['expires'] ?? 0);
                $isActive = $exp > $now;
                if (!$isActive) continue;
                $hasSessions = true;
                $daysLeft = max(0, (int)ceil(($exp - $now) / 86400));
            ?>
            <tr>
                <td><code style="font-size:10.5px"><?=h(substr($dev, 0, 12))?>…</code></td>
                <td><code style="font-size:10.5px"><?=h($s['key'] ?? '—')?></code></td>
                <td style="font-size:11px;color:#8f93a3"><?=date('d/m/Y H:i', $exp)?></td>
                <td><span class="badge active"><?=$daysLeft?> dias</span></td>
                <td><form method="post" style="margin:0" onsubmit="return confirm('Revogar acesso VIP?')"><input type="hidden" name="action" value="revoke_device"><input type="hidden" name="device" value="<?=h($dev)?>"><button class="btn-sm">Revogar</button></form></td>
            </tr>
            <?php endforeach; ?>
            <?php if (!$hasSessions): ?><tr><td colspan="5" class="empty-row">Nenhum dispositivo VIP ativo.</td></tr><?php endif; ?>
            </tbody>
        </table>
        </div>
    </div>
</div>
<?php endif; ?>

</body>
</html>