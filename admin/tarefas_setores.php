<?php
declare(strict_types=1);

// Rotinas e Tarefas: Setores (ex.: Caixa, Estoque, Cozinha) com os usuários de cada um.
// Tarefa passada para o setor aparece para todos do setor; quem começar "pega" a tarefa.
// Setor só inativa (não exclui), para não perder o histórico das tarefas.
require __DIR__ . '/_bootstrap.php';
require __DIR__ . '/_chrome.php';
require __DIR__ . '/_tarefas.php';

$cid = tf_guard($pdo, ['tarefas_equipe']);

if (tf_ready($pdo)) {
  tf_post_handle('tarefas_setores.php', function () use ($pdo, $cid) {
    $id = (int)($_POST['id'] ?? 0);
    $membros = is_array($_POST['membros'] ?? null) ? $_POST['membros'] : [];
    tf_setor_save($pdo, $cid, $id, (string)($_POST['nome'] ?? ''), (string)($_POST['cor'] ?? ''), !empty($_POST['ativo']), $membros);
    return $id > 0 ? 'Setor alterado.' : 'Setor cadastrado.';
  });
}

tf_start($pdo, 'setores', 'Setores', 'Agrupe as pessoas por área (Caixa, Estoque, Cozinha…). Uma tarefa passada para o setor aparece para todos dele; quem começar fica como responsável.',
  '<button type="button" class="tf-btn pri" onclick="tfSetor(0)">+ Novo setor</button>');

$users = tf_users($pdo, $cid);
$setores = tf_setores($pdo, $cid, false);
$cnt = [];
$st = $pdo->prepare("SELECT setor_id, COUNT(*) n FROM rt_tarefas WHERE company_id = ? AND status IN ('A_FAZER','FAZENDO') AND setor_id IS NOT NULL GROUP BY setor_id");
$st->execute([$cid]);
foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) $cnt[(int)$r['setor_id']] = (int)$r['n'];
$js = [];
?>
<div class="tf-card">
  <?php if (!$setores): ?>
    <div class="tf-empty">Nenhum setor cadastrado. Use "+ Novo setor" — por exemplo: Caixa, Estoque, Cozinha, Entregas, Escritório.</div>
  <?php else: ?>
  <table class="tf-table cards">
    <thead><tr><th>Setor</th><th>Pessoas</th><th class="num">Tarefas abertas</th><th>Situação</th><th></th></tr></thead>
    <tbody>
      <?php foreach ($setores as $sid => $s): $js[$sid] = ['id' => (int)$sid, 'nome' => $s['nome'], 'cor' => tf_cor((string)$s['cor']), 'ativo' => (int)$s['ativo'], 'membros' => $s['membros']]; ?>
        <tr class="<?= (int)$s['ativo'] ? '' : 'off' ?>">
          <td data-l="Setor"><span class="tf-setor" style="--c:<?= tf_h(tf_cor((string)$s['cor'])) ?>;font-size:13.5px"><i></i><?= tf_h($s['nome']) ?></span></td>
          <td data-l="Pessoas"><?= $s['membros'] ? tf_h(implode(', ', array_map(static fn($u) => $users[$u] ?? ('Usuário ' . $u), $s['membros']))) : '<span class="tf-hint">Ninguém ainda</span>' ?></td>
          <td class="num" data-l="Tarefas abertas"><?= (int)($cnt[$sid] ?? 0) ?></td>
          <td data-l="Situação"><?= (int)$s['ativo'] ? '<span class="tf-badge g">Ativo</span>' : '<span class="tf-badge n">Inativo</span>' ?></td>
          <td class="act"><button type="button" class="tf-btn sm" onclick="tfSetor(<?= (int)$sid ?>)">Alterar</button></td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>
<dialog class="tf-modal" id="tf-setor-modal">
  <form method="post">
    <?= tf_csrf_field() ?><input type="hidden" name="id" value="0">
    <div class="tf-mh"><h3 data-title>Novo setor</h3><button type="button" class="tf-x" onclick="this.closest('dialog').close()" aria-label="Fechar">×</button></div>
    <div class="tf-mb">
      <div class="tf-grid">
        <label class="f">Nome do setor *<input type="text" name="nome" maxlength="80" required placeholder="Ex.: Caixa"></label>
        <label class="f">Cor<input type="color" name="cor" value="#2563eb" style="width:60px;min-height:38px;padding:2px;border:1px solid #cbd5e1;border-radius:10px"></label>
        <div class="f s2"><b style="font-size:12px;color:#334155">Pessoas do setor</b>
          <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(200px,1fr));gap:6px;margin-top:6px;max-height:260px;overflow:auto;border:1px solid #e2e8f0;border-radius:10px;padding:8px">
            <?php foreach ($users as $u => $nome): ?><label class="ck"><input type="checkbox" name="membros[]" value="<?= (int)$u ?>"> <?= tf_h($nome) ?></label><?php endforeach; ?>
            <?php if (!$users): ?><span class="tf-hint">Nenhum usuário ativo.</span><?php endif; ?>
          </div>
        </div>
        <label class="ck s2"><input type="checkbox" name="ativo" value="1" checked> Setor ativo (desmarque para inativar; as tarefas antigas continuam no histórico)</label>
      </div>
    </div>
    <div class="tf-mf"><button type="button" class="tf-btn" onclick="this.closest('dialog').close()">Cancelar</button><button type="submit" class="tf-btn pri">Salvar setor</button></div>
  </form>
</dialog>
<script>
(function(){
  const data=<?= json_encode((object)$js, JSON_UNESCAPED_UNICODE) ?>;
  window.tfSetor=function(id){
    const d=document.getElementById('tf-setor-modal'),f=d.querySelector('form'),s=data[id]||{id:0,nome:'',cor:'#2563eb',ativo:1,membros:[]};
    const el=f.elements;el['id'].value=s.id;el['nome'].value=s.nome;el['cor'].value=s.cor;el['ativo'].checked=!!s.ativo;
    d.querySelector('[data-title]').textContent=s.id?'Alterar setor':'Novo setor';
    f.querySelectorAll('input[name="membros[]"]').forEach(c=>{c.checked=s.membros.indexOf(parseInt(c.value,10))>=0;});
    tfOpen('tf-setor-modal');
  };
})();
</script>
<?php
tf_end();
