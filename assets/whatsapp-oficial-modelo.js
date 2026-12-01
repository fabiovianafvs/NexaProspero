/*
 * Seletor de modelo aprovado da API Oficial do WhatsApp (Meta).
 * Usado em WhatsApp > API Oficial, Campanhas, Cobranças e Atendimento.
 * HTML montado por waof_picker() (admin/_whatsapp_oficial_modelo.php):
 *   <div class="waof-pick" data-base="campo" data-selected='{"name":..,"lang":..,"body":[..],"header":[..]}' data-default-body='[..]'>
 *     <select data-waof-select> com <option data-tpl='{...modelo...}'>
 *     <input type="hidden" data-waof-name name="campo[name]"> <input type="hidden" data-waof-lang name="campo[lang]">
 *     <div data-waof-vars></div> <div data-waof-prev></div> <button data-waof-var="{{nome}}">…
 * Cada variável do modelo vira um campo campo[header][] / campo[body][]; os botões de variável
 * do sistema inserem {{nome}} no campo que estava em foco.
 */
(function () {
  'use strict';
  const esc = (s) => String(s == null ? '' : s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' }[c]));
  const parse = (txt, def) => { try { const v = JSON.parse(txt || ''); return v == null ? def : v; } catch (e) { return def; } };

  function fill(text, keys, values) {
    return String(text || '').replace(/\{\{\s*([A-Za-z0-9_]+)\s*\}\}/g, (m, k) => {
      const i = (keys || []).indexOf(k);
      if (i < 0) return m;
      const v = String(values[i] == null ? '' : values[i]).trim();
      return v === '' ? '[' + m + ']' : v;
    });
  }

  function init(box) {
    if (!box || box.dataset.waofReady) return;
    box.dataset.waofReady = '1';
    const base = box.dataset.base || 'tpl';
    const sel = box.querySelector('[data-waof-select]');
    const hidName = box.querySelector('[data-waof-name]');
    const hidLang = box.querySelector('[data-waof-lang]');
    const varsBox = box.querySelector('[data-waof-vars]');
    const prev = box.querySelector('[data-waof-prev]');
    const selected = parse(box.dataset.selected, null);
    const defBody = parse(box.dataset.defaultBody, []);
    let lastInput = null;
    if (!sel) return;

    const current = () => { const o = sel.selectedOptions && sel.selectedOptions[0]; return o && o.dataset.tpl ? parse(o.dataset.tpl, null) : null; };

    function values(kind) {
      return Array.from(varsBox.querySelectorAll('input[data-kind="' + kind + '"]')).map((i) => i.value);
    }

    function render() {
      const t = current();
      if (!prev) return;
      if (!t) { prev.innerHTML = ''; return; }
      let html = '';
      if (t.header_format === 'TEXT' && t.header_text) html += '<b>' + esc(fill(t.header_text, t.header_vars, values('header'))) + '</b><br>';
      if (t.header_format === 'DOCUMENT') html += '<span class="waof-doc">📄 documento (o arquivo enviado)</span><br>';
      html += esc(fill(t.body, t.body_vars, values('body'))).replace(/\n/g, '<br>');
      if (t.footer) html += '<br><i class="waof-foot">' + esc(t.footer) + '</i>';
      if (t.buttons && t.buttons.length) html += '<div class="waof-btns">' + t.buttons.map((b) => '<span>' + esc(b) + '</span>').join('') + '</div>';
      prev.innerHTML = html;
    }

    function build() {
      const t = current();
      if (hidName) hidName.value = t ? t.name : '';
      if (hidLang) hidLang.value = t ? t.lang : '';
      varsBox.innerHTML = '';
      if (!t) { render(); return; }
      const same = selected && selected.name === t.name && selected.lang === t.lang;
      const mk = (kind, key, i) => {
        const wrap = document.createElement('label');
        wrap.className = 'waof-var';
        const tag = document.createElement('span');
        tag.textContent = (kind === 'header' ? 'Título ' : '') + '{{' + key + '}}';
        const inp = document.createElement('input');
        inp.name = base + '[' + kind + '][]';
        inp.dataset.kind = kind;
        inp.maxLength = 1000;
        inp.autocomplete = 'off';
        let v = '';
        if (same) v = ((selected[kind] || [])[i]) || '';
        // Sugestão inicial: uma só = vai na última variável do corpo; várias = uma por posição.
        else if (kind === 'body' && defBody.length === 1) v = i === t.body_vars.length - 1 ? defBody[0] : '';
        else if (kind === 'body') v = defBody[i] || '';
        inp.value = v;
        inp.placeholder = 'Texto ou variável do sistema';
        inp.addEventListener('focus', () => { lastInput = inp; });
        inp.addEventListener('input', render);
        wrap.appendChild(tag);
        wrap.appendChild(inp);
        varsBox.appendChild(wrap);
      };
      (t.header_vars || []).forEach((k, i) => mk('header', k, i));
      (t.body_vars || []).forEach((k, i) => mk('body', k, i));
      if (!(t.header_vars || []).length && !(t.body_vars || []).length) {
        varsBox.innerHTML = '<div class="waof-mut">Este modelo não tem variáveis: o texto vai exatamente como aprovado.</div>';
      }
      render();
    }

    box.querySelectorAll('[data-waof-var]').forEach((b) => b.addEventListener('mousedown', (e) => e.preventDefault()));
    box.querySelectorAll('[data-waof-var]').forEach((b) => b.addEventListener('click', () => {
      const inp = lastInput && box.contains(lastInput) ? lastInput : varsBox.querySelector('input');
      if (!inp) return;
      const tok = b.getAttribute('data-waof-var');
      const s = inp.selectionStart == null ? inp.value.length : inp.selectionStart;
      const e = inp.selectionEnd == null ? inp.value.length : inp.selectionEnd;
      inp.value = inp.value.slice(0, s) + tok + inp.value.slice(e);
      inp.focus();
      inp.setSelectionRange(s + tok.length, s + tok.length);
      render();
    }));
    sel.addEventListener('change', build);
    build();
  }

  /** Valores do seletor (Atendimento manda por fetch): {name, lang, header:[], body:[]}. */
  function value(box) {
    const o = box && box.querySelector('[data-waof-select]');
    const t = o && o.selectedOptions[0] && o.selectedOptions[0].dataset.tpl ? parse(o.selectedOptions[0].dataset.tpl, null) : null;
    if (!t) return null;
    const get = (k) => Array.from(box.querySelectorAll('input[data-kind="' + k + '"]')).map((i) => i.value);
    return { name: t.name, lang: t.lang, header: get('header'), body: get('body') };
  }

  window.NexaWaOf = { init, value, scan: (root) => (root || document).querySelectorAll('.waof-pick').forEach(init) };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', () => window.NexaWaOf.scan());
  else window.NexaWaOf.scan();
})();
