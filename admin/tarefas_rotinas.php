<?php
declare(strict_types=1);

// Rotinas e Tarefas: Rotinas (checklists que se repetem e viram tarefas sozinhas).
// Lista com quando acontece, responsável, a tarefa de hoje e o cumprimento nos últimos 30 dias.
// Permissão tarefas_equipe (gestor). Rotina só pausa, nunca é apagada.
require __DIR__ . '/_bootstrap.php';
require __DIR__ . '/_chrome.php';
require __DIR__ . '/_tarefas.php';

$cid = tf_guard($pdo, ['tarefas_equipe']);

if (tf_v2_ready($pdo)) {
  tf_post_handle('tarefas_rotinas.php', function () use ($pdo, $cid) {
    $id = (int)($_POST['id'] ?? 0);
    if ((string)($_POST['action'] ?? '') === 'ativo') {
      $on = !empty($_POST['ativo']);
      tf_rot_set_ativo($pdo, $cid, $id, $on);
      return $on ? 'Rotina reativada. As tarefas voltam a ser criadas a partir de hoje.' : 'Rotina pausada. Nenhuma tarefa nova será criada até reativar.';
    }
    throw new RuntimeException('Ação inválida.');
  });
}

tf_start($pdo, 'rotinas', 'Rotinas', 'Checklists que se repetem (abertura e fechamento da loja, limpeza, conferências…). Todo dia marcado, o Nexa cria a tarefa sozinho para o responsável ou setor, com o checklist para marcar.',
  tf_v2_ready($pdo) ? '<a class="tf-btn pri" href="tarefas_rotina.php">+ Nova rotina</a>' : '');

if (!tf_v2_ready($pdo)) {
  echo '<div class="tf-msg warn">As Rotinas precisam da atualização "Rotinas e Tarefas v2" no banco. O administrador da plataforma deve aplicá-la no Atualizador do Banco.</div>';
  tf_end();
  return;
}

$rotinas = tf_rot_list($pdo, $cid);
$stats = tf_rot_stats($pdo, $cid, 30);
$hoje = date('Y-m-d');
$ativas = count(array_filter($rotinas, static fn($r) => (int)$r['ativo'] === 1));
$k = ['hoje' => 0, 'hoje_ok' => 0, 'geradas' => 0, 'concl' => 0, 'nao' => 0];
foreach ($rotinas as $r) {
  $s = $stats[(int)$r['id']] ?? null;
  if (!$s) continue;
  if ($s['hoje_id']) { $k['hoje']++; if ($s['hoje_status'] === 'CONCLUIDA') $k['hoje_ok']++; }
  $k['geradas'] += $s['geradas']; $k['concl'] += $s['concluidas']; $k['nao'] += $s['nao_feitas'];
}
$fechadas = $k['geradas'] - array_sum(array_map(static fn($s) => (int)$s['abertas'], $stats));
$pct = $fechadas > 0 ? (int)round($k['concl'] * 100 / $fechadas) : null;
?>
<div class="tf-kpis">
  <div class="tf-kpi"><small>Rotinas ativas</small><strong><?= $ativas ?></strong></div>
  <a class="tf-kpi org" href="tarefas_quadro.php?origem=rotina&prazo=hoje"><small>Hoje: feitas</small><strong><?= $k['hoje_ok'] ?> de <?= $k['hoje'] ?></strong></a>
  <div class="tf-kpi grn"><small>Cumprimento (30 dias)</small><strong><?= $pct === null ? '—' : $pct . '%' ?></strong></div>
  <div class="tf-kpi red"><small>Não feitas (30 dias)</small><strong><?= $k['nao'] ?></strong></div>
</div>
<div class="tf-card">
  <?php if (!$rotinas): ?>
    <div class="tf-empty">Nenhuma rotina cadastrada ainda. Use "+ Nova rotina" — dá para começar de um modelo pronto (abertura da loja, fechamento, limpeza do banheiro, conferência de validade…).</div>
  <?php else: ?>
  <table class="tf-table cards">
    <thead><tr><th>Rotina</th><th>Quando</th><th>Responsável</th><th>Hoje</th><th class="num">Últimos 30 dias</th><th>Situação</th><th></th></tr></thead>
    <tbody>
      <?php foreach ($rotinas as $r):
        $rid = (int)$r['id'];
        $s = $stats[$rid] ?? ['geradas' => 0, 'concluidas' => 0, 'no_prazo' => 0, 'nao_feitas' => 0, 'abertas' => 0, 'hoje_id' => 0, 'hoje_status' => ''];
        $ativa = (int)$r['ativo'] === 1;
        $prox = $ativa ? tf_rot_proxima($r, $hoje) : null;
        $fech = $s['geradas'] - $s['abertas'];
      ?>
        <tr class="<?= $ativa ? '' : 'off' ?>">
          <td data-l="Rotina"><a class="tf-tt" href="tarefas_rotina.php?id=<?= $rid ?>"><?= tf_h($r['titulo']) ?></a>
            <div class="tf-meta"><?= (int)$r['n_itens'] > 0 ? '<span>☑ ' . (int)$r['n_itens'] . ' ite' . ((int)$r['n_itens'] > 1 ? 'ns' : 'm') . '</span>' : '<span>sem checklist</span>' ?><?= (string)$r['prioridade'] !== 'NORMAL' ? tf_prio_badge((string)$r['prioridade']) : '' ?><?= !empty($r['exige_foto']) ? '<span>📷 foto no fim</span>' : '' ?></div></td>
          <td data-l="Quando"><?= tf_h(tf_rot_quando($r)) ?><?php if (!empty($r['data_fim'])): ?><div class="tf-hint">até <?= tf_h(date('d/m/Y', strtotime((string)$r['data_fim']))) ?></div><?php endif; ?></td>
          <td data-l="Responsável"><?= (int)$r['responsavel_id'] ? tf_h(tf_user_name($pdo, $cid, (int)$r['responsavel_id'])) : '' ?><?= (int)$r['responsavel_id'] && (int)$r['setor_id'] ? '<br>' : '' ?><?= tf_setor_html($r) ?></td>
          <td data-l="Hoje">
            <?php if ($s['hoje_id']): ?>
              <a href="tarefa.php?id=<?= (int)$s['hoje_id'] ?>"><?= tf_status_badge($s['hoje_status'], ['origem' => 'ROTINA']) ?></a>
            <?php elseif ($prox): ?>
              <span class="tf-hint">próxima: <?= tf_h($prox === $hoje ? 'hoje' : date('d/m', strtotime($prox))) ?></span>
            <?php else: ?><span class="tf-hint">—</span><?php endif; ?>
          </td>
          <td class="num" data-l="Últimos 30 dias">
            <?php if ($s['geradas'] === 0): ?><span class="tf-hint">—</span><?php else: ?>
              <?php $p = $fech > 0 ? (int)round($s['concluidas'] * 100 / $fech) : null; ?>
              <?= (int)$s['concluidas'] ?> de <?= $fech ?> feitas <?php if ($p !== null): ?><span class="tf-badge <?= $p >= 90 ? 'g' : ($p >= 60 ? 'y' : 'r') ?>"><?= $p ?>%</span><?php endif; ?>
              <?php if ($s['nao_feitas'] > 0): ?><div class="tf-hint" style="color:#dc2626;font-weight:800"><?= (int)$s['nao_feitas'] ?> não feita<?= $s['nao_feitas'] > 1 ? 's' : '' ?></div><?php endif; ?>
            <?php endif; ?>
          </td>
          <td data-l="Situação"><?= $ativa ? '<span class="tf-badge g">Ativa</span>' : '<span class="tf-badge n">Pausada</span>' ?></td>
          <td class="act">
            <a class="tf-btn sm" href="tarefas_rotina.php?id=<?= $rid ?>">Abrir</a>
            <form method="post" style="display:inline" data-confirm="<?= tf_h($ativa ? 'Pausar esta rotina? Nenhuma tarefa nova será criada até reativar.' : 'Reativar esta rotina?') ?>"><?= tf_csrf_field() ?><input type="hidden" name="action" value="ativo"><input type="hidden" name="id" value="<?= $rid ?>"><input type="hidden" name="ativo" value="<?= $ativa ? '0' : '1' ?>"><button type="submit" class="tf-btn sm"><?= $ativa ? '⏸ Pausar' : '▶ Reativar' ?></button></form>
          </td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>
<p class="tf-hint">Como funciona: no dia marcado, a tarefa aparece em "Minhas tarefas" do responsável (ou de todos do setor) com o prazo até a hora limite. Se o dia passar sem ela ser concluída, ela fica como <b>Não feita</b> quando a rotina gerar a próxima. Alterar a rotina vale para as próximas tarefas.</p>
<?php
tf_end();
