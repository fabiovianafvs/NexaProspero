<?php
declare(strict_types=1);

// WhatsApp > API Oficial: troca o WhatsApp da empresa do QR Code para a API Oficial da Meta
// (WhatsApp Cloud API). Sempre da empresa de login (sem F11). Regras em config/whatsapp_oficial.php;
// mensagens recebidas pelo webhooks/whatsapp_oficial.php.
require __DIR__ . '/_bootstrap.php';
require __DIR__ . '/_chrome.php';
require_once __DIR__ . '/../config/whatsapp_oficial.php';
require_once __DIR__ . '/_whatsapp_oficial_modelo.php';

$cid = (int)COMPANY_ID;
$uid = (int)(auth_user_id() ?? 0);
$h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$ready = whatsapp_oficial_table_ready($pdo);
if (session_status() === PHP_SESSION_ACTIVE && empty($_SESSION['nexa_waof_csrf'])) $_SESSION['nexa_waof_csrf'] = bin2hex(random_bytes(20));
$csrf = (string)($_SESSION['nexa_waof_csrf'] ?? '');
$ok = (string)($_GET['ok'] ?? '');
$err = '';
$testInfo = null;

if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
  $action = (string)($_POST['action'] ?? '');
  try {
    if ($csrf === '' || !hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) throw new RuntimeException('Sessão expirada. Atualize a página e tente novamente.');
    if ($action === 'save') {
      $row = wa_of_save($pdo, $cid, $uid, $_POST);
      $msg = !empty($row['active']) ? 'API Oficial ligada: o WhatsApp desta empresa agora funciona pela Meta.' : 'Dados salvos. O WhatsApp continua pelo QR Code.';
      // Primeira vez com tudo preenchido: já busca os modelos aprovados.
      if (!empty($row['active']) && empty($row['templates_at'])) {
        try { $n = count(wa_of_templates_sync($pdo, $cid)); $msg .= ' ' . $n . ' modelo(s) encontrados na Meta.'; } catch (Throwable $e) { $msg .= ' Não foi possível buscar os modelos agora: ' . $e->getMessage(); }
      }
      header('Location: whatsapp_oficial.php?ok=' . rawurlencode($msg));
      exit;
    }
    if ($action === 'new_verify') {
      $row = wa_of_row($pdo, $cid) ?: [];
      wa_of_save($pdo, $cid, $uid, ['active' => $row['active'] ?? 0, 'phone_number_id' => $row['phone_number_id'] ?? '', 'waba_id' => $row['waba_id'] ?? '', 'api_version' => $row['api_version'] ?? '', 'new_verify_token' => 1]);
      header('Location: whatsapp_oficial.php?ok=' . rawurlencode('Novo token de verificação gerado. Atualize-o no app da Meta (Webhook).'));
      exit;
    }
    if ($action === 'test') {
      $testInfo = wa_of_status($pdo, $cid);
      $ok = 'Conexão com a Meta funcionando.';
    }
    if ($action === 'subscribe') {
      $of = wa_of_cfg($pdo, $cid);
      if (trim((string)$of['waba_id']) === '') throw new RuntimeException('Informe o WABA ID primeiro.');
      wa_of_graph($of, 'POST', '/' . rawurlencode((string)$of['waba_id']) . '/subscribed_apps', []);
      $ok = 'Pronto: a conta do WhatsApp Business está ligada ao app. Agora confira o Webhook no app da Meta (passo 2).';
    }
    if ($action === 'sync') {
      $n = count(wa_of_templates_sync($pdo, $cid));
      header('Location: whatsapp_oficial.php?ok=' . rawurlencode($n . ' modelo(s) encontrados na Meta.') . '#modelos');
      exit;
    }
    if ($action === 'fallback') {
      if (!wa_of_row($pdo, $cid)) throw new RuntimeException('Salve os dados da Meta primeiro.');
      wa_of_fallback_save($pdo, $cid, wa_of_selection_normalize($_POST['fb_text'] ?? null), wa_of_selection_normalize($_POST['fb_doc'] ?? null));
      header('Location: whatsapp_oficial.php?ok=' . rawurlencode('Modelos para mensagens fora da janela de 24 h salvos.') . '#fora');
      exit;
    }
    if ($action === 'send_test') {
      $to = (string)($_POST['to'] ?? '');
      $wa = whatsapp_load_config($pdo, $cid, false, true);
      if (($wa['provider'] ?? '') !== 'OFICIAL') throw new RuntimeException('Ligue a API Oficial antes de testar o envio.');
      $tpl = wa_of_selection_normalize($_POST['tt'] ?? null);
      $payload = ['company_id' => whatsapp_service_company_id($wa, $cid), 'to' => whatsapp_normalize_phone($to), 'message' => "Teste de envio pela API Oficial do WhatsApp - Nexa Próspero\n" . date('d/m/Y H:i')];
      if ($tpl) $payload['template'] = wa_of_selection_render($tpl, ['empresa' => wa_of_company_name($pdo, $cid), 'data' => date('d/m/Y'), 'mensagem' => 'Teste de envio']);
      $res = whatsapp_api_request($wa, 'POST', '/send', $payload);
      whatsapp_log($pdo, $cid, null, 'test', whatsapp_normalize_phone($to), $payload['message'], 'sent', '', $res);
      $ok = 'Mensagem de teste enviada' . (($res['via'] ?? '') === 'template' ? ' (como modelo aprovado)' : '') . '. Confira o celular — se não chegar, veja a situação na lista de envios do WhatsApp.';
    }
  } catch (Throwable $e) {
    $err = $e->getMessage();
  }
}

$row = $ready ? (wa_of_row($pdo, $cid) ?: []) : [];
$active = !empty($row['active']);
$templatesAll = $ready ? wa_of_templates($pdo, $cid, false) : [];
$templatesText = $ready ? wa_of_templates($pdo, $cid) : [];
$templatesDoc = array_values(array_filter($ready ? wa_of_templates($pdo, $cid, true, true) : [], static fn($t) => ($t['header_format'] ?? '') === 'DOCUMENT'));
$fallback = wa_of_fallback($row ?: null);
$webhookUrl = wa_of_webhook_url();
$shared = whatsapp_shared_owner($pdo, $cid);
$statusPt = ['APPROVED' => 'Aprovado', 'PENDING' => 'Em análise', 'REJECTED' => 'Recusado', 'PAUSED' => 'Pausado', 'DISABLED' => 'Desativado', 'IN_APPEAL' => 'Em recurso'];
$catPt = ['MARKETING' => 'Marketing', 'UTILITY' => 'Utilidade', 'AUTHENTICATION' => 'Autenticação'];

admin_topbar('WhatsApp - API Oficial', 'whatsapp');
?>
<style>
.wof{max-width:1180px;margin:14px auto 0;display:grid;gap:14px;color:#0f172a}
.wof-card{background:#fff;border:1px solid #dbeafe;border-radius:20px;padding:18px;box-shadow:0 14px 34px rgba(11,31,91,.07)}
.wof-card h2{margin:0 0 6px;color:#0b1f5b;font-size:20px}.wof-card h3{margin:0 0 8px;color:#0b1f5b;font-size:16px}
.wof-muted{color:#64748b;font-size:13px;line-height:1.55}
.wof-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:12px}
.wof-field label{display:block;font-size:12px;font-weight:800;color:#334155;margin-bottom:4px}.wof-field input,.wof-field select{width:100%;box-sizing:border-box}
.wof-switch{display:flex;gap:10px;align-items:center;padding:12px 14px;border-radius:14px;border:1px solid #dbe4f0;background:#f8fbff;font-weight:800;color:#0b1f5b;cursor:pointer}
.wof-switch:has(input:checked){background:#ecfdf5;border-color:#a7f3d0;color:#047857}
.wof-btns{display:flex;gap:8px;flex-wrap:wrap;align-items:center}.wof-btns .btn{font-size:13px!important;padding:8px 14px!important;min-height:0!important;line-height:1.2!important}
.wof-copy{display:flex;gap:6px}.wof-copy input{flex:1;font-family:ui-monospace,monospace;font-size:12.5px;background:#f8fafc}
.wof-steps{margin:0;padding-left:20px;font-size:13.5px;line-height:1.6;color:#334155}.wof-steps li{margin-bottom:6px}
.wof-kpis{display:flex;gap:10px;flex-wrap:wrap}.wof-kpi{border:1px solid #e2e8f0;border-radius:12px;padding:8px 12px;background:#f8fafc;font-size:12px;color:#64748b;font-weight:700}.wof-kpi b{display:block;font-size:15px;color:#0b1f5b}
.wof-table{width:100%;border-collapse:collapse;font-size:13px}.wof-table th{text-align:left;color:#475569;font-size:12px;padding:8px;border-bottom:1px solid #e2e8f0}.wof-table td{padding:8px;border-bottom:1px solid #f1f5f9;vertical-align:top}
.wof-chip{display:inline-block;padding:2px 9px;border-radius:999px;font-weight:800;font-size:11px;background:#f1f5f9;color:#475569;white-space:nowrap}.wof-chip.ok{background:#ecfdf5;color:#047857}.wof-chip.err{background:#fef2f2;color:#b91c1c}.wof-chip.warn{background:#fffbeb;color:#92400e}
.wof-body{white-space:pre-wrap;color:#334155;font-size:12.5px;max-width:520px}
.wof-note{border-radius:14px;padding:10px 12px;font-size:13px;line-height:1.5;background:#fffbeb;border:1px solid #fde68a;color:#78350f}.wof-note.info{background:#eff6ff;border-color:#bfdbfe;color:#1e3a8a}
</style>
<div class="wof">
<?php if ($ok !== ''): ?><div class="msg ok"><?= $h($ok) ?></div><?php endif; ?>
<?php if ($err !== ''): ?><div class="msg err"><?= $h($err) ?></div><?php endif; ?>
<?php if (!$ready): ?>
  <div class="msg err">A API Oficial do WhatsApp ainda não foi instalada. Peça ao administrador da plataforma para aplicar "WhatsApp - API Oficial v1" no Atualizador do Banco.</div>
<?php else: ?>

<?php if ($shared): ?><div class="wof-note info">Esta empresa usa o WhatsApp de <b><?= $h($shared['name']) ?></b> (Grupo Empresarial). Se a principal usar a API Oficial, os envios desta empresa também saem por ela — configure lá.</div><?php endif; ?>

<div class="wof-card">
  <h2>API Oficial do WhatsApp (Meta)</h2>
  <div class="wof-muted">Com a API Oficial o número fica cadastrado no WhatsApp Business Platform da Meta: não usa QR Code nem celular ligado, e não corre risco de bloqueio por uso não oficial. O robô, o Atendimento, as campanhas e as cobranças continuam iguais. A Meta cobra por conversa iniciada pela empresa (modelos) — veja os preços na sua conta da Meta.</div>
  <div class="wof-kpis" style="margin-top:12px">
    <div class="wof-kpi">Como funciona hoje<b><?= $active ? '✅ API Oficial' : 'QR Code (motor próprio)' ?></b></div>
    <?php if (!empty($row['display_phone'])): ?><div class="wof-kpi">Número<b><?= $h($row['display_phone']) ?></b></div><?php endif; ?>
    <?php if (!empty($row['verified_name'])): ?><div class="wof-kpi">Nome verificado<b><?= $h($row['verified_name']) ?></b></div><?php endif; ?>
    <?php if (!empty($row['quality'])): ?><div class="wof-kpi">Qualidade na Meta<b><?= $h(['GREEN' => '🟢 Alta', 'YELLOW' => '🟡 Média', 'RED' => '🔴 Baixa'][$row['quality']] ?? $row['quality']) ?></b></div><?php endif; ?>
    <div class="wof-kpi">Último aviso recebido da Meta<b><?= !empty($row['last_webhook_at']) ? $h(date('d/m/Y H:i', strtotime((string)$row['last_webhook_at']))) : 'nenhum ainda' ?></b></div>
    <div class="wof-kpi">Modelos aprovados<b><?= count(array_filter($templatesAll, static fn($t) => ($t['status'] ?? '') === 'APPROVED')) ?></b></div>
  </div>
</div>

<form method="post" class="wof-card" autocomplete="off">
  <input type="hidden" name="csrf" value="<?= $h($csrf) ?>"><input type="hidden" name="action" value="save">
  <h3>1. Dados da Meta</h3>
  <div class="wof-muted" style="margin-bottom:10px">No <a href="https://developers.facebook.com/apps" target="_blank" rel="noopener">painel de apps da Meta</a>, abra o app da empresa → <b>WhatsApp → Configuração da API</b>. Token e chave secreta ficam guardados criptografados; em branco = mantém o que já está salvo.</div>
  <label class="wof-switch" style="margin-bottom:12px"><input type="checkbox" name="active" value="1" <?= $active ? 'checked' : '' ?>> Usar a API Oficial da Meta neste WhatsApp (desmarcado = QR Code)</label>
  <div class="wof-grid">
    <div class="wof-field"><label>Phone Number ID (Identificação do número de telefone)</label><input name="phone_number_id" inputmode="numeric" value="<?= $h($row['phone_number_id'] ?? '') ?>" placeholder="Ex.: 123456789012345"></div>
    <div class="wof-field"><label>WABA ID (Identificação da conta do WhatsApp Business)</label><input name="waba_id" inputmode="numeric" value="<?= $h($row['waba_id'] ?? '') ?>" placeholder="Ex.: 109876543210987"></div>
    <div class="wof-field"><label>Token de acesso permanente</label><input type="password" name="token" value="" placeholder="<?= !empty($row['token_enc']) ? '•••••••• guardado (em branco = manter)' : 'Cole o token do usuário do sistema' ?>"></div>
    <div class="wof-field"><label>Chave secreta do app (App secret)</label><input type="password" name="app_secret" value="" placeholder="<?= !empty($row['app_secret_enc']) ? '•••••••• guardada (em branco = manter)' : 'Configurações do app → Básico' ?>"></div>
    <div class="wof-field"><label>Versão da Graph API</label><input name="api_version" value="<?= $h($row['api_version'] ?? WA_OF_DEFAULT_VERSION) ?>" placeholder="<?= $h(WA_OF_DEFAULT_VERSION) ?>"></div>
  </div>
  <div class="wof-btns" style="margin-top:12px">
    <button class="btn btn-primary" type="submit">Salvar</button>
    <?php if (!empty($row['token_enc'])): ?>
      <button class="btn" type="submit" name="action" value="test">Testar conexão</button>
      <button class="btn" type="submit" name="action" value="subscribe" title="Liga a conta do WhatsApp Business a este app (necessário para receber mensagens)">Ligar recebimento de mensagens</button>
    <?php endif; ?>
  </div>
  <?php if ($testInfo): ?><div class="wof-note info" style="margin-top:10px">Número <b><?= $h($testInfo['display_phone_number'] ?? '') ?></b> · nome verificado <b><?= $h($testInfo['verified_name'] ?? '') ?></b> · qualidade <b><?= $h($testInfo['quality_rating'] ?? '-') ?></b><?= !empty($testInfo['platform_type']) ? ' · plataforma ' . $h($testInfo['platform_type']) : '' ?>.</div><?php endif; ?>
</form>

<div class="wof-card">
  <h3>2. Webhook (mensagens recebidas)</h3>
  <div class="wof-muted" style="margin-bottom:10px">No app da Meta: <b>WhatsApp → Configuração → Webhook → Editar</b>. Cole o endereço e o token de verificação abaixo, clique em <b>Verificar e salvar</b> e, em <b>Campos do webhook</b>, assine <b>messages</b>.</div>
  <div class="wof-grid">
    <div class="wof-field"><label>URL de callback</label><div class="wof-copy"><input readonly value="<?= $h($webhookUrl) ?>" id="wofUrl"><button class="btn" type="button" data-copy="wofUrl">Copiar</button></div></div>
    <div class="wof-field"><label>Token de verificação</label><div class="wof-copy"><input readonly value="<?= $h($row['verify_token'] ?? 'salve os dados da Meta primeiro') ?>" id="wofVerify"><button class="btn" type="button" data-copy="wofVerify">Copiar</button></div></div>
  </div>
  <?php if (!empty($row['verify_token'])): ?>
  <form method="post" style="margin-top:8px" onsubmit="return confirm('Gerar outro token de verificação? Será preciso colar o novo no app da Meta.')"><input type="hidden" name="csrf" value="<?= $h($csrf) ?>"><input type="hidden" name="action" value="new_verify"><button class="btn" type="submit" style="font-size:12px;padding:5px 10px">Gerar novo token de verificação</button></form>
  <?php endif; ?>
</div>

<div class="wof-card" id="modelos">
  <div class="wof-btns" style="justify-content:space-between"><h3 style="margin:0">3. Modelos aprovados</h3>
    <?php if (!empty($row['token_enc'])): ?><form method="post"><input type="hidden" name="csrf" value="<?= $h($csrf) ?>"><input type="hidden" name="action" value="sync"><button class="btn" type="submit">🔄 Atualizar modelos da Meta</button></form><?php endif; ?>
  </div>
  <div class="wof-muted" style="margin:6px 0 10px">Os modelos são criados e aprovados no <a href="https://business.facebook.com/wa/manage/message-templates/" target="_blank" rel="noopener">Gerenciador do WhatsApp da Meta</a>. Depois de aprovados, clique em <b>Atualizar modelos</b>. Fora da janela de 24 h, campanhas, cobranças e o Atendimento só enviam modelos aprovados.<?php if (!empty($row['templates_at'])): ?> Última atualização: <?= $h(date('d/m/Y H:i', strtotime((string)$row['templates_at']))) ?>.<?php endif; ?></div>
  <?php if (!$templatesAll): ?>
    <div class="wof-muted">Nenhum modelo carregado ainda.</div>
  <?php else: ?>
  <div style="overflow:auto"><table class="wof-table">
    <thead><tr><th>Modelo</th><th>Categoria</th><th>Situação</th><th>Texto</th><th>No sistema</th></tr></thead>
    <tbody>
    <?php foreach ($templatesAll as $t): $st = (string)($t['status'] ?? ''); $usable = $st === 'APPROVED' && empty($t['dynamic_buttons']) && in_array($t['header_format'] ?? 'NONE', ['NONE', 'TEXT', 'DOCUMENT'], true); ?>
      <tr>
        <td><b><?= $h($t['name']) ?></b><br><span class="wof-muted"><?= $h($t['lang']) ?></span></td>
        <td><?= $h($catPt[$t['category'] ?? ''] ?? ($t['category'] ?? '')) ?></td>
        <td><span class="wof-chip <?= $st === 'APPROVED' ? 'ok' : ($st === 'REJECTED' || $st === 'DISABLED' ? 'err' : 'warn') ?>"><?= $h($statusPt[$st] ?? $st) ?></span></td>
        <td><div class="wof-body"><?php if (($t['header_format'] ?? '') === 'TEXT'): ?><b><?= $h($t['header_text']) ?></b><br><?php elseif (!in_array($t['header_format'] ?? 'NONE', ['NONE', 'TEXT'], true)): ?><i>[<?= $h(['DOCUMENT' => 'documento', 'IMAGE' => 'imagem', 'VIDEO' => 'vídeo', 'LOCATION' => 'localização'][$t['header_format']] ?? $t['header_format']) ?> no título]</i><br><?php endif; ?><?= $h($t['body']) ?></div></td>
        <td><?= $usable ? (($t['header_format'] ?? '') === 'DOCUMENT' ? '<span class="wof-chip ok">arquivos</span>' : '<span class="wof-chip ok">sim</span>') : '<span class="wof-chip" title="' . $h(!empty($t['dynamic_buttons']) ? 'Botão com parte variável ou código ainda não é preenchido pelo sistema.' : ($st !== 'APPROVED' ? 'Só modelos aprovados podem ser enviados.' : 'Imagem/vídeo no título ainda não é enviado pelo sistema.')) . '">não</span>' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</div>

<form method="post" class="wof-card" id="fora">
  <input type="hidden" name="csrf" value="<?= $h($csrf) ?>"><input type="hidden" name="action" value="fallback">
  <h3>4. Mensagens automáticas fora da janela de 24 h</h3>
  <div class="wof-muted" style="margin-bottom:10px">Avisos de pedido, boletos, notas, O.S. e mensagens programadas são textos livres: a Meta só entrega se o cliente escreveu nas últimas 24 h. Fora disso, o sistema manda o modelo escolhido aqui, com o texto do aviso na variável <code>{{mensagem}}</code> (as quebras de linha viram espaço). Sugestão de modelo (categoria Utilidade): <i>"Olá! Mensagem de {{1}}: {{2}}"</i>. Sem modelo escolhido, o envio fora da janela falha e aparece o motivo.</div>
  <div class="wof-grid">
    <div class="wof-field"><label>Modelo para mensagens de texto</label><?= waof_picker('fb_text', $templatesText, $fallback['text'], wa_of_fallback_vars(), ['empty' => '— Nenhum (fora da janela não envia) —', 'default_body' => ['{{mensagem}}']]) ?></div>
    <div class="wof-field"><label>Modelo para arquivos (boleto, nota, PDF) — precisa ter <b>documento no título</b></label><?= waof_picker('fb_doc', $templatesDoc, $fallback['doc'], wa_of_fallback_vars(), ['empty' => $templatesDoc ? '— Nenhum (fora da janela não envia arquivo) —' : '— Nenhum modelo aprovado com documento no título —', 'default_body' => ['{{mensagem}}']]) ?></div>
  </div>
  <div class="wof-btns" style="margin-top:12px"><button class="btn btn-primary" type="submit">Salvar modelos</button></div>
</form>

<?php if ($active): ?>
<form method="post" class="wof-card">
  <input type="hidden" name="csrf" value="<?= $h($csrf) ?>"><input type="hidden" name="action" value="send_test">
  <h3>5. Enviar um teste</h3>
  <div class="wof-muted" style="margin-bottom:10px">Sem modelo: manda um texto (só chega se esse número escreveu para a empresa nas últimas 24 h; fora disso usa o modelo do passo 4). Com modelo: manda o modelo escolhido.</div>
  <div class="wof-grid">
    <div class="wof-field"><label>Celular com DDD</label><input name="to" inputmode="tel" placeholder="(31) 99999-9999" required></div>
    <div class="wof-field"><label>Modelo (opcional)</label><?= waof_picker('tt', $templatesText, null, ['{{empresa}}' => 'Empresa', '{{data}}' => 'Data de hoje'], ['empty' => '— Sem modelo (texto) —']) ?></div>
  </div>
  <div class="wof-btns" style="margin-top:12px"><button class="btn" type="submit">Enviar teste</button></div>
</form>
<?php endif; ?>

<div class="wof-card">
  <h3>Passo a passo na Meta (uma vez por empresa)</h3>
  <ol class="wof-steps">
    <li>Em <a href="https://business.facebook.com" target="_blank" rel="noopener">business.facebook.com</a>, tenha o <b>Portfólio empresarial</b> da empresa (de preferência verificado) e uma forma de pagamento cadastrada no WhatsApp.</li>
    <li>Em <a href="https://developers.facebook.com/apps" target="_blank" rel="noopener">developers.facebook.com/apps</a>, crie um app do tipo <b>Empresa</b>, ligado a esse portfólio, e adicione o produto <b>WhatsApp</b>. Em <b>WhatsApp → Configuração da API</b>, adicione o número da empresa (ele não pode estar em uso no aplicativo do WhatsApp; para continuar usando o app no celular, apague a conta do WhatsApp nele antes) e confirme o código por SMS/ligação. Copie o <b>Phone Number ID</b> e o <b>WABA ID</b>.</li>
    <li>Em <b>Configurações do negócio → Usuários do sistema</b>, crie um usuário do sistema <b>Administrador</b>, dê acesso ao app e à conta do WhatsApp, e gere um <b>token sem expiração</b> com as permissões <code>whatsapp_business_messaging</code> e <code>whatsapp_business_management</code>. Em <b>Configurações do app → Básico</b>, copie a <b>Chave secreta do app</b>. Cole tudo no passo 1, marque "Usar a API Oficial" e salve.</li>
    <li>Configure o <b>Webhook</b> (passo 2), assine o campo <b>messages</b> e clique em <b>Ligar recebimento de mensagens</b> (passo 1). Publique o app (modo <b>Ao vivo</b>).</li>
    <li>Crie os modelos no Gerenciador do WhatsApp (ex.: aviso de cobrança, aniversário, campanha, aviso com documento), espere a aprovação e clique em <b>Atualizar modelos</b>. Escolha os modelos do passo 4 e, em Campanhas e Cobranças, o modelo de cada envio.</li>
  </ol>
</div>
<?php endif; ?>
</div>
<script>
document.querySelectorAll('[data-copy]').forEach((b) => b.addEventListener('click', () => {
  const i = document.getElementById(b.getAttribute('data-copy')); if (!i) return;
  i.select(); try { navigator.clipboard.writeText(i.value); } catch (e) { document.execCommand('copy'); }
  const t = b.textContent; b.textContent = 'Copiado!'; setTimeout(() => { b.textContent = t; }, 1500);
}));
</script>
<?php admin_footer(); ?>
