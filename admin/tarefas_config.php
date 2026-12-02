<?php
declare(strict_types=1);

// Rotinas e Tarefas: Avisos (V4) — resumo do dia e aviso de atraso pelo WhatsApp para o dono/gestores
// (app_config chave 'tarefas', config/tarefas_alertas.php) e as regras do Nexa Brain. Permissão tarefas_equipe.
require __DIR__ . '/_bootstrap.php';
require __DIR__ . '/_chrome.php';
require __DIR__ . '/_tarefas.php';
require_once __DIR__ . '/../config/tarefas_alertas.php';

$cid = tf_guard($pdo, ['tarefas_equipe']);
$uid = tf_user_id();

if (tf_ready($pdo)) {
  tf_post_handle('tarefas_config.php', function () use ($pdo, $cid) {
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'save') {
      tf_cfg_save($pdo, $cid, $_POST);
      return 'Avisos salvos.';
    }
    if ($action === 'teste') {
      $cfg = tf_cfg($pdo, $cid);
      if (!$cfg['wa_numeros']) throw new RuntimeException('Salve pelo menos um número de WhatsApp antes de enviar o teste.');
      [$n, $err] = tf_wa_enviar($pdo, $cid, $cfg['wa_numeros'], tf_resumo_texto(tf_resumo_dia($pdo, $cid), tf_empresa_nome($pdo, $cid)), 'tarefas_resumo');
      if ($n === 0) throw new RuntimeException($err !== '' ? $err : 'Nada foi enviado.');
      return 'Resumo colocado na fila do WhatsApp para ' . $n . ' número' . ($n > 1 ? 's' : '') . '. Chega em instantes.';
    }
    throw new RuntimeException('Ação inválida.');
  });
}

tf_start($pdo, 'config', 'Avisos', 'Resumo do dia e avisos de atraso pelo WhatsApp para o dono ou os gestores, e os alertas de tarefas no Nexa Brain.');
$cfg = tf_cfg($pdo, $cid);
$homolog = function_exists('nexa_is_homologacao') && nexa_is_homologacao();
$previa = tf_resumo_texto(tf_resumo_dia($pdo, $cid), tf_empresa_nome($pdo, $cid));
$regras = [];
try {
  $st = $pdo->query("SELECT rule_code, name, description FROM brain_rules WHERE company_id = 0 AND module_code = 'tarefas' ORDER BY rule_code");
  $regras = $st ? ($st->fetchAll(PDO::FETCH_ASSOC) ?: []) : [];
} catch (Throwable $e) { $regras = []; }
?>
<div class="tf-det" style="grid-template-columns:minmax(0,1.1fr) minmax(300px,1fr)">
  <div>
    <form method="post" class="tf-card">
      <?= tf_csrf_field() ?><input type="hidden" name="action" value="save">
      <h2>📲 WhatsApp para o dono / gestores</h2>
      <p class="tf-sub">As mensagens saem pelo WhatsApp da empresa (menu WhatsApp), para os números abaixo.<?= $homolog ? ' <b>Na homologação nada é enviado.</b>' : '' ?></p>
      <div style="display:grid;gap:12px">
        <div style="display:flex;flex-wrap:wrap;gap:10px;align-items:center">
          <label class="ck"><input type="checkbox" name="wa_resumo" value="1"<?= $cfg['wa_resumo'] ? ' checked' : '' ?>> Enviar o resumo do dia às</label>
          <input type="time" name="wa_resumo_hora" value="<?= tf_h($cfg['wa_resumo_hora']) ?>" style="width:120px">
        </div>
        <label class="ck"><input type="checkbox" name="wa_atraso" value="1"<?= $cfg['wa_atraso'] ? ' checked' : '' ?>> Avisar na hora quando uma rotina (ou tarefa urgente com hora) passar do horário sem ser concluída</label>
        <label class="f">Números de WhatsApp que recebem (um por linha, até 5)
          <textarea name="wa_numeros" rows="3" placeholder="(31) 99999-9999"><?= tf_h(implode("\n", array_map('tf_fmt_numero', $cfg['wa_numeros']))) ?></textarea>
        </label>
      </div>
      <p class="tf-hint" style="margin:10px 0 0">O resumo sai uma vez por dia, a partir da hora marcada. O aviso de atraso sai uma vez por tarefa, logo depois que passa a hora limite (fica registrado no histórico da tarefa).</p>
      <div class="tf-actions" style="margin-top:12px;justify-content:flex-end"><button type="submit" class="tf-btn pri">Salvar</button></div>
    </form>
    <div class="tf-card">
      <h2>🧠 Alertas no Nexa Brain</h2>
      <p class="tf-sub">O Brain analisa as tarefas e abre alertas na Central de Ações. Em cada alerta (de qualquer área) há o botão <b>📋 Criar tarefa</b> para passar a ação para alguém da equipe.</p>
      <?php if (!$regras): ?>
        <div class="tf-msg warn" style="margin:0">As regras de tarefas do Brain ainda não estão instaladas: aplique "Rotinas e Tarefas v3" no Atualizador do Banco (precisa da Central de Ações do Brain instalada).</div>
      <?php else: ?>
        <ul style="margin:0;padding-left:18px;display:grid;gap:6px;font-size:13px">
          <?php foreach ($regras as $r): ?><li><b><?= tf_h($r['name']) ?></b> — <span class="tf-hint"><?= tf_h($r['description']) ?></span></li><?php endforeach; ?>
        </ul>
        <div class="tf-actions" style="margin-top:10px"><a class="tf-btn sm" href="brain_alertas.php?module=tarefas">Ver alertas de tarefas</a><a class="tf-btn sm" href="brain_configuracoes.php">Ajustar limites no Brain</a></div>
      <?php endif; ?>
    </div>
  </div>
  <div class="tf-card">
    <h2>Prévia do resumo de hoje</h2>
    <p class="tf-sub">É assim que a mensagem chega (com os números do momento).</p>
    <pre style="white-space:pre-wrap;background:#ecfdf5;border:1px solid #bbf7d0;border-radius:12px;padding:12px;font:13px/1.5 Inter,Segoe UI,Arial,sans-serif;margin:0"><?= tf_h($previa) ?></pre>
    <form method="post" style="margin-top:10px" data-confirm="Enviar agora o resumo de hoje para os números salvos?">
      <?= tf_csrf_field() ?><input type="hidden" name="action" value="teste">
      <button type="submit" class="tf-btn"<?= $cfg['wa_numeros'] ? '' : ' disabled title="Salve um número primeiro"' ?>>📲 Enviar o resumo agora (teste)</button>
    </form>
  </div>
</div>
<?php
tf_end();
