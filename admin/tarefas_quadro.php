<?php
declare(strict_types=1);

// Rotinas e Tarefas: Quadro da equipe (colunas por situação; arrastar o cartão troca a situação)
// e resumo por pessoa. Permissão tarefas_equipe (gestor).
require __DIR__ . '/_bootstrap.php';
require __DIR__ . '/_chrome.php';
require __DIR__ . '/_tarefas.php';

$cid = tf_guard($pdo, ['tarefas_equipe']);
$uid = tf_user_id();
$gestor = true;

$f = [
  'escopo' => 'todas',
  'responsavel' => (string)($_GET['responsavel'] ?? ''),
  'setor' => (int)($_GET['setor'] ?? 0),
  'prioridade' => (string)($_GET['prioridade'] ?? ''),
  'prazo' => (string)($_GET['prazo'] ?? ''),
  'q' => trim((string)($_GET['q'] ?? '')),
  'origem' => (string)($_GET['origem'] ?? ''),
  'concluidas_dias' => 7,
];
if (!in_array($f['origem'], ['', 'rotina', 'avulsa'], true)) $f['origem'] = '';
if ($f['responsavel'] !== 'sem') $f['responsavel'] = (string)(int)$f['responsavel'];
if ($f['responsavel'] === '0') $f['responsavel'] = '';
if (!in_array($f['prazo'], ['', 'atrasadas', 'hoje', 'semana', 'sem'], true)) $f['prazo'] = '';
$qs = http_build_query(array_filter(['responsavel' => $f['responsavel'], 'setor' => $f['setor'] ?: '', 'prioridade' => $f['prioridade'], 'prazo' => $f['prazo'], 'origem' => $f['origem'], 'q' => $f['q']], static fn($v) => $v !== '' && $v !== null));
$selfUrl = 'tarefas_quadro.php' . ($qs !== '' ? '?' . $qs : '');

tf_start($pdo, 'quadro', 'Quadro da equipe', 'Todas as tarefas da equipe. Arraste o cartão para mudar a situação; abra o cartão para ver o histórico e as fotos.',
  '<button type="button" class="tf-btn pri" onclick="tfOpen(\'tf-task-modal\')">+ Nova tarefa</button>');

$users = tf_users($pdo, $cid);
$setores = tf_setores($pdo, $cid, true);
$rows = tf_list($pdo, $cid, $uid, true, $f);
$cols = ['A_FAZER' => ['A fazer', '#64748b'], 'FAZENDO' => ['Fazendo', '#2563eb'], 'CONCLUIDA' => ['Concluídas (7 dias)', '#16a34a']];
$byCol = ['A_FAZER' => [], 'FAZENDO' => [], 'CONCLUIDA' => []];
$k = ['abertas' => 0, 'atrasadas' => 0, 'hoje' => 0, 'sem_resp' => 0, 'concl' => 0];
foreach ($rows as $r) {
  $st = (string)$r['status'];
  if (isset($byCol[$st])) $byCol[$st][] = $r;
  if (in_array($st, ['A_FAZER', 'FAZENDO'], true)) {
    $k['abertas']++;
    if ($r['prazo_estado'] === 'atrasada') $k['atrasadas']++;
    if ($r['prazo_estado'] === 'hoje') $k['hoje']++;
    if (!(int)$r['responsavel_id']) $k['sem_resp']++;
  } elseif ($st === 'CONCLUIDA') $k['concl']++;
}
$resumo = tf_resumo_pessoas($pdo, $cid, 30);
$link = static function (array $over) use ($f): string {
  $p = array_merge(['responsavel' => $f['responsavel'], 'setor' => $f['setor'] ?: '', 'prioridade' => $f['prioridade'], 'prazo' => $f['prazo'], 'origem' => $f['origem'], 'q' => $f['q']], $over);
  $qs = http_build_query(array_filter($p, static fn($v) => $v !== '' && $v !== null));
  return 'tarefas_quadro.php' . ($qs !== '' ? '?' . $qs : '');
};
?>
<form method="get" class="tf-search">
  <label class="f">Responsável
    <select name="responsavel"><option value="">Todos</option><option value="sem"<?= $f['responsavel'] === 'sem' ? ' selected' : '' ?>>Sem responsável</option>
      <?php foreach ($users as $u => $nome): ?><option value="<?= (int)$u ?>"<?= (string)$u === $f['responsavel'] ? ' selected' : '' ?>><?= tf_h($nome) ?></option><?php endforeach; ?>
    </select></label>
  <label class="f">Setor
    <select name="setor"><option value="">Todos</option>
      <?php foreach ($setores as $sid => $s): ?><option value="<?= (int)$sid ?>"<?= $sid === $f['setor'] ? ' selected' : '' ?>><?= tf_h($s['nome']) ?></option><?php endforeach; ?>
    </select></label>
  <label class="f">Prioridade
    <select name="prioridade"><option value="">Todas</option>
      <?php foreach (tf_prioridades() as $code => [$lb]): ?><option value="<?= tf_h($code) ?>"<?= $code === $f['prioridade'] ? ' selected' : '' ?>><?= tf_h($lb) ?></option><?php endforeach; ?>
    </select></label>
  <label class="f">Prazo
    <select name="prazo">
      <?php foreach (['' => 'Todos', 'atrasadas' => 'Atrasadas', 'hoje' => 'Para hoje', 'semana' => 'Até 7 dias', 'sem' => 'Sem prazo'] as $v => $lb): ?><option value="<?= tf_h($v) ?>"<?= $v === $f['prazo'] ? ' selected' : '' ?>><?= tf_h($lb) ?></option><?php endforeach; ?>
    </select></label>
  <label class="f">Origem
    <select name="origem"><?php foreach (['' => 'Todas', 'rotina' => 'Rotinas', 'avulsa' => 'Avulsas'] as $v => $lb): ?><option value="<?= tf_h($v) ?>"<?= $v === $f['origem'] ? ' selected' : '' ?>><?= tf_h($lb) ?></option><?php endforeach; ?></select></label>
  <label class="f grow">Pesquisar<input type="search" name="q" value="<?= tf_h($f['q']) ?>" placeholder="Título ou nº da tarefa"></label>
  <button type="submit" class="tf-btn pri">Filtrar</button>
  <a class="tf-btn" href="tarefas_quadro.php">Limpar</a>
</form>
<div class="tf-kpis">
  <a class="tf-kpi" href="<?= tf_h($link(['prazo' => ''])) ?>"><small>Abertas</small><strong><?= $k['abertas'] ?></strong></a>
  <a class="tf-kpi red<?= $f['prazo'] === 'atrasadas' ? ' on' : '' ?>" href="<?= tf_h($link(['prazo' => 'atrasadas'])) ?>"><small>Atrasadas</small><strong><?= $k['atrasadas'] ?></strong></a>
  <a class="tf-kpi org<?= $f['prazo'] === 'hoje' ? ' on' : '' ?>" href="<?= tf_h($link(['prazo' => 'hoje'])) ?>"><small>Para hoje</small><strong><?= $k['hoje'] ?></strong></a>
  <a class="tf-kpi<?= $f['responsavel'] === 'sem' ? ' on' : '' ?>" href="<?= tf_h($link(['responsavel' => 'sem'])) ?>"><small>Sem responsável</small><strong><?= $k['sem_resp'] ?></strong></a>
  <div class="tf-kpi grn"><small>Concluídas (7 dias)</small><strong><?= $k['concl'] ?></strong></div>
</div>
<div class="tf-board" id="tf-board">
  <?php foreach ($cols as $st => [$label, $cor]): ?>
    <section class="tf-col" data-status="<?= tf_h($st) ?>" style="--c:<?= tf_h($cor) ?>">
      <div class="tf-col-h"><?= tf_h($label) ?><span class="n" data-count><?= count($byCol[$st]) ?></span></div>
      <div class="tf-col-b">
        <?php foreach ($byCol[$st] as $r): $prio = tf_prioridades()[(string)$r['prioridade']] ?? tf_prioridades()['NORMAL']; ?>
          <article class="tf-tk" draggable="true" data-id="<?= (int)$r['id'] ?>" data-block="<?= (int)$r['n_itens_pend'] > 0 ? 'checklist' : ((!empty($r['exige_foto']) && (int)$r['n_fotos'] === 0) ? 'foto' : '') ?>" style="--p:<?= tf_h($prio[1]) ?>">
            <a class="tf-tt" href="tarefa.php?id=<?= (int)$r['id'] ?>" draggable="false"><?= tf_h($r['titulo']) ?></a>
            <div class="tf-meta"><?= tf_prazo_html($r) ?><?= (string)$r['prioridade'] !== 'NORMAL' ? tf_prio_badge((string)$r['prioridade']) : '' ?><?= tf_setor_html($r) ?><?= tf_extra_html($r) ?></div>
            <div class="tf-foot">
              <?php if ((int)$r['responsavel_id']): ?><span class="tf-av" title="<?= tf_h($r['responsavel_nome']) ?>"><?= tf_h(tf_initials((string)$r['responsavel_nome'])) ?></span><span><?= tf_h($r['responsavel_nome']) ?></span><?php else: ?><span class="tf-av none">?</span><em>sem responsável</em><?php endif; ?>
              <span class="r"><?php if ((int)$r['n_coment'] > 0): ?><span title="Comentários e fotos">💬 <?= (int)$r['n_coment'] ?></span><?php endif; ?><?php if (!empty($r['exige_foto'])): ?><span title="Exige foto para concluir">📷<?= (int)$r['n_fotos'] > 0 ? '✓' : '' ?></span><?php endif; ?>#<?= (int)$r['id'] ?></span>
            </div>
          </article>
        <?php endforeach; ?>
        <?php if (!$byCol[$st]): ?><div class="tf-empty" data-empty>Nenhuma tarefa.</div><?php endif; ?>
      </div>
    </section>
  <?php endforeach; ?>
</div>
<div class="tf-card" style="margin-top:10px">
  <h2>Por pessoa <span class="n">últimos 30 dias</span></h2>
  <p class="tf-sub">Abertas e atrasadas agora; concluídas, não feitas (rotinas que passaram do dia) e % no prazo nos últimos 30 dias (só tarefas com prazo contam no %).</p>
  <?php if (!$resumo): ?><div class="tf-empty">Ainda não há tarefas com responsável.</div><?php else: ?>
  <table class="tf-table cards">
    <thead><tr><th>Pessoa</th><th class="num">Abertas</th><th class="num">Atrasadas</th><th class="num">Concluídas</th><th class="num">Não feitas</th><th class="num">No prazo</th><th></th></tr></thead>
    <tbody>
      <?php foreach ($resumo as $p): ?>
        <tr>
          <td data-l="Pessoa"><strong><?= tf_h($p['nome']) ?></strong></td>
          <td class="num" data-l="Abertas"><?= (int)$p['abertas'] ?></td>
          <td class="num" data-l="Atrasadas"><?= (int)$p['atrasadas'] > 0 ? '<span style="color:#dc2626;font-weight:900">' . (int)$p['atrasadas'] . '</span>' : '0' ?></td>
          <td class="num" data-l="Concluídas"><?= (int)$p['concluidas'] ?></td>
          <td class="num" data-l="Não feitas" title="Tarefas de rotina que passaram do dia sem ser feitas"><?= (int)$p['nao_feitas'] > 0 ? '<span style="color:#dc2626;font-weight:900">' . (int)$p['nao_feitas'] . '</span>' : '0' ?></td>
          <td class="num" data-l="No prazo"><?= $p['pct_prazo'] === null ? '—' : '<span class="tf-badge ' . ($p['pct_prazo'] >= 80 ? 'g' : ($p['pct_prazo'] >= 50 ? 'y' : 'r')) . '">' . (int)$p['pct_prazo'] . '%</span>' ?></td>
          <td class="act"><a class="tf-btn sm" href="<?= tf_h($link(['responsavel' => (string)$p['user_id']])) ?>">Ver tarefas</a></td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>
<script>
(function(){
  const board=document.getElementById('tf-board');if(!board)return;
  const csrf=<?= json_encode(tf_csrf()) ?>;
  let drag=null,from=null;
  const count=()=>board.querySelectorAll('.tf-col').forEach(c=>{const n=c.querySelectorAll('.tf-tk').length;c.querySelector('[data-count]').textContent=n;const e=c.querySelector('[data-empty]');if(e)e.hidden=n>0;});
  board.addEventListener('dragstart',e=>{const tk=e.target.closest('.tf-tk');if(!tk)return;drag=tk;from=tk.parentElement;tk.classList.add('drag');e.dataTransfer.effectAllowed='move';try{e.dataTransfer.setData('text/plain',tk.dataset.id);}catch(_){}});
  board.addEventListener('dragend',()=>{if(drag)drag.classList.remove('drag');board.querySelectorAll('.tf-col.over').forEach(c=>c.classList.remove('over'));});
  board.querySelectorAll('.tf-col').forEach(col=>{
    col.addEventListener('dragover',e=>{if(!drag)return;e.preventDefault();col.classList.add('over');});
    col.addEventListener('dragleave',e=>{if(!col.contains(e.relatedTarget))col.classList.remove('over');});
    col.addEventListener('drop',async e=>{
      e.preventDefault();col.classList.remove('over');if(!drag)return;
      const tk=drag,src=from,dest=col.querySelector('.tf-col-b'),status=col.dataset.status;drag=null;
      if(dest===src)return;
      if(status==='CONCLUIDA'&&tk.dataset.block==='foto'){if(confirm('Esta tarefa exige foto para ser concluída. Abrir a tarefa para enviar a foto?'))location.href='tarefa.php?id='+tk.dataset.id+'#comentar';return;}
      if(status==='CONCLUIDA'&&tk.dataset.block==='checklist'){if(confirm('Esta tarefa tem itens do checklist ainda não marcados. Abrir a tarefa para ver o checklist?'))location.href='tarefa.php?id='+tk.dataset.id+'#checklist';return;}
      dest.prepend(tk);count();
      try{
        const fd=new FormData();fd.append('action','status');fd.append('id',tk.dataset.id);fd.append('status',status);
        const r=await fetch('tarefas_api.php',{method:'POST',body:fd,headers:{'X-CSRF':csrf},credentials:'same-origin'});
        const j=await r.json().catch(()=>({ok:false,message:'Resposta inválida do servidor.'}));
        if(!j.ok)throw new Error(j.message||'Não foi possível mudar a situação.');
      }catch(err){src.prepend(tk);count();alert(err.message);}
    });
  });
})();
</script>
<?php
tf_task_modal($pdo, $cid, $uid, $gestor, null, $selfUrl);
tf_end();
