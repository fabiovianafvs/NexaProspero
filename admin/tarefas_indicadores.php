<?php
declare(strict_types=1);

// Rotinas e Tarefas: Indicadores (V5) — % no prazo do mês, ranking da equipe, setores, rotinas que mais
// falham, histórico de 6 meses e reconhecimento ("Parabenizar" pelo Chat interno). Permissão tarefas_equipe.
// Regra dos números em config/tarefas_indicadores.php. Só leitura (menos o envio do parabéns).
require __DIR__ . '/_bootstrap.php';
require __DIR__ . '/_chrome.php';
require __DIR__ . '/_tarefas.php';

$cid = tf_guard($pdo, ['tarefas_equipe']);
$uid = tf_user_id();
[$ym, $ini, $fim] = tf_ind_mes((string)($_GET['mes'] ?? $_POST['mes'] ?? date('Y-m')));
$self = 'tarefas_indicadores.php?mes=' . $ym;

if (tf_ready($pdo)) {
  tf_post_handle($self, function () use ($pdo, $cid, $uid) {
    if ((string)($_POST['action'] ?? '') !== 'parabens') throw new RuntimeException('Ação inválida.');
    $para = (int)($_POST['user_id'] ?? 0);
    $texto = trim((string)($_POST['texto'] ?? ''));
    if ($para <= 0 || !isset(tf_users($pdo, $cid)[$para])) throw new RuntimeException('Pessoa não encontrada.');
    if ($para === $uid) throw new RuntimeException('Escolha outra pessoa.');
    if ($texto === '' || mb_strlen($texto) > 1000) throw new RuntimeException('Escreva a mensagem (até 1.000 letras).');
    if (!is_file(__DIR__ . '/../config/chat_interno.php')) throw new RuntimeException('Chat interno indisponível.');
    require_once __DIR__ . '/../config/chat_interno.php';
    if (!function_exists('chat_ready') || !chat_ready($pdo)) throw new RuntimeException('O Chat interno ainda não está instalado.');
    $users = chat_users($pdo, $cid);
    if (!isset($users[$uid], $users[$para])) throw new RuntimeException('Você ou a pessoa não têm acesso ao Chat interno.');
    chat_send($pdo, $cid, $uid, chat_open_direct($pdo, $cid, $uid, $para), $texto);
    return 'Mensagem enviada para ' . tf_user_name($pdo, $cid, $para) . ' pelo Chat interno. 👏';
  });
}

tf_start($pdo, 'indicadores', 'Indicadores', 'Quanto a equipe cumpre no prazo: ranking, setores, rotinas e a evolução mês a mês. Use para reconhecer quem se destaca e conversar com quem precisa de apoio.');

$min = 5;
$per = tf_ind_periodo($pdo, $cid, $ini, $fim);
[$ymAnt, $iniAnt, $fimAnt] = tf_ind_mes(date('Y-m', strtotime($ini . ' -1 month')));
$ant = tf_ind_periodo($pdo, $cid, $iniAnt, $fimAnt);
$rank = tf_ind_ranking($pdo, $cid, $per, $min);
$setores = tf_setores($pdo, $cid, false);
$hist = tf_ind_historico($pdo, $cid, $ym, 6);
$t = $per['total'];
$delta = ($t['pct'] !== null && $ant['total']['pct'] !== null) ? $t['pct'] - $ant['total']['pct'] : null;
$cor = static fn(?int $p): string => $p === null ? '#94a3b8' : ($p >= 90 ? '#16a34a' : ($p >= 70 ? '#d97706' : '#dc2626'));
$bar = static fn(?int $p): string => $p === null ? '<span class="tf-hint">—</span>' : '<span class="tfi-bar"><i style="width:' . max(2, $p) . '%;background:' . $cor($p) . '"></i></span><b style="color:' . $cor($p) . '">' . $p . '%</b>';
$deltaHtml = static function (?int $a, ?int $b): string {
  if ($a === null || $b === null) return '<span class="tf-hint">—</span>';
  $d = $a - $b;
  if ($d === 0) return '<span class="tf-hint">=</span>';
  return '<span style="font-weight:900;color:' . ($d > 0 ? '#16a34a' : '#dc2626') . '">' . ($d > 0 ? '▲ +' : '▼ ') . $d . '</span>';
};
$medal = [1 => '🥇', 2 => '🥈', 3 => '🥉'];
$mesAnt = date('Y-m', strtotime($ini . ' -1 month'));
$mesProx = date('Y-m', strtotime($ini . ' +1 month'));
$parabens = [];
?>
<style>
.tfi-bar{display:inline-block;width:90px;height:8px;border-radius:99px;background:#e2e8f0;overflow:hidden;vertical-align:middle;margin-right:6px}.tfi-bar i{display:block;height:100%;border-radius:99px}
.tfi-hist{display:flex;gap:10px;align-items:flex-end;height:150px;padding:6px 4px 0;border-bottom:1px solid #e2e8f0}
.tfi-hist div{flex:1;display:flex;flex-direction:column;align-items:center;justify-content:flex-end;height:100%;gap:4px;min-width:0}
.tfi-hist span.v{font-size:12px;font-weight:900}.tfi-hist i{display:block;width:70%;max-width:48px;border-radius:8px 8px 0 0;min-height:2px}
.tfi-hist-l{display:flex;gap:10px;padding:4px 4px 0}.tfi-hist-l span{flex:1;text-align:center;font-size:11.5px;font-weight:800;color:#64748b}.tfi-hist-l span.on{color:#0b1f5b}
.tfi-cell{display:inline-block;min-width:42px;text-align:center;border-radius:8px;padding:2px 6px;font-weight:900;font-size:12px}
.tf-table tr.me td{background:#f0f7ff}
.tfi-scroll{overflow-x:auto}.tfi-scroll .act{display:flex;gap:6px;justify-content:flex-end;flex-wrap:wrap}
@media print{.tfi-scroll{overflow:visible}}
</style>
<form method="get" class="tf-search">
  <a class="tf-btn" href="tarefas_indicadores.php?mes=<?= tf_h($mesAnt) ?>">← <?= tf_h(tf_ind_mes_label($mesAnt)) ?></a>
  <label class="f">Mês<input type="month" name="mes" value="<?= tf_h($ym) ?>" max="<?= date('Y-m') ?>" style="width:170px"></label>
  <button type="submit" class="tf-btn pri">Ver</button>
  <?php if ($mesProx <= date('Y-m')): ?><a class="tf-btn" href="tarefas_indicadores.php?mes=<?= tf_h($mesProx) ?>"><?= tf_h(tf_ind_mes_label($mesProx)) ?> →</a><?php endif; ?>
  <span class="tf-hint" style="margin-left:auto">Mês de <b><?= tf_h(tf_ind_mes_label($ym)) ?></b><?= $ym === date('Y-m') ? ' (até agora)' : '' ?></span>
</form>
<div class="tf-kpis">
  <div class="tf-kpi"><small>% no prazo</small><strong style="color:<?= tf_h($cor($t['pct'])) ?>"><?= $t['pct'] === null ? '—' : $t['pct'] . '%' ?></strong><span class="tf-hint">vs <?= tf_h(tf_ind_mes_label($ymAnt)) ?>: <?= $delta === null ? '—' : $deltaHtml($t['pct'], $ant['total']['pct']) . ' pts' ?></span></div>
  <div class="tf-kpi grn"><small>Concluídas no mês</small><strong><?= (int)$per['concluidas'] ?></strong><span class="tf-hint"><?= (int)$t['no_prazo'] ?> no prazo, <?= (int)$t['concl_atraso'] ?> depois</span></div>
  <div class="tf-kpi"><small>Rotinas feitas</small><strong><?= $t['rot_vencidas'] ? (int)round($t['rot_feitas'] * 100 / $t['rot_vencidas']) . '%' : '—' ?></strong><span class="tf-hint"><?= (int)$t['rot_feitas'] ?> de <?= (int)$t['rot_vencidas'] ?></span></div>
  <div class="tf-kpi red"><small>Não feitas</small><strong><?= (int)$t['nao_feitas'] ?></strong><span class="tf-hint">rotinas que passaram do dia</span></div>
  <div class="tf-kpi org"><small>Ainda atrasadas</small><strong><?= (int)$t['abertas_atraso'] ?></strong><span class="tf-hint">venceram no mês e seguem abertas</span></div>
  <div class="tf-kpi"><small>Tempo médio p/ concluir</small><strong><?= $per['horas_media'] === null ? '—' : tf_h(str_replace('.', ',', (string)$per['horas_media'])) . ' h' ?></strong><span class="tf-hint">tarefas avulsas</span></div>
</div>

<div class="tf-card">
  <h2>🏆 Ranking da equipe <span class="n"><?= tf_h(tf_ind_mes_label($ym)) ?></span></h2>
  <p class="tf-sub">Entram as tarefas com prazo que venceu no mês. <b>% no prazo</b> = concluídas até o prazo ÷ todas que venceram (concluídas depois, "Não feitas" e ainda abertas contam como fora do prazo; canceladas não contam). Para ter posição no ranking: pelo menos <?= $min ?> tarefas no mês.</p>
  <?php if (!$rank): ?><div class="tf-empty">Nenhuma tarefa com prazo venceu neste mês.</div><?php else: ?>
  <div class="tfi-scroll">
  <table class="tf-table cards">
    <thead><tr><th>#</th><th>Pessoa</th><th>% no prazo</th><th class="num">No prazo</th><th class="num">Fora do prazo</th><th class="num">Não feitas</th><th class="num">Ainda atrasadas</th><th class="num">Rotinas</th><th class="num">vs mês anterior</th><th></th></tr></thead>
    <tbody>
      <?php foreach ($rank as $r): $antP = $ant['pessoas'][$r['user_id']]['pct'] ?? null; ?>
        <tr class="<?= $r['user_id'] === $uid ? 'me' : '' ?>">
          <td data-l="Posição"><?= $r['posicao'] ? '<b>' . ($medal[$r['posicao']] ?? $r['posicao'] . 'º') . '</b>' : '<span class="tf-hint" title="Menos de ' . $min . ' tarefas no mês">—</span>' ?></td>
          <td data-l="Pessoa"><strong><?= tf_h($r['nome']) ?></strong><?php if (!$r['qualifica']): ?><div class="tf-hint">poucas tarefas no mês</div><?php endif; ?></td>
          <td data-l="% no prazo"><?= $bar($r['pct']) ?></td>
          <td class="num" data-l="No prazo"><?= (int)$r['no_prazo'] ?> <span class="tf-hint">de <?= (int)$r['vencidas'] ?></span></td>
          <td class="num" data-l="Fora do prazo"><?= (int)$r['concl_atraso'] ?></td>
          <td class="num" data-l="Não feitas"><?= $r['nao_feitas'] ? '<b style="color:#dc2626">' . (int)$r['nao_feitas'] . '</b>' : '0' ?></td>
          <td class="num" data-l="Ainda atrasadas"><?= $r['abertas_atraso'] ? '<b style="color:#c2410c">' . (int)$r['abertas_atraso'] . '</b>' : '0' ?></td>
          <td class="num" data-l="Rotinas"><?= $r['rot_vencidas'] ? (int)$r['rot_feitas'] . '/' . (int)$r['rot_vencidas'] : '—' ?></td>
          <td class="num" data-l="vs mês anterior"><?= $deltaHtml($r['pct'], $antP) ?></td>
          <td class="act">
            <?php if ($r['qualifica'] && (int)$r['pct'] >= 80 && $r['user_id'] !== $uid): $parabens[$r['user_id']] = tf_ind_parabens_texto($r['nome'], $r, $ym); ?>
              <button type="button" class="tf-btn sm" data-parabens="<?= (int)$r['user_id'] ?>" data-nome="<?= tf_h($r['nome']) ?>">👏 Parabenizar</button>
            <?php endif; ?>
            <a class="tf-btn sm" href="tarefas_quadro.php?responsavel=<?= (int)$r['user_id'] ?>">Tarefas</a>
          </td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php endif; ?>
</div>

<div class="tf-det">
  <div class="tf-card">
    <h2>Por setor</h2>
    <?php if (!$per['setores']): ?><div class="tf-empty">Nenhuma tarefa de setor venceu neste mês.</div><?php else: $ss = $per['setores']; uasort($ss, static fn($a, $b) => ($b['pct'] ?? -1) <=> ($a['pct'] ?? -1)); ?>
    <table class="tf-table cards">
      <thead><tr><th>Setor</th><th>% no prazo</th><th class="num">Tarefas</th><th class="num">Não feitas</th><th class="num">vs mês anterior</th></tr></thead>
      <tbody>
        <?php foreach ($ss as $sid => $a): ?>
          <tr>
            <td data-l="Setor"><?= tf_setor_html(['setor_id' => $sid, 'setor_nome' => $setores[$sid]['nome'] ?? 'Setor #' . $sid, 'setor_cor' => $setores[$sid]['cor'] ?? '']) ?></td>
            <td data-l="% no prazo"><?= $bar($a['pct']) ?></td>
            <td class="num" data-l="Tarefas"><?= (int)$a['vencidas'] ?></td>
            <td class="num" data-l="Não feitas"><?= (int)$a['nao_feitas'] ?></td>
            <td class="num" data-l="vs mês anterior"><?= $deltaHtml($a['pct'], $ant['setores'][$sid]['pct'] ?? null) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <?php endif; ?>
  </div>
  <div class="tf-card">
    <h2>Rotinas que mais falham</h2>
    <?php $rr = array_filter($per['rotinas'], static fn($a) => $a['vencidas'] > 0); uasort($rr, static fn($a, $b) => [$a['pct'] ?? 101, -$a['nao_feitas']] <=> [$b['pct'] ?? 101, -$b['nao_feitas']]); $rr = array_slice($rr, 0, 8, true); ?>
    <?php if (!$rr): ?><div class="tf-empty">Nenhuma rotina venceu neste mês.</div><?php else: ?>
    <table class="tf-table cards">
      <thead><tr><th>Rotina</th><th>% no prazo</th><th class="num">Não feitas</th></tr></thead>
      <tbody>
        <?php foreach ($rr as $rid => $a): $rot = function_exists('tf_rot_get') ? tf_rot_get($pdo, $cid, (int)$rid) : null; ?>
          <tr>
            <td data-l="Rotina"><?= $rot ? '<a href="tarefas_rotina.php?id=' . (int)$rid . '">' . tf_h($rot['titulo']) . '</a>' : 'Rotina #' . (int)$rid ?><div class="tf-hint"><?= (int)$a['vencidas'] ?> dia<?= $a['vencidas'] > 1 ? 's' : '' ?> no mês</div></td>
            <td data-l="% no prazo"><?= $bar($a['pct']) ?></td>
            <td class="num" data-l="Não feitas"><?= $a['nao_feitas'] ? '<b style="color:#dc2626">' . (int)$a['nao_feitas'] . '</b>' : '0' ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <?php endif; ?>
  </div>
</div>

<div class="tf-card">
  <h2>Evolução — últimos 6 meses</h2>
  <p class="tf-sub">% no prazo da equipe toda, mês a mês, e de cada pessoa.</p>
  <div class="tfi-hist">
    <?php foreach ($hist as $m => $h): $p = $h['total']['pct']; ?>
      <div title="<?= tf_h(tf_ind_mes_label($m)) ?>: <?= $p === null ? 'sem tarefas' : $p . '% no prazo (' . (int)$h['total']['vencidas'] . ' tarefas)' ?>"><span class="v" style="color:<?= tf_h($cor($p)) ?>"><?= $p === null ? '—' : $p . '%' ?></span><i style="height:<?= $p === null ? 2 : max(3, (int)round($p * 1.1)) ?>px;background:<?= tf_h($cor($p)) ?>"></i></div>
    <?php endforeach; ?>
  </div>
  <div class="tfi-hist-l"><?php foreach (array_keys($hist) as $m): ?><span class="<?= $m === $ym ? 'on' : '' ?>"><?= tf_h(substr(tf_ind_mes_label($m), 0, 3) . '/' . substr($m, 2, 2)) ?></span><?php endforeach; ?></div>
  <?php
    $pessoas = [];
    foreach ($hist as $m => $h) foreach ($h['pessoas'] as $u => $a) $pessoas[(int)$u] = tf_user_name($pdo, $cid, (int)$u);
    asort($pessoas);
  ?>
  <?php if ($pessoas): ?>
  <div class="tfi-scroll"><table class="tf-table" style="margin-top:12px">
    <thead><tr><th>Pessoa</th><?php foreach (array_keys($hist) as $m): ?><th class="num"><?= tf_h(substr(tf_ind_mes_label($m), 0, 3) . '/' . substr($m, 2, 2)) ?></th><?php endforeach; ?></tr></thead>
    <tbody>
      <?php foreach ($pessoas as $u => $nome): ?>
        <tr>
          <td><?= tf_h($nome) ?></td>
          <?php foreach ($hist as $m => $h): $a = $h['pessoas'][$u] ?? null; $p = $a['pct'] ?? null; ?>
            <td class="num"><?= $p === null ? '<span class="tf-hint">—</span>' : '<span class="tfi-cell" style="color:' . tf_h($cor($p)) . ';background:' . tf_h($cor($p)) . '14" title="' . (int)$a['no_prazo'] . ' de ' . (int)$a['vencidas'] . '">' . $p . '%</span>' ?></td>
          <?php endforeach; ?>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</div>

<dialog class="tf-modal" id="tfi-parabens">
  <form method="post">
    <?= tf_csrf_field() ?><input type="hidden" name="action" value="parabens"><input type="hidden" name="mes" value="<?= tf_h($ym) ?>"><input type="hidden" name="user_id" value="">
    <div class="tf-mh"><h3>👏 Parabenizar <span data-nome></span></h3><button type="button" class="tf-x" onclick="this.closest('dialog').close()" aria-label="Fechar">×</button></div>
    <div class="tf-mb">
      <label class="f">Mensagem (vai pelo Chat interno, em seu nome)<textarea name="texto" rows="5" maxlength="1000"></textarea></label>
      <p class="tf-hint" style="margin:8px 0 0">Reconhecer em público ou em particular faz diferença: elogie o resultado e o comportamento (capricho, constância, ajuda aos colegas).</p>
    </div>
    <div class="tf-mf"><button type="button" class="tf-btn" onclick="this.closest('dialog').close()">Cancelar</button><button type="submit" class="tf-btn pri">Enviar</button></div>
  </form>
</dialog>
<script>
(function(){
  const msgs=<?= json_encode($parabens, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>,d=document.getElementById('tfi-parabens');
  document.querySelectorAll('[data-parabens]').forEach(b=>b.addEventListener('click',()=>{
    const f=d.querySelector('form');f.elements['user_id'].value=b.dataset.parabens;f.elements['texto'].value=msgs[b.dataset.parabens]||'';
    d.querySelector('[data-nome]').textContent=b.dataset.nome;d.showModal();f.elements['texto'].focus();
  }));
})();
</script>
<?php
tf_end();
