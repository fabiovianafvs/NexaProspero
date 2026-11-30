/*
 * Nexa Próspero - Modo aplicativo das listas no celular.
 * Comportamento comum: limpar pesquisa, procurar dentro dos filtros, gaveta de
 * filtros, botão "Ver totais", atalhos de período e a lista de cards (montada
 * aos poucos conforme a pessoa rola a tela, com ordenação).
 *
 * Uso na tela:
 *   NexaMobileList.list({ data: 'rmData', card: function (r, h) { return '<article ...>'; },
 *                         sorts: { nome: function (a, b, h) { ... } } });
 */
(function (w, d) {
  'use strict';
  var nf2 = new Intl.NumberFormat('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  var nf1 = new Intl.NumberFormat('pt-BR', { minimumFractionDigits: 1, maximumFractionDigits: 1 });
  var col = new Intl.Collator('pt-BR', { sensitivity: 'base', numeric: true });
  var h = {
    esc: function (s) {
      return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
        return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
      });
    },
    money: function (v) { return 'R$ ' + nf2.format(+v || 0); },
    qty: function (v) {
      v = +v || 0;
      return new Intl.NumberFormat('pt-BR', { minimumFractionDigits: 0, maximumFractionDigits: Math.abs(v - Math.round(v)) > 0.0001 ? 3 : 0 }).format(v);
    },
    pct: function (v) { return v === null || v === undefined || isNaN(v) ? '—' : nf1.format(v) + '%'; },
    cmp: function (a, b) { return col.compare(String(a == null ? '' : a), String(b == null ? '' : b)); },
    item: function (label, val, cls) {
      return val !== '' && val != null ? '<div' + (cls ? ' class="' + cls + '"' : '') + '><dt>' + h.esc(label) + '</dt><dd>' + h.esc(val) + '</dd></div>' : '';
    },
    initials: function (name) {
      var p = String(name || '').trim().split(/\s+/).filter(Boolean);
      return h.esc(((p[0] || '?')[0] + (p.length > 1 ? p[p.length - 1][0] : '')).toUpperCase());
    }
  };

  function pad(n) { return (n < 10 ? '0' : '') + n; }
  function ymd(dt) { return dt.getFullYear() + '-' + pad(dt.getMonth() + 1) + '-' + pad(dt.getDate()); }

  function init() {
    var app = d.getElementById('rmApp');
    if (!app) return;
    d.body.classList.add('admin-compact-mobile');

    var q = app.querySelector('.rm-search input[type=search]'), qx = app.querySelector('.rm-x');
    if (q && qx) {
      q.addEventListener('input', function () { qx.hidden = q.value === ''; });
      qx.addEventListener('click', function () { q.value = ''; qx.hidden = true; q.focus(); });
    }
    // Procurar dentro de uma lista de botões (categorias, grupos...)
    app.querySelectorAll('[data-filter-for]').forEach(function (inp) {
      var box = d.getElementById(inp.getAttribute('data-filter-for'));
      if (!box) return;
      inp.addEventListener('input', function () {
        var t = inp.value.trim().toLowerCase();
        box.querySelectorAll('[data-name]').forEach(function (l) {
          l.style.display = !t || l.dataset.name === '' || l.dataset.name.indexOf(t) > -1 ? '' : 'none';
        });
      });
    });
    // Contador de marcados: <span data-count-for="nome[]">
    app.addEventListener('change', function (e) {
      var name = e.target && e.target.name;
      if (!name) return;
      app.querySelectorAll('[data-count-for="' + name + '"]').forEach(function (c) {
        var n = app.querySelectorAll('input[name="' + name + '"]:checked').length;
        c.textContent = n ? '(' + n + ')' : '';
      });
    });
    // Atalhos de período: <button data-date-preset="0|7|30|mes" data-from="campo" data-to="campo">
    app.querySelectorAll('[data-date-preset]').forEach(function (b) {
      b.addEventListener('click', function () {
        var form = b.closest('form'); if (!form) return;
        var from = form.querySelector('[name="' + b.dataset.from + '"]'), to = form.querySelector('[name="' + b.dataset.to + '"]');
        var now = new Date(), start = new Date(now), p = b.dataset.datePreset;
        if (p === 'mes') start = new Date(now.getFullYear(), now.getMonth(), 1);
        else if (p === 'tudo') { if (from) from.value = ''; if (to) to.value = ''; return; }
        else start.setDate(now.getDate() - (parseInt(p, 10) || 0));
        if (from) from.value = ymd(start);
        if (to) to.value = ymd(now);
      });
    });
    // Gaveta de filtros e totais
    var open = d.getElementById('rmOpenFilters');
    if (open) open.addEventListener('click', function () { app.classList.add('sheet-open'); });
    app.querySelectorAll('[data-rm-close]').forEach(function (b) {
      b.addEventListener('click', function () { app.classList.remove('sheet-open'); });
    });
    var tb = d.getElementById('rmTotBtn');
    if (tb) tb.addEventListener('click', function () {
      var o = app.classList.toggle('totals-open');
      tb.textContent = o ? '📊 Ocultar' : '📊 Ver totais';
      tb.setAttribute('aria-expanded', o ? 'true' : 'false');
    });
  }

  function list(opts) {
    var dataEl = d.getElementById(opts.data || 'rmData');
    var listEl = d.getElementById(opts.list || 'rmList');
    var more = d.getElementById(opts.more || 'rmMore');
    var sortSel = d.getElementById(opts.sortSelect || 'rmSort');
    if (!dataEl || !listEl) return;
    var rows = [];
    try { rows = JSON.parse(dataEl.textContent) || []; } catch (e) { rows = []; }
    var view = rows.slice(), shown = 0, step = opts.step || 40;
    var empty = opts.empty || 'Nada encontrado.<br>Toque em <b>Filtros</b> para mudar a pesquisa.';

    function renderMore() {
      if (shown >= view.length) return;
      var html = '', end = Math.min(view.length, shown + step);
      for (var i = shown; i < end; i++) html += opts.card(view[i], h);
      listEl.insertAdjacentHTML('beforeend', html);
      shown = end;
    }
    function reset() {
      listEl.innerHTML = ''; shown = 0;
      if (!view.length) { listEl.innerHTML = '<div class="rm-empty">' + empty + '</div>'; return; }
      renderMore();
    }
    if (sortSel) sortSel.addEventListener('change', function () {
      var fn = opts.sorts && opts.sorts[sortSel.value];
      view = rows.slice();
      if (fn) view.sort(function (a, b) { return fn(a, b, h); });
      reset();
      w.scrollTo({ top: 0, behavior: 'smooth' });
    });
    // Tocar no card abre/fecha os detalhes (botões e links funcionam normalmente).
    listEl.addEventListener('click', function (e) {
      if (e.target.closest('a,button,form,input,select,label,.rm-more')) return;
      var c = e.target.closest('.rm-card'); if (c) c.classList.toggle('open');
    });
    if (more && 'IntersectionObserver' in w) {
      new IntersectionObserver(function (en) { if (en[0].isIntersecting) renderMore(); }, { rootMargin: '600px' }).observe(more);
    } else {
      w.addEventListener('scroll', function () { if (w.innerHeight + w.scrollY > d.body.offsetHeight - 800) renderMore(); });
    }
    reset();
  }

  w.NexaMobileList = { list: list, h: h };
  if (d.readyState === 'loading') d.addEventListener('DOMContentLoaded', init); else init();
})(window, document);
