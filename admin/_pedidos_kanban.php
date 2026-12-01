<?php
/**
 * Nexa Próspero - Kanban dos pedidos do Delivery (Catálogo de Pedidos).
 * Modal aberto pelo botão "Kanban Delivery" da Consulta de Pedidos (pedidos.php).
 * Dados: pedidos_kanban_api.php. Arrastar um card troca o status pelo mesmo
 * pedido_status.php da tela (mesmas regras, estornos e aviso ao cliente).
 * Não é carregado no contexto Multiempresa (F11).
 */
$kanbanColumns = [];
foreach (['aberto' => '#2563eb', 'confirmado' => '#4f46e5', 'em_producao' => '#d97706', 'saiu_entrega' => '#0891b2', 'finalizado' => '#16a34a', 'cancelado' => '#dc2626'] as $kanbanKey => $kanbanColor) {
  $kanbanColumns[] = ['key' => $kanbanKey, 'label' => function_exists('fmt_status') ? fmt_status($kanbanKey) : $kanbanKey, 'color' => $kanbanColor];
}
?>
<style>
.kb-modal{position:fixed;inset:0;z-index:2000;display:none;background:rgba(15,23,42,.55);padding:10px}
.kb-modal.open{display:flex}
.kb-box{flex:1;display:flex;flex-direction:column;min-width:0;background:#f1f5f9;border-radius:18px;overflow:hidden;box-shadow:0 30px 80px rgba(2,6,23,.4)}
.kb-head{display:flex;flex-direction:column;gap:6px;padding:8px 14px 10px;background:#fff;border-bottom:1px solid #e2e8f0}
.kb-row1,.kb-row2{display:flex;align-items:center;gap:10px}
.kb-row1{justify-content:space-between;min-height:34px}
.kb-row2{flex-wrap:wrap}
.kb-head h2{margin:0;font-size:18px;color:var(--admin-primary,#0b1f5b);letter-spacing:-.02em;white-space:nowrap}
.kb-head .kb-sp{flex:1}
#kbModal .kb-head input,#kbModal .kb-head select{height:34px!important;min-height:34px!important;margin:0!important;border:1px solid #cbd5e1!important;border-radius:10px!important;padding:0 10px!important;font-size:13px!important;width:auto!important;flex:0 0 auto!important;box-shadow:none!important}
#kbModal .kb-head input[type=search]{width:280px!important}
#kbModal .kb-brand{flex:0 0 auto;width:132px;height:46px;display:flex;align-items:center;justify-content:center;border:1px solid #dbe4f0;border-radius:12px;background:#fff;padding:1px 4px;box-shadow:0 8px 20px rgba(11,31,91,.08)}
#kbModal .kb-logo{display:block;width:100%;height:100%;object-fit:contain}
.kb-period{display:flex;align-items:center;gap:5px;padding:3px 5px;border:1px solid #e2e8f0;border-radius:12px;background:#f8fafc}
.kb-period.on{border-color:#93c5fd;background:#eff6ff}
.kb-period span{font-size:12px;color:#64748b;font-weight:700}
#kbModal .kb-period input[type=date]{width:138px!important;padding:0 6px!important}
.kb-period button{height:30px;min-height:30px;padding:0 9px;font-size:12px}
.kb-doneopt{margin:0;font-size:12px;font-weight:800;color:#475569;display:flex;align-items:center;gap:6px}
.kb-doneopt.off{display:none}
.kb-pv{font-size:10.5px;font-weight:850;color:#7c3aed;white-space:nowrap}
.kb-warn{grid-column:1/-1;background:#fff7ed;border:1px solid #fed7aa;color:#9a3412;border-radius:10px;padding:6px 10px;font-size:12px;font-weight:700}
.kb-head .kb-upd{font-size:12px;color:#64748b;white-space:nowrap}
.kb-head button{height:34px;min-height:34px;border:1px solid #cbd5e1;border-radius:10px;background:#fff;padding:0 12px;font-weight:800;font-size:13px;cursor:pointer;color:#0f172a}
.kb-head .kb-close{width:34px;padding:0;font-size:20px;line-height:1}
.kb-board{flex:1;display:grid;grid-template-columns:repeat(6,minmax(150px,1fr));gap:8px;padding:10px;min-height:0;overflow-x:auto}
.kb-col{display:flex;flex-direction:column;min-height:0;background:#e9eef5;border-radius:14px;border-top:4px solid var(--c)}
.kb-col.drop{background:#dbeafe;outline:2px dashed var(--c);outline-offset:-3px}
.kb-colhead{display:flex;align-items:baseline;justify-content:space-between;gap:6px;padding:8px 10px 6px}
.kb-colhead b{font-size:13px;color:#0f172a;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.kb-colhead span{font-size:11px;font-weight:800;color:#fff;background:var(--c);border-radius:999px;padding:1px 7px}
.kb-colsum{padding:0 10px 6px;font-size:11px;color:#64748b;font-weight:700}
.kb-list{flex:1;overflow-y:auto;padding:0 6px 8px;display:flex;flex-direction:column;gap:5px}
.kb-card{position:relative;background:#fff;border:1px solid #dbe4f0;border-left:4px solid var(--c);border-radius:9px;padding:5px 7px;cursor:grab;font-size:12px;line-height:1.25;box-shadow:0 1px 3px rgba(2,6,23,.06)}
.kb-card:hover{border-color:#94a3b8;box-shadow:0 4px 12px rgba(2,6,23,.12)}
.kb-card.dragging{opacity:.45}
.kb-card.saving{opacity:.6;pointer-events:none}
.kb-card.locked{cursor:default}
.kb-card.is-new{animation:kbNew 1.2s ease-in-out 5}
@keyframes kbNew{50%{box-shadow:0 0 0 4px rgba(37,99,235,.35)}}
.kb-top{display:flex;align-items:center;justify-content:space-between;gap:6px}
.kb-no{font-size:15px;font-weight:950;color:#0b1f5b;text-decoration:none;letter-spacing:-.02em}
.kb-no:hover{text-decoration:underline}
.kb-age{font-size:10.5px;font-weight:800;color:#64748b;white-space:nowrap}
.kb-age.warn{color:#c2410c}.kb-age.late{color:#dc2626}
.kb-name{font-weight:800;color:#0f172a;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;margin-top:1px}
.kb-bottom{display:flex;align-items:center;justify-content:space-between;gap:4px;margin-top:3px;min-height:20px}
.kb-prn{display:flex;gap:3px;flex:0 0 auto}
.kb-pbtn{position:relative;width:24px;height:22px;display:inline-flex;align-items:center;justify-content:center;border:1px solid #d5e0f0;border-radius:6px;background:#fff;color:#1e40af;text-decoration:none;cursor:pointer}
.kb-pbtn:hover{background:#dce9fe;border-color:#93b4ec}
.kb-pbtn svg{width:14px;height:14px;fill:none;stroke:currentColor;stroke-width:1.8;stroke-linecap:round;stroke-linejoin:round}
.kb-pbtn i{position:absolute;right:-4px;bottom:-5px;font-style:normal;font-size:8px;font-weight:900;line-height:1;background:#1e40af;color:#fff;border-radius:4px;padding:1px 2px}
.kb-pbtn.cz i{background:#b45309}.kb-pbtn.pr i{background:#047857}
.kb-pbtn.ed{color:#0f766e;border-color:#b7e1d9}.kb-pbtn.ed:hover{background:#d9f3ee;border-color:#7cc9bb}
.kb-pay{display:inline-block;max-width:100%;font-size:10.5px;font-weight:850;color:#065f46;background:#d1fae5;border-radius:6px;padding:1px 6px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.kb-empty{font-size:12px;color:#94a3b8;text-align:center;padding:14px 4px}
.kb-tip{position:fixed;z-index:2100;width:290px;max-height:70vh;overflow:auto;background:#0f172a;color:#e2e8f0;border-radius:12px;padding:10px 12px;font-size:12px;line-height:1.4;box-shadow:0 18px 40px rgba(2,6,23,.45);pointer-events:none;display:none}
.kb-tip b{color:#fff}
.kb-tip .t-h{font-size:14px;margin-bottom:4px}
.kb-tip .t-s{color:#94a3b8;font-size:11px;text-transform:uppercase;letter-spacing:.04em;margin-top:8px}
.kb-tip ul{margin:3px 0 0;padding:0;list-style:none}
.kb-tip li{display:flex;justify-content:space-between;gap:8px;padding:2px 0;border-bottom:1px dashed #334155}
.kb-tip li em{display:block;color:#fbbf24;font-style:normal;font-size:11px}
.kb-tip .t-tot{display:flex;justify-content:space-between;margin-top:6px;font-size:13px}
.kb-toast{position:fixed;z-index:2200;left:50%;bottom:22px;transform:translateX(-50%);max-width:min(560px,92vw);background:#0f172a;color:#fff;border-radius:12px;padding:10px 14px;font-size:13px;font-weight:700;box-shadow:0 14px 34px rgba(2,6,23,.35);display:none}
.kb-toast.err{background:#b91c1c}
.kb-msg{grid-column:1/-1;background:#fff;border-radius:14px;padding:30px;text-align:center;color:#64748b}
@media(max-width:1000px){#kbModal .kb-head input[type=search]{width:180px!important}}
</style>

<div class="kb-modal" id="kbModal" role="dialog" aria-modal="true" aria-labelledby="kbTitle">
  <div class="kb-box">
    <div class="kb-head">
      <div class="kb-row1">
        <h2 id="kbTitle">🗂️ Kanban Delivery</h2>
        <span class="kb-brand"><img class="kb-logo" src="/assets/logo-nexa-v6-1.png" alt="Nexa Próspero"></span>
      </div>
      <div class="kb-row2">
      <input type="search" id="kbSearch" placeholder="🔍 Nº ou cliente" autocomplete="off">
      <div class="kb-period" title="Com um período escolhido, todas as colunas mostram só os pedidos desse período">
        <select id="kbTipo" aria-label="Tipo de data"><option value="pedido">Data do pedido</option><option value="entrega">Data de entrega</option></select>
        <input type="date" id="kbDe" aria-label="De"><span>até</span><input type="date" id="kbAte" aria-label="Até">
        <button type="button" data-kb-preset="0">Hoje</button><button type="button" data-kb-preset="1">Amanhã</button>
        <button type="button" id="kbLimparDatas" title="Tirar o período" aria-label="Tirar o período">✕</button>
      </div>
      <label class="kb-doneopt" id="kbDoneOpt">Finalizados/cancelados
        <select id="kbDias"><option value="1">Hoje</option><option value="3">3 dias</option><option value="7">7 dias</option></select>
      </label>
      <span class="kb-sp"></span>
      <span class="kb-upd" id="kbUpd"></span>
      <button type="button" id="kbRefresh" title="Atualizar agora">↻ Atualizar</button>
      <button type="button" class="kb-close" id="kbClose" aria-label="Fechar">×</button>
      </div>
    </div>
    <div class="kb-board" id="kbBoard"></div>
  </div>
</div>
<div class="kb-tip" id="kbTip"></div>
<div class="kb-toast" id="kbToast"></div>

<script>
(function(){
  var COLS = <?= json_encode($kanbanColumns, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
  var KITCHEN = <?= !empty($showKitchenButton) ? 'true' : 'false' ?>;
  var EDT = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z"/></svg>';
  // Página que abriu o Kanban (Consulta de Pedidos ou PDV Resumido): o Editar volta para ela com o Kanban aberto.
  var BACK = /gestao_pdv_resumido\.php$/.test(location.pathname) ? 'gestao_pdv_resumido.php' : 'pedidos.php';
  var PRN = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 9V3h12v6M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><path d="M6 14h12v8H6zM18 12h.01"/></svg>';
  function printBtns(p){
    var h = '<a class="kb-pbtn ed" draggable="false" title="Editar pedido" href="pedido_editar.php?id=' + p.id + '&from=kanban&back=' + BACK + '">' + EDT + '</a>'
      + '<a class="kb-pbtn" draggable="false" target="_blank" rel="noopener" title="Imprimir pedido" href="pedido_print.php?id=' + p.id + '&autoprint=1&return_to=pedidos.php">' + PRN + '</a>'
      + '<a class="kb-pbtn pr" draggable="false" target="_blank" rel="noopener" title="Imprimir produção" href="pedido_print_producao.php?id=' + p.id + '&auto=1">' + PRN + '<i>P</i></a>';
    if (KITCHEN) h += '<a class="kb-pbtn cz" draggable="false" target="_blank" rel="noopener" title="Imprimir cozinha" href="pedido_print_cozinha.php?id=' + p.id + '&auto=1">' + PRN + '<i>C</i></a>';
    return '<span class="kb-prn">' + h + '</span>';
  }
  var ACTIVE = {aberto:1, confirmado:1, em_producao:1, saiu_entrega:1};
  var modal = document.getElementById('kbModal'), board = document.getElementById('kbBoard');
  var tip = document.getElementById('kbTip'), toastEl = document.getElementById('kbToast');
  var search = document.getElementById('kbSearch'), diasSel = document.getElementById('kbDias'), upd = document.getElementById('kbUpd');
  var openBtn = document.getElementById('kbOpen');
  var tipoSel = document.getElementById('kbTipo'), deIn = document.getElementById('kbDe'), ateIn = document.getElementById('kbAte');
  var periodBox = modal.querySelector('.kb-period'), doneOpt = document.getElementById('kbDoneOpt'), lastResp = {};
  if (!modal || !openBtn) return;
  var data = [], known = null, newIds = {}, timer = null, dragging = false, loading = false, toastTimer = null;
  var nf = new Intl.NumberFormat('pt-BR', {minimumFractionDigits: 2, maximumFractionDigits: 2});
  function money(v){ return 'R$ ' + nf.format(+v || 0); }
  function qty(v){ v = +v || 0; return Math.abs(v - Math.round(v)) > 0.0001 ? String(v).replace('.', ',') : String(Math.round(v)); }
  function esc(s){ return String(s == null ? '' : s).replace(/[&<>"']/g, function(c){ return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }
  function age(min){ if (min < 60) return min + ' min'; var h = Math.floor(min / 60); return h < 24 ? h + 'h' + (min % 60 ? String(min % 60).padStart(2, '0') : '') : Math.floor(h / 24) + 'd'; }
  try { var saved = localStorage.getItem('nexa.kanban.dias'); if (saved) diasSel.value = saved; } catch(e) {}
  try { var savedTipo = localStorage.getItem('nexa.kanban.tipo'); if (savedTipo) tipoSel.value = savedTipo; } catch(e) {}
  try { deIn.value = sessionStorage.getItem('nexa.kanban.de') || ''; ateIn.value = sessionStorage.getItem('nexa.kanban.ate') || ''; } catch(e) {}
  function ymd(d){ return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); }
  function hasPeriod(){ return !!(deIn.value || ateIn.value); }
  function syncPeriodUi(){
    periodBox.classList.toggle('on', hasPeriod());
    doneOpt.classList.toggle('off', hasPeriod());
    try { sessionStorage.setItem('nexa.kanban.de', deIn.value); sessionStorage.setItem('nexa.kanban.ate', ateIn.value); localStorage.setItem('nexa.kanban.tipo', tipoSel.value); } catch(e) {}
  }
  syncPeriodUi();

  function toast(msg, isErr){
    toastEl.textContent = msg; toastEl.className = 'kb-toast' + (isErr ? ' err' : ''); toastEl.style.display = 'block';
    clearTimeout(toastTimer); toastTimer = setTimeout(function(){ toastEl.style.display = 'none'; }, isErr ? 7000 : 3000);
  }

  function load(silent){
    if (loading || dragging) return;
    loading = true;
    if (!silent) upd.textContent = 'Carregando…';
    var qs = 'dias=' + encodeURIComponent(diasSel.value) + '&tipo=' + encodeURIComponent(tipoSel.value)
      + '&de=' + encodeURIComponent(deIn.value) + '&ate=' + encodeURIComponent(ateIn.value);
    fetch('pedidos_kanban_api.php?' + qs, {credentials: 'same-origin', cache: 'no-store', headers: {'X-Requested-With': 'XMLHttpRequest'}})
      .then(function(r){ return r.json(); })
      .then(function(j){
        if (!j || !j.ok) { board.innerHTML = '<div class="kb-msg">' + esc((j && j.message) || 'Não foi possível carregar os pedidos.') + '</div>'; upd.textContent = ''; return; }
        var list = j.pedidos || [];
        if (known) list.forEach(function(p){ if (!known[p.id] && p.st === 'aberto') newIds[p.id] = Date.now(); });
        known = {}; list.forEach(function(p){ known[p.id] = 1; });
        lastResp = j; data = list; render();
        upd.textContent = '↻ ' + j.agora;
      })
      .catch(function(){ upd.textContent = 'Sem conexão — tentando de novo'; })
      .then(function(){ loading = false; });
  }

  function render(){
    var t = (search.value || '').trim().toLowerCase();
    var html = lastResp.limite ? '<div class="kb-warn">Mostrando os primeiros 600 pedidos. Diminua o período para ver todos.</div>' : '';
    COLS.forEach(function(c){
      var items = data.filter(function(p){
        if (p.st !== c.key) return false;
        return !t || (p.no + ' ' + p.cl + ' ' + p.pg).toLowerCase().indexOf(t) > -1;
      });
      var byDelivery = lastResp.periodo && lastResp.tipo === 'entrega';
      if (byDelivery) items.sort(function(a, b){ return (a.pvd || '9') < (b.pvd || '9') ? -1 : ((a.pvd || '9') > (b.pvd || '9') ? 1 : 0); });
      else if (!ACTIVE[c.key]) items.reverse(); // finalizados/cancelados: mais recentes primeiro
      var sum = items.reduce(function(a, p){ return a + (+p.tt || 0); }, 0);
      html += '<section class="kb-col" style="--c:' + esc(c.color) + '" data-status="' + esc(c.key) + '">'
        + '<div class="kb-colhead"><b>' + esc(c.label) + '</b><span>' + items.length + '</span></div>'
        + '<div class="kb-colsum">' + money(sum) + '</div><div class="kb-list">';
      if (!items.length) html += '<div class="kb-empty">Nenhum pedido</div>';
      items.forEach(function(p){
        var locked = p.st === 'cancelado';
        var ageCls = ACTIVE[p.st] ? (p.min >= 60 ? ' late' : (p.min >= 30 ? ' warn' : '')) : '';
        var isNew = newIds[p.id] && Date.now() - newIds[p.id] < 120000;
        html += '<article class="kb-card' + (locked ? ' locked' : '') + (isNew ? ' is-new' : '') + '" style="--c:' + esc(c.color) + '" data-id="' + p.id + '"' + (locked ? '' : ' draggable="true"') + '>'
          + '<div class="kb-top"><a class="kb-no" href="pedido_editar.php?id=' + p.id + '" target="_blank" rel="noopener" title="Abrir o pedido">#' + esc(p.no) + '</a>'
          + (byDelivery && p.pv ? '<span class="kb-pv" title="Entrega prevista">📅 ' + esc(p.pv) + '</span>' : '<span class="kb-age' + ageCls + '">' + (ACTIVE[p.st] ? age(p.min) : esc(p.hr)) + '</span>') + '</div>'
          + '<div class="kb-name">' + esc(p.cl) + '</div>'
          + '<div class="kb-bottom">' + (p.pg ? '<span class="kb-pay">' + esc(p.pg) + '</span>' : '<span></span>') + printBtns(p) + '</div>'
          + '</article>';
      });
      html += '</div></section>';
    });
    board.innerHTML = html;
  }

  function find(id){ for (var i = 0; i < data.length; i++) if (data[i].id === id) return data[i]; return null; }

  function tipHtml(p){
    var h = '<div class="t-h"><b>#' + esc(p.no) + '</b> · ' + esc(p.cl) + '</div>';
    h += '<div>' + esc(p.hr) + (p.wa ? ' · ☎ ' + esc(p.wa) : '') + '</div>';
    if (p.en || p.ad) h += '<div class="t-s">Entrega</div><div>' + esc(p.en) + (p.ad ? '<br>' + esc(p.ad) : '') + '</div>';
    if (p.pv) h += '<div>Previsto: <b>' + esc(p.pv) + '</b></div>';
    h += '<div class="t-s">Produtos</div><ul>';
    (p.it || []).forEach(function(i){ h += '<li><span>' + qty(i.q) + '× ' + esc(i.n) + (i.o ? '<em>' + esc(i.o) + '</em>' : '') + '</span><span>' + money(i.t) + '</span></li>'; });
    if (!(p.it || []).length) h += '<li><span>Sem itens</span><span></span></li>';
    h += '</ul>';
    if (p.tx > 0) h += '<div class="t-tot" style="font-size:12px"><span>Taxa de entrega</span><span>' + money(p.tx) + '</span></div>';
    h += '<div class="t-tot"><b>Total</b><b>' + money(p.tt) + '</b></div>';
    if (p.pg) h += '<div>Pagamento: <b>' + esc(p.pg) + '</b></div>';
    if (p.ob) h += '<div class="t-s">Observações</div><div>' + esc(p.ob) + '</div>';
    return h;
  }
  function showTip(card){
    var p = find(+card.dataset.id); if (!p) return;
    tip.innerHTML = tipHtml(p); tip.style.display = 'block';
    var r = card.getBoundingClientRect(), w = tip.offsetWidth, hgt = tip.offsetHeight;
    var left = r.right + 8; if (left + w > window.innerWidth - 8) left = r.left - w - 8; if (left < 8) left = 8;
    var top = Math.min(Math.max(8, r.top), window.innerHeight - hgt - 8);
    tip.style.left = left + 'px'; tip.style.top = Math.max(8, top) + 'px';
  }
  function hideTip(){ tip.style.display = 'none'; }
  board.addEventListener('mouseover', function(e){ var c = e.target.closest('.kb-card'); if (c && !dragging) showTip(c); });
  board.addEventListener('mouseout', function(e){ var c = e.target.closest('.kb-card'); if (c && !c.contains(e.relatedTarget)) hideTip(); });
  board.addEventListener('scroll', hideTip, true);

  // Arrastar e soltar = trocar o status (pedido_status.php)
  var dragId = 0;
  board.addEventListener('dragstart', function(e){
    var c = e.target.closest('.kb-card'); if (!c || c.classList.contains('locked')) return;
    dragId = +c.dataset.id; dragging = true; hideTip(); c.classList.add('dragging');
    try { e.dataTransfer.setData('text/plain', String(dragId)); e.dataTransfer.effectAllowed = 'move'; } catch(err) {}
  });
  board.addEventListener('dragend', function(e){
    var c = e.target.closest('.kb-card'); if (c) c.classList.remove('dragging');
    board.querySelectorAll('.kb-col.drop').forEach(function(x){ x.classList.remove('drop'); });
    dragging = false;
  });
  board.addEventListener('dragover', function(e){
    var col = e.target.closest('.kb-col'); if (!col || !dragId) return;
    e.preventDefault();
    board.querySelectorAll('.kb-col.drop').forEach(function(x){ if (x !== col) x.classList.remove('drop'); });
    col.classList.add('drop');
  });
  board.addEventListener('drop', function(e){
    var col = e.target.closest('.kb-col'); if (!col || !dragId) return;
    e.preventDefault(); col.classList.remove('drop');
    var p = find(dragId), status = col.dataset.status; dragId = 0; dragging = false;
    if (!p || p.st === status) return;
    var label = (COLS.filter(function(c){ return c.key === status; })[0] || {}).label || status;
    if (status === 'cancelado' && !confirm('Cancelar o pedido #' + p.no + ' de ' + p.cl + '?\n\nO estoque e o financeiro do pedido serão estornados e ele não poderá voltar para outra situação.')) return;
    if (p.st === 'finalizado' && !confirm('O pedido #' + p.no + ' já está Finalizado. Mudar para "' + label + '"?')) return;
    changeStatus(p, status, label);
  });

  function changeStatus(p, status, label){
    var old = p.st; p.st = status; render();
    var card = board.querySelector('.kb-card[data-id="' + p.id + '"]'); if (card) card.classList.add('saving');
    var body = new URLSearchParams();
    body.set('id', String(p.id)); body.set('status', status); body.set('return_to', 'pedidos.php?kanban_ack=1');
    fetch('pedido_status.php', {method: 'POST', credentials: 'same-origin', headers: {'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8'}, body: body.toString()})
      .then(function(r){ return r.json(); })
      .then(function(j){
        if (j && j.ok) { toast('Pedido #' + p.no + ' → ' + label + (j.message ? ' · ' + j.message : '')); }
        else { p.st = old; render(); toast((j && j.message) || 'Não foi possível trocar o status.', true); }
      })
      .catch(function(){ p.st = old; render(); toast('Não foi possível confirmar a troca de status. Confira o pedido na Consulta de Pedidos.', true); })
      .then(function(){ load(true); });
  }

  function open(){
    modal.classList.add('open'); document.body.style.overflow = 'hidden';
    load(false);
    clearInterval(timer); timer = setInterval(function(){ if (!document.hidden) load(true); }, 30000);
  }
  function close(){
    modal.classList.remove('open'); document.body.style.overflow = ''; hideTip(); clearInterval(timer); timer = null;
  }
  openBtn.addEventListener('click', open);
  // Voltando da edição (pedido_editar → "Voltar ao Kanban" = ?kanban=1): abre o Kanban sozinho.
  // Espera o DOM pronto porque a memória de filtros da Consulta de Pedidos pode recarregar a página antes.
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
  document.getElementById('kbClose').addEventListener('click', close);
  document.getElementById('kbRefresh').addEventListener('click', function(){ load(false); });
  diasSel.addEventListener('change', function(){ try { localStorage.setItem('nexa.kanban.dias', diasSel.value); } catch(e) {} load(false); });
  search.addEventListener('input', render);
  tipoSel.addEventListener('change', function(){ syncPeriodUi(); if (hasPeriod()) load(false); });
  [deIn, ateIn].forEach(function(el){ el.addEventListener('change', function(){ syncPeriodUi(); load(false); }); });
  modal.querySelectorAll('[data-kb-preset]').forEach(function(b){
    b.addEventListener('click', function(){
      var d = new Date(); d.setDate(d.getDate() + (+b.dataset.kbPreset || 0));
      deIn.value = ymd(d); ateIn.value = ymd(d); syncPeriodUi(); load(false);
    });
  });
  document.getElementById('kbLimparDatas').addEventListener('click', function(){ deIn.value = ''; ateIn.value = ''; syncPeriodUi(); load(false); });
  modal.addEventListener('click', function(e){ if (e.target === modal) close(); });
  // Com o Kanban aberto, as teclas ficam só com ele: os atalhos da tela de trás
  // (ex.: PDV Resumido: +, −, números, F2/F3/F5/F8) não agem na venda escondida,
  // e as teclas F não recarregam a página (F5 perderia o carrinho do PDV).
  window.addEventListener('keydown', function(e){
    if (!modal.classList.contains('open')) return;
    if (e.key === 'Escape') { e.preventDefault(); close(); }
    else if (/^F([1-9]|1[01])$/.test(e.key)) e.preventDefault();
    e.stopPropagation();
  }, true);
})();
</script>
