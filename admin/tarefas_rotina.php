<?php
declare(strict_types=1);

// Rotinas e Tarefas: cadastro de uma rotina (nova ou alterar) e o histórico das tarefas que ela criou.
// Permissão tarefas_equipe (gestor). Mudanças valem para as próximas tarefas.
require __DIR__ . '/_bootstrap.php';
require __DIR__ . '/_chrome.php';
require __DIR__ . '/_tarefas.php';

$cid = tf_guard($pdo, ['tarefas_equipe']);
$uid = tf_user_id();
$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);

if (tf_v2_ready($pdo)) {
  tf_post_handle($id > 0 ? 'tarefas_rotina.php?id=' . $id : 'tarefas_rotinas.php', function () use ($pdo, $cid, $uid, $id) {
    if ((string)($_POST['action'] ?? '') !== 'save') throw new RuntimeException('Ação inválida.');
    $novo = tf_rot_save($pdo, $cid, $uid, $_POST, $id);
    return [$id > 0 ? 'Rotina alterada. As mudanças valem para as próximas tarefas.' : 'Rotina criada. Se hoje for um dos dias dela, a tarefa de hoje já foi criada.', 'tarefas_rotina.php?id=' . $novo];
  });
}

$r = $id > 0 ? tf_rot_get($pdo, $cid, $id) : null;
tf_start($pdo, 'rotinas', $r ? 'Rotina: ' . $r['titulo'] : ($id > 0 ? 'Rotina' : 'Nova rotina'), $r ? '' : 'Defina o que precisa ser feito, em que dias e por quem. O Nexa cria a tarefa sozinho em cada dia marcado.',
  '<a class="tf-btn" href="tarefas_rotinas.php">← Rotinas</a>');
if (!tf_v2_ready($pdo)) {
  echo '<div class="tf-msg warn">As Rotinas precisam da atualização "Rotinas e Tarefas v2" no banco. O administrador da plataforma deve aplicá-la no Atualizador do Banco.</div>';
  tf_end();
  return;
}
if ($id > 0 && !$r) {
  echo '<div class="tf-empty">Rotina não encontrada.</div>';
  tf_end();
  return;
}

$users = tf_users($pdo, $cid);
$setores = tf_setores($pdo, $cid, true);
$itens = $r ? tf_rot_itens($pdo, $cid, $id) : [];
$freq = (string)($r['frequencia'] ?? 'SEMANA');
$dias = $r ? tf_rot_dias((string)$r['dias_semana']) : [1, 2, 3, 4, 5, 6];
$diaMes = (int)($r['dia_mes'] ?? 1) ?: 1;
$modelos = tf_rot_modelos();
$hist = $r ? tf_rot_historico($pdo, $cid, $id, 30) : [];
$fmt = static fn($d) => $d ? date('d/m H:i', strtotime((string)$d)) : '';
$semana = [1 => 'seg', 2 => 'ter', 3 => 'qua', 4 => 'qui', 5 => 'sex', 6 => 'sáb', 7 => 'dom'];
?>
<div class="tf-det" style="grid-template-columns:minmax(0,1.25fr) minmax(300px,1fr)">
  <form method="post" class="tf-card" id="tf-rot-form">
    <?= tf_csrf_field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= $id ?>">
    <?php if (!$r): ?>
      <label class="f" style="margin-bottom:12px!important">Começar de um modelo (opcional)
        <select id="tf-modelo"><option value="">— Em branco —</option><?php foreach ($modelos as $k => $m): ?><option value="<?= tf_h($k) ?>"><?= tf_h($m['titulo']) ?></option><?php endforeach; ?></select>
      </label>
    <?php elseif (!(int)$r['ativo']): ?>
      <div class="tf-msg warn">Esta rotina está pausada: nenhuma tarefa nova é criada. Reative na lista de Rotinas.</div>
    <?php endif; ?>
    <div class="tf-grid">
      <label class="f s2">Nome da rotina *<input type="text" name="titulo" maxlength="160" required value="<?= tf_h($r['titulo'] ?? '') ?>" placeholder="Ex.: Abertura da loja"></label>
      <label class="f s2">Instruções (opcional)<textarea name="descricao" maxlength="5000" rows="2" placeholder="Como fazer, onde ficam as coisas, observações…"><?= tf_h($r['descricao'] ?? '') ?></textarea></label>
      <label class="f">Responsável
        <select name="responsavel_id"><option value="0">— Ninguém (fica para o setor) —</option>
          <?php foreach ($users as $u => $nome): ?><option value="<?= (int)$u ?>"<?= (int)($r['responsavel_id'] ?? 0) === $u ? ' selected' : '' ?>><?= tf_h($nome) ?></option><?php endforeach; ?>
        </select></label>
      <label class="f">Setor
        <select name="setor_id"><option value="0">— Sem setor —</option>
          <?php foreach ($setores as $sid => $s): ?><option value="<?= (int)$sid ?>"<?= (int)($r['setor_id'] ?? 0) === $sid ? ' selected' : '' ?>><?= tf_h($s['nome']) ?></option><?php endforeach; ?>
        </select></label>
      <div class="s2">
        <div class="tf-days" style="margin-bottom:8px">
          <label><input type="radio" name="frequencia" value="SEMANA"<?= $freq !== 'MENSAL' ? ' checked' : '' ?>> Em dias da semana</label>
          <label><input type="radio" name="frequencia" value="MENSAL"<?= $freq === 'MENSAL' ? ' checked' : '' ?>> Uma vez por mês</label>
        </div>
        <div data-freq="SEMANA">
          <div class="tf-days">
            <?php foreach (tf_rot_dias_semana() as $n => $lb): ?><label><input type="checkbox" name="dias[]" value="<?= $n ?>"<?= in_array($n, $dias, true) ? ' checked' : '' ?>> <?= tf_h($lb) ?></label><?php endforeach; ?>
          </div>
          <div style="display:flex;gap:6px;flex-wrap:wrap;margin-top:6px">
            <button type="button" class="tf-btn sm" data-dias="1,2,3,4,5,6,7">Todos os dias</button>
            <button type="button" class="tf-btn sm" data-dias="1,2,3,4,5,6">Seg a Sáb</button>
            <button type="button" class="tf-btn sm" data-dias="1,2,3,4,5">Seg a Sex</button>
          </div>
        </div>
        <label class="f" data-freq="MENSAL" style="max-width:260px">Dia do mês
          <select name="dia_mes"><?php for ($d = 1; $d <= 31; $d++): ?><option value="<?= $d ?>"<?= $d === $diaMes ? ' selected' : '' ?>><?= $d === 31 ? 'Último dia do mês' : 'Dia ' . $d ?></option><?php endfor; ?></select>
          <span class="tf-hint" style="font-weight:600">Dia 29 ou 30 em mês mais curto = último dia do mês.</span>
        </label>
      </div>
      <label class="f">Fazer até (hora, opcional)<input type="time" name="hora_limite" value="<?= tf_h(!empty($r['hora_limite']) ? substr((string)$r['hora_limite'], 0, 5) : '') ?>"></label>
      <label class="f">Prioridade
        <select name="prioridade"><?php $pr = (string)($r['prioridade'] ?? 'NORMAL'); foreach (tf_prioridades() as $code => [$lb]): ?><option value="<?= tf_h($code) ?>"<?= $code === $pr ? ' selected' : '' ?>><?= tf_h($lb) ?></option><?php endforeach; ?></select></label>
      <label class="f">Começa em<input type="date" name="data_inicio" value="<?= tf_h($r['data_inicio'] ?? date('Y-m-d')) ?>"></label>
      <label class="f">Termina em (opcional)<input type="date" name="data_fim" value="<?= tf_h($r['data_fim'] ?? '') ?>"></label>
      <div class="s2"><label class="ck"><input type="checkbox" name="exige_foto" value="1"<?= !empty($r['exige_foto']) ? ' checked' : '' ?>> Exigir uma foto para concluir a tarefa (além das fotos dos itens)</label></div>
    </div>
    <h2 style="margin-top:16px">Checklist</h2>
    <p class="tf-sub">Os passos que a pessoa vai marcar. Marque "📷 foto" nos itens que precisam de comprovação. Arraste ⋮⋮ para mudar a ordem; Enter cria o próximo item.</p>
    <ul class="tf-items" id="tf-items">
      <?php $n = 0; foreach ($itens as $i): ?>
        <li draggable="true"><span class="h" title="Arraste para mudar a ordem">⋮⋮</span><input type="text" name="item_texto[<?= $n ?>]" maxlength="200" value="<?= tf_h($i['texto']) ?>"><label class="ck"><input type="checkbox" name="item_foto[<?= $n ?>]" value="1"<?= !empty($i['exige_foto']) ? ' checked' : '' ?>> 📷 foto</label><button type="button" class="tf-btn sm red" data-rm title="Remover">×</button></li>
      <?php $n++; endforeach; ?>
    </ul>
    <button type="button" class="tf-btn sm" id="tf-add" style="margin-top:8px">+ Adicionar item</button>
    <div class="tf-actions" style="margin-top:16px;justify-content:flex-end">
      <a class="tf-btn" href="tarefas_rotinas.php">Cancelar</a>
      <button type="submit" class="tf-btn pri"><?= $r ? 'Salvar alterações' : 'Criar rotina' ?></button>
    </div>
  </form>
  <div class="tf-card">
    <?php if (!$r): ?>
      <h2>Dicas</h2>
      <ul class="tf-sub" style="padding-left:18px;margin:0;display:grid;gap:6px">
        <li>Passe a rotina para um <b>setor</b> quando qualquer pessoa dele puder fazer (quem começar fica como responsável naquele dia).</li>
        <li>Use a <b>hora limite</b> para o que tem horário (ex.: abertura até 08:30). Depois da hora, a tarefa aparece como atrasada.</li>
        <li>Peça <b>foto</b> só onde a comprovação importa (fachada aberta, banheiro limpo, alarme ligado).</li>
        <li>Se o dia passar sem a tarefa ser concluída, ela fica como <b>Não feita</b> e conta no resumo da pessoa.</li>
      </ul>
    <?php else: ?>
      <h2>Últimos 30 dias <span class="n"><?= count($hist) ?></span></h2>
      <p class="tf-sub"><?= tf_h(tf_rot_quando($r)) ?><?php $prox = (int)$r['ativo'] ? tf_rot_proxima($r, date('Y-m-d', strtotime('+1 day'))) : null; ?><?= $prox ? ' · próxima: ' . tf_h(date('d/m', strtotime($prox))) : '' ?></p>
      <?php if (!$hist): ?><div class="tf-empty">Ainda não há tarefas desta rotina.</div><?php else: ?>
      <table class="tf-table">
        <thead><tr><th>Dia</th><th>Situação</th><th>Quem</th><th class="num">Checklist</th></tr></thead>
        <tbody>
          <?php foreach ($hist as $h): $hs = (string)$h['status']; $ts = strtotime((string)$h['data_ref']); ?>
            <tr>
              <td><a href="tarefa.php?id=<?= (int)$h['id'] ?>"><?= tf_h($semana[(int)date('N', $ts)] . ' ' . date('d/m', $ts)) ?></a></td>
              <td><?= tf_status_badge($hs, ['origem' => 'ROTINA', 'cancelada_por' => $h['cancelada_por']]) ?>
                <?php if ($hs === 'CONCLUIDA'): ?><div class="tf-hint"><?= tf_h($fmt($h['concluida_em'])) ?><?= strtotime((string)$h['concluida_em']) > strtotime((string)$h['prazo']) ? ' · <span style="color:#dc2626;font-weight:800">atrasada</span>' : '' ?></div>
                <?php elseif (in_array($hs, ['A_FAZER', 'FAZENDO'], true) && strtotime((string)$h['prazo']) < time()): ?><div class="tf-hint" style="color:#dc2626;font-weight:800">passou da hora</div><?php endif; ?>
              </td>
              <td><?= tf_h(tf_user_name($pdo, $cid, (int)($h['concluida_por'] ?: $h['responsavel_id']))) ?></td>
              <td class="num"><?= (int)$h['n_itens'] > 0 ? (int)$h['n_feitos'] . '/' . (int)$h['n_itens'] : '—' ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
      <?php endif; ?>
    <?php endif; ?>
  </div>
</div>
<script>
(function(){
  const form=document.getElementById('tf-rot-form');if(!form)return;
  const list=document.getElementById('tf-items'),modelos=<?= json_encode($modelos, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
  let seq=<?= max(1, count($itens)) + 100 ?>;
  const row=(txt,foto)=>{const li=document.createElement('li');li.draggable=true;const i=seq++;
    li.innerHTML='<span class="h" title="Arraste para mudar a ordem">⋮⋮</span><input type="text" maxlength="200"><label class="ck"><input type="checkbox" value="1"> 📷 foto</label><button type="button" class="tf-btn sm red" data-rm title="Remover">×</button>';
    const t=li.querySelector('input[type=text]'),c=li.querySelector('input[type=checkbox]');t.name='item_texto['+i+']';c.name='item_foto['+i+']';t.value=txt||'';c.checked=!!foto;return li;};
  const add=(txt,foto,after)=>{const li=row(txt,foto);if(after)after.after(li);else list.appendChild(li);return li;};
  document.getElementById('tf-add').addEventListener('click',()=>add('',false).querySelector('input').focus());
  list.addEventListener('click',e=>{const b=e.target.closest('[data-rm]');if(b)b.closest('li').remove();});
  list.addEventListener('keydown',e=>{if(e.key==='Enter'&&e.target.matches('input[type=text]')){e.preventDefault();add('',false,e.target.closest('li')).querySelector('input').focus();}});
  if(!list.children.length)add('',false);
  // Arrastar para reordenar
  let drag=null;
  list.addEventListener('dragstart',e=>{drag=e.target.closest('li');if(drag)drag.classList.add('drag');});
  list.addEventListener('dragend',()=>{if(drag)drag.classList.remove('drag');drag=null;});
  list.addEventListener('dragover',e=>{if(!drag)return;e.preventDefault();const li=e.target.closest('li');if(!li||li===drag)return;const r=li.getBoundingClientRect();(e.clientY<r.top+r.height/2)?li.before(drag):li.after(drag);});
  // Frequência
  const freq=()=>{const v=form.querySelector('input[name=frequencia]:checked').value;form.querySelectorAll('[data-freq]').forEach(el=>el.hidden=el.dataset.freq!==v);};
  form.querySelectorAll('input[name=frequencia]').forEach(r=>r.addEventListener('change',freq));freq();
  const setDias=csv=>{const d=csv.split(',');form.querySelectorAll('input[name="dias[]"]').forEach(c=>c.checked=d.includes(c.value));};
  form.querySelectorAll('[data-dias]').forEach(b=>b.addEventListener('click',()=>setDias(b.dataset.dias)));
  // Modelo
  const sel=document.getElementById('tf-modelo');
  if(sel)sel.addEventListener('change',()=>{const m=modelos[sel.value];if(!m)return;
    const has=[...list.querySelectorAll('input[type=text]')].some(i=>i.value.trim())||form.titulo.value.trim();
    if(has&&!confirm('Trocar o que já foi preenchido pelo modelo "'+m.titulo+'"?')){sel.value='';return;}
    form.titulo.value=m.titulo;form.descricao.value=m.descricao||'';form.prioridade.value=m.prioridade||'NORMAL';form.hora_limite.value=m.hora||'';
    form.querySelector('input[name=frequencia][value='+(m.frequencia==='MENSAL'?'MENSAL':'SEMANA')+']').checked=true;freq();
    if(m.dias)setDias(m.dias.join(','));if(m.dia_mes)form.dia_mes.value=String(m.dia_mes);
    list.innerHTML='';(m.itens||[]).forEach(it=>add(it[0],it[1]));if(!list.children.length)add('',false);
  });
  form.addEventListener('submit',e=>{if(form.responsavel_id.value==='0'&&form.setor_id.value==='0'){e.preventDefault();e.stopImmediatePropagation();alert('Escolha o responsável ou o setor da rotina.');}},true);
})();
</script>
<?php
tf_end();
