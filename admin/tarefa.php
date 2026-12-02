<?php
declare(strict_types=1);

// Rotinas e Tarefas: uma tarefa (detalhes, situação, histórico, comentários e fotos).
// Também recebe os POSTs do formulário de tarefa (nova/alterar) e das ações rápidas das listas.
require __DIR__ . '/_bootstrap.php';
require __DIR__ . '/_chrome.php';
require __DIR__ . '/_tarefas.php';

$cid = tf_guard($pdo, ['tarefas', 'tarefas_equipe']);
$uid = tf_user_id();
$gestor = tf_is_gestor($pdo, $cid);
$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$self = 'tarefa.php?id=' . $id;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && tf_ready($pdo)) {
  $action = (string)($_POST['action'] ?? '');
  $back = tf_back((string)($_POST['back'] ?? ''), $id > 0 ? $self : 'tarefas.php');
  tf_post_handle($back, function () use ($pdo, $cid, $uid, $gestor, $id, $action, $back) {
    if ($action === 'save') {
      $new = tf_save($pdo, $cid, $uid, $gestor, $_POST, $id);
      return $id > 0 ? 'Tarefa alterada.' : ['Tarefa #' . $new . ' criada.', $back];
    }
    if ($id <= 0) throw new RuntimeException('Tarefa não encontrada.');
    if ($action === 'status') {
      $novo = (string)($_POST['status'] ?? '');
      $t = tf_get($pdo, $cid, $id);
      // Concluir pela lista uma tarefa que exige foto: abre a tarefa para enviar a foto.
      if ($t && $novo === 'CONCLUIDA' && !empty($t['exige_foto']) && !tf_has_photo($pdo, $cid, $id)) {
        tf_flash('warn', 'Esta tarefa exige foto: envie a foto abaixo e marque "Concluir a tarefa".');
        tf_redirect('tarefa.php?id=' . $id . '#comentar');
      }
      return tf_set_status($pdo, $cid, $uid, $gestor, $id, $novo, (string)($_POST['nota'] ?? ''));
    }
    if ($action === 'take') { tf_take($pdo, $cid, $uid, $gestor, $id); return 'Agora a tarefa é sua.'; }
    if ($action === 'comment') {
      tf_comment($pdo, $cid, $uid, $gestor, $id, (string)($_POST['texto'] ?? ''), $_FILES['foto'] ?? null);
      if (!empty($_POST['concluir'])) return [tf_set_status($pdo, $cid, $uid, $gestor, $id, 'CONCLUIDA'), 'tarefa.php?id=' . $id];
      return ['Comentário enviado.', 'tarefa.php?id=' . $id . '#comentar'];
    }
    throw new RuntimeException('Ação inválida.');
  });
}

$t = tf_ready($pdo) && $id > 0 ? tf_get($pdo, $cid, $id) : null;
$mine = tf_ready($pdo) ? tf_my_setores($pdo, $cid, $uid) : [];
$can = $t ? tf_can($t, $uid, $gestor, $mine) : ['view' => false];
if ($t && !$can['view']) $t = null;

tf_start($pdo, 'minhas', $t ? 'Tarefa #' . (int)$t['id'] : 'Tarefa', $t ? '' : '', '<a class="tf-btn" href="tarefas.php">← Minhas tarefas</a>' . ($gestor ? '<a class="tf-btn" href="tarefas_quadro.php">Quadro da equipe</a>' : ''));

if (!$t) {
  echo '<div class="tf-empty">Tarefa não encontrada, ou ela não é sua nem do seu setor.</div>';
  tf_end();
  return;
}
$open = in_array((string)$t['status'], ['A_FAZER', 'FAZENDO'], true);
$t['prazo_estado'] = $open ? tf_prazo_estado($t) : 'fechada';
$events = tf_events($pdo, $cid, $id);
$hasPhoto = tf_has_photo($pdo, $cid, $id);
$prio = tf_prioridades()[(string)$t['prioridade']] ?? tf_prioridades()['NORMAL'];
$statusForm = static function (string $status, string $label, string $cls = '', string $confirm = '') use ($id): string {
  return '<form method="post"' . ($confirm !== '' ? ' data-confirm="' . tf_h($confirm) . '"' : '') . '>' . tf_csrf_field()
    . '<input type="hidden" name="action" value="status"><input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="status" value="' . tf_h($status) . '">'
    . '<button type="submit" class="tf-btn ' . $cls . '">' . $label . '</button></form>';
};
$fmt = static fn($d) => $d ? date('d/m/Y H:i', strtotime((string)$d)) : '';
?>
<div class="tf-det">
  <div>
    <div class="tf-card" style="border-left:5px solid <?= tf_h($prio[1]) ?>">
      <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-bottom:6px">
        <?= tf_status_badge((string)$t['status']) ?> <?= tf_prio_badge((string)$t['prioridade']) ?> <?= tf_prazo_html($t) ?> <?= tf_setor_html($t) ?>
        <?php if (!empty($t['exige_foto'])): ?><span class="tf-badge <?= $hasPhoto ? 'g' : 'y' ?>">📷 <?= $hasPhoto ? 'Foto enviada' : 'Exige foto' ?></span><?php endif; ?>
      </div>
      <h2 style="font-size:19px;margin:2px 0 6px"><?= tf_h($t['titulo']) ?></h2>
      <?php if (trim((string)($t['descricao'] ?? '')) !== ''): ?><div class="tf-desc"><?= tf_h($t['descricao']) ?></div><?php endif; ?>
      <dl class="tf-dl" style="margin-top:12px">
        <dt>Responsável</dt><dd><?= (int)$t['responsavel_id'] ? tf_h(tf_user_name($pdo, $cid, (int)$t['responsavel_id'])) : '<em>Ninguém ainda — tarefa do setor</em>' ?></dd>
        <dt>Criada por</dt><dd><?= tf_h(tf_user_name($pdo, $cid, (int)$t['created_by'])) ?> em <?= tf_h($fmt($t['created_at'])) ?></dd>
        <?php if (!empty($t['iniciada_em'])): ?><dt>Começou</dt><dd><?= tf_h($fmt($t['iniciada_em'])) ?></dd><?php endif; ?>
        <?php if ((string)$t['status'] === 'CONCLUIDA'): ?><dt>Concluída</dt><dd><?= tf_h($fmt($t['concluida_em'])) ?> por <?= tf_h(tf_user_name($pdo, $cid, (int)$t['concluida_por'])) ?><?php if (!empty($t['prazo'])): ?> · <?= strtotime((string)$t['concluida_em']) <= strtotime((string)$t['prazo']) ? '<span class="tf-badge g">no prazo</span>' : '<span class="tf-badge r">depois do prazo</span>' ?><?php endif; ?></dd><?php endif; ?>
        <?php if ((string)$t['status'] === 'CANCELADA'): ?><dt>Cancelada</dt><dd><?= tf_h($fmt($t['cancelada_em'])) ?> por <?= tf_h(tf_user_name($pdo, $cid, (int)$t['cancelada_por'])) ?></dd><?php endif; ?>
      </dl>
      <?php if (!empty($t['exige_foto']) && $open && !$hasPhoto): ?><div class="tf-msg warn" style="margin:12px 0 0">Esta tarefa exige foto: envie a foto em "Comentários e fotos" e marque "Concluir a tarefa".</div><?php endif; ?>
      <div class="tf-actions" style="margin-top:12px">
        <?php if ($open): ?>
          <?php if ($can['take']): ?><form method="post"><?= tf_csrf_field() ?><input type="hidden" name="action" value="take"><input type="hidden" name="id" value="<?= $id ?>"><button type="submit" class="tf-btn pri">✋ Pegar para mim</button></form><?php endif; ?>
          <?php if ((string)$t['status'] === 'A_FAZER') echo $statusForm('FAZENDO', '▶ Começar', 'pri'); ?>
          <?php if ((string)$t['status'] === 'FAZENDO') echo $statusForm('A_FAZER', '⏸ Voltar para "A fazer"'); ?>
          <?php if (empty($t['exige_foto']) || $hasPhoto) echo $statusForm('CONCLUIDA', '✓ Concluir', 'ok'); ?>
          <?php if ($can['edit']): ?><button type="button" class="tf-btn" onclick="tfOpen('tf-task-modal')">✏️ Alterar</button><?php endif; ?>
          <?php if ($can['cancel']) echo $statusForm('CANCELADA', 'Cancelar tarefa', 'red', 'Cancelar esta tarefa? Ela fica no histórico como cancelada.'); ?>
        <?php elseif ($can['reopen']): ?>
          <?= $statusForm('A_FAZER', '↩ Reabrir tarefa', '', 'Reabrir esta tarefa?') ?>
        <?php endif; ?>
      </div>
    </div>
  </div>
  <div class="tf-card" id="comentar">
    <h2>Comentários e fotos <span class="n"><?= count(array_filter($events, static fn($e) => in_array($e['tipo'], ['COMENTARIO', 'FOTO'], true))) ?></span></h2>
    <ul class="tf-tl">
      <?php foreach ($events as $e): $sys = !in_array($e['tipo'], ['COMENTARIO', 'FOTO'], true); ?>
        <li class="<?= $sys ? 'sys' : '' ?>">
          <span class="tf-av<?= $sys ? ' none' : '' ?>"><?= $sys ? '•' : tf_h(tf_initials((string)$e['user_name'])) ?></span>
          <div class="bx">
            <?php if ($sys): ?>
              <?= tf_h($e['user_name'] !== '' ? $e['user_name'] . ': ' : '') ?><?= nl2br(tf_h($e['texto'] ?? '')) ?> <span class="when"><?= tf_h($fmt($e['created_at'])) ?></span>
            <?php else: ?>
              <span class="who"><?= tf_h($e['user_name']) ?></span><span class="when"><?= tf_h($fmt($e['created_at'])) ?></span>
              <?php if (trim((string)($e['texto'] ?? '')) !== ''): ?><div class="txt"><?= tf_h($e['texto']) ?></div><?php endif; ?>
              <?php if (!empty($e['arquivo'])): ?><a href="tarefa_arquivo.php?f=<?= rawurlencode((string)$e['arquivo']) ?>" target="_blank" rel="noopener"><img src="tarefa_arquivo.php?f=<?= rawurlencode((string)$e['arquivo']) ?>" alt="Foto da tarefa" loading="lazy"></a><?php endif; ?>
            <?php endif; ?>
          </div>
        </li>
      <?php endforeach; ?>
    </ul>
    <?php if ($can['work']): ?>
      <form method="post" enctype="multipart/form-data" style="margin-top:12px;display:grid;gap:8px">
        <?= tf_csrf_field() ?><input type="hidden" name="action" value="comment"><input type="hidden" name="id" value="<?= $id ?>">
        <textarea name="texto" maxlength="3000" placeholder="Escreva um comentário (o que foi feito, dúvida, problema…)"></textarea>
        <label class="f">Foto (opcional)<input type="file" name="foto" accept="image/jpeg,image/png,image/webp" capture="environment"></label>
        <?php if ($open): ?><label class="ck"><input type="checkbox" name="concluir" value="1"<?= (!empty($t['exige_foto']) && !$hasPhoto) ? ' checked' : '' ?>> Concluir a tarefa ao enviar</label><?php endif; ?>
        <div><button type="submit" class="tf-btn pri">Enviar</button></div>
      </form>
    <?php endif; ?>
  </div>
</div>
<?php
if ($can['edit'] ?? false) tf_task_modal($pdo, $cid, $uid, $gestor, $t, $self);
tf_end();
