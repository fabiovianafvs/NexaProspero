<?php
declare(strict_types=1);

// Rotinas e Tarefas: Minhas tarefas (comigo / que eu passei / do meu setor), agrupadas pelo prazo.
require __DIR__ . '/_bootstrap.php';
require __DIR__ . '/_chrome.php';
require __DIR__ . '/_tarefas.php';

$cid = tf_guard($pdo, ['tarefas', 'tarefas_equipe']);
$uid = tf_user_id();
$gestor = tf_is_gestor($pdo, $cid);

$escopo = (string)($_GET['escopo'] ?? 'minhas');
$mySet = tf_ready($pdo) ? tf_my_setores($pdo, $cid, $uid) : [];
if (!in_array($escopo, ['minhas', 'passei', 'setor'], true) || ($escopo === 'setor' && !$mySet)) $escopo = 'minhas';
$q = trim((string)($_GET['q'] ?? ''));
$selfUrl = 'tarefas.php?escopo=' . rawurlencode($escopo) . ($q !== '' ? '&q=' . rawurlencode($q) : '');

tf_start($pdo, 'minhas', 'Minhas tarefas', 'O que você precisa fazer, por ordem de prazo. Toque no círculo para concluir; abra a tarefa para comentar, enviar foto ou ver o histórico.',
  '<button type="button" class="tf-btn pri" onclick="tfOpen(\'tf-task-modal\')">+ Nova tarefa</button>');

$rows = tf_list($pdo, $cid, $uid, $gestor, ['escopo' => $escopo, 'q' => $q, 'concluidas_dias' => 7]);
$groups = ['atrasada' => [], 'hoje' => [], 'proxima' => [], 'sem' => [], 'fechada' => []];
foreach ($rows as $r) $groups[$r['prazo_estado']][] = $r;
$abertas = count($rows) - count($groups['fechada']);
$concl = count(array_filter($groups['fechada'], static fn($r) => (string)$r['status'] === 'CONCLUIDA'));
$labels = [
  'atrasada' => ['⚠ Atrasadas', '#dc2626'],
  'hoje' => ['Para hoje', '#c2410c'],
  'proxima' => ['Próximas', '#2563eb'],
  'sem' => ['Sem prazo', '#64748b'],
];

$item = static function (array $r) use ($escopo, $uid, $selfUrl, $pdo, $cid): string {
  $id = (int)$r['id'];
  $open = in_array((string)$r['status'], ['A_FAZER', 'FAZENDO'], true);
  $prio = tf_prioridades()[(string)$r['prioridade']] ?? tf_prioridades()['NORMAL'];
  $h = '<li class="tf-item' . ($open ? '' : ' done') . '" style="--p:' . $prio[1] . '">';
  if ($open && $r['can']['work']) {
    if ((int)$r['n_itens_pend'] > 0) {
      $h .= '<a class="tf-check cam" href="tarefa.php?id=' . $id . '#checklist" title="Abrir o checklist">☑</a>';
    } elseif (!empty($r['exige_foto']) && (int)$r['n_fotos'] === 0) {
      $h .= '<a class="tf-check cam" href="tarefa.php?id=' . $id . '#comentar" title="Exige foto: abrir para enviar a foto e concluir">📷</a>';
    } else {
      $h .= '<form method="post" action="tarefa.php">' . tf_csrf_field() . '<input type="hidden" name="action" value="status"><input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="status" value="CONCLUIDA"><input type="hidden" name="back" value="' . tf_h($selfUrl) . '"><button type="submit" class="tf-check" title="Concluir">✓</button></form>';
    }
  } else {
    $h .= '<span class="tf-check" style="cursor:default">' . ((string)$r['status'] === 'CONCLUIDA' ? '✓' : '×') . '</span>';
  }
  $h .= '<div class="tf-main"><a class="tf-tt" href="tarefa.php?id=' . $id . '">' . tf_h($r['titulo']) . '</a><div class="tf-meta">';
  $h .= tf_prazo_html($r);
  if ((string)$r['prioridade'] !== 'NORMAL') $h .= tf_prio_badge((string)$r['prioridade']);
  if ((string)$r['status'] === 'FAZENDO') $h .= tf_status_badge('FAZENDO');
  if (!$open) $h .= tf_status_badge((string)$r['status'], $r);
  $h .= tf_extra_html($r);
  $h .= tf_setor_html($r);
  if ($escopo !== 'minhas' || (int)$r['responsavel_id'] !== $uid) $h .= '<span>👤 ' . ((int)$r['responsavel_id'] ? tf_h($r['responsavel_nome']) : '<em>sem responsável</em>') . '</span>';
  if ((int)$r['created_by'] !== $uid && $escopo !== 'passei') $h .= '<span>de ' . tf_h($r['criador_nome']) . '</span>';
  if ((int)$r['n_coment'] > 0) $h .= '<span title="Comentários e fotos">💬 ' . (int)$r['n_coment'] . '</span>';
  if (!empty($r['exige_foto'])) $h .= '<span title="Exige foto para concluir">📷' . ((int)$r['n_fotos'] > 0 ? ' ✓' : '') . '</span>';
  $h .= '</div></div><div class="tf-go">';
  if ($open && $r['can']['take']) {
    $h .= '<form method="post" action="tarefa.php">' . tf_csrf_field() . '<input type="hidden" name="action" value="take"><input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="back" value="' . tf_h($selfUrl) . '"><button type="submit" class="tf-btn sm pri">✋ Pegar</button></form>';
  } elseif ($open && (string)$r['status'] === 'A_FAZER' && $r['can']['work']) {
    $h .= '<form method="post" action="tarefa.php">' . tf_csrf_field() . '<input type="hidden" name="action" value="status"><input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="status" value="FAZENDO"><input type="hidden" name="back" value="' . tf_h($selfUrl) . '"><button type="submit" class="tf-btn sm">▶ Começar</button></form>';
  }
  $h .= '<a class="tf-btn sm" href="tarefa.php?id=' . $id . '">Abrir</a></div></li>';
  return $h;
};
?>
<div class="tf-search">
  <div class="tf-tabs" style="margin:0">
    <a class="<?= $escopo === 'minhas' ? 'on' : '' ?>" href="tarefas.php?escopo=minhas">Comigo</a>
    <a class="<?= $escopo === 'passei' ? 'on' : '' ?>" href="tarefas.php?escopo=passei">Que eu passei</a>
    <?php if ($mySet): ?><a class="<?= $escopo === 'setor' ? 'on' : '' ?>" href="tarefas.php?escopo=setor">Do meu setor</a><?php endif; ?>
  </div>
  <form method="get" class="grow" style="display:flex;gap:8px;margin:0">
    <input type="hidden" name="escopo" value="<?= tf_h($escopo) ?>">
    <input type="search" name="q" value="<?= tf_h($q) ?>" placeholder="Pesquisar tarefa (título ou nº)">
    <button type="submit" class="tf-btn">Pesquisar</button>
  </form>
</div>
<div class="tf-kpis">
  <div class="tf-kpi"><small>Abertas</small><strong><?= $abertas ?></strong></div>
  <div class="tf-kpi red"><small>Atrasadas</small><strong><?= count($groups['atrasada']) ?></strong></div>
  <div class="tf-kpi org"><small>Para hoje</small><strong><?= count($groups['hoje']) ?></strong></div>
  <div class="tf-kpi grn"><small>Concluídas (7 dias)</small><strong><?= $concl ?></strong></div>
  <?php
    // V5: o próprio % no prazo do mês (mesma regra dos Indicadores).
    [$tfYm, $tfIni, $tfFim] = tf_ind_mes(date('Y-m'));
    $meu = tf_ind_periodo($pdo, $cid, $tfIni, $tfFim)['pessoas'][$uid] ?? null;
    if ($meu && $meu['pct'] !== null):
      $meuCor = $meu['pct'] >= 90 ? 'grn' : ($meu['pct'] >= 70 ? 'org' : 'red');
  ?>
    <div class="tf-kpi <?= $meuCor ?>" title="Das suas tarefas que venceram em <?= tf_h(tf_ind_mes_label($tfYm)) ?>, quantas você concluiu até o prazo"><small>Meu mês no prazo</small><strong><?= (int)$meu['pct'] ?>%</strong><span class="tf-hint"><?= (int)$meu['no_prazo'] ?> de <?= (int)$meu['vencidas'] ?> em <?= tf_h(tf_ind_mes_label($tfYm)) ?></span></div>
  <?php endif; ?>
</div>
<?php if ($abertas === 0): ?>
  <div class="tf-card"><div class="tf-empty"><?= $escopo === 'passei' ? 'Nenhuma tarefa que você passou está aberta.' : 'Nenhuma tarefa aberta. 🎉' ?> <?= $escopo === 'minhas' ? 'Use "+ Nova tarefa" para anotar o que precisa ser feito.' : '' ?></div></div>
<?php endif; ?>
<?php foreach ($labels as $key => [$label, $cor]): if (!$groups[$key]) continue; ?>
  <div class="tf-card">
    <h2 style="color:<?= tf_h($cor) ?>"><?= tf_h($label) ?> <span class="n"><?= count($groups[$key]) ?></span></h2>
    <ul class="tf-list"><?php foreach ($groups[$key] as $r) echo $item($r); ?></ul>
  </div>
<?php endforeach; ?>
<?php if ($groups['fechada']): ?>
  <details class="tf-card">
    <summary style="cursor:pointer;font-weight:900;color:#0b1f5b">Concluídas e canceladas nos últimos 7 dias (<?= count($groups['fechada']) ?>)</summary>
    <ul class="tf-list" style="margin-top:8px"><?php foreach ($groups['fechada'] as $r) echo $item($r); ?></ul>
  </details>
<?php endif; ?>
<?php
// V4: "Criar tarefa" a partir de um alerta do Nexa Brain (brain.php / brain_alertas.php) abre o formulário preenchido.
$brainPreset = [];
$brainId = (int)($_GET['brain'] ?? 0);
if ($brainId > 0) {
  $alerta = tf_brain_alert($pdo, $cid, $brainId);
  if ($alerta) $brainPreset = tf_brain_preset($alerta);
  else echo '<div class="tf-msg warn">Alerta do Nexa Brain não encontrado.</div>';
}
tf_task_modal($pdo, $cid, $uid, $gestor, null, $selfUrl, $brainPreset);
if ($brainPreset) echo '<script>document.addEventListener("DOMContentLoaded",function(){tfOpen("tf-task-modal");});</script>';
tf_end();
