<?php
/**
 * Nexa Próspero - "Pedidos em andamento" (status Incompleto) em post-its.
 * Modal aberto pelo botão da Consulta de Pedidos (pedidos.php), ao lado do Kanban.
 * Dados: pedidos_andamento_api.php. Os post-its enchem a tela da esquerda para a
 * direita e descem. Trocar o status usa o mesmo pedido_status.php da tela
 * (mesmas regras, estornos e aviso ao cliente); o pedido que sai de Incompleto some daqui.
 * Não é carregado no contexto Multiempresa (F11).
 */
$andStatusOptions = [];
foreach (['aberto', 'confirmado', 'em_producao', 'saiu_entrega', 'finalizado', 'cancelado'] as $andKey) {
  $andStatusOptions[] = ['key' => $andKey, 'label' => function_exists('fmt_status') ? fmt_status($andKey) : $andKey];
}
?>
<style>
.pa-modal{position:fixed;inset:0;z-index:2000;display:none;background:rgba(15,23,42,.55);padding:10px}
.pa-modal.open{display:flex}
.pa-box{flex:1;display:flex;flex-direction:column;min-width:0;background:#eef2f7;border-radius:18px;overflow:hidden;box-shadow:0 30px 80px rgba(2,6,23,.4)}
.pa-head{display:flex;align-items:center;gap:10px;flex-wrap:wrap;padding:10px 14px;background:#fff;border-bottom:1px solid #e2e8f0}
.pa-head h2{margin:0;font-size:18px;color:var(--admin-primary,#0b1f5b);letter-spacing:-.02em;white-space:nowrap}
.pa-head .pa-count{font-size:12px;font-weight:900;color:#854d0e;background:#fef08a;border-radius:999px;padding:2px 10px}
.pa-head .pa-sp{flex:1}
#paModal .pa-head input{height:34px!important;min-height:34px!important;margin:0!important;border:1px solid #cbd5e1!important;border-radius:10px!important;padding:0 10px!important;font-size:13px!important;width:260px!important;box-shadow:none!important}
.pa-head .pa-upd{font-size:12px;color:#64748b;white-space:nowrap}
.pa-head button{height:34px;min-height:34px;border:1px solid #cbd5e1;border-radius:10px;background:#fff;padding:0 12px;font-weight:800;font-size:13px;cursor:pointer;color:#0f172a}
.pa-head .pa-close{width:34px;padding:0;font-size:20px;line-height:1}
.pa-board{flex:1;overflow-y:auto;padding:16px;display:grid;grid-template-columns:repeat(auto-fill,minmax(235px,1fr));gap:16px;align-content:start}
.pa-note{position:relative;display:flex;flex-direction:column;min-height:210px;background:#fef9c3;border:1px solid #fde68a;border-radius:4px 4px 4px 18px;padding:12px 12px 10px;box-shadow:0 10px 18px rgba(120,90,0,.14),0 2px 3px rgba(0,0,0,.06);font-size:12.5px;line-height:1.3;color:#3f3a1d}
.pa-note::before{content:"";position:absolute;top:-7px;left:50%;width:70px;height:16px;transform:translateX(-50%) rotate(-2deg);background:rgba(255,255,255,.55);border:1px solid rgba(0,0,0,.05);box-shadow:0 1px 2px rgba(0,0,0,.06)}
.pa-note:nth-child(4n+2){background:#fef3c7}.pa-note:nth-child(4n+3){background:#fefce8}.pa-note:nth-child(4n){background:#fdf6b2}
.pa-note.late{border-color:#f59e0b}
.pa-note.saving{opacity:.55;pointer-events:none}
.pa-top{display:flex;align-items:baseline;justify-content:space-between;gap:6px}
.pa-no{font-size:17px;font-weight:950;color:#713f12;text-decoration:none;letter-spacing:-.02em}
.pa-no:hover{text-decoration:underline}
.pa-age{font-size:11px;font-weight:850;color:#92400e;white-space:nowrap}
.pa-age.late{color:#b91c1c}
.pa-cli{font-weight:900;font-size:14px;color:#1c1917;margin-top:3px;word-break:break-word}
.pa-wa{font-size:11.5px;color:#57534e}
.pa-tags{display:flex;flex-wrap:wrap;gap:4px;margin-top:5px}
.pa-tag{font-size:10.5px;font-weight:900;border-radius:6px;padding:1px 6px;background:#fff;border:1px solid #e7d27a;color:#713f12;white-space:nowrap}
.pa-tag.ent{background:#e0f2fe;border-color:#7dd3fc;color:#075985}
.pa-tag.ret{background:#ede9fe;border-color:#c4b5fd;color:#5b21b6}
.pa-tag.pv{background:#fae8ff;border-color:#f0abfc;color:#86198f}
.pa-addr{font-size:11.5px;color:#57534e;margin-top:4px}
.pa-items{list-style:none;margin:7px 0 0;padding:6px 0 0;border-top:1px dashed #d6c56a;flex:1}
.pa-items li{display:flex;justify-content:space-between;gap:6px;padding:1px 0}
.pa-items li span:first-child{min-width:0;word-break:break-word}
.pa-items li em{display:block;font-style:normal;font-size:11px;color:#b45309}
.pa-items li span:last-child{white-space:nowrap;color:#57534e}
.pa-items .pa-more{color:#92400e;font-weight:800}
.pa-obs{margin-top:5px;font-size:11.5px;color:#7c2d12;background:rgba(255,255,255,.55);border-radius:6px;padding:3px 6px;word-break:break-word}
.pa-tot{display:flex;justify-content:space-between;align-items:baseline;margin-top:7px;padding-top:6px;border-top:1px dashed #d6c56a}
.pa-tot b{font-size:15px;color:#1c1917}
.pa-tot small{font-size:11px;color:#57534e;text-align:right;max-width:60%;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.pa-seller{font-size:11px;color:#57534e;margin-top:2px}
.pa-act{display:flex;gap:5px;align-items:center;margin-top:8px}
.pa-btn{height:28px;display:inline-flex;align-items:center;justify-content:center;gap:4px;border:1px solid #d6c56a;border-radius:8px;background:#fff;color:#713f12;font-size:12px;font-weight:850;text-decoration:none;padding:0 8px;cursor:pointer;white-space:nowrap}
.pa-btn:hover{background:#fffbeb;border-color:#b45309}
#paModal .pa-act select{flex:1;min-width:0;height:28px!important;min-height:28px!important;margin:0!important;border:1px solid #d6c56a!important;border-radius:8px!important;padding:0 6px!important;font-size:12px!important;font-weight:800!important;background:#fff!important;color:#713f12!important;box-shadow:none!important}
.pa-msg{grid-column:1/-1;background:#fff;border-radius:14px;padding:34px;text-align:center;color:#64748b;font-size:14px}
.pa-warn{grid-column:1/-1;background:#fff7ed;border:1px solid #fed7aa;color:#9a3412;border-radius:10px;padding:6px 10px;font-size:12px;font-weight:700}
.pa-toast{position:fixed;z-index:2200;left:50%;bottom:22px;transform:translateX(-50%);max-width:min(560px,92vw);background:#0f172a;color:#fff;border-radius:12px;padding:10px 14px;font-size:13px;font-weight:700;box-shadow:0 14px 34px rgba(2,6,23,.35);display:none}
.pa-toast.err{background:#b91c1c}
@media(max-width:700px){#paModal .pa-head input{width:100%!important}.pa-board{grid-template-columns:1fr;padding:12px}}
</style>

<div class="pa-modal" id="paModal" role="dialog" aria-modal="true" aria-labelledby="paTitle">
  <div class="pa-box">
    <div class="pa-head">
      <h2 id="paTitle">📝 Pedidos em andamento</h2>
      <span class="pa-count" id="paCount">0</span>
      <input type="search" id="paSearch" placeholder="🔍 Nº, cliente ou produto" autocomplete="off">
      <span class="pa-sp"></span>
      <span class="pa-upd" id="paUpd"></span>
      <button type="button" id="paRefresh" title="Atualizar agora">↻ Atualizar</button>
      <button type="button" class="pa-close" id="paClose" aria-label="Fechar">×</button>
    </div>
    <div class="pa-board" id="paBoard"></div>
  </div>
</div>
<div class="pa-toast" id="paToast"></div>

<script>
(function(){
  var OPTS = <?= json_encode($andStatusOptions, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
  var modal = document.getElementById('paModal'), board = document.getElementById('paBoard');
  var openBtn = document.getElementById('paOpen');
  if (!modal || !openBtn) return;
  var search = document.getElementById('paSearch'), upd = document.getElementById('paUpd'), countEl = document.getElementById('paCount');
  var toastEl = document.getElementById('paToast'), toastTimer = null, timer = null, loading = false, data = [], lastResp = {};
  var nf = new Intl.NumberFormat('pt-BR', {minimumFractionDigits: 2, maximumFractionDigits: 2});
  var MAXIT = 8;
  function money(v){ return 'R$ ' + nf.format(+v || 0); }
  function qty(v){ v = +v || 0; return Math.abs(v - Math.round(v)) > 0.0001 ? String(v).replace('.', ',') : String(Math.round(v)); }
  function esc(s){ return String(s == null ? '' : s).replace(/[&<>"']/g, function(c){ return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }
  function age(min){ if (min < 60) return min + ' min'; var h = Math.floor(min / 60); return h < 24 ? h + 'h' + (min % 60 ? String(min % 60).padStart(2, '0') : '') : Math.floor(h / 24) + 'd'; }
  function toast(msg, isErr){
    toastEl.textContent = msg; toastEl.className = 'pa-toast' + (isErr ? ' err' : ''); toastEl.style.display = 'block';
    clearTimeout(toastTimer); toastTimer = setTimeout(function(){ toastEl.style.display = 'none'; }, isErr ? 7000 : 3000);
  }

  function load(silent){
    if (loading) return;
    loading = true;
    if (!silent) upd.textContent = 'Carregando…';
    fetch('pedidos_andamento_api.php', {credentials: 'same-origin', cache: 'no-store', headers: {'X-Requested-With': 'XMLHttpRequest'}})
      .then(function(r){ return r.json(); })
      .then(function(j){
        if (!j || !j.ok) { board.innerHTML = '<div class="pa-msg">' + esc((j && j.message) || 'Não foi possível carregar os pedidos.') + '</div>'; upd.textContent = ''; return; }
        lastResp = j; data = j.pedidos || []; render();
        upd.textContent = '↻ ' + j.agora;
      })
      .catch(function(){ upd.textContent = 'Sem conexão — tentando de novo'; })
      .then(function(){ loading = false; });
  }

  function note(p){
    var late = p.min >= 60;
    var tipo = p.tp === 'entrega' ? '<span class="pa-tag ent">🛵 Entrega</span>' : (p.tp === 'retirada' ? '<span class="pa-tag ret">🛍️ Retirada</span>' : (p.tp ? '<span class="pa-tag">' + esc(p.tp) + '</span>' : ''));
    var h = '<article class="pa-note' + (late ? ' late' : '') + '" data-id="' + p.id + '">'
      + '<div class="pa-top"><a class="pa-no" href="pedido_editar.php?id=' + p.id + '&from=andamento&back=pedidos.php" title="Abrir o pedido">#' + esc(p.no) + '</a>'
      + '<span class="pa-age' + (late ? ' late' : '') + '" title="Lançado às ' + esc(p.hr) + '">⏱ ' + age(p.min) + '</span></div>'
      + '<div class="pa-cli">' + esc(p.cl) + '</div>'
      + (p.wa ? '<div class="pa-wa">☎ ' + esc(p.wa) + '</div>' : '')
      + '<div class="pa-tags">' + tipo + (p.pv ? '<span class="pa-tag pv" title="Previsto">📅 ' + esc(p.pv) + '</span>' : '') + '</div>'
      + (p.ad ? '<div class="pa-addr">📍 ' + esc(p.ad) + '</div>' : '')
      + '<ul class="pa-items">';
    var it = p.it || [];
    it.slice(0, MAXIT).forEach(function(i){
      h += '<li><span>' + qty(i.q) + '× ' + esc(i.n) + (i.o ? '<em>' + esc(i.o) + '</em>' : '') + '</span><span>' + money(i.t) + '</span></li>';
    });
    if (it.length > MAXIT) h += '<li class="pa-more"><span>+ ' + (it.length - MAXIT) + ' item(ns)</span><span></span></li>';
    if (!it.length) h += '<li><span>Sem itens</span><span></span></li>';
    h += '</ul>'
      + (p.ob ? '<div class="pa-obs">📝 ' + esc(p.ob) + '</div>' : '')
      + '<div class="pa-tot"><b>' + money(p.tt) + '</b><small title="' + esc(p.pg) + '">' + esc(p.pg) + '</small></div>'
      + (p.vd ? '<div class="pa-seller">Vendedor: ' + esc(p.vd) + '</div>' : '')
      + '<div class="pa-act">'
      + '<a class="pa-btn" href="pedido_editar.php?id=' + p.id + '&from=andamento&back=pedidos.php" title="Editar / completar o pedido">✏️ Editar</a>'
      + '<a class="pa-btn" target="_blank" rel="noopener" href="pedido_print.php?id=' + p.id + '&autoprint=1&return_to=pedidos.php" title="Imprimir pedido">🖨</a>'
      + '<select data-pa-status aria-label="Mudar status"><option value="">Mudar status…</option>';
    OPTS.forEach(function(o){ h += '<option value="' + esc(o.key) + '">' + esc(o.label) + '</option>'; });
    h += '</select></div></article>';
    return h;
  }

  function render(){
    var t = (search.value || '').trim().toLowerCase();
    var list = data.filter(function(p){
      if (!t) return true;
      var txt = p.no + ' ' + p.cl + ' ' + p.wa + ' ' + p.vd + ' ' + (p.it || []).map(function(i){ return i.n; }).join(' ');
      return txt.toLowerCase().indexOf(t) > -1;
    });
    countEl.textContent = data.length + (data.length === 1 ? ' pedido' : ' pedidos');
    var html = lastResp.limite ? '<div class="pa-warn">Mostrando os 400 pedidos mais antigos.</div>' : '';
    if (!data.length) html += '<div class="pa-msg">Nenhum pedido incompleto no momento. 🎉</div>';
    else if (!list.length) html += '<div class="pa-msg">Nenhum pedido encontrado para “' + esc(search.value) + '”.</div>';
    list.forEach(function(p){ html += note(p); });
    board.innerHTML = html;
  }

  function find(id){ for (var i = 0; i < data.length; i++) if (data[i].id === id) return data[i]; return null; }

  board.addEventListener('change', function(e){
    var sel = e.target.closest('select[data-pa-status]'); if (!sel || !sel.value) return;
    var card = sel.closest('.pa-note'), p = find(+card.dataset.id), status = sel.value;
    var label = sel.options[sel.selectedIndex].text;
    if (!p) return;
    if (status === 'cancelado' && !confirm('Cancelar o pedido #' + p.no + ' de ' + p.cl + '?\n\nO estoque e o financeiro do pedido serão estornados e ele não poderá voltar para outra situação.')) { sel.value = ''; return; }
    card.classList.add('saving');
    var body = new URLSearchParams();
    body.set('id', String(p.id)); body.set('status', status); body.set('return_to', 'pedidos.php?kanban_ack=1');
    fetch('pedido_status.php', {method: 'POST', credentials: 'same-origin', headers: {'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8'}, body: body.toString()})
      .then(function(r){ return r.json(); })
      .then(function(j){
        if (j && j.ok) {
          toast('Pedido #' + p.no + ' → ' + label + (j.message ? ' · ' + j.message : ''));
          data = data.filter(function(x){ return x.id !== p.id; }); render();
        } else { card.classList.remove('saving'); sel.value = ''; toast((j && j.message) || 'Não foi possível trocar o status.', true); }
      })
      .catch(function(){ card.classList.remove('saving'); sel.value = ''; toast('Não foi possível confirmar a troca de status. Confira o pedido na Consulta de Pedidos.', true); })
      .then(function(){ load(true); });
  });

  function open(){
    modal.classList.add('open'); document.body.style.overflow = 'hidden';
    load(false);
    clearInterval(timer); timer = setInterval(function(){ if (!document.hidden) load(true); }, 30000);
  }
  function close(){
    modal.classList.remove('open'); document.body.style.overflow = ''; clearInterval(timer); timer = null;
  }
  openBtn.addEventListener('click', open);
  // Voltando da edição (pedido_editar → "Voltar aos Pedidos em andamento" = ?andamento=1): abre sozinho.
  document.addEventListener('DOMContentLoaded', function(){
    try {
      var qs = new URLSearchParams(location.search);
      if (qs.get('andamento') !== '1') return;
      qs.delete('andamento');
      var rest = qs.toString();
      history.replaceState(null, '', location.pathname + (rest ? '?' + rest : '') + location.hash);
      open();
    } catch (e) {}
  });
  document.getElementById('paClose').addEventListener('click', close);
  document.getElementById('paRefresh').addEventListener('click', function(){ load(false); });
  search.addEventListener('input', render);
  modal.addEventListener('click', function(e){ if (e.target === modal) close(); });
  window.addEventListener('keydown', function(e){
    if (!modal.classList.contains('open')) return;
    if (e.key === 'Escape') { e.preventDefault(); close(); }
    else if (/^F([1-9]|1[01])$/.test(e.key)) e.preventDefault();
    e.stopPropagation();
  }, true);
})();
</script>
