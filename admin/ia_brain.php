<?php
declare(strict_types=1);

// Configurações > Agentes de IA > Nexa Brain com IA: assistente (limites e consumo),
// perguntas pelo WhatsApp e resumos programados por WhatsApp/e-mail.
// Sempre da empresa de login (sem F11). Números do WhatsApp e resumos: só o administrador da empresa
// (cada um responde com as permissões do usuário escolhido).
require __DIR__ . '/_bootstrap.php';
require __DIR__ . '/_chrome.php';
require_once __DIR__ . '/../config/brain_ia.php';

$cid = (int)COMPANY_ID;
$isMaster = function_exists('access_is_company_master') && access_is_company_master();
$allowed = $isMaster || (function_exists('access_has_permission') && access_has_permission($pdo, $cid, 'ia_configuracoes'));
if (!$allowed) {
  if (function_exists('access_render_denied')) access_render_denied('Seu usuário não possui permissão para configurar os agentes de IA.');
  http_response_code(403); exit('Acesso restrito.');
}
function bic_h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }

if (session_status() === PHP_SESSION_ACTIVE && empty($_SESSION['nexa_iac_csrf'])) $_SESSION['nexa_iac_csrf'] = bin2hex(random_bytes(20));
$csrf = (string)($_SESSION['nexa_iac_csrf'] ?? '');
$ready = bia_ready($pdo);
$msg = isset($_GET['ok']) ? (string)$_GET['ok'] : '';
$err = '';
$preview = null;

$users = [];
try {
  $st = $pdo->prepare('SELECT id, name, email, role FROM users WHERE company_id = ? AND is_active = 1 ORDER BY name LIMIT 500');
  $st->execute([$cid]);
  foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $u) $users[(int)$u['id']] = $u;
} catch (Throwable $e) {}
$selfId = (int)(auth_user_id() ?? 0);
$types = bia_report_types();
$diasNomes = [1 => 'Seg', 2 => 'Ter', 3 => 'Qua', 4 => 'Qui', 5 => 'Sex', 6 => 'Sáb', 7 => 'Dom'];
$splitList = static fn($v) => array_values(array_filter(array_map('trim', preg_split('/[,;\s]+/', (string)$v) ?: []), static fn($x) => $x !== ''));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  try {
    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) throw new RuntimeException('Sessão expirada. Recarregue a página e tente novamente.');
    if (!$ready) throw new RuntimeException('Aplique a atualização "Nexa Brain com IA v1" no Atualizador do Banco.');
    $action = (string)($_POST['action'] ?? '');
    $cfg = bia_config($pdo, $cid);
    if ($action === 'salvar') {
      $cfg['assistente'] = !empty($_POST['assistente']);
      $cfg['limite_usuario_dia'] = max(0, min(1000, (int)($_POST['limite_usuario_dia'] ?? 30)));
      $cfg['limite_empresa_dia'] = max(0, min(10000, (int)($_POST['limite_empresa_dia'] ?? 300)));
      if ($isMaster) {
        $cfg['whatsapp']['enabled'] = !empty($_POST['wa_enabled']);
        $palavra = mb_strtolower(trim((string)($_POST['wa_palavra'] ?? 'nexa')), 'UTF-8');
        if (!preg_match('/^[\p{L}\p{N}]{2,20}$/u', $palavra)) throw new RuntimeException('A palavra-chave deve ter de 2 a 20 letras ou números, sem espaço.');
        $cfg['whatsapp']['palavra'] = $palavra;
        $nums = [];
        $seen = [];
        foreach ((array)($_POST['wa_num'] ?? []) as $row) {
          $telRaw = trim((string)($row['telefone'] ?? ''));
          $uid = (int)($row['user_id'] ?? 0);
          if ($telRaw === '' && $uid === 0) continue;
          $tel = bia_phone_digits($telRaw);
          if ($tel === '') throw new RuntimeException('Celular inválido: ' . $telRaw . ' (use DDD + número).');
          if (!isset($users[$uid])) throw new RuntimeException('Escolha o usuário do Nexa para o celular ' . $telRaw . '.');
          $k = bia_phone_key($tel);
          if (isset($seen[$k])) throw new RuntimeException('O celular ' . $telRaw . ' está repetido.');
          $seen[$k] = true;
          $nums[] = ['telefone' => $tel, 'user_id' => $uid];
        }
        if (count($nums) > 10) throw new RuntimeException('No máximo 10 celulares.');
        $cfg['whatsapp']['numeros'] = $nums;
        $ags = [];
        foreach ((array)($_POST['ag'] ?? []) as $row) {
          $tipo = (string)($row['tipo'] ?? '');
          if ($tipo === '' || !isset($types[$tipo])) continue;
          $uid = (int)($row['user_id'] ?? 0);
          if (!isset($users[$uid])) throw new RuntimeException('Escolha o usuário do resumo "' . ($row['nome'] ?? $types[$tipo][0]) . '".');
          $wa = [];
          foreach ($splitList($row['whatsapp'] ?? '') as $t) { $d = bia_phone_digits($t); if ($d === '') throw new RuntimeException('Celular inválido no resumo: ' . $t); $wa[] = $d; }
          $em = [];
          foreach ($splitList($row['email'] ?? '') as $e) { if (!filter_var($e, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('E-mail inválido no resumo: ' . $e); $em[] = $e; }
          if (!$wa && !$em) throw new RuntimeException('Informe ao menos um celular ou e-mail no resumo "' . ($row['nome'] ?: $types[$tipo][0]) . '".');
          if ($tipo === 'personalizado' && trim((string)($row['pergunta'] ?? '')) === '') throw new RuntimeException('Escreva a pergunta do resumo personalizado.');
          if (count($wa) > 5 || count($em) > 5) throw new RuntimeException('No máximo 5 celulares e 5 e-mails por resumo.');
          $ags[] = ['id' => (string)($row['id'] ?? '') ?: bin2hex(random_bytes(5)), 'nome' => (string)($row['nome'] ?? ''), 'tipo' => $tipo, 'pergunta' => (string)($row['pergunta'] ?? ''),
            'hora' => (string)($row['hora'] ?? '19:00'), 'dias' => array_map('intval', (array)($row['dias'] ?? [])), 'whatsapp' => $wa, 'email' => $em, 'user_id' => $uid, 'ativo' => !empty($row['ativo'])];
        }
        if (count($ags) > 10) throw new RuntimeException('No máximo 10 resumos programados.');
        $cfg['agendados'] = $ags;
      }
      bia_config_save($pdo, $cid, $cfg);
      header('Location: ia_brain.php?ok=' . rawurlencode('Configurações do Nexa Brain com IA salvas.'));
      exit;
    }
    if (($action === 'enviar_agora' || $action === 'previa') && $isMaster) {
      $reason = ia_unavailable_reason($pdo, $cid);
      if ($reason !== '') throw new RuntimeException($reason);
      $id = (string)($_POST['id'] ?? '');
      $ag = null;
      foreach ($cfg['agendados'] as $a) if ($a['id'] === $id) $ag = $a;
      if (!$ag) throw new RuntimeException('Resumo não encontrado. Salve antes de enviar.');
      @set_time_limit(180);
      if ($action === 'previa') {
        $ctx = bia_user_ctx($pdo, $cid, (int)$ag['user_id']);
        if (!$ctx) throw new RuntimeException('O usuário do resumo está inativo.');
        [$txt, $e] = bia_report_text($pdo, $cid, $ag, $ctx, $ag['whatsapp'] ? 'AGENDADO_WA' : 'EMAIL');
        if ($e !== '') throw new RuntimeException($e);
        $preview = ['nome' => $ag['nome'], 'texto' => $ag['whatsapp'] ? bia_format_whatsapp($txt) : bia_format_text($txt)];
      } else {
        $r = bia_report_send($pdo, $cid, $ag);
        if (!empty($r['texto'])) $preview = ['nome' => $ag['nome'], 'texto' => bia_format_whatsapp((string)$r['texto'])];
        $msg = 'Resumo "' . $ag['nome'] . '": ' . $r['whatsapp'] . ' WhatsApp e ' . $r['email'] . ' e-mail(s) enviados.' . ($r['aviso'] !== '' ? ' ' . $r['aviso'] : '');
      }
    }
  } catch (Throwable $e) {
    $err = $e->getMessage();
  }
}

$cfg = bia_config($pdo, $cid);
$iaReason = ia_unavailable_reason($pdo, $cid);
$usage = bia_usage_month($pdo, $cid);
$hasChatbot = function_exists('saas_company_has_module') && saas_company_has_module($pdo, $cid, 'whatsapp_chatbot');
$log = [];
if ($ready) {
  try {
    $st = $pdo->prepare("SELECT m.created_at, m.canal, m.user_id, m.pergunta, m.ok, m.erro, m.tokens_in, m.tokens_out, COALESCE(u.name, '') nome FROM brain_ia_mensagens m LEFT JOIN users u ON u.id = m.user_id WHERE m.company_id = ? ORDER BY m.id DESC LIMIT 30");
    $st->execute([$cid]);
    $log = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
  } catch (Throwable $e) {}
}
$canalLabel = ['WEB' => 'Tela do Brain', 'WHATSAPP' => 'WhatsApp', 'ANALISE' => 'Análise do dia', 'ALERTA' => 'Explicar alerta', 'AGENDADO' => 'Resumo programado'];
$userOptions = static function (int $sel) use ($users): string {
  $h = '<option value="">Escolha…</option>';
  foreach ($users as $id => $u) $h .= '<option value="' . $id . '"' . ($id === $sel ? ' selected' : '') . '>' . bic_h($u['name'] . (in_array($u['role'], ['company_admin', 'platform_admin'], true) ? ' (administrador)' : '')) . '</option>';
  return $h;
};
$fmtTel = static function (string $d): string {
  $n = strlen($d) >= 12 ? substr($d, 2) : $d;
  return strlen($n) === 11 ? '(' . substr($n, 0, 2) . ') ' . substr($n, 2, 5) . '-' . substr($n, 7) : (strlen($n) === 10 ? '(' . substr($n, 0, 2) . ') ' . substr($n, 2, 4) . '-' . substr($n, 6) : $d);
};

admin_topbar('Nexa Brain com IA', 'ia_configuracoes');
?>
<style>
.bic-wrap{max-width:1180px;margin:14px auto 0;display:grid;gap:14px}.bic-card{background:#fff;border:1px solid #dbeafe;border-radius:22px;padding:18px;box-shadow:0 14px 34px rgba(11,31,91,.07)}.bic-card h2{margin:0 0 6px;color:#0b1f5b;font-size:20px}.bic-muted{color:#64748b;line-height:1.5;font-size:13px}
.bic-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:12px;margin-top:12px}.bic-field label{display:block;font-size:12px;font-weight:700;color:#334155;margin-bottom:4px}.bic-field input,.bic-field select,.bic-field textarea,.bic-table input,.bic-table select,.bic-table textarea{width:100%;box-sizing:border-box;padding:7px 9px;border:1px solid #cbd5e1;border-radius:9px;font:inherit;font-size:13px;background:#fff}
.bic-switch{display:flex;align-items:flex-start;gap:10px;padding:12px 14px;border-radius:14px;border:1px solid #dbe4f0;background:#f8fbff;color:#0b1f5b}.bic-switch input{width:20px;height:20px;flex:0 0 auto;margin-top:1px}.bic-switch b{display:block}.bic-switch span{display:block;font-size:12px;color:#64748b;font-weight:500;margin-top:2px;line-height:1.4}
.bic-head{display:flex;justify-content:space-between;gap:16px;align-items:flex-start;flex-wrap:wrap}.bic-head>div:first-child{flex:1;min-width:240px}
.bic-status{display:flex;gap:10px;align-items:center;padding:10px 14px;border-radius:14px;font-weight:700;margin-top:12px}.bic-status.ok{background:#f0fdf4;border:1px solid #bbf7d0;color:#166534}.bic-status.err{background:#fff7ed;border:1px solid #fed7aa;color:#9a3412}
.bic-kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px;margin-top:12px}.bic-kpi{border:1px solid #e2e8f0;border-radius:14px;padding:10px 12px;background:#f8fafc}.bic-kpi span{display:block;font-size:12px;color:#64748b;font-weight:700}.bic-kpi strong{font-size:20px;color:#0b1f5b}
.bic-table{width:100%;border-collapse:collapse;font-size:13px;margin-top:10px;min-width:0}.bic-table th{text-align:left;color:#475569;font-size:12px;padding:6px;border-bottom:1px solid #e2e8f0}.bic-table td{padding:6px;border-bottom:1px solid #f1f5f9;vertical-align:top}
.bic-dias{display:flex;gap:4px;flex-wrap:wrap}.bic-dias label{display:inline-flex;gap:3px;align-items:center;font-size:12px;background:#f1f5f9;border-radius:8px;padding:3px 6px}.bic-dias input{width:auto!important}
.bic-foot{display:flex;gap:8px;justify-content:flex-end;flex-wrap:wrap;margin-top:14px;position:sticky;bottom:8px;margin-left:auto;width:max-content;padding:6px;border-radius:12px;background:rgba(255,255,255,.92);box-shadow:0 4px 14px rgba(15,23,42,.12)}.bic-note{border:1px dashed #cbd5e1;border-radius:14px;padding:10px 14px;color:#475569;font-size:13px;margin-top:12px;line-height:1.5}
.bic-chip{display:inline-block;padding:2px 9px;border-radius:999px;font-weight:800;font-size:11px;background:#dcfce7;color:#166534}.bic-chip.err{background:#fee2e2;color:#991b1b}
.bic-ag{border:1px solid #e2e8f0;border-radius:16px;padding:12px;margin-top:10px;background:#fbfdff}.bic-ag-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:10px}.bic-ag-actions{display:flex;gap:8px;justify-content:flex-end;margin-top:8px;flex-wrap:wrap}
.bic-preview{white-space:pre-wrap;background:#f0fdf4;border:1px solid #bbf7d0;border-radius:14px;padding:12px 14px;font-size:13px;line-height:1.5}
@media(max-width:760px){.bic-table thead{display:none}.bic-table tr{display:block;border-bottom:1px solid #e2e8f0;padding:6px 0}.bic-table td{display:block;border:0;padding:3px 0}}
</style>
<div class="bic-wrap">
<div><a class="btn btn-sm" href="ia_configuracoes.php">← Agentes de IA</a></div>
<?php if ($msg !== ''): ?><div class="msg ok"><?= bic_h($msg) ?></div><?php endif; ?>
<?php if ($err !== ''): ?><div class="msg err"><?= bic_h($err) ?></div><?php endif; ?>
<?php if (!$ready): ?><div class="msg err">O Nexa Brain com IA ainda não foi instalado. Peça ao administrador da plataforma para aplicar "Nexa Brain com IA v1" no Atualizador do Banco.</div><?php endif; ?>
<?php if ($preview): ?><section class="bic-card"><h2>Prévia: <?= bic_h($preview['nome']) ?></h2><div class="bic-preview"><?= bic_h($preview['texto']) ?></div></section><?php endif; ?>

<form method="post" id="bicForm">
<input type="hidden" name="csrf" value="<?= bic_h($csrf) ?>"><input type="hidden" name="action" value="salvar">
<section class="bic-card">
  <div class="bic-head"><div><h2>✨ Nexa Brain com IA</h2><div class="bic-muted">Perguntas livres sobre a empresa na tela do Brain, Análise do dia, "Explicar com IA" nos alertas, perguntas pelo WhatsApp e resumos programados. A IA só <b>consulta</b> (não altera nada) e cada pessoa vê só o que o perfil dela permite: contas a receber, a pagar, saldos e caixa só para quem tem essas permissões; custo e lucro somem para perfis com "Desativa preço de custo".</div></div></div>
  <?php if ($iaReason === ''): ?><div class="bic-status ok">✓ IA pronta (modelo e chave de Configurações > Agentes de IA).</div>
  <?php else: ?><div class="bic-status err">⚠ <?= bic_h($iaReason) ?></div><?php endif; ?>
  <div class="bic-grid">
    <label class="bic-switch"><input type="checkbox" name="assistente" value="1" <?= $cfg['assistente'] ? 'checked' : '' ?>><div><b>Ligar o assistente com IA no Brain</b><span>Para quem é administrador ou tem a permissão "Assistente com IA no Nexa Brain" no perfil (Configurações > Perfis de acesso, grupo Geral).</span></div></label>
    <div class="bic-field"><label>Limite de perguntas por usuário por dia</label><input type="number" name="limite_usuario_dia" min="0" max="1000" value="<?= (int)$cfg['limite_usuario_dia'] ?>"><div class="bic-muted">Vale para a tela, o WhatsApp, a Análise do dia e o Explicar com IA.</div></div>
    <div class="bic-field"><label>Limite de perguntas da empresa por dia</label><input type="number" name="limite_empresa_dia" min="0" max="10000" value="<?= (int)$cfg['limite_empresa_dia'] ?>"><div class="bic-muted">Soma de todos os usuários. Os resumos programados não contam.</div></div>
  </div>
  <div class="bic-kpis">
    <div class="bic-kpi"><span>Perguntas hoje</span><strong><?= (int)$usage['hoje'] ?></strong></div>
    <div class="bic-kpi"><span>Perguntas no mês</span><strong><?= (int)$usage['perguntas'] ?></strong></div>
    <div class="bic-kpi"><span>Tokens no mês (entrada / saída)</span><strong style="font-size:16px"><?= number_format($usage['tokens_in'], 0, ',', '.') ?> / <?= number_format($usage['tokens_out'], 0, ',', '.') ?></strong></div>
    <div class="bic-kpi"><span>Custo estimado no mês</span><strong><?= $usage['usd'] > 0 && $usage['usd'] < 0.01 ? 'menos de US$ 0,01' : 'US$ ' . number_format($usage['usd'], 2, ',', '.') ?></strong></div>
  </div>
  <?php if ($usage['canais'] || $usage['usuarios_hoje']): ?><div class="bic-muted" style="margin-top:8px">
    <?php if ($usage['canais']): ?>No mês: <?= bic_h(implode(' · ', array_map(static fn($k, $v) => ($canalLabel[$k] ?? $k) . ' ' . $v, array_keys($usage['canais']), $usage['canais']))) ?>.<?php endif; ?>
    <?php if ($usage['usuarios_hoje']): ?> Hoje por usuário: <?= bic_h(implode(' · ', array_map(static fn($u) => $u['nome'] . ' ' . $u['n'], $usage['usuarios_hoje']))) ?>.<?php endif; ?>
  </div><?php endif; ?>
</section>

<section class="bic-card">
  <div class="bic-head"><div><h2>📱 Perguntas pelo WhatsApp</h2><div class="bic-muted">Os celulares autorizados mandam uma mensagem para o WhatsApp da empresa começando pela palavra-chave — por exemplo <b>"<?= bic_h($cfg['whatsapp']['palavra']) ?> quanto vendi hoje?"</b> — e a IA responde com as permissões do usuário ligado ao celular. Essas conversas não aparecem no Atendimento e, depois da resposta, são apagadas do celular/WhatsApp Web da empresa ("apagar para mim"): ficam só no celular de quem perguntou.</div></div></div>
  <?php if (!$hasChatbot): ?><div class="bic-status err">⚠ Precisa do módulo Chatbot WhatsApp (recebimento das mensagens) liberado para a empresa.</div><?php endif; ?>
  <?php if (!$isMaster): ?><div class="bic-note">Só o administrador da empresa altera os celulares e os resumos programados.</div><?php endif; ?>
  <fieldset <?= $isMaster ? '' : 'disabled' ?> style="border:0;padding:0;margin:0">
  <div class="bic-grid">
    <label class="bic-switch"><input type="checkbox" name="wa_enabled" value="1" <?= $cfg['whatsapp']['enabled'] ? 'checked' : '' ?>><div><b>Responder perguntas pelo WhatsApp</b><span>Mensagens de outros números, ou sem a palavra-chave, seguem para o robô/Atendimento normalmente.</span></div></label>
    <div class="bic-field"><label>Palavra-chave</label><input type="text" name="wa_palavra" maxlength="20" value="<?= bic_h($cfg['whatsapp']['palavra']) ?>"><div class="bic-muted">Uma palavra, sem espaço (padrão: nexa).</div></div>
  </div>
  <table class="bic-table"><thead><tr><th style="width:35%">Celular (com DDD)</th><th>Usuário do Nexa (a IA responde com as permissões dele)</th></tr></thead><tbody>
  <?php $rows = $cfg['whatsapp']['numeros']; for ($i = 0; $i < max(3, count($rows) + 1) && $i < 10; $i++): $n = $rows[$i] ?? ['telefone' => '', 'user_id' => 0]; ?>
    <tr><td><input type="text" name="wa_num[<?= $i ?>][telefone]" inputmode="tel" placeholder="(11) 98765-4321" value="<?= bic_h($n['telefone'] !== '' ? $fmtTel($n['telefone']) : '') ?>"></td><td><select name="wa_num[<?= $i ?>][user_id]"><?= $userOptions((int)$n['user_id']) ?></select></td></tr>
  <?php endfor; ?>
  </tbody></table>
  </fieldset>
</section>

<section class="bic-card">
  <div class="bic-head"><div><h2>🕒 Resumos programados</h2><div class="bic-muted">A IA monta o resumo na hora marcada e envia por WhatsApp e/ou e-mail (o e-mail sai pelo SMTP do usuário escolhido, em Configurações de e-mail). Sai uma vez por dia, nos dias marcados, até 3 horas depois do horário. Os resumos não contam no limite diário.</div></div></div>
  <fieldset <?= $isMaster ? '' : 'disabled' ?> style="border:0;padding:0;margin:0">
  <?php $ags = $cfg['agendados']; if (count($ags) < 10) $ags[] = ['id' => '', 'nome' => '', 'tipo' => '', 'pergunta' => '', 'hora' => '19:00', 'dias' => [1, 2, 3, 4, 5, 6], 'whatsapp' => [], 'email' => [], 'user_id' => $selfId, 'ativo' => true, '_novo' => true]; ?>
  <?php foreach ($ags as $i => $a): $novo = !empty($a['_novo']); ?>
  <div class="bic-ag">
    <input type="hidden" name="ag[<?= $i ?>][id]" value="<?= bic_h($a['id']) ?>">
    <div class="bic-muted" style="font-weight:800;margin-bottom:6px"><?= $novo ? '+ Novo resumo (escolha o tipo para criar)' : bic_h($a['nome']) ?></div>
    <div class="bic-ag-grid">
      <div class="bic-field"><label>Tipo</label><select name="ag[<?= $i ?>][tipo]" data-bic-tipo><?php if ($novo): ?><option value="">—</option><?php endif; ?><?php foreach ($types as $k => $t): ?><option value="<?= bic_h($k) ?>" <?= $a['tipo'] === $k ? 'selected' : '' ?>><?= bic_h($t[0]) ?></option><?php endforeach; ?><?php if (!$novo): ?><option value="">✕ Excluir este resumo</option><?php endif; ?></select></div>
      <div class="bic-field"><label>Nome</label><input type="text" name="ag[<?= $i ?>][nome]" maxlength="60" value="<?= bic_h($novo ? '' : $a['nome']) ?>" placeholder="Ex.: Fechamento do caixa"></div>
      <div class="bic-field"><label>Horário</label><input type="time" name="ag[<?= $i ?>][hora]" value="<?= bic_h($a['hora']) ?>"></div>
      <div class="bic-field"><label>Usuário (permissões e e-mail de saída)</label><select name="ag[<?= $i ?>][user_id]"><?= $userOptions((int)$a['user_id']) ?></select></div>
    </div>
    <div class="bic-field" style="margin-top:8px" data-bic-pergunta <?= $a['tipo'] === 'personalizado' ? '' : 'hidden' ?>><label>Pergunta para a IA</label><textarea name="ag[<?= $i ?>][pergunta]" rows="2" maxlength="400" placeholder="Ex.: Quais produtos venderam abaixo do custo hoje?"><?= bic_h($a['pergunta']) ?></textarea></div>
    <div class="bic-ag-grid" style="margin-top:8px">
      <div class="bic-field"><label>Dias</label><div class="bic-dias"><?php foreach ($diasNomes as $d => $dn): ?><label><input type="checkbox" name="ag[<?= $i ?>][dias][]" value="<?= $d ?>" <?= in_array($d, $a['dias'], true) ? 'checked' : '' ?>><?= $dn ?></label><?php endforeach; ?></div></div>
      <div class="bic-field"><label>WhatsApp (celulares separados por vírgula)</label><input type="text" name="ag[<?= $i ?>][whatsapp]" value="<?= bic_h(implode(', ', array_map($fmtTel, $a['whatsapp']))) ?>" placeholder="(11) 98765-4321"></div>
      <div class="bic-field"><label>E-mail (separados por vírgula)</label><input type="text" name="ag[<?= $i ?>][email]" value="<?= bic_h(implode(', ', $a['email'])) ?>" placeholder="dono@empresa.com.br"></div>
      <label class="bic-switch" style="padding:8px 10px"><input type="checkbox" name="ag[<?= $i ?>][ativo]" value="1" <?= $a['ativo'] ? 'checked' : '' ?>><div><b>Ativo</b></div></label>
    </div>
    <?php if (!$novo && $isMaster): ?><div class="bic-ag-actions">
      <button class="btn btn-sm" type="submit" form="bicAcao" name="id" value="<?= bic_h($a['id']) ?>" onclick="document.getElementById('bicAcaoTipo').value='previa';this.textContent='Gerando…'">👁 Ver prévia</button>
      <button class="btn btn-sm" type="submit" form="bicAcao" name="id" value="<?= bic_h($a['id']) ?>" onclick="if(!confirm('Gerar e enviar este resumo agora?'))return false;document.getElementById('bicAcaoTipo').value='enviar_agora';this.textContent='Enviando…'">📤 Enviar agora</button>
    </div><?php endif; ?>
  </div>
  <?php endforeach; ?>
  </fieldset>
  <div class="bic-foot"><button class="btn btn-primary" type="submit">Salvar</button></div>
</section>
</form>
<form method="post" id="bicAcao"><input type="hidden" name="csrf" value="<?= bic_h($csrf) ?>"><input type="hidden" name="action" id="bicAcaoTipo" value="previa"></form>

<section class="bic-card">
  <h2>Últimas perguntas</h2>
  <div class="bic-muted">Cada pessoa vê aqui só o texto das próprias perguntas; as respostas ficam só com quem perguntou.</div>
  <?php if (!$log): ?><div class="bic-muted" style="margin-top:10px">Nenhuma pergunta ainda.</div><?php else: ?>
  <table class="bic-table"><thead><tr><th>Quando</th><th>Onde</th><th>Usuário</th><th>Pergunta</th><th>Situação</th><th>Tokens</th></tr></thead><tbody>
  <?php foreach ($log as $l): ?>
    <tr><td style="white-space:nowrap"><?= bic_h(date('d/m H:i', strtotime((string)$l['created_at']))) ?></td><td><?= bic_h($canalLabel[(string)$l['canal']] ?? $l['canal']) ?></td><td><?= bic_h($l['nome']) ?></td><td><?= (int)$l['user_id'] === $selfId || (string)$l['canal'] === 'AGENDADO' ? bic_h(mb_strimwidth((string)$l['pergunta'], 0, 140, '…', 'UTF-8')) : '<span class="bic-muted">🔒 restrita a quem perguntou</span>' ?></td>
      <td><?= (int)$l['ok'] === 1 ? '<span class="bic-chip">ok</span>' : '<span class="bic-chip err" title="' . bic_h((string)$l['erro']) . '">' . bic_h(mb_strimwidth((string)($l['erro'] ?: 'falhou'), 0, 40, '…', 'UTF-8')) . '</span>' ?></td>
      <td style="white-space:nowrap"><?= number_format((int)$l['tokens_in'] + (int)$l['tokens_out'], 0, ',', '.') ?></td></tr>
  <?php endforeach; ?>
  </tbody></table>
  <?php endif; ?>
</section>
</div>
<script>
document.querySelectorAll('[data-bic-tipo]').forEach(function (sel) {
  var box = sel.closest('.bic-ag'); var p = box && box.querySelector('[data-bic-pergunta]');
  sel.addEventListener('change', function () { if (p) p.hidden = sel.value !== 'personalizado'; });
});
</script>
<?php admin_footer(); ?>
