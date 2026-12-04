<?php
/**
 * Nexa Próspero - CRM: Kanban das oportunidades, no mesmo formato do Kanban Delivery
 * da Consulta de Pedidos (admin/_pedidos_kanban.php): janela por cima da lista de
 * Atendimentos, uma coluna por status do CRM, cartões compactos com os detalhes ao
 * passar o mouse, arrastar = mudar o status (POST em crm_kanban.php, com histórico),
 * período, atualização a cada 30 s e botões Visualizar/Tramitar/Editar em cada cartão.
 * Dados em crm_kanban.php?ajax=1 (só leitura). Precisa de $pdo, $cid, $statusRows e $users.
 */
$ckbColumns = [];
foreach ($statusRows as $ckbS) $ckbColumns[] = ['id' => (int)$ckbS['id'], 'label' => (string)$ckbS['name'], 'color' => crm_clean_color((string)($ckbS['color'] ?? '#2563EB'))];
$ckbUsers = [];
foreach ($users as $ckbU) $ckbUsers[] = ['id' => (int)$ckbU['id'], 'name' => (string)$ckbU['name']];
?>
<style>
.ckb-modal{position:fixed;inset:0;z-index:2000;display:none;background:rgba(15,23,42,.55);padding:10px}
.ckb-modal.open{display:flex}
.ckb-box{flex:1;display:flex;flex-direction:column;min-width:0;background:#f1f5f9;border-radius:18px;overflow:hidden;box-shadow:0 30px 80px rgba(2,6,23,.4)}
.ckb-head{display:flex;flex-direction:column;gap:6px;padding:8px 14px 10px;background:#fff;border-bottom:1px solid #e2e8f0}
.ckb-row1,.ckb-row2{display:flex;align-items:center;gap:10px}
.ckb-row1{justify-content:space-between;min-height:34px}
.ckb-row2{flex-wrap:wrap}
.ckb-head h2{margin:0;font-size:18px;color:var(--admin-primary,#0b1f5b);letter-spacing:-.02em;white-space:nowrap}
.ckb-head .ckb-sp{flex:1}
#crmKbModal .ckb-head input,#crmKbModal .ckb-head select{height:34px!important;min-height:34px!important;margin:0!important;border:1px solid #cbd5e1!important;border-radius:10px!important;padding:0 10px!important;font-size:13px!important;width:auto!important;flex:0 0 auto!important;box-shadow:none!important;background:#fff}
#crmKbModal .ckb-head input[type=search]{width:260px!important}
#crmKbModal .ckb-brand{flex:0 0 auto;width:132px;height:46px;display:flex;align-items:center;justify-content:center;border:1px solid #dbe4f0;border-radius:12px;background:#fff;padding:1px 4px;box-shadow:0 8px 20px rgba(11,31,91,.08)}
#crmKbModal .ckb-logo{display:block;width:100%;height:100%;object-fit:contain}
.ckb-period{display:flex;align-items:center;gap:5px;padding:3px 5px;border:1px solid #e2e8f0;border-radius:12px;background:#f8fafc}
.ckb-period.on{border-color:#93c5fd;background:#eff6ff}
.ckb-period span{font-size:12px;color:#64748b;font-weight:700}
#crmKbModal .ckb-period input[type=date]{width:138px!important;padding:0 6px!important}
.ckb-period button{height:30px;min-height:30px;padding:0 9px;font-size:12px}
.ckb-doneopt{margin:0;font-size:12px;font-weight:800;color:#475569;display:flex;align-items:center;gap:6px}
.ckb-doneopt.off{display:none}
.ckb-warn{grid-column:1/-1;background:#fff7ed;border:1px solid #fed7aa;color:#9a3412;border-radius:10px;padding:6px 10px;font-size:12px;font-weight:700}
.ckb-head .ckb-upd{font-size:12px;color:#64748b;white-space:nowrap}
.ckb-head button{height:34px;min-height:34px;border:1px solid #cbd5e1;border-radius:10px;background:#fff;padding:0 12px;font-weight:800;font-size:13px;cursor:pointer;color:#0f172a}
.ckb-head .ckb-close{width:34px;padding:0;font-size:20px;line-height:1}
.ckb-board{flex:1;display:grid;grid-auto-flow:column;grid-auto-columns:minmax(185px,1fr);gap:8px;padding:10px;min-height:0;overflow-x:auto}
.ckb-col{display:flex;flex-direction:column;min-height:0;background:#e9eef5;border-radius:14px;border-top:4px solid var(--c)}
.ckb-col.drop{background:#dbeafe;outline:2px dashed var(--c);outline-offset:-3px}
.ckb-colhead{display:flex;align-items:baseline;justify-content:space-between;gap:6px;padding:8px 10px 6px}
.ckb-colhead b{font-size:13px;color:#0f172a;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.ckb-colhead span{font-size:11px;font-weight:800;color:#fff;background:var(--c);border-radius:999px;padding:1px 7px}
.ckb-colsum{padding:0 10px 6px;font-size:11px;color:#64748b;font-weight:700;min-height:14px}
.ckb-colsum .late{color:#dc2626}
.ckb-list{flex:1;overflow-y:auto;padding:0 6px 8px;display:flex;flex-direction:column;gap:5px}
.ckb-card{position:relative;background:#fff;border:1px solid #dbe4f0;border-left:4px solid var(--c);border-radius:9px;padding:5px 7px;cursor:grab;font-size:12px;line-height:1.25;box-shadow:0 1px 3px rgba(2,6,23,.06)}
.ckb-card:hover{border-color:#94a3b8;box-shadow:0 4px 12px rgba(2,6,23,.12)}
.ckb-card.dragging{opacity:.45}
.ckb-card.saving{opacity:.6;pointer-events:none}
.ckb-card.done{background:#f8fafc}
.ckb-card.done .ckb-name{color:#64748b}
.ckb-top{display:flex;align-items:center;justify-content:space-between;gap:6px}
.ckb-no{font-size:14px;font-weight:950;color:#0b1f5b;text-decoration:none;letter-spacing:-.02em}
.ckb-no:hover{text-decoration:underline}
.ckb-next{font-size:10.5px;font-weight:850;color:#475569;white-space:nowrap}
.ckb-next.today{color:#c2410c}.ckb-next.late{color:#dc2626}
.ckb-name{font-weight:800;color:#0f172a;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;margin-top:1px}
.ckb-req{font-size:11px;color:#64748b;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.ckb-bottom{display:flex;align-items:center;justify-content:space-between;gap:4px;margin-top:3px;min-height:20px}
.ckb-chips{display:flex;gap:3px;min-width:0;overflow:hidden}
.ckb-temp{display:inline-block;font-size:10.5px;font-weight:850;border-radius:6px;padding:1px 6px;white-space:nowrap;color:var(--t);background:color-mix(in srgb,var(--t) 14%,#fff)}
.ckb-done{display:inline-block;font-size:10.5px;font-weight:850;border-radius:6px;padding:1px 6px;white-space:nowrap;color:#166534;background:#dcfce7}
.ckb-btns{display:flex;gap:3px;flex:0 0 auto}
.ckb-btn{width:24px;height:22px;display:inline-flex;align-items:center;justify-content:center;border:1px solid #d5e0f0;border-radius:6px;background:#fff;color:#1e40af;text-decoration:none;cursor:pointer}
.ckb-btn:hover{background:#dce9fe;border-color:#93b4ec}
.ckb-btn svg{width:14px;height:14px;fill:none;stroke:currentColor;stroke-width:1.8;stroke-linecap:round;stroke-linejoin:round}
.ckb-btn.tr{color:#047857;border-color:#b7e1d9}.ckb-btn.tr:hover{background:#d9f3ee}
.ckb-btn.ed{color:#0f766e;border-color:#b7e1d9}.ckb-btn.ed:hover{background:#d9f3ee;border-color:#7cc9bb}
.ckb-empty{font-size:12px;color:#94a3b8;text-align:center;padding:14px 4px}
.ckb-tip{position:fixed;z-index:2100;width:300px;max-height:70vh;overflow:auto;background:#0f172a;color:#e2e8f0;border-radius:12px;padding:10px 12px;font-size:12px;line-height:1.4;box-shadow:0 18px 40px rgba(2,6,23,.45);pointer-events:none;display:none}
.ckb-tip b{color:#fff}
.ckb-tip .t-h{font-size:14px;margin-bottom:4px}
.ckb-tip .t-s{color:#94a3b8;font-size:11px;text-transform:uppercase;letter-spacing:.04em;margin-top:8px}
.ckb-tip .t-l{display:flex;justify-content:space-between;gap:8px;padding:2px 0;border-bottom:1px dashed #334155}
.ckb-tip .t-l span:first-child{color:#94a3b8}
.ckb-toast{position:fixed;z-index:2200;left:50%;bottom:22px;transform:translateX(-50%);max-width:min(560px,92vw);background:#0f172a;color:#fff;border-radius:12px;padding:10px 14px;font-size:13px;font-weight:700;box-shadow:0 14px 34px rgba(2,6,23,.35);display:none}
.ckb-toast.err{background:#b91c1c}
.ckb-msg{grid-column:1/-1;background:#fff;border-radius:14px;padding:30px;text-align:center;color:#64748b}
@media(max-width:1000px){#crmKbModal .ckb-head input[type=search]{width:170px!important}}
@media(max-width:650px){.ckb-board{grid-auto-columns:82vw}.ckb-period{flex-wrap:wrap}}
/* Impressão do Kanban aberto: só as colunas, em grade de 5, cartões pequenos e sem botões. */
@media print{
body.crm-kb-on .crm-wrap>*:not(#crmKbModal):not(.ntp-head):not(.ntp-foot){display:none!important}
body.crm-kb-on #crmKbModal{position:static!important;display:block!important;background:none!important;padding:0!important}
body.crm-kb-on .ckb-box{display:block;background:none;border-radius:0;box-shadow:none!important;overflow:visible}
body.crm-kb-on .ckb-head,body.crm-kb-on .ckb-btns,.ckb-tip,.ckb-toast{display:none!important}
body.crm-kb-on .ckb-board{display:grid!important;grid-auto-flow:row!important;grid-template-columns:repeat(5,minmax(0,1fr))!important;gap:5px;overflow:visible!important;padding:0!important}
body.crm-kb-on .ckb-col{border-radius:4px;border-top-width:2px;background:#f3f4f6;break-inside:avoid}
body.crm-kb-on .ckb-colhead{padding:2px 5px}body.crm-kb-on .ckb-colhead b{font-size:8pt}body.crm-kb-on .ckb-colsum{padding:0 5px 2px;font-size:7pt}
body.crm-kb-on .ckb-list{overflow:visible;padding:0 3px 3px;gap:3px}
body.crm-kb-on .ckb-card{padding:2px 4px;border-radius:3px;break-inside:avoid}
body.crm-kb-on .ckb-card *{font-size:7pt!important;line-height:1.25}
}
</style>

<div class="ckb-modal" id="crmKbModal" role="dialog" aria-modal="true" aria-labelledby="crmKbTitle">
  <div class="ckb-box">
    <div class="ckb-head">
      <div class="ckb-row1">
        <h2 id="crmKbTitle">▥ Kanban de oportunidades</h2>
        <span class="ckb-brand"><img class="ckb-logo" src="/assets/logo-nexa-v6-1.png" alt="Nexa Próspero"></span>
      </div>
      <div class="ckb-row2">
        <input type="search" id="ckbSearch" placeholder="🔍 Nº, nome, telefone ou solicitação" autocomplete="off">
        <select id="ckbResp" aria-label="Responsável" title="Responsável"><option value="0">Todos os responsáveis</option><?php foreach ($ckbUsers as $ckbU): ?><option value="<?= (int)$ckbU['id'] ?>"><?= crm_e($ckbU['name']) ?></option><?php endforeach; ?></select>
        <div class="ckb-period" title="Com um período escolhido, as colunas mostram só os atendimentos desse período (pendentes e concluídos)">
          <select id="ckbTipo" aria-label="Tipo de data"><option value="proximo">Próximo contato</option><option value="atendimento">Data do atendimento</option></select>
          <input type="date" id="ckbDe" aria-label="De"><span>até</span><input type="date" id="ckbAte" aria-label="Até">
          <button type="button" data-ckb-preset="0">Hoje</button><button type="button" data-ckb-preset="1">Amanhã</button>
          <button type="button" id="ckbLimparDatas" title="Tirar o período" aria-label="Tirar o período">✕</button>
        </div>
        <label class="ckb-doneopt" id="ckbDoneOpt">Concluídos
          <select id="ckbDias"><option value="0">Não mostrar</option><option value="7">7 dias</option><option value="30">30 dias</option><option value="90">90 dias</option></select>
        </label>
        <span class="ckb-sp"></span>
        <span class="ckb-upd" id="ckbUpd"></span>
        <button type="button" id="ckbPrint" title="Imprimir o Kanban">🖨</button>
        <button type="button" id="ckbRefresh" title="Atualizar agora">↻ Atualizar</button>
        <button type="button" class="ckb-close" id="ckbClose" aria-label="Fechar">×</button>
      </div>
    </div>
    <div class="ckb-board" id="ckbBoard"></div>
  </div>
</div>
<div class="ckb-tip" id="ckbTip"></div>
<div class="ckb-toast" id="ckbToast"></div>

<script>
(function(){
  var COLS = <?= json_encode($ckbColumns, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
  var CSRF = <?= json_encode(crm_csrf_token()) ?>;
  var SVG = {
    ver: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>',
    tr: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg>',
    ed: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z"/></svg>'
  };
  var modal = document.getElementById('crmKbModal'), board = document.getElementById('ckbBoard');
  var openBtn = document.getElementById('crmKbOpen');
  if (!modal || !openBtn) return;
  var tip = document.getElementById('ckbTip'), toastEl = document.getElementById('ckbToast');
  var search = document.getElementById('ckbSearch'), respSel = document.getElementById('ckbResp'), diasSel = document.getElementById('ckbDias'), upd = document.getElementById('ckbUpd');
  var tipoSel = document.getElementById('ckbTipo'), deIn = document.getElementById('ckbDe'), ateIn = document.getElementById('ckbAte');
  var periodBox = modal.querySelector('.ckb-period'), doneOpt = document.getElementById('ckbDoneOpt');
  var data = [], lastResp = {}, timer = null, dragging = false, loading = false, toastTimer = null, dragId = 0;
  function esc(s){ return String(s == null ? '' : s).replace(/[&<>"']/g, function(c){ return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }
  function ymd(d){ return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); }
  function hasPeriod(){ return !!(deIn.value || ateIn.value); }
  try { diasSel.value = localStorage.getItem('nexa.crmkb.dias') || '30'; } catch(e) { diasSel.value = '30'; }
  try { tipoSel.value = localStorage.getItem('nexa.crmkb.tipo') || 'proximo'; respSel.value = localStorage.getItem('nexa.crmkb.resp') || '0'; } catch(e) {}
  if (!respSel.value) respSel.value = '0';
  try { deIn.value = sessionStorage.getItem('nexa.crmkb.de') || ''; ateIn.value = sessionStorage.getItem('nexa.crmkb.ate') || ''; } catch(e) {}
  function syncPeriodUi(){
    periodBox.classList.toggle('on', hasPeriod());
    doneOpt.classList.toggle('off', hasPeriod());
    try { sessionStorage.setItem('nexa.crmkb.de', deIn.value); sessionStorage.setItem('nexa.crmkb.ate', ateIn.value); localStorage.setItem('nexa.crmkb.tipo', tipoSel.value); } catch(e) {}
  }
  syncPeriodUi();
  function toast(msg, isErr){
    toastEl.textContent = msg; toastEl.className = 'ckb-toast' + (isErr ? ' err' : ''); toastEl.style.display = 'block';
    clearTimeout(toastTimer); toastTimer = setTimeout(function(){ toastEl.style.display = 'none'; }, isErr ? 7000 : 3000);
  }

  function load(silent){
    if (loading || dragging) return;
    loading = true;
    if (!silent) upd.textContent = 'Carregando…';
    var qs = 'ajax=1&dias=' + encodeURIComponent(diasSel.value) + '&tipo=' + encodeURIComponent(tipoSel.value)
      + '&de=' + encodeURIComponent(deIn.value) + '&ate=' + encodeURIComponent(ateIn.value);
    fetch('crm_kanban.php?' + qs, {credentials: 'same-origin', cache: 'no-store', headers: {'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json'}})
      .then(function(r){ return r.json(); })
      .then(function(j){
        if (!j || !j.ok) { board.innerHTML = '<div class="ckb-msg">' + esc((j && j.message) || 'Não foi possível carregar os atendimentos.') + '</div>'; upd.textContent = ''; return; }
        lastResp = j; data = j.itens || []; render();
        upd.textContent = '↻ ' + j.agora;
      })
      .catch(function(){ upd.textContent = 'Sem conexão — tentando de novo'; })
      .then(function(){ loading = false; });
  }

  function cardHtml(a, c){
    var nextCls = a.sit === 'PENDENTE' && a.nx ? (a.nx < lastResp.hoje ? ' late' : (a.nx === lastResp.hoje ? ' today' : '')) : '';
    var nextTxt = a.sit === 'CONCLUIDO' ? (a.fc ? '✓ ' + esc(a.fc) : '✓') : (a.nx ? '📅 ' + esc(a.nxc) : 'sem data');
    return '<article class="ckb-card' + (a.sit === 'CONCLUIDO' ? ' done' : '') + '" style="--c:' + esc(c) + '" data-id="' + a.id + '" draggable="true">'
      + '<div class="ckb-top"><a class="ckb-no" draggable="false" href="crm_atendimento.php?id=' + a.id + '&view=1&from=kanban" title="Visualizar o atendimento">#' + a.id + '</a>'
      + '<span class="ckb-next' + nextCls + '" title="' + (a.sit === 'CONCLUIDO' ? 'Concluído' : 'Próximo contato') + '">' + nextTxt + '</span></div>'
      + '<div class="ckb-name">' + esc(a.nm || 'Sem nome informado') + '</div>'
      + (a.rq ? '<div class="ckb-req">' + esc(a.rq) + '</div>' : '')
      + '<div class="ckb-bottom"><span class="ckb-chips">' + (a.sit === 'CONCLUIDO' ? '<span class="ckb-done">Concluído</span>' : '<span class="ckb-temp" style="--t:' + esc(a.tc) + '">🌡 ' + esc(a.tl) + '</span>') + '</span>'
      + '<span class="ckb-btns">'
      + '<a class="ckb-btn" draggable="false" title="Visualizar" href="crm_atendimento.php?id=' + a.id + '&view=1&from=kanban">' + SVG.ver + '</a>'
      + '<a class="ckb-btn tr" draggable="false" title="Tramitar" href="crm_tramitar.php?id=' + a.id + '&from=kanban">' + SVG.tr + '</a>'
      + '<a class="ckb-btn ed" draggable="false" title="Editar" href="crm_atendimento.php?id=' + a.id + '&from=kanban">' + SVG.ed + '</a>'
      + '</span></div></article>';
  }

  function render(){
    var t = (search.value || '').trim().toLowerCase(), rid = +respSel.value || 0;
    var html = lastResp.limite ? '<div class="ckb-warn">Mostrando os primeiros ' + lastResp.limite + ' atendimentos. Diminua o período ou filtre o responsável.</div>' : '';
    var cols = COLS.slice();
    if (data.some(function(a){ return !a.so; })) cols.push({id: 0, label: 'Sem status / inativo', color: '#64748b'});
    cols.forEach(function(c){
      var items = data.filter(function(a){
        if ((a.so ? a.st : 0) !== c.id) return false;
        if (rid && a.rid !== rid) return false;
        return !t || ('#' + a.id + ' ' + a.nm + ' ' + a.ph + ' ' + a.rq).toLowerCase().indexOf(t) > -1;
      });
      var pend = items.filter(function(a){ return a.sit === 'PENDENTE'; }).length;
      var late = items.filter(function(a){ return a.sit === 'PENDENTE' && a.nx && a.nx < lastResp.hoje; }).length;
      html += '<section class="ckb-col" style="--c:' + esc(c.color) + '" data-status="' + c.id + '">'
        + '<div class="ckb-colhead"><b title="' + esc(c.label) + '">' + esc(c.label) + '</b><span>' + items.length + '</span></div>'
        + '<div class="ckb-colsum">' + pend + ' pendente' + (pend === 1 ? '' : 's') + (late ? ' · <span class="late">' + late + ' atrasado' + (late === 1 ? '' : 's') + '</span>' : '') + '</div><div class="ckb-list">';
      if (!items.length) html += '<div class="ckb-empty">Nenhum atendimento</div>';
      items.forEach(function(a){ html += cardHtml(a, c.color); });
      html += '</div></section>';
    });
    if (!cols.length) html += '<div class="ckb-msg">Cadastre os status do CRM em ⚙ Status, tipos e mensagens.</div>';
    board.innerHTML = html;
  }

  function find(id){ for (var i = 0; i < data.length; i++) if (data[i].id === id) return data[i]; return null; }
  function line(k, v){ return v ? '<div class="t-l"><span>' + esc(k) + '</span><b>' + esc(v) + '</b></div>' : ''; }
  function tipHtml(a){
    var h = '<div class="t-h"><b>#' + a.id + '</b> · ' + esc(a.nm || 'Sem nome informado') + '</div>';
    h += line('Telefone', a.ph) + line('Responsável', a.rs) + line('Tipo', a.ty) + line('Temperatura', a.tl + ' (' + a.tp + '%)')
      + line('Situação', a.sit === 'CONCLUIDO' ? 'Concluído' + (a.fc ? ' em ' + a.fc : '') : 'Pendente')
      + line('Próximo contato', a.nxc) + line('Atendimento', a.cr);
    if (a.pr) h += '<div class="t-s">Pendência</div><div>' + esc(a.pr) + '</div>';
    if (a.rqf) h += '<div class="t-s">Solicitação</div><div>' + esc(a.rqf) + '</div>';
    return h;
  }
  function showTip(card){
    var a = find(+card.dataset.id); if (!a) return;
    tip.innerHTML = tipHtml(a); tip.style.display = 'block';
    var r = card.getBoundingClientRect(), w = tip.offsetWidth, hgt = tip.offsetHeight;
    var left = r.right + 8; if (left + w > window.innerWidth - 8) left = r.left - w - 8; if (left < 8) left = 8;
    var top = Math.min(Math.max(8, r.top), window.innerHeight - hgt - 8);
    tip.style.left = left + 'px'; tip.style.top = Math.max(8, top) + 'px';
  }
  function hideTip(){ tip.style.display = 'none'; }
  board.addEventListener('mouseover', function(e){ var c = e.target.closest('.ckb-card'); if (c && !dragging) showTip(c); });
  board.addEventListener('mouseout', function(e){ var c = e.target.closest('.ckb-card'); if (c && !c.contains(e.relatedTarget)) hideTip(); });
  board.addEventListener('scroll', hideTip, true);

  // Arrastar e soltar = mudar o status (crm_kanban.php grava e anota no histórico do atendimento).
  board.addEventListener('dragstart', function(e){
    var c = e.target.closest('.ckb-card'); if (!c) return;
    dragId = +c.dataset.id; dragging = true; hideTip(); c.classList.add('dragging');
    try { e.dataTransfer.setData('text/plain', String(dragId)); e.dataTransfer.effectAllowed = 'move'; } catch(err) {}
  });
  board.addEventListener('dragend', function(e){
    var c = e.target.closest('.ckb-card'); if (c) c.classList.remove('dragging');
    board.querySelectorAll('.ckb-col.drop').forEach(function(x){ x.classList.remove('drop'); });
    dragging = false;
  });
  board.addEventListener('dragover', function(e){
    var col = e.target.closest('.ckb-col'); if (!col || !dragId || +col.dataset.status < 1) return;
    e.preventDefault();
    board.querySelectorAll('.ckb-col.drop').forEach(function(x){ if (x !== col) x.classList.remove('drop'); });
    col.classList.add('drop');
  });
  board.addEventListener('drop', function(e){
    var col = e.target.closest('.ckb-col'); if (!col || !dragId) return;
    e.preventDefault(); col.classList.remove('drop');
    var a = find(dragId), status = +col.dataset.status; dragId = 0; dragging = false;
    if (!a || status < 1 || (a.so && a.st === status)) return;
    var label = (COLS.filter(function(c){ return c.id === status; })[0] || {}).label || '';
    changeStatus(a, status, label);
  });
  function changeStatus(a, status, label){
    var oldSt = a.st, oldSo = a.so; a.st = status; a.so = 1; render();
    var card = board.querySelector('.ckb-card[data-id="' + a.id + '"]'); if (card) card.classList.add('saving');
    var body = new URLSearchParams(); body.set('csrf', CSRF); body.set('id', String(a.id)); body.set('status_id', String(status));
    fetch('crm_kanban.php', {method: 'POST', credentials: 'same-origin', headers: {'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8', 'Accept': 'application/json'}, body: body.toString()})
      .then(function(r){ return r.json(); })
      .then(function(j){
        if (j && j.ok) toast('Atendimento #' + a.id + ' → ' + (j.name || label));
        else { a.st = oldSt; a.so = oldSo; render(); toast((j && j.message) || 'Não foi possível mudar o status.', true); }
      })
      .catch(function(){ a.st = oldSt; a.so = oldSo; render(); toast('Não foi possível confirmar a mudança de status. Confira o atendimento.', true); })
      .then(function(){ load(true); });
  }

  // Impressão: o cabeçalho do papel passa a dizer "Kanban de oportunidades" e os filtros do Kanban.
  var ntpC = document.querySelector('.ntp-head .ntp-c'), ntpR = document.querySelector('.ntp-head .ntp-r'), ntpSave = null;
  window.addEventListener('beforeprint', function(){
    if (!modal.classList.contains('open') || !ntpC) return;
    ntpSave = [ntpC.textContent, ntpR ? ntpR.innerHTML : ''];
    var parts = [];
    if (+respSel.value) parts.push('Responsável: ' + respSel.options[respSel.selectedIndex].text);
    if (hasPeriod()) parts.push(tipoSel.options[tipoSel.selectedIndex].text + ': ' + (deIn.value ? deIn.value.split('-').reverse().join('/') : '…') + ' a ' + (ateIn.value ? ateIn.value.split('-').reverse().join('/') : '…'));
    else parts.push('Concluídos: ' + diasSel.options[diasSel.selectedIndex].text.toLowerCase());
    if ((search.value || '').trim()) parts.push('Pesquisa: ' + search.value.trim());
    ntpC.textContent = 'Kanban de oportunidades';
    if (ntpR) ntpR.innerHTML = esc(parts.join(' · ')) + '<br>Emitido em ' + esc(new Date().toLocaleString('pt-BR').slice(0, 17).replace(',', ''));
  });
  window.addEventListener('afterprint', function(){ if (ntpSave && ntpC) { ntpC.textContent = ntpSave[0]; if (ntpR) ntpR.innerHTML = ntpSave[1]; ntpSave = null; } });

  function open(){
    modal.classList.add('open'); document.body.classList.add('crm-kb-on'); document.body.style.overflow = 'hidden';
    load(false);
    clearInterval(timer); timer = setInterval(function(){ if (!document.hidden) load(true); }, 30000);
  }
  function close(){
    modal.classList.remove('open'); document.body.classList.remove('crm-kb-on'); document.body.style.overflow = ''; hideTip(); clearInterval(timer); timer = null;
  }
  openBtn.addEventListener('click', open);
  // Menu "Kanban" e "← Voltar" das telas abertas pelo Kanban chegam com ?kanban=1: abre sozinho.
  document.addEventListener('DOMContentLoaded', function(){
    try {
      var qs = new URLSearchParams(location.search);
      if (qs.get('kanban') !== '1') return;
      qs.delete('kanban');
      var rest = qs.toString();
      history.replaceState(null, '', location.pathname + (rest ? '?' + rest : '') + location.hash);
      open();
    } catch (e) {}
  });
  document.getElementById('ckbClose').addEventListener('click', close);
  document.getElementById('ckbRefresh').addEventListener('click', function(){ load(false); });
  document.getElementById('ckbPrint').addEventListener('click', function(){ hideTip(); window.print(); });
  diasSel.addEventListener('change', function(){ try { localStorage.setItem('nexa.crmkb.dias', diasSel.value); } catch(e) {} load(false); });
  respSel.addEventListener('change', function(){ try { localStorage.setItem('nexa.crmkb.resp', respSel.value); } catch(e) {} render(); });
  search.addEventListener('input', render);
  tipoSel.addEventListener('change', function(){ syncPeriodUi(); if (hasPeriod()) load(false); });
  [deIn, ateIn].forEach(function(el){ el.addEventListener('change', function(){ syncPeriodUi(); load(false); }); });
  modal.querySelectorAll('[data-ckb-preset]').forEach(function(b){
    b.addEventListener('click', function(){
      var d = new Date(); d.setDate(d.getDate() + (+b.dataset.ckbPreset || 0));
      deIn.value = ymd(d); ateIn.value = ymd(d); syncPeriodUi(); load(false);
    });
  });
  document.getElementById('ckbLimparDatas').addEventListener('click', function(){ deIn.value = ''; ateIn.value = ''; syncPeriodUi(); load(false); });
  modal.addEventListener('click', function(e){ if (e.target === modal) close(); });
  window.addEventListener('keydown', function(e){
    if (!modal.classList.contains('open')) return;
    if (e.key === 'Escape') { e.preventDefault(); close(); e.stopPropagation(); }
  }, true);
})();
</script>
