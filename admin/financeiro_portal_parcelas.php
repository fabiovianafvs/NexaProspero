<?php
declare(strict_types=1);

// Financeiro > Link de parcelas (Pix): configuração do link público de consulta de parcelas (consulta.php) e a lista
// dos Pix gerados por ele. Sempre a empresa de login (sem F11). Regras em config/portal_parcelas.php.
require __DIR__ . '/_bootstrap.php';
require __DIR__ . '/_chrome.php';
require_once __DIR__ . '/../config/portal_parcelas.php';

$cid = (int)COMPANY_ID;
$ready = pp_ready($pdo);
$h = 'pp_h';
if (session_status() === PHP_SESSION_ACTIVE && empty($_SESSION['nexa_pp_csrf'])) $_SESSION['nexa_pp_csrf'] = bin2hex(random_bytes(20));
$csrf = (string)($_SESSION['nexa_pp_csrf'] ?? '');
$ok = (string)($_GET['ok'] ?? '');
$err = '';
$postCfg = null;

if ($ready && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
  try {
    if ($csrf === '' || !hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) throw new RuntimeException('Sessão expirada. Atualize a página e tente novamente.');
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'save') {
      $saved = pp_config_save($pdo, $cid, $_POST);
      header('Location: financeiro_portal_parcelas.php?ok=' . rawurlencode($saved['ativo'] ? 'Configuração salva: o link está ligado.' : 'Configuração salva (link desligado).'));
      exit;
    }
    if ($action === 'conferir') {
      $p = pp_pix_conferir($pdo, $cid, (int)($_POST['id'] ?? 0), 0);
      if (!$p) throw new RuntimeException('Pix não encontrado.');
      $msg = 'Pix #' . (int)$p['id'] . ': ' . strtolower((string)$p['status']) . ((string)($p['message'] ?? '') !== '' ? ' — ' . $p['message'] : '') . '.';
      header('Location: financeiro_portal_parcelas.php?ok=' . rawurlencode($msg) . '&st=' . rawurlencode((string)($_GET['st'] ?? '')));
      exit;
    }
    throw new RuntimeException('Ação inválida.');
  } catch (Throwable $e) {
    $err = $e->getMessage();
    if ((string)($_POST['action'] ?? '') === 'save') $postCfg = $_POST;
  }
}

$cfg = $ready ? pp_config($pdo, $cid) : pp_config_defaults();
if ($postCfg !== null) {
  $cfg = array_merge($cfg, ['ativo' => !empty($postCfg['ativo']), 'payment_method_id' => (int)($postCfg['payment_method_id'] ?? 0), 'validade_min' => (int)($postCfg['validade_min'] ?? 30),
    'aviso' => (string)($postCfg['aviso'] ?? ''), 'whatsapp' => (string)($postCfg['whatsapp'] ?? ''), 'cor' => (string)($postCfg['cor'] ?? '')]);
}
$metodos = $ready ? pp_pix_methods($pdo, $cid) : [];
$link = pp_link($pdo, $cid);
$linkQr = function_exists('pix_checkout_qr_data_uri') ? pix_checkout_qr_data_uri($link) : '';
$st = strtoupper((string)($_GET['st'] ?? ''));
$lista = $ready ? pp_pix_lista($pdo, $cid, $st, 200) : [];
$semData = 0;
if ($ready) {
  try {
    $q = $pdo->prepare("SELECT COUNT(DISTINCT r.person_id) FROM finance_receivables r JOIN finance_people p ON p.id=r.person_id AND p.company_id=r.company_id
      WHERE r.company_id=? AND r.status IN ('ABERTO','PARCIAL') AND r.open_amount > 0.009
        AND (p.birth_opening_date IS NULL OR COALESCE(p.document,'') = '')");
    $q->execute([$cid]);
    $semData = (int)$q->fetchColumn();
  } catch (Throwable $e) {}
}
$contagem = [];
if ($ready) {
  try {
    $q = $pdo->prepare('SELECT status, COUNT(*) FROM portal_parcelas_pix WHERE company_id=? GROUP BY status');
    $q->execute([$cid]);
    $contagem = $q->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];
  } catch (Throwable $e) {}
}
$statusInfo = [
  'AGUARDANDO' => ['Aguardando', '#92400e', '#fef3c7'],
  'BAIXADO' => ['Pago e baixado', '#166534', '#dcfce7'],
  'CONFERIR' => ['Pago — conferir', '#9a3412', '#ffedd5'],
  'EXPIRADO' => ['Venceu sem pagar', '#475569', '#f1f5f9'],
  'ERRO' => ['Erro ao gerar', '#991b1b', '#fee2e2'],
  'CRIANDO' => ['Gerando', '#475569', '#f1f5f9'],
];
$moeda = static fn($v): string => 'R$ ' . number_format((float)$v, 2, ',', '.');
$dt = static fn($v): string => $v ? date('d/m/Y H:i', strtotime((string)$v)) : '-';

admin_topbar('Link de consulta de parcelas (Pix)', 'fin_portal');
?>
<style>
.ppa{max-width:1180px;margin:14px auto 0;display:grid;gap:14px;color:#0f172a}
.ppa-card{background:#fff;border:1px solid #dbeafe;border-radius:20px;padding:18px;box-shadow:0 14px 34px rgba(11,31,91,.07)}
.ppa-card h2{margin:0 0 6px;color:#0b1f5b;font-size:20px}.ppa-card h3{margin:0 0 10px;color:#0b1f5b;font-size:16px}
.ppa-muted{color:#64748b;font-size:13px;line-height:1.5}
.ppa-top{display:grid;grid-template-columns:1fr auto;gap:18px;align-items:center}
.ppa-link{display:flex;gap:8px;align-items:center;margin-top:10px;flex-wrap:wrap}
.ppa-link input{flex:1;min-width:240px;height:38px;border:1px solid #cbd5e1;border-radius:10px;padding:0 10px;font-size:14px;background:#f8fafc}
.ppa-qr{width:132px;height:132px;border:1px solid #e2e8f0;border-radius:12px;padding:6px;background:#fff;image-rendering:pixelated}
.ppa-pill{display:inline-block;border-radius:999px;padding:3px 10px;font-size:12px;font-weight:800}
.ppa-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:12px 16px}
.ppa-grid label{display:block;font-weight:700;font-size:13px;color:#334155}
.ppa-grid input,.ppa-grid select,.ppa-grid textarea{width:100%;margin-top:4px}
.ppa-grid .full{grid-column:1/-1}
.ppa-check{display:flex;gap:8px;align-items:center;font-weight:800;color:#0b1f5b}
.ppa-check input{width:18px;height:18px}
.ppa-warn{background:#fff7ed;border:1px solid #fed7aa;color:#9a3412;border-radius:12px;padding:10px 12px;font-size:13px;line-height:1.45}
.ppa-info{background:#eff6ff;border:1px solid #bfdbfe;color:#1e3a8a;border-radius:12px;padding:10px 12px;font-size:13px;line-height:1.45}
.ppa-tabs{display:flex;gap:6px;flex-wrap:wrap;margin-bottom:10px}
.ppa-tabs a{border:1px solid #cbd5e1;border-radius:999px;padding:4px 12px;font-size:13px;font-weight:700;color:#334155;text-decoration:none;background:#fff}
.ppa-tabs a.on{background:#0b1f5b;border-color:#0b1f5b;color:#fff}
.ppa table{width:100%;min-width:0;border-collapse:collapse;font-size:13px}
.ppa th{text-align:left;color:#475569;font-size:12px;border-bottom:1px solid #e2e8f0;padding:6px 8px;white-space:nowrap}
.ppa td{border-bottom:1px solid #f1f5f9;padding:7px 8px;vertical-align:top}
.ppa td.n{text-align:right;white-space:nowrap}
.ppa .msg-row{color:#9a3412;font-size:12px;margin-top:3px}
@media(max-width:760px){.ppa-top{grid-template-columns:1fr}.ppa-qr{display:none}}
</style>
<div class="ppa">
  <?php if ($ok !== ''): ?><div class="msg ok"><?= $h($ok) ?></div><?php endif; ?>
  <?php if ($err !== ''): ?><div class="msg err"><?= $h($err) ?></div><?php endif; ?>
  <?php if (!$ready): ?>
    <div class="msg err">Aplique a atualização <b>"Link de consulta de parcelas v1"</b> no Atualizador do Banco para usar esta tela.</div>
  <?php else: ?>
  <div class="ppa-card ppa-top">
    <div>
      <h2>🔗 Link de consulta de parcelas</h2>
      <div class="ppa-muted">O cliente abre o link, digita o <b>CPF ou CNPJ</b> e a <b>data de nascimento (ou de abertura)</b> do cadastro de Pessoas, vê as parcelas em aberto do Contas a Receber com juros/multa/desconto do dia, marca as que quer pagar e paga com o <b>QR Code Pix</b> na tela. Quando o banco confirma, as parcelas são <b>baixadas sozinhas</b> na conta da forma de pagamento Pix.</div>
      <div class="ppa-link">
        <input id="ppaLink" readonly value="<?= $h($link) ?>">
        <button type="button" class="btn btn-primary" id="ppaCopiar">Copiar</button>
        <a class="btn" style="font-size:14px;padding:10px 16px" href="<?= $h($link) ?>" target="_blank" rel="noopener">Abrir</a>
        <span class="ppa-pill" style="<?= $cfg['ativo'] ? 'background:#dcfce7;color:#166534' : 'background:#f1f5f9;color:#475569' ?>"><?= $cfg['ativo'] ? 'Ligado' : 'Desligado' ?></span>
      </div>
      <?php if (pp_simulado()): ?><div class="ppa-info" style="margin-top:10px">Homologação: o Pix é <b>simulado</b> (não chama o banco) e a tela do cliente mostra o botão "Simular pagamento" para testar a baixa.</div><?php endif; ?>
      <?php if ($semData > 0): ?><div class="ppa-warn" style="margin-top:10px">⚠ <?= $semData ?> cliente(s) com parcela em aberto estão sem CPF/CNPJ ou sem data de nascimento/abertura no cadastro de Pessoas — esses clientes não conseguem consultar pelo link.</div><?php endif; ?>
    </div>
    <?php if ($linkQr !== ''): ?><img class="ppa-qr" src="<?= $h($linkQr) ?>" alt="QR Code do link"><?php endif; ?>
  </div>

  <form method="post" class="ppa-card">
    <input type="hidden" name="csrf" value="<?= $h($csrf) ?>"><input type="hidden" name="action" value="save">
    <h3>Configuração</h3>
    <div class="ppa-grid">
      <label class="ppa-check full"><input type="checkbox" name="ativo" value="1" <?= !empty($cfg['ativo']) ? 'checked' : '' ?>> Link ligado (clientes podem consultar e pagar com Pix)</label>
      <label>Forma de pagamento Pix (QR Code automático)
        <select name="payment_method_id">
          <option value="0">— escolha —</option>
          <?php foreach ($metodos as $m): $prov = strtoupper((string)($m['pix_provider'] ?? '')); ?>
            <option value="<?= (int)$m['id'] ?>" <?= (int)$cfg['payment_method_id'] === (int)$m['id'] ? 'selected' : '' ?>><?= $h($m['name']) ?><?= in_array($prov, ['ITAU', 'SICOOB'], true) ? ' · ' . ($prov === 'ITAU' ? 'Itaú' : 'Sicoob') : '' ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label>O Pix vale por (minutos)
        <input type="number" name="validade_min" min="5" max="1440" value="<?= (int)$cfg['validade_min'] ?>">
      </label>
      <label>WhatsApp da empresa (botão "Falar com a empresa")
        <input name="whatsapp" value="<?= $h($cfg['whatsapp']) ?>" placeholder="DDD + número" inputmode="numeric">
      </label>
      <label>Cor do link
        <input type="color" name="cor" value="<?= $h($cfg['cor'] !== '' ? $cfg['cor'] : '#00a884') ?>" style="height:38px;padding:2px">
      </label>
      <label class="full">Aviso na tela de consulta (opcional)
        <textarea name="aviso" rows="2" maxlength="300" placeholder="Ex.: Dúvidas, ligue (11) 0000-0000."><?= $h($cfg['aviso']) ?></textarea>
      </label>
    </div>
    <?php if (!$metodos): ?>
      <div class="ppa-warn" style="margin-top:10px">Nenhuma forma de pagamento Pix com <b>QR Code automático</b>. Cadastre em <a href="gestao_formas_pagamento.php">Formas de pagamento</a> (tipo Pix, "Pix automático", Banco/Caixa com o serviço Pix Recebimentos do Itaú ou Sicoob e a Chave Pix).</div>
    <?php endif; ?>
    <div class="ppa-muted" style="margin-top:10px">Valores: juros, multa, carência e desconto antes do vencimento seguem as regras de Configurações do Contas a Receber. A baixa usa os valores do momento em que o Pix foi gerado. Parcela com boleto registrado também pode ser paga pelo Pix — nesse caso, baixe/cancele o boleto no banco.</div>
    <div style="margin-top:12px"><button class="btn btn-primary" type="submit">Salvar</button></div>
  </form>

  <div class="ppa-card">
    <h3>Pix gerados pelo link</h3>
    <div class="ppa-tabs">
      <a href="financeiro_portal_parcelas.php" class="<?= $st === '' ? 'on' : '' ?>">Todos</a>
      <?php foreach (['AGUARDANDO', 'BAIXADO', 'CONFERIR', 'EXPIRADO', 'ERRO'] as $sk): ?>
        <a href="financeiro_portal_parcelas.php?st=<?= $sk ?>" class="<?= $st === $sk ? 'on' : '' ?>"><?= $h($statusInfo[$sk][0]) ?> (<?= (int)($contagem[$sk] ?? 0) ?>)</a>
      <?php endforeach; ?>
    </div>
    <?php if (!$lista): ?>
      <div class="ppa-muted">Nenhum Pix gerado ainda.</div>
    <?php else: ?>
    <div style="overflow-x:auto">
    <table>
      <thead><tr><th>#</th><th>Gerado em</th><th>Cliente</th><th>Parcelas</th><th style="text-align:right">Valor</th><th>Situação</th><th>Pago em</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($lista as $p): $si = $statusInfo[strtoupper((string)$p['status'])] ?? [(string)$p['status'], '#475569', '#f1f5f9']; ?>
        <tr>
          <td><?= (int)$p['id'] ?><?= strtoupper((string)$p['provider']) === 'SIMULADO' ? ' <small style="color:#7c3aed">simulado</small>' : '' ?></td>
          <td><?= $h($dt($p['created_at'])) ?></td>
          <td><?= $h($p['person_name'] ?: ('Pessoa #' . (int)$p['person_id'])) ?></td>
          <td><?= (int)$p['parcelas'] ?></td>
          <td class="n"><?= $h($moeda($p['amount'])) ?></td>
          <td><span class="ppa-pill" style="background:<?= $si[2] ?>;color:<?= $si[1] ?>"><?= $h($si[0]) ?></span>
            <?php if ((string)($p['message'] ?? '') !== '' && in_array(strtoupper((string)$p['status']), ['CONFERIR', 'ERRO', 'AGUARDANDO'], true)): ?><div class="msg-row"><?= $h($p['message']) ?></div><?php endif; ?></td>
          <td><?= $h($dt($p['paid_at'])) ?></td>
          <td>
            <?php if (strtoupper((string)$p['status']) === 'AGUARDANDO'): ?>
              <form method="post" style="margin:0"><input type="hidden" name="csrf" value="<?= $h($csrf) ?>"><input type="hidden" name="action" value="conferir"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
                <button class="btn" type="submit" style="padding:4px 10px;font-size:12px">Conferir agora</button></form>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
    <?php endif; ?>
    <div class="ppa-muted" style="margin-top:8px"><b>Pago — conferir</b>: o dinheiro entrou, mas alguma parcela mudou depois do Pix (já baixada, cancelada ou com valor diferente). Confira no Contas a Receber e dê a baixa ou devolva o valor ao cliente.</div>
  </div>
  <?php endif; ?>
</div>
<script>
(function(){
  var b = document.getElementById('ppaCopiar'), i = document.getElementById('ppaLink');
  if (!b || !i) return;
  b.addEventListener('click', function(){
    i.select();
    var ok = function(){ b.textContent = 'Copiado!'; setTimeout(function(){ b.textContent = 'Copiar'; }, 2000); };
    if (navigator.clipboard) navigator.clipboard.writeText(i.value).then(ok, function(){ document.execCommand('copy'); ok(); });
    else { document.execCommand('copy'); ok(); }
  });
})();
</script>
<?php admin_footer(); ?>
