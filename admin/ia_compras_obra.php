<?php
declare(strict_types=1);

// Configurações > Agentes de IA > Pedido de compra da obra (WhatsApp → Lista de Compras).
// Liga o agente, cadastra os celulares dos gestores de obra (usuário do Nexa e obras/centros de custo permitidos) e
// quem é avisado pelo Chat interno. Mostra os últimos pedidos. Sempre a empresa de login (sem F11).
// Celulares dos gestores: só o administrador da empresa (a lista é criada em nome do usuário escolhido).
require __DIR__ . '/_bootstrap.php';
require __DIR__ . '/_chrome.php';
require_once __DIR__ . '/../config/ia_compras_obra.php';

$cid = (int)COMPANY_ID;
$isMaster = function_exists('access_is_company_master') && access_is_company_master();
$allowed = $isMaster || (function_exists('access_has_permission') && access_has_permission($pdo, $cid, 'ia_configuracoes'));
if (!$allowed) {
  if (function_exists('access_render_denied')) access_render_denied('Seu usuário não possui permissão para configurar os agentes de IA.');
  http_response_code(403); exit('Acesso restrito.');
}

if (session_status() === PHP_SESSION_ACTIVE && empty($_SESSION['nexa_iac_csrf'])) $_SESSION['nexa_iac_csrf'] = bin2hex(random_bytes(20));
$csrf = (string)($_SESSION['nexa_iac_csrf'] ?? '');
$ready = ico_ready($pdo);
$msg = isset($_GET['ok']) ? (string)$_GET['ok'] : '';
$err = '';

$users = [];
try {
  $st = $pdo->prepare('SELECT id, name, role FROM users WHERE company_id = ? AND is_active = 1 ORDER BY name LIMIT 500');
  $st->execute([$cid]);
  foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $u) $users[(int)$u['id']] = $u;
} catch (Throwable $e) {}
$centros = ico_centros($pdo, $cid, [], '', 1000);
$centroIds = array_column($centros, 'id');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  try {
    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) throw new RuntimeException('Sessão expirada. Recarregue a página e tente novamente.');
    if (!$ready) throw new RuntimeException('Aplique a atualização "Compras - Pedido da obra pelo WhatsApp v1" no Atualizador do Banco.');
    if (($_POST['action'] ?? '') !== 'salvar') throw new RuntimeException('Ação inválida.');
    $cfg = ico_config($pdo, $cid);
    $cfg['enabled'] = !empty($_POST['enabled']);
    $avisar = [];
    foreach ((array)($_POST['avisar'] ?? []) as $u) { $u = (int)$u; if (isset($users[$u])) $avisar[] = $u; }
    if (count($avisar) > 20) throw new RuntimeException('No máximo 20 pessoas avisadas.');
    $cfg['avisar'] = $avisar;
    if ($isMaster) {
      $g = []; $seen = [];
      foreach ((array)($_POST['g'] ?? []) as $row) {
        $telRaw = trim((string)($row['telefone'] ?? ''));
        $uid = (int)($row['user_id'] ?? 0);
        if ($telRaw === '' && $uid === 0) continue;
        $tel = ico_phone_digits($telRaw);
        if ($tel === '') throw new RuntimeException('Celular inválido: ' . $telRaw . ' (use DDD + número).');
        if (!isset($users[$uid])) throw new RuntimeException('Escolha o usuário do Nexa para o celular ' . $telRaw . '.');
        $k = ico_phone_key($tel);
        if (isset($seen[$k])) throw new RuntimeException('O celular ' . $telRaw . ' está repetido.');
        $seen[$k] = true;
        $cc = array_values(array_intersect(array_map('intval', (array)($row['centros'] ?? [])), $centroIds));
        $g[] = ['telefone' => $tel, 'user_id' => $uid, 'centros' => $cc];
      }
      if (count($g) > 50) throw new RuntimeException('No máximo 50 gestores.');
      $cfg['gestores'] = $g;
    }
    ico_config_save($pdo, $cid, $cfg);
    header('Location: ia_compras_obra.php?ok=' . rawurlencode('Configurações do pedido de compra da obra salvas.'));
    exit;
  } catch (Throwable $e) {
    $err = $e->getMessage();
  }
}

$cfg = ico_config($pdo, $cid);
$reason = ico_unavailable_reason($pdo, $cid, $cfg);
$iaReason = ia_unavailable_reason($pdo, $cid);
$hasChatbot = function_exists('saas_company_has_module') && saas_company_has_module($pdo, $cid, 'whatsapp_chatbot');
$hasMenu = false;
try {
  $st = $pdo->prepare("SELECT COUNT(*) FROM whatsapp_bot_nodes WHERE company_id = ? AND action = 'compras_obra' AND active = 1");
  $st->execute([$cid]);
  $hasMenu = (int)$st->fetchColumn() > 0;
} catch (Throwable $e) {}
$hist = ico_historico($pdo, $cid, 30);
$ccNames = [];
foreach ($centros as $c) $ccNames[$c['id']] = $c['nome'];
$userOptions = static function (int $sel) use ($users): string {
  $h = '<option value="">Escolha…</option>';
  foreach ($users as $id => $u) $h .= '<option value="' . $id . '"' . ($id === $sel ? ' selected' : '') . '>' . ico_h($u['name'] . (in_array($u['role'], ['company_admin', 'platform_admin'], true) ? ' (administrador)' : '')) . '</option>';
  return $h;
};
$stLabel = ['RASCUNHO' => ['Em conversa', '#92400e', '#fef3c7'], 'CRIADA' => ['Lista criada', '#166534', '#dcfce7'], 'CANCELADO' => ['Cancelado', '#991b1b', '#fee2e2']];

admin_topbar('Pedido de compra da obra (IA)', 'ia_configuracoes');
?>
<style>
.ico-wrap{max-width:1180px;margin:14px auto 0;display:grid;gap:14px}.ico-card{background:#fff;border:1px solid #dbeafe;border-radius:22px;padding:18px;box-shadow:0 14px 34px rgba(11,31,91,.07)}.ico-card h2{margin:0 0 6px;color:#0b1f5b;font-size:20px}.ico-muted{color:#64748b;line-height:1.5;font-size:13px}
.ico-status{display:flex;gap:10px;align-items:center;padding:10px 14px;border-radius:14px;font-weight:700;margin-top:10px}.ico-status.ok{background:#f0fdf4;border:1px solid #bbf7d0;color:#166534}.ico-status.err{background:#fff7ed;border:1px solid #fed7aa;color:#9a3412}
.ico-switch{display:flex;align-items:flex-start;gap:10px;padding:12px 14px;border-radius:14px;border:1px solid #dbe4f0;background:#f8fbff;color:#0b1f5b;margin-top:12px}.ico-switch input{width:20px;height:20px;flex:0 0 auto;margin-top:1px}.ico-switch b{display:block}.ico-switch span{display:block;font-size:12px;color:#64748b;font-weight:500;margin-top:2px;line-height:1.4}
.ico-table{width:100%;border-collapse:collapse;font-size:13px;margin-top:10px;min-width:0}.ico-table th{text-align:left;color:#475569;font-size:12px;padding:6px;border-bottom:1px solid #e2e8f0}.ico-table td{padding:6px;border-bottom:1px solid #f1f5f9;vertical-align:top}
.ico-table input,.ico-table select{width:100%;box-sizing:border-box;padding:7px 9px;border:1px solid #cbd5e1;border-radius:9px;font:inherit;font-size:13px;background:#fff}
.ico-cc{position:relative}.ico-cc>summary{list-style:none;cursor:pointer;border:1px solid #cbd5e1;border-radius:9px;padding:7px 9px;background:#fff;font-size:13px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}.ico-cc>summary::-webkit-details-marker{display:none}
.ico-cc-panel{position:absolute;z-index:30;top:calc(100% + 4px);left:0;width:320px;max-height:280px;overflow:auto;background:#fff;border:1px solid #cbd5e1;border-radius:10px;box-shadow:0 14px 34px #0f172a2b;padding:8px}
.ico-cc-panel label,.ico-users label{display:flex;gap:7px;align-items:center;font-size:12.5px;padding:3px;border-radius:6px;cursor:pointer}.ico-cc-panel label:hover{background:#f1f5f9}.ico-cc-panel input,.ico-users input{width:15px!important;height:15px;flex:0 0 15px;margin:0}
.ico-users{display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:4px 12px;margin-top:10px}
.ico-foot{display:flex;justify-content:flex-end;margin-top:14px;position:sticky;bottom:8px;margin-left:auto;width:max-content;padding:6px;border-radius:12px;background:rgba(255,255,255,.92);box-shadow:0 4px 14px rgba(15,23,42,.12)}
.ico-chip{display:inline-block;padding:2px 9px;border-radius:999px;font-weight:800;font-size:11px}
.ico-steps{margin:10px 0 0;padding-left:20px;color:#334155;font-size:13px;line-height:1.7}
@media(max-width:760px){.ico-table thead{display:none}.ico-table tr{display:block;border-bottom:1px solid #e2e8f0;padding:6px 0}.ico-table td{display:block;border:0;padding:3px 0}}
</style>
<div class="ico-wrap">
<div><a class="btn btn-sm" href="ia_configuracoes.php">← Agentes de IA</a></div>
<?php if ($msg !== ''): ?><div class="msg ok"><?= ico_h($msg) ?></div><?php endif; ?>
<?php if ($err !== ''): ?><div class="msg err"><?= ico_h($err) ?></div><?php endif; ?>
<?php if (!$ready): ?><div class="msg err">Este agente ainda não foi instalado. Peça ao administrador da plataforma para aplicar "Compras - Pedido da obra pelo WhatsApp v1" no Atualizador do Banco.</div><?php endif; ?>

<form method="post">
<input type="hidden" name="csrf" value="<?= ico_h($csrf) ?>"><input type="hidden" name="action" value="salvar">
<section class="ico-card">
  <h2>🏗️ Pedido de compra da obra pelo WhatsApp</h2>
  <div class="ico-muted">O gestor de obra chama o WhatsApp da empresa e escolhe no menu a opção de pedido de compra:</div>
  <ol class="ico-steps">
    <li>escolhe a <b>obra</b> (Centro de Custo do Financeiro);</li>
    <li>manda a <b>lista dos produtos</b> com as quantidades — digitada, foto de uma lista escrita à mão ou PDF;</li>
    <li>a IA entende os itens, procura cada um no cadastro de Produtos e mostra o que entendeu; o gestor confirma, corrige ou cancela;</li>
    <li>confirmado, o Nexa cria a <b>Lista de Compras</b> (Compras > Listas de Compras) com a obra, pronta para cotar. O que não estiver cadastrado entra como <b>"item não cadastrado"</b> para o comprador vincular a um produto antes da cotação.</li>
  </ol>
  <?php if ($reason === ''): ?><div class="ico-status ok">✓ Pronto para receber pedidos.</div>
  <?php elseif ($iaReason !== '' || !$ready || !$hasChatbot): ?><div class="ico-status err">⚠ <?= ico_h($reason) ?></div><?php endif; ?>
  <?php if (!$hasMenu): ?><div class="ico-status err">⚠ Falta a opção no menu do robô: em WhatsApp &gt; Chatbot, cadastre uma opção (ex.: "Pedido de compra / cotação") com a ação <b>"Pedido de compra da obra (IA monta a Lista de Compras)"</b>.</div><?php endif; ?>
  <?php if (!$centros): ?><div class="ico-status err">⚠ Não há centros de custo ativos. Cadastre as obras em Financeiro &gt; Centros de custo.</div><?php endif; ?>
  <label class="ico-switch"><input type="checkbox" name="enabled" value="1" <?= $cfg['enabled'] ? 'checked' : '' ?>><div><b>Ligar o pedido de compra da obra</b><span>Só os celulares cadastrados abaixo usam a opção; outros números recebem um aviso e voltam ao menu.</span></div></label>
</section>

<section class="ico-card">
  <h2>📱 Gestores de obra</h2>
  <div class="ico-muted">Celular de cada gestor, o usuário do Nexa dele (a lista é criada em nome desse usuário) e as obras que ele pode pedir (nenhuma marcada = todas as obras ativas).</div>
  <?php if (!$isMaster): ?><div class="ico-status err" style="font-weight:600">Só o administrador da empresa altera os gestores.</div><?php endif; ?>
  <fieldset <?= $isMaster ? '' : 'disabled' ?> style="border:0;padding:0;margin:0">
  <table class="ico-table"><thead><tr><th style="width:24%">Celular (com DDD)</th><th style="width:30%">Usuário do Nexa</th><th>Obras (centros de custo)</th></tr></thead><tbody>
  <?php $rows = $cfg['gestores']; for ($i = 0; $i < max(3, count($rows) + 1) && $i < 50; $i++): $g = $rows[$i] ?? ['telefone' => '', 'user_id' => 0, 'centros' => []];
    $sel = $g['centros']; $lbl = !$sel ? 'Todas as obras' : (count($sel) === 1 ? ($ccNames[$sel[0]] ?? '1 obra') : count($sel) . ' obras'); ?>
    <tr>
      <td><input type="text" name="g[<?= $i ?>][telefone]" inputmode="tel" placeholder="(11) 98765-4321" value="<?= ico_h($g['telefone'] !== '' ? ico_phone_fmt($g['telefone']) : '') ?>"></td>
      <td><select name="g[<?= $i ?>][user_id]"><?= $userOptions((int)$g['user_id']) ?></select></td>
      <td><details class="ico-cc"><summary data-cc-label><?= ico_h($lbl) ?> ▾</summary><div class="ico-cc-panel">
        <?php if (!$centros): ?><div class="ico-muted">Nenhum centro de custo ativo.</div><?php endif; ?>
        <?php foreach ($centros as $c): ?><label><input type="checkbox" name="g[<?= $i ?>][centros][]" value="<?= (int)$c['id'] ?>" <?= in_array($c['id'], $sel, true) ? 'checked' : '' ?>><?= ico_h(($c['codigo'] !== '' ? $c['codigo'] . ' · ' : '') . $c['nome']) ?></label><?php endforeach; ?>
      </div></details></td>
    </tr>
  <?php endfor; ?>
  </tbody></table>
  </fieldset>
  <div class="ico-muted" style="margin-top:6px">Para mais linhas, salve: aparece uma linha em branco nova.</div>
</section>

<section class="ico-card">
  <h2>🔔 Quem é avisado</h2>
  <div class="ico-muted">A cada lista criada, essas pessoas recebem uma mensagem no Chat interno (em nome do gestor) com o número da lista.</div>
  <div class="ico-users">
    <?php foreach ($users as $id => $u): ?><label><input type="checkbox" name="avisar[]" value="<?= $id ?>" <?= in_array($id, $cfg['avisar'], true) ? 'checked' : '' ?>><?= ico_h($u['name']) ?></label><?php endforeach; ?>
  </div>
  <div class="ico-foot"><button class="btn btn-primary" type="submit">Salvar</button></div>
</section>
</form>

<section class="ico-card">
  <h2>Últimos pedidos</h2>
  <?php if (!$hist): ?><div class="ico-muted" style="margin-top:8px">Nenhum pedido ainda.</div><?php else: ?>
  <table class="ico-table"><thead><tr><th>Quando</th><th>Gestor</th><th>Obra</th><th>Situação</th><th>Itens</th><th>Lista</th></tr></thead><tbody>
  <?php foreach ($hist as $h): $s = $stLabel[(string)$h['status']] ?? [(string)$h['status'], '#334155', '#f1f5f9'];
    if ((string)$h['status'] === 'RASCUNHO' && strtotime((string)$h['updated_at']) < time() - 7200) $s = ['Não concluído', '#475569', '#e2e8f0']; ?>
    <tr>
      <td style="white-space:nowrap"><?= ico_h(date('d/m/Y H:i', strtotime((string)$h['created_at']))) ?></td>
      <td><?= ico_h($h['usuario'] ?: '-') ?><div class="ico-muted"><?= ico_h(ico_phone_fmt((string)$h['telefone'])) ?></div></td>
      <td><?= ico_h($h['cost_center_nome'] ?: '-') ?></td>
      <td><span class="ico-chip" style="color:<?= $s[1] ?>;background:<?= $s[2] ?>"><?= ico_h($s[0]) ?></span><?php if (!empty($h['erro']) && $h['status'] !== 'CRIADA'): ?><div class="ico-muted" title="<?= ico_h($h['erro']) ?>"><?= ico_h(mb_strimwidth((string)$h['erro'], 0, 60, '…', 'UTF-8')) ?></div><?php endif; ?></td>
      <td><?= (int)$h['itens_total'] ?><?php if ((int)$h['itens_pendentes'] > 0): ?> <span class="ico-muted">(<?= (int)$h['itens_pendentes'] ?> não cadastrado<?= (int)$h['itens_pendentes'] > 1 ? 's' : '' ?>)</span><?php endif; ?></td>
      <td><?php if ((int)$h['lista_id'] > 0): ?><a class="btn btn-sm" href="compras_lista_editar.php?id=<?= (int)$h['lista_id'] ?>">Lista nº <?= (int)$h['lista_id'] ?></a><?php else: ?>-<?php endif; ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody></table>
  <?php endif; ?>
</section>
</div>
<script>
document.querySelectorAll('.ico-cc').forEach(function (d) {
  var lbl = d.querySelector('[data-cc-label]');
  d.addEventListener('change', function () {
    var c = [].slice.call(d.querySelectorAll('input:checked'));
    lbl.textContent = (!c.length ? 'Todas as obras' : (c.length === 1 ? c[0].parentNode.textContent.trim() : c.length + ' obras')) + ' ▾';
  });
});
document.addEventListener('click', function (e) { document.querySelectorAll('.ico-cc[open]').forEach(function (d) { if (!d.contains(e.target)) d.open = false; }); });
</script>
<?php admin_footer(); ?>
