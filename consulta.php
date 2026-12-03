<?php
declare(strict_types=1);

/**
 * Nexa Próspero - Link público de consulta de parcelas com Pix: /consulta/<empresa> (ou /consulta no subdomínio).
 *
 * O cliente digita CPF/CNPJ + data de nascimento/abertura (as duas do cadastro de Pessoas), vê as parcelas em aberto
 * do Contas a Receber com o valor do dia, marca as que quer pagar e paga com o QR Code Pix na tela. Quando o banco
 * confirma, as parcelas são baixadas sozinhas (config/portal_parcelas.php).
 *
 * Segurança: precisa dos DOIS dados certos (a mensagem de erro não diz qual errou); limite de tentativas por IP e por
 * documento (só o hash do documento é guardado); a sessão guarda só os ids das pessoas achadas (30 min); o valor e as
 * parcelas são sempre recalculados no servidor; Pix e consulta conferem a empresa e a pessoa da sessão.
 */

require_once __DIR__ . '/config/helpers.php';
require_once __DIR__ . '/config/pdo.php';
require_once __DIR__ . '/config/tenant.php';
require_once __DIR__ . '/config/load_config.php';
if (is_file(__DIR__ . '/config/ambiente.php')) require_once __DIR__ . '/config/ambiente.php';

$company = tenant_resolve_company($pdo, (string)($_GET['company'] ?? ''), true);
$cid = tenant_company_id($company);
require_once __DIR__ . '/config/portal_parcelas.php';
try { app_apply_company_timezone($pdo, 'America/Sao_Paulo'); } catch (Throwable $e) {}

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');

$https = (($_SERVER['HTTPS'] ?? '') === 'on') || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https'
  || stripos((string)($_SERVER['HTTP_CF_VISITOR'] ?? ''), 'https') !== false;
session_name('NEXAPARCELAS');
session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax']);
session_start();
if (empty($_SESSION['pp_csrf'])) $_SESSION['pp_csrf'] = bin2hex(random_bytes(16));
$csrf = (string)$_SESSION['pp_csrf'];

$ready = pp_ready($pdo);
$cfg = $ready ? pp_config($pdo, $cid) : pp_config_defaults();
$acesso = function_exists('tenant_access_status') ? tenant_access_status($pdo, $company) : ['allowed' => true];
$disponivel = $ready && !empty($cfg['ativo']) && !empty($acesso['allowed']);
$biz = [];
try { $biz = load_business_config($cid); } catch (Throwable $e) {}
$nomeEmpresa = trim((string)($company['name'] ?? '')) ?: 'Consulta de parcelas';
$logoFile = trim((string)($biz['logo']['file'] ?? ''));
$logoUrl = ($logoFile !== '' && !empty($biz['logo']['enabled'])) ? '/uploads/logos/' . rawurlencode(basename($logoFile)) : '';

// Sessão do cliente: só os ids das pessoas achadas, desta empresa, por 30 min sem uso.
$sess = $_SESSION['pp'][$cid] ?? null;
if (!is_array($sess) || time() - (int)($sess['at'] ?? 0) > 1800) { $sess = null; unset($_SESSION['pp'][$cid]); }
else { $_SESSION['pp'][$cid]['at'] = time(); }
$pessoas = $sess ? array_values(array_filter(array_map('intval', (array)($sess['people'] ?? [])))) : [];

// Endereço desta página para voltar depois do POST (mesmo caminho e parâmetros; só caminho local).
$self = (string)($_SERVER['REQUEST_URI'] ?? '/consulta');
if ($self === '' || $self[0] !== '/' || str_starts_with($self, '//') || preg_match('/[\r\n]/', $self)) $self = '/consulta';

$json = static function (array $d, int $code = 200): void {
  http_response_code($code);
  header('Content-Type: application/json; charset=utf-8');
  echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  exit;
};
$pixDaSessao = static function (int $pixId) use ($pdo, $cid, &$pessoas): array {
  $p = $pixId > 0 ? pp_pix_get($pdo, $cid, $pixId) : [];
  return ($p && in_array((int)$p['person_id'], $pessoas, true)) ? $p : [];
};

$erro = '';
$acao = (string)($_POST['acao'] ?? '');
if ($disponivel && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
  $csrfOk = hash_equals($csrf, (string)($_POST['csrf'] ?? ''));
  $ajax = in_array($acao, ['pix', 'status', 'simular'], true);
  if ($ajax) {
    if (!$csrfOk) $json(['ok' => false, 'erro' => 'A página expirou. Atualize e tente de novo.'], 419);
    if (!$pessoas) $json(['ok' => false, 'erro' => 'Sua consulta expirou. Digite os dados de novo.', 'sair' => true], 401);
    try {
      if ($acao === 'pix') {
        $ids = array_map('intval', (array)($_POST['ids'] ?? []));
        $p = pp_pix_criar($pdo, $cid, $pessoas, $ids, session_id());
        $json(['ok' => true, 'pix' => pp_pix_publico($p)]);
      }
      $p = $pixDaSessao((int)($_POST['pix'] ?? 0));
      if (!$p) $json(['ok' => false, 'erro' => 'Pix não encontrado.'], 404);
      if ($acao === 'simular') {
        if (strtoupper((string)$p['provider']) !== 'SIMULADO' || !pp_simulado()) $json(['ok' => false, 'erro' => 'Só na homologação.'], 403);
        $p = pp_pix_baixar($pdo, $cid, (int)$p['id'], date('Y-m-d H:i:s'), (float)$p['amount'], 'SIMULADO' . (int)$p['id']);
        $json(['ok' => true, 'pix' => pp_pix_publico($p)]);
      }
      $p = pp_pix_conferir($pdo, $cid, (int)$p['id'], 4);
      $json(['ok' => true, 'pix' => pp_pix_publico($p)]);
    } catch (RuntimeException $e) {
      $json(['ok' => false, 'erro' => $e->getMessage()], 422);
    } catch (Throwable $e) {
      error_log('[consulta ' . $cid . '] ' . $e->getMessage());
      $json(['ok' => false, 'erro' => 'Não foi possível concluir agora. Tente de novo em alguns minutos.'], 500);
    }
  }

  if ($acao === 'sair') {
    unset($_SESSION['pp'][$cid]);
    header('Location: ' . $self, true, 303);
    exit;
  }

  if ($acao === 'consultar') {
    $ip = substr((string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    $doc = pp_digits((string)($_POST['doc'] ?? ''));
    $data = pp_data((string)($_POST['data'] ?? ''));
    $docHash = hash('sha256', $cid . '|' . $doc);
    if (!$csrfOk || (string)($_POST['site'] ?? '') !== '') {
      $erro = 'A página expirou. Tente de novo.';
    } elseif (!pp_limite($pdo, $cid, $ip, $docHash)) {
      $erro = 'Muitas tentativas. Por segurança, aguarde alguns minutos e tente de novo.';
    } elseif (!((strlen($doc) === 11 && pp_cpf_valido($doc)) || (strlen($doc) === 14 && pp_cnpj_valido($doc)))) {
      $erro = 'CPF ou CNPJ inválido. Confira os números.';
    } elseif ($data === null) {
      $erro = 'Data inválida. Use o formato dia/mês/ano, ex.: 25/03/1980.';
    } else {
      try {
        $achadas = pp_pessoas($pdo, $cid, $doc, $data);
        if (!$achadas) {
          pp_tentativa($pdo, $cid, $ip, $docHash, false);
          $erro = 'Não encontramos cadastro com esses dados. Confira o ' . (strlen($doc) === 14 ? 'CNPJ e a data de abertura' : 'CPF e a data de nascimento') . '. Se estiverem certos, fale com a empresa.';
        } else {
          pp_tentativa($pdo, $cid, $ip, $docHash, true);
          session_regenerate_id(true);
          $primeiro = trim((string)$achadas[0]['name']);
          if (strlen($doc) === 11) $primeiro = (string)(preg_split('/\s+/', $primeiro)[0] ?? $primeiro);
          $_SESSION['pp'][$cid] = ['people' => array_map(static fn($r) => (int)$r['id'], $achadas), 'nome' => $primeiro, 'at' => time()];
          header('Location: ' . $self, true, 303);
          exit;
        }
      } catch (Throwable $e) {
        error_log('[consulta ' . $cid . '] ' . $e->getMessage());
        $erro = 'Não foi possível concluir a consulta agora. Tente de novo em alguns minutos.';
      }
    }
  }
}

$titulos = [];
$pendentes = [];
if ($disponivel && $pessoas) {
  try {
    $titulos = pp_titulos($pdo, $cid, $pessoas);
    $ph = implode(',', array_fill(0, count($pessoas), '?'));
    $st = $pdo->prepare("SELECT * FROM portal_parcelas_pix WHERE company_id=? AND person_id IN ($ph) AND status='AGUARDANDO' AND expires_at > ? ORDER BY id DESC LIMIT 3");
    $st->execute(array_merge([$cid], $pessoas, [date('Y-m-d H:i:s')]));
    $pendentes = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
  } catch (Throwable $e) {
    error_log('[consulta ' . $cid . '] ' . $e->getMessage());
    $erro = 'Não foi possível carregar as parcelas agora. Tente de novo em alguns minutos.';
  }
}
$moeda = static fn(float $v): string => 'R$ ' . number_format($v, 2, ',', '.');
$dataBr = static fn(string $d): string => $d !== '' && ($t = strtotime($d)) ? date('d/m/Y', $t) : '-';
$wa = (string)($cfg['whatsapp'] ?? '');
if ($wa !== '' && strlen($wa) <= 11) $wa = '55' . $wa;

// Cores a partir da cor escolhida (padrão: verde). Cor muito clara é escurecida para o texto branco continuar legível.
$tema = ['c' => '#00a884', 'c2' => '#008069', 'c3' => '#0b4f45', 'c4' => '#0e6b5c', 'c5' => '#0d6b4f', 'cl' => '#e7f8f2', 'cl2' => '#f0fbf7', 'cb' => '#bfeadb', 'ct' => '#c3e6dd'];
if (preg_match('/^#[0-9a-f]{6}$/i', (string)$cfg['cor'])) {
  $rgb = array_map('hexdec', str_split(substr((string)$cfg['cor'], 1), 2));
  $lum = static fn(array $c): float => (0.299 * $c[0] + 0.587 * $c[1] + 0.114 * $c[2]) / 255;
  $mix = static fn(array $c, array $com, float $t): array => array_map(static fn($a, $b) => (int)round($a + ($b - $a) * $t), $c, $com);
  while ($lum($rgb) > 0.6) $rgb = $mix($rgb, [0, 0, 0], 0.1);
  $hex = static fn(array $c): string => sprintf('#%02x%02x%02x', ...$c);
  $tema = ['c' => $hex($rgb), 'c2' => $hex($mix($rgb, [0, 0, 0], 0.22)), 'c3' => $hex($mix($rgb, [0, 0, 0], 0.55)), 'c4' => $hex($mix($rgb, [0, 0, 0], 0.38)),
    'c5' => $hex($mix($rgb, [0, 0, 0], 0.4)), 'cl' => $hex($mix($rgb, [255, 255, 255], 0.9)), 'cl2' => $hex($mix($rgb, [255, 255, 255], 0.94)),
    'cb' => $hex($mix($rgb, [255, 255, 255], 0.75)), 'ct' => $hex($mix($rgb, [255, 255, 255], 0.78))];
}
$temaCss = '';
foreach ($tema as $k => $v) $temaCss .= '--' . $k . ':' . $v . ';';
$h = 'pp_h';
?><!DOCTYPE html>
<html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Consulta de parcelas · <?= $h($nomeEmpresa) ?></title>
<style>
:root{<?= $temaCss ?>}
*{box-sizing:border-box}body{margin:0;font:16px/1.5 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;color:#111b21;background:#f0f2f5}
.topo{background:linear-gradient(135deg,var(--c3),var(--c4));color:#fff;padding:28px 20px 70px;text-align:center}
.topo .ico{width:52px;height:52px;border-radius:14px;background:var(--c);display:inline-grid;place-items:center;font-size:26px;margin-bottom:10px;box-shadow:0 8px 24px rgba(0,0,0,.2)}
.topo .logo{background:#fff;border-radius:14px;padding:6px 10px;display:inline-flex;align-items:center;justify-content:center;height:64px;box-shadow:0 8px 24px rgba(0,0,0,.2);margin-bottom:12px}
.topo .logo img{max-height:52px;max-width:min(180px,50vw);object-fit:contain;display:block}
.topo h1{margin:0;font-size:22px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}.topo p{margin:4px 0 0;color:var(--ct);font-size:14px}
.caixa{max-width:560px;margin:-48px auto 30px;padding:0 14px}
.card{background:#fff;border-radius:18px;box-shadow:0 10px 30px rgba(11,20,26,.08);padding:24px;margin-bottom:16px}
.card h2{margin:0 0 4px;font-size:19px}.sub{color:#667781;font-size:14px;margin:0 0 18px}
label.f{display:block;font-weight:600;font-size:14px;margin:14px 0 6px;color:#334155}
input.i{width:100%;padding:14px;border:1px solid #cfd8d5;border-radius:12px;font:inherit;font-size:17px;letter-spacing:.02em}
input.i:focus{outline:0;border-color:var(--c);box-shadow:0 0 0 4px rgba(0,168,132,.15)}
.btn{display:block;width:100%;margin-top:20px;padding:15px;background:var(--c);color:#fff;border:0;border-radius:12px;font:inherit;font-weight:700;font-size:17px;cursor:pointer;text-align:center;text-decoration:none}
.btn:disabled{opacity:.6}.btn.sec{background:#e7ecea;color:#111b21;margin-top:10px}
.erro{background:#ffe1e1;color:#a51d1d;padding:12px 14px;border-radius:12px;font-size:14.5px;margin-bottom:6px}
.seg{font-size:12.5px;color:#8696a0;text-align:center;margin-top:14px}
.hp{position:absolute;left:-9999px;width:1px;height:1px;overflow:hidden}
.total{display:flex;justify-content:space-between;align-items:center;gap:10px;background:var(--cl2);border:1px solid var(--cb);border-radius:14px;padding:14px 16px;margin:6px 0 4px}
.total b{font-size:22px;color:var(--c3);white-space:nowrap}.total span{color:#41525d;font-size:14px}
.lista-cab{display:flex;justify-content:space-between;align-items:center;margin:16px 0 8px;gap:10px}
.lista-cab b{color:var(--c2);font-size:15px}
.todas{width:auto;margin:0;padding:4px 12px;font-size:12.5px;font-weight:700;background:var(--cl);color:var(--c2);border:0;border-radius:999px;cursor:pointer}
label.parc{border:1px solid #e9edef;border-radius:14px;padding:12px 14px;margin-bottom:8px;display:flex;justify-content:space-between;gap:12px;align-items:center;cursor:pointer;position:relative;-webkit-tap-highlight-color:transparent;transition:border-color .12s,background .12s}
label.parc .info{flex:1;min-width:0}.parc .v{text-align:right;white-space:nowrap}.parc .v b{font-size:17px;display:block}.parc small{color:#667781;font-size:13px}
label.parc .chk{position:absolute;opacity:0;pointer-events:none}
.caixa-chk{width:24px;height:24px;border-radius:7px;border:2px solid #c3ccc9;flex:0 0 24px;display:grid;place-items:center;transition:all .12s}
label.parc.sel{border-color:var(--c);background:var(--cl2)}
label.parc.sel .caixa-chk{background:var(--c);border-color:var(--c)}
label.parc.sel .caixa-chk::after{content:'';width:6px;height:11px;border:solid #fff;border-width:0 3px 3px 0;transform:rotate(45deg) translate(-1px,-1px)}
label.parc:focus-within{outline:2px solid var(--c);outline-offset:2px}
.tag{display:inline-block;font-size:12px;font-weight:700;border-radius:999px;padding:2px 8px;margin-top:3px}
.tag.atr{background:#ffe9e0;color:#b4380f}.tag.dia{background:var(--cl);color:var(--c5)}.tag.des{background:#efe5ff;color:#5b2ca8}.tag.pend{background:#fff4c2;color:#7a5600}
.risc{text-decoration:line-through;color:#8696a0;font-size:13px;font-weight:400}
.vazio{text-align:center;padding:16px 0;color:var(--c5);font-weight:600}
.dica-sel{color:#41525d;font-size:14px;margin:14px 0 0}
.pend-box{background:#fff8d6;border:1px solid #f2d36b;border-radius:14px;padding:12px 14px;margin:0 0 14px;font-size:14px;color:#5c4400;display:flex;justify-content:space-between;align-items:center;gap:10px}
.pend-box button{width:auto;margin:0;padding:8px 14px;font-size:14px;border-radius:10px}
.barra-pag{position:fixed;left:0;right:0;bottom:0;background:#fff;box-shadow:0 -8px 30px rgba(11,20,26,.15);padding:12px 16px calc(12px + env(safe-area-inset-bottom));display:flex;gap:12px;align-items:center;justify-content:center;z-index:20;animation:sobe .2s ease-out}
.barra-pag[hidden]{display:none}.barra-pag .bp-info{max-width:300px;flex:1;line-height:1.25}
.barra-pag .bp-info span{display:block;font-size:13px;color:#667781}.barra-pag .bp-info b{font-size:21px;color:var(--c3)}
.barra-pag .btn{width:auto;margin:0;padding:14px 20px;white-space:nowrap}
@keyframes sobe{from{transform:translateY(100%)}}
body.com-barra .caixa{padding-bottom:90px}
.modal{position:fixed;inset:0;background:rgba(11,20,26,.5);display:flex;align-items:flex-end;justify-content:center;z-index:30}
.modal[hidden]{display:none}.modal-card{background:#fff;width:100%;max-width:520px;border-radius:20px 20px 0 0;padding:22px 20px calc(20px + env(safe-area-inset-bottom));max-height:96vh;overflow:auto;text-align:center}
.modal-card h3{margin:0 0 4px;font-size:19px}
.qr{width:240px;height:240px;margin:12px auto 6px;display:block;image-rendering:pixelated;border:1px solid #e9edef;border-radius:12px;padding:8px;background:#fff}
.copia{display:flex;gap:8px;margin-top:10px}
.copia input{flex:1;min-width:0;padding:11px;border:1px solid #cfd8d5;border-radius:10px;font-size:13px;color:#41525d;background:#f7f9f8}
.copia .btn{width:auto;margin:0;padding:11px 14px;font-size:15px}
.tempo{font-size:13.5px;color:#667781;margin:10px 0 0}
.esperando{display:flex;align-items:center;justify-content:center;gap:8px;color:var(--c2);font-weight:700;font-size:14.5px;margin-top:12px}
.esperando i{width:10px;height:10px;border-radius:50%;background:var(--c);animation:pulsa 1s infinite alternate}
@keyframes pulsa{from{opacity:.25;transform:scale(.8)}to{opacity:1;transform:scale(1.1)}}
.ok-ico{font-size:58px;line-height:1;margin:8px 0}
.carregando{padding:30px 0;color:#667781}
@media(min-width:620px){.modal{align-items:center}.modal-card{border-radius:20px}}
.aviso-loja{background:#fff8e6;border-radius:12px;padding:10px 14px;font-size:14px;color:#6b5200;margin-bottom:12px;white-space:pre-wrap}
.simul{background:#ede9fe;color:#5b21b6;border-radius:10px;padding:8px 10px;font-size:13px;margin-top:10px}
</style></head><body>
<div class="topo">
  <?php if ($logoUrl !== ''): ?><span class="logo"><img src="<?= $h($logoUrl) ?>" alt="<?= $h($nomeEmpresa) ?>"></span><br><?php else: ?><div class="ico">📄</div><?php endif; ?>
  <h1><?= $h($nomeEmpresa) ?></h1><p>Consulta de parcelas em aberto</p>
</div>
<div class="caixa">
<?php if (!$disponivel): ?>
  <div class="card"><h2>Link indisponível</h2><p class="sub">Este endereço de consulta não está ativo. Fale com a empresa.</p></div>
<?php elseif ($pessoas): ?>
  <?php
    $qtd = count($titulos);
    $total = array_sum(array_map(static fn($t) => (float)$t['total'], $titulos));
    $totalDesc = array_sum(array_map(static fn($t) => (float)$t['desconto'], $titulos));
  ?>
  <div class="card">
    <h2>Olá, <?= $h((string)($sess['nome'] ?? '')) ?>! 👋</h2>
    <?php if ($erro !== ''): ?><div class="erro"><?= $h($erro) ?></div><?php endif; ?>
    <?php foreach ($pendentes as $pp): ?>
      <div class="pend-box"><span>⏳ Você tem um Pix de <b><?= $h($moeda((float)$pp['amount'])) ?></b> esperando pagamento.</span><button type="button" class="btn" data-ver-pix="<?= (int)$pp['id'] ?>">Ver Pix</button></div>
    <?php endforeach; ?>
    <?php if (!$qtd): ?>
      <p class="vazio">✅ Você não tem parcelas em aberto. Obrigado por ser nosso cliente!</p>
    <?php else: ?>
      <p class="sub">Valores atualizados até hoje, <?= date('d/m/Y') ?>.</p>
      <div class="total"><span><?= $qtd ?> <?= $qtd === 1 ? 'parcela em aberto' : 'parcelas em aberto' ?></span><b><?= $h($moeda($total)) ?></b></div>
      <?php if ($totalDesc > 0): ?><p class="sub" style="margin:4px 0 0">Já com <?= $h($moeda($totalDesc)) ?> de desconto para pagar agora.</p><?php endif; ?>
      <p class="dica-sel">👆 Toque nas parcelas que você quer pagar.</p>
      <div class="lista-cab"><b>Parcelas</b><button type="button" class="todas" id="todas">Marcar todas</button></div>
      <?php foreach ($titulos as $t):
        $atr = (int)$t['dias_atraso'];
        $cheio = round((float)$t['principal'] + (float)$t['multa'] + (float)$t['juros'], 2);
        $info = [];
        if ($t['parcela'] !== '') $info[] = 'Parcela ' . $t['parcela'];
        if ($t['documento'] !== '') $info[] = 'doc. ' . $t['documento'];
        elseif ($t['descricao'] !== '') $info[] = mb_substr($t['descricao'], 0, 60, 'UTF-8');
      ?>
        <label class="parc" data-valor="<?= number_format((float)$t['total'], 2, '.', '') ?>" data-venc="<?= $h($dataBr($t['due_date'])) ?>">
          <input type="checkbox" class="chk" value="<?= (int)$t['id'] ?>"><span class="caixa-chk" aria-hidden="true"></span>
          <div class="info"><b>Venc. <?= $h($dataBr($t['due_date'])) ?></b><br>
            <?php if ($info): ?><small><?= $h(implode(' · ', $info)) ?></small><br><?php endif; ?>
            <?= $atr > 0 ? '<span class="tag atr">' . $atr . ($atr === 1 ? ' dia' : ' dias') . ' em atraso</span>' : '<span class="tag dia">em dia</span>' ?>
            <?= (float)$t['desconto'] > 0 ? ' <span class="tag des">desconto ' . $h($moeda((float)$t['desconto'])) . '</span>' : '' ?>
            <?= (int)$t['pix_pendente'] > 0 ? ' <span class="tag pend">Pix gerado</span>' : '' ?></div>
          <div class="v"><?= (float)$t['desconto'] > 0 ? '<span class="risc">' . $h($moeda($cheio)) . '</span>' : '' ?><b><?= $h($moeda((float)$t['total'])) ?></b>
            <?php if ((float)$t['multa'] + (float)$t['juros'] > 0.009): ?><small>original <?= $h($moeda((float)$t['principal'])) ?></small><?php endif; ?></div>
        </label>
      <?php endforeach; ?>
    <?php endif; ?>
    <?php if ($wa !== ''): ?>
      <a class="btn sec" href="https://wa.me/<?= $h($wa) ?>?text=<?= rawurlencode('Olá, tenho uma dúvida sobre minhas parcelas') ?>" target="_blank" rel="noopener">💬 Falar com a empresa pelo WhatsApp</a>
    <?php endif; ?>
    <form method="post"><input type="hidden" name="csrf" value="<?= $h($csrf) ?>"><input type="hidden" name="acao" value="sair"><button class="btn sec" type="submit">Sair</button></form>
  </div>
  <div class="barra-pag" id="barraPag" hidden>
    <div class="bp-info"><span id="bpQtd"></span><b id="bpTotal"></b></div>
    <button type="button" class="btn" id="bpPagar">Pagar com Pix</button>
  </div>
  <div class="modal" id="modalPix" hidden><div class="modal-card" id="mpCorpo"></div></div>
<?php else: ?>
  <div class="card">
    <h2>Consulte suas parcelas</h2>
    <p class="sub">Digite o seu CPF (ou o CNPJ da empresa) e a data de nascimento (ou de abertura da empresa), como estão no seu cadastro.</p>
    <?php if ((string)$cfg['aviso'] !== ''): ?><div class="aviso-loja"><?= $h((string)$cfg['aviso']) ?></div><?php endif; ?>
    <?php if ($erro !== ''): ?><div class="erro"><?= $h($erro) ?></div><?php endif; ?>
    <form method="post" autocomplete="off" onsubmit="var b=this.querySelector('button');b.disabled=true;b.textContent='Consultando…'">
      <input type="hidden" name="csrf" value="<?= $h($csrf) ?>"><input type="hidden" name="acao" value="consultar">
      <div class="hp" aria-hidden="true"><input name="site" tabindex="-1" autocomplete="off"></div>
      <label class="f" for="doc">CPF ou CNPJ</label>
      <input class="i" id="doc" name="doc" inputmode="numeric" placeholder="000.000.000-00" maxlength="18" required value="<?= $h((string)($_POST['doc'] ?? '')) ?>">
      <label class="f" for="data" id="dataLbl">Data de nascimento</label>
      <input class="i" id="data" name="data" inputmode="numeric" placeholder="dd/mm/aaaa" maxlength="10" required>
      <button class="btn">Consultar parcelas</button>
    </form>
    <p class="seg">🔒 Seus dados são usados só para esta consulta e não ficam guardados.</p>
  </div>
<?php endif; ?>
</div>
<script>
(function(){
  var CSRF = <?= json_encode($csrf) ?>;
  var moeda = function(v){ return (+v || 0).toLocaleString('pt-BR', {style: 'currency', currency: 'BRL'}); };
  var esc = function(s){ return String(s == null ? '' : s).replace(/[&<>"']/g, function(c){ return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); };
  // Máscaras: CPF/CNPJ e data
  var doc = document.getElementById('doc'), data = document.getElementById('data'), lbl = document.getElementById('dataLbl');
  if (doc) doc.addEventListener('input', function(){
    var d = doc.value.replace(/\D/g, '').slice(0, 14);
    if (d.length <= 11) d = d.replace(/(\d{3})(\d)/, '$1.$2').replace(/(\d{3})\.(\d{3})(\d)/, '$1.$2.$3').replace(/(\d{3})\.(\d{3})\.(\d{3})(\d)/, '$1.$2.$3-$4');
    else d = d.replace(/^(\d{2})(\d{3})(\d{3})(\d{4})(\d{0,2}).*/, '$1.$2.$3/$4-$5');
    doc.value = d;
    if (lbl) lbl.textContent = doc.value.replace(/\D/g, '').length > 11 ? 'Data de abertura da empresa' : 'Data de nascimento';
  });
  if (data) data.addEventListener('input', function(){
    data.value = data.value.replace(/\D/g, '').slice(0, 8).replace(/(\d{2})(\d)/, '$1/$2').replace(/(\d{2})\/(\d{2})(\d)/, '$1/$2/$3');
  });

  var itens = [].slice.call(document.querySelectorAll('label.parc'));
  var barra = document.getElementById('barraPag'), modal = document.getElementById('modalPix'), corpo = document.getElementById('mpCorpo');
  var todas = document.getElementById('todas');
  function marcadas(){ return itens.filter(function(l){ return l.querySelector('.chk').checked; }); }
  function atualizar(){
    var sel = marcadas(), total = sel.reduce(function(s, l){ return s + parseFloat(l.dataset.valor); }, 0);
    itens.forEach(function(l){ l.classList.toggle('sel', l.querySelector('.chk').checked); });
    if (barra) {
      barra.hidden = !sel.length; document.body.classList.toggle('com-barra', sel.length > 0);
      document.getElementById('bpQtd').textContent = sel.length + (sel.length === 1 ? ' parcela marcada' : ' parcelas marcadas');
      document.getElementById('bpTotal').textContent = moeda(total);
    }
    if (todas) todas.textContent = itens.length && sel.length === itens.length ? 'Desmarcar' : 'Marcar todas';
  }
  itens.forEach(function(l){ l.querySelector('.chk').addEventListener('change', atualizar); });
  if (todas) todas.addEventListener('click', function(){
    var marcar = marcadas().length !== itens.length;
    itens.forEach(function(l){ l.querySelector('.chk').checked = marcar; });
    atualizar();
  });

  function post(dados){
    var fd = new URLSearchParams(); fd.set('csrf', CSRF);
    Object.keys(dados).forEach(function(k){ var v = dados[k]; if (Array.isArray(v)) v.forEach(function(x){ fd.append(k + '[]', x); }); else fd.set(k, v); });
    return fetch(location.pathname + location.search, {method: 'POST', credentials: 'same-origin', headers: {'Content-Type': 'application/x-www-form-urlencoded'}, body: fd.toString()})
      .then(function(r){ return r.json().catch(function(){ return {ok: false, erro: 'Resposta inválida.'}; }); });
  }

  var timer = null, relogio = null, atual = null;
  function fechar(){ if (modal) modal.hidden = true; clearInterval(timer); clearInterval(relogio); timer = relogio = null; }
  function abrir(html){ corpo.innerHTML = html; modal.hidden = false; }
  function erroModal(msg){ abrir('<h3>Ops!</h3><p class="sub" style="margin:8px 0 0">' + esc(msg) + '</p><button type="button" class="btn sec" data-fechar>Voltar</button>'); }
  function mostrar(p){
    atual = p;
    if (p.baixado || p.pago) {
      clearInterval(timer); clearInterval(relogio);
      abrir('<div class="ok-ico">✅</div><h3>Pagamento confirmado!</h3><p class="sub" style="margin:8px 0 0">Recebemos o seu Pix de <b>' + moeda(p.valor) + '</b>.' + (p.baixado ? ' As parcelas já foram baixadas.' : ' A empresa vai conferir e baixar as parcelas.') + ' Obrigado!</p><button type="button" class="btn" data-recarregar>Ver minhas parcelas</button>');
      return;
    }
    if (p.expirado) {
      clearInterval(timer); clearInterval(relogio);
      abrir('<div class="ok-ico">⌛</div><h3>Este Pix venceu</h3><p class="sub" style="margin:8px 0 0">O tempo para pagar acabou. Marque as parcelas e gere um Pix novo.</p><button type="button" class="btn" data-recarregar>Voltar às parcelas</button>');
      return;
    }
    abrir('<h3>Pague ' + moeda(p.valor) + ' com Pix</h3><p class="sub" style="margin:0">Abra o app do seu banco, escolha Pix e leia o QR Code ou use o copia e cola.</p>'
      + (p.qr ? '<img class="qr" alt="QR Code Pix" src="' + esc(p.qr) + '">' : '')
      + '<div class="copia"><input id="pxCopia" readonly value="' + esc(p.copia_cola) + '"><button type="button" class="btn" id="pxCopiar">Copiar</button></div>'
      + '<p class="tempo" id="pxTempo"></p><div class="esperando"><i></i> Esperando o pagamento…</div>'
      + (p.simulado ? '<div class="simul">Homologação: este Pix é simulado. <button type="button" class="btn" id="pxSimular" style="margin-top:8px;padding:10px">Simular pagamento</button></div>' : '')
      + '<button type="button" class="btn sec" data-fechar>Fechar</button>');
    var fim = Date.now() + (p.segundos || 0) * 1000;
    var tick = function(){
      var s = Math.max(0, Math.round((fim - Date.now()) / 1000)), el = document.getElementById('pxTempo');
      if (el) el.textContent = s > 0 ? 'Vale por ' + Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0') : 'Tempo esgotado. Conferindo…';
    };
    tick(); clearInterval(relogio); relogio = setInterval(tick, 1000);
    clearInterval(timer); timer = setInterval(conferir, 5000);
  }
  function conferir(){
    if (!atual) return;
    post({acao: 'status', pix: atual.id}).then(function(j){
      if (j && j.ok) { if (j.pix.pago || j.pix.baixado || j.pix.expirado) mostrar(j.pix); }
      else if (j && j.sair) location.reload();
    }).catch(function(){});
  }
  if (corpo) corpo.addEventListener('click', function(e){
    if (e.target.closest('[data-fechar]')) { fechar(); return; }
    if (e.target.closest('[data-recarregar]')) { location.reload(); return; }
    if (e.target.id === 'pxCopiar') {
      var inp = document.getElementById('pxCopia'); inp.select();
      var ok = function(){ e.target.textContent = 'Copiado!'; setTimeout(function(){ e.target.textContent = 'Copiar'; }, 2000); };
      if (navigator.clipboard) navigator.clipboard.writeText(inp.value).then(ok, function(){ document.execCommand('copy'); ok(); });
      else { document.execCommand('copy'); ok(); }
    }
    if (e.target.id === 'pxSimular') {
      e.target.disabled = true;
      post({acao: 'simular', pix: atual.id}).then(function(j){ if (j && j.ok) mostrar(j.pix); else erroModal((j && j.erro) || 'Falhou.'); });
    }
  });
  var pagar = document.getElementById('bpPagar');
  if (pagar) pagar.addEventListener('click', function(){
    var ids = marcadas().map(function(l){ return l.querySelector('.chk').value; });
    if (!ids.length) return;
    pagar.disabled = true;
    abrir('<div class="carregando">Gerando o seu Pix…</div>');
    post({acao: 'pix', ids: ids}).then(function(j){
      pagar.disabled = false;
      if (j && j.ok) mostrar(j.pix); else if (j && j.sair) location.reload(); else erroModal((j && j.erro) || 'Não foi possível gerar o Pix.');
    }).catch(function(){ pagar.disabled = false; erroModal('Sem conexão. Tente de novo.'); });
  });
  document.querySelectorAll('[data-ver-pix]').forEach(function(b){
    b.addEventListener('click', function(){
      abrir('<div class="carregando">Carregando…</div>');
      post({acao: 'status', pix: b.getAttribute('data-ver-pix')}).then(function(j){ if (j && j.ok) mostrar(j.pix); else erroModal((j && j.erro) || 'Não foi possível abrir o Pix.'); });
    });
  });
  if (modal) modal.addEventListener('click', function(e){ if (e.target === modal) fechar(); });
  atualizar();
})();
</script>
</body></html>
