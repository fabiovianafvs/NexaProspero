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
      if ($t && $novo === 'CONCLUIDA' && in_array((string)$t['status'], ['A_FAZER', 'FAZENDO'], true) && tf_itens_pendentes($pdo, $cid, $id) > 0) {
        tf_flash('warn', 'Esta tarefa tem checklist: marque todos os itens (e tire as fotos pedidas) para concluir.');
        tf_redirect('tarefa.php?id=' . $id . '#checklist');
      }
      return tf_set_status($pdo, $cid, $uid, $gestor, $id, $novo, (string)($_POST['nota'] ?? ''));
    }
    if ($action === 'item') {
      $r = tf_item_set($pdo, $cid, $uid, $gestor, $id, (int)($_POST['item'] ?? 0), !empty($_POST['feito']), $_FILES['foto'] ?? null);
      return [$r['pendentes'] === 0 ? 'Checklist completo! Agora é só concluir a tarefa.' : '', 'tarefa.php?id=' . $id . '#checklist'];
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
$itens = tf_itens($pdo, $cid, $id);
$pendItens = 0;
foreach ($itens as $i) if (empty($i['feito']) || (!empty($i['exige_foto']) && empty($i['arquivo']))) $pendItens++;
$rotina = ((string)$t['origem'] === 'ROTINA' && function_exists('tf_rot_get')) ? tf_rot_get($pdo, $cid, (int)$t['origem_ref']) : null;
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
        <?= tf_status_badge((string)$t['status'], $t) ?> <?= tf_prio_badge((string)$t['prioridade']) ?> <?= tf_prazo_html($t) ?> <?= tf_setor_html($t) ?>
        <?php if (!empty($t['exige_foto'])): ?><span class="tf-badge <?= $hasPhoto ? 'g' : 'y' ?>">📷 <?= $hasPhoto ? 'Foto enviada' : 'Exige foto' ?></span><?php endif; ?>
      </div>
      <h2 style="font-size:19px;margin:2px 0 6px"><?= tf_h($t['titulo']) ?></h2>
      <?php if (trim((string)($t['descricao'] ?? '')) !== ''): ?><div class="tf-desc"><?= tf_h($t['descricao']) ?></div><?php endif; ?>
      <dl class="tf-dl" style="margin-top:12px">
        <dt>Responsável</dt><dd><?= (int)$t['responsavel_id'] ? tf_h(tf_user_name($pdo, $cid, (int)$t['responsavel_id'])) : '<em>Ninguém ainda — tarefa do setor</em>' ?></dd>
        <?php if ($rotina): ?><dt>Rotina</dt><dd>🔁 <?= $gestor ? '<a href="tarefas_rotina.php?id=' . (int)$rotina['id'] . '">' . tf_h($rotina['titulo']) . '</a>' : tf_h($rotina['titulo']) ?> · <?= tf_h(tf_rot_quando($rotina)) ?><?php if (!empty($t['data_ref'])): ?> · dia <?= tf_h(date('d/m/Y', strtotime((string)$t['data_ref']))) ?><?php endif; ?></dd><?php endif; ?>
        <?php if ((string)$t['origem'] === 'BRAIN' && ($alerta = tf_brain_alert($pdo, $cid, (int)$t['origem_ref']))): ?><dt>Origem</dt><dd>🧠 <a href="brain_alertas.php?status=all">Alerta do Nexa Brain</a>: <?= tf_h($alerta['title']) ?><?php if (!empty($alerta['action_url'])): ?> · <a href="<?= tf_h($alerta['action_url']) ?>">Abrir ação</a><?php endif; ?></dd><?php endif; ?>
        <dt>Criada por</dt><dd><?= tf_h(tf_user_name($pdo, $cid, (int)$t['created_by'])) ?> em <?= tf_h($fmt($t['created_at'])) ?></dd>
        <?php if (!empty($t['iniciada_em'])): ?><dt>Começou</dt><dd><?= tf_h($fmt($t['iniciada_em'])) ?></dd><?php endif; ?>
        <?php if ((string)$t['status'] === 'CONCLUIDA'): ?><dt>Concluída</dt><dd><?= tf_h($fmt($t['concluida_em'])) ?> por <?= tf_h(tf_user_name($pdo, $cid, (int)$t['concluida_por'])) ?><?php if (!empty($t['prazo'])): ?> · <?= strtotime((string)$t['concluida_em']) <= strtotime((string)$t['prazo']) ? '<span class="tf-badge g">no prazo</span>' : '<span class="tf-badge r">depois do prazo</span>' ?><?php endif; ?></dd><?php endif; ?>
        <?php if ((string)$t['status'] === 'CANCELADA'): ?><dt><?= (int)$t['cancelada_por'] ? 'Cancelada' : 'Encerrada' ?></dt><dd><?= tf_h($fmt($t['cancelada_em'])) ?> <?= (int)$t['cancelada_por'] ? 'por ' . tf_h(tf_user_name($pdo, $cid, (int)$t['cancelada_por'])) : '— não foi feita no dia' ?></dd><?php endif; ?>
      </dl>
      <?php if (!empty($t['exige_foto']) && $open && !$hasPhoto): ?><div class="tf-msg warn" style="margin:12px 0 0">Esta tarefa exige foto: envie a foto em "Comentários e fotos" e marque "Concluir a tarefa".</div><?php endif; ?>
      <div class="tf-actions" style="margin-top:12px">
        <?php if ($open): ?>
          <?php if ($can['take']): ?><form method="post"><?= tf_csrf_field() ?><input type="hidden" name="action" value="take"><input type="hidden" name="id" value="<?= $id ?>"><button type="submit" class="tf-btn pri">✋ Pegar para mim</button></form><?php endif; ?>
          <?php if ((string)$t['status'] === 'A_FAZER') echo $statusForm('FAZENDO', '▶ Começar', 'pri'); ?>
          <?php if ((string)$t['status'] === 'FAZENDO') echo $statusForm('A_FAZER', '⏸ Voltar para "A fazer"'); ?>
          <?php if ((empty($t['exige_foto']) || $hasPhoto) && $pendItens === 0) echo $statusForm('CONCLUIDA', '✓ Concluir', 'ok'); ?>
          <?php if ($pendItens > 0): ?><a class="tf-btn" href="#checklist" data-ck-falta title="Marque todos os itens para concluir">☑ Falta<?= $pendItens > 1 ? 'm ' . $pendItens . ' itens' : ' 1 item' ?> do checklist</a><?php endif; ?>
          <?php if ($can['edit']): ?><button type="button" class="tf-btn" onclick="tfOpen('tf-task-modal')">✏️ Alterar</button><?php endif; ?>
          <?php if ($can['cancel']) echo $statusForm('CANCELADA', 'Cancelar tarefa', 'red', 'Cancelar esta tarefa? Ela fica no histórico como cancelada.'); ?>
        <?php elseif ($can['reopen']): ?>
          <?= $statusForm('A_FAZER', '↩ Reabrir tarefa', '', 'Reabrir esta tarefa?') ?>
        <?php endif; ?>
      </div>
    </div>
    <?php if ($itens): $feitos = count(array_filter($itens, static fn($i) => !empty($i['feito']))); $pode = $open && $can['work']; ?>
    <div class="tf-card" id="checklist" data-pend="<?= $pendItens ?>">
      <h2>Checklist <span class="n" data-ck-count><?= $feitos ?>/<?= count($itens) ?></span></h2>
      <div class="tf-bar"><i data-ck-bar style="width:<?= (int)round($feitos * 100 / max(1, count($itens))) ?>%"></i></div>
      <ul class="tf-ck">
        <?php foreach ($itens as $i): $done = !empty($i['feito']); $needPhoto = !empty($i['exige_foto']) && empty($i['arquivo']); ?>
          <li class="<?= $done ? 'done' : '' ?>" data-item="<?= (int)$i['id'] ?>">
            <form method="post" enctype="multipart/form-data" class="tf-ckf"<?= $pode && !$needPhoto ? ' data-ajax="1"' : '' ?>>
              <?= tf_csrf_field() ?><input type="hidden" name="action" value="item"><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="item" value="<?= (int)$i['id'] ?>"><input type="hidden" name="feito" value="<?= $done ? '0' : '1' ?>">
              <?php if (!$pode): ?>
                <span class="tf-ckb" style="cursor:default"><?= $done ? '✓' : '' ?></span>
              <?php elseif ($needPhoto): ?>
                <label class="tf-ckb cam" title="Tirar a foto e marcar">📷<input type="file" name="foto" accept="image/jpeg,image/png,image/webp" capture="environment" onchange="if(this.files.length){this.closest('li').classList.add('busy');this.form.submit();}"></label>
              <?php else: ?>
                <button type="submit" class="tf-ckb" title="<?= $done ? 'Desmarcar' : 'Marcar como feito' ?>">✓</button>
              <?php endif; ?>
              <div class="tx"><?= tf_h($i['texto']) ?>
                <small data-ck-who><?php if ($done): ?>✓ <?= tf_h(tf_user_name($pdo, $cid, (int)$i['feito_por'])) ?> · <?= tf_h(date('d/m H:i', strtotime((string)$i['feito_em']))) ?><?php elseif (!empty($i['exige_foto'])): ?><span class="need">📷 exige foto<?= $needPhoto ? ' — toque na câmera' : '' ?></span><?php endif; ?></small>
              </div>
              <?php if (!empty($i['arquivo'])): ?><a class="ph" href="tarefa_arquivo.php?f=<?= rawurlencode((string)$i['arquivo']) ?>" target="_blank" rel="noopener"><img src="tarefa_arquivo.php?f=<?= rawurlencode((string)$i['arquivo']) ?>" alt="Foto do item" loading="lazy"></a><?php endif; ?>
            </form>
          </li>
        <?php endforeach; ?>
      </ul>
      <?php if ($pode): ?><div class="tf-msg ok" data-ck-done style="margin:10px 0 0;display:flex;gap:10px;align-items:center;justify-content:space-between;flex-wrap:wrap"<?= $pendItens === 0 ? '' : ' hidden' ?>><span>Checklist completo! 🎉</span><?= (empty($t['exige_foto']) || $hasPhoto) ? $statusForm('CONCLUIDA', '✓ Concluir a tarefa', 'ok') : '<a class="tf-btn" href="#comentar">📷 Enviar a foto da tarefa</a>' ?></div><?php endif; ?>
    </div>
    <?php endif; ?>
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
        <?php if ($open && $pendItens === 0): ?><label class="ck"><input type="checkbox" name="concluir" value="1"<?= (!empty($t['exige_foto']) && !$hasPhoto) ? ' checked' : '' ?>> Concluir a tarefa ao enviar</label><?php endif; ?>
        <div><button type="submit" class="tf-btn pri">Enviar</button></div>
      </form>
    <?php endif; ?>
  </div>
</div>
<?php
if ($can['edit'] ?? false) tf_task_modal($pdo, $cid, $uid, $gestor, $t, $self);
?>
<script>
(function(){
  const box=document.getElementById('checklist');if(!box)return;
  const csrf=<?= json_encode(tf_csrf()) ?>;
  box.addEventListener('submit',async e=>{
    const f=e.target;if(!f.matches('.tf-ckf[data-ajax]'))return;
    e.preventDefault();e.stopImmediatePropagation();
    const li=f.closest('li'),fd=new FormData(f);li.classList.add('busy');
    try{
      const r=await fetch('tarefas_api.php',{method:'POST',body:fd,headers:{'X-CSRF':csrf},credentials:'same-origin'});
      const j=await r.json().catch(()=>({ok:false,message:'Resposta inválida do servidor.'}));
      if(!j.ok)throw new Error(j.message||'Não foi possível marcar o item.');
      if(j.mudou_status||j.pendentes===0||box.dataset.pend==='0'){location.hash='checklist';location.reload();return;}
      const on=f.elements['feito'].value==='1';li.classList.toggle('done',on);f.elements['feito'].value=on?'0':'1';
      const w=li.querySelector('[data-ck-who]');if(w)w.textContent=on?'✓ agora':'';
      box.querySelector('[data-ck-count]').textContent=j.feitos+'/'+j.total;
      box.querySelector('[data-ck-bar]').style.width=Math.round(j.feitos*100/Math.max(1,j.total))+'%';
      box.dataset.pend=String(j.pendentes);
      const fl=document.querySelector('[data-ck-falta]');if(fl)fl.textContent='☑ Falta'+(j.pendentes>1?'m '+j.pendentes+' itens':' 1 item')+' do checklist';
    }catch(err){alert(err.message);}finally{li.classList.remove('busy');}
  },true);
})();
</script>
<?php
tf_end();
