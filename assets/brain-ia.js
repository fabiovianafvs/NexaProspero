/* Nexa Brain com IA — conversa, Análise do dia e "Explicar com IA" (usa admin/brain_ia_api.php). */
(() => {
  const cfg = window.NEXA_BIA || {};
  const api = 'brain_ia_api.php';

  /* Markdown simples e seguro: escapa tudo e depois aplica títulos, negrito, listas e tabelas. */
  const esc = (s) => String(s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const inline = (s) => esc(s)
    .replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>')
    .replace(/(^|[\s(])\*(?!\s)([^*]+?)\*(?=[\s).,;:!?]|$)/g, '$1<strong>$2</strong>')
    .replace(/`([^`]+)`/g, '<code>$1</code>');
  const md = (text) => {
    const lines = String(text || '').replace(/\r/g, '').split('\n');
    let html = '';
    let list = '';
    let table = [];
    const closeList = () => { if (list) { html += `</${list}>`; list = ''; } };
    const closeTable = () => {
      if (!table.length) return;
      const rows = table.filter((r) => !/^\s*\|?\s*:?-{2,}/.test(r));
      html += '<div class="bia-table"><table>' + rows.map((r, i) => {
        const cells = r.trim().replace(/^\|/, '').replace(/\|$/, '').split('|');
        const tag = i === 0 ? 'th' : 'td';
        return '<tr>' + cells.map((c) => `<${tag}>${inline(c.trim())}</${tag}>`).join('') + '</tr>';
      }).join('') + '</table></div>';
      table = [];
    };
    for (const raw of lines) {
      const line = raw.trimEnd();
      if (/^\s*\|.*\|\s*$/.test(line)) { closeList(); table.push(line); continue; }
      closeTable();
      let m;
      if ((m = line.match(/^\s*#{1,6}\s+(.+)$/))) { closeList(); html += `<h4>${inline(m[1])}</h4>`; continue; }
      if ((m = line.match(/^\s*(?:[-*•])\s+(.+)$/))) { if (list !== 'ul') { closeList(); html += '<ul>'; list = 'ul'; } html += `<li>${inline(m[1])}</li>`; continue; }
      if ((m = line.match(/^\s*\d+[.)]\s+(.+)$/))) { if (list !== 'ol') { closeList(); html += '<ol>'; list = 'ol'; } html += `<li>${inline(m[1])}</li>`; continue; }
      closeList();
      if (line.trim() === '') continue;
      html += `<p>${inline(line)}</p>`;
    }
    closeList();
    closeTable();
    return html;
  };

  const post = async (body, timeoutMs = 120000) => {
    const controller = new AbortController();
    const timer = window.setTimeout(() => controller.abort(), timeoutMs);
    try {
      const res = await fetch(api, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        body: JSON.stringify({ ...body, csrf: cfg.csrf || '' }),
        signal: controller.signal,
        credentials: 'same-origin',
      });
      let data = null;
      try { data = await res.json(); } catch (_) {}
      if (!data) return { ok: false, answer: `Falha na comunicação (HTTP ${res.status}).` };
      return data;
    } catch (e) {
      return { ok: false, answer: e && e.name === 'AbortError' ? 'A IA demorou além do esperado. Tente novamente.' : 'Falha de comunicação. Tente novamente.' };
    } finally {
      window.clearTimeout(timer);
    }
  };

  const setBusy = (v) => { window.NEXA_BRAIN_BUSY = !!v; };

  /* ---------- Conversa ---------- */
  const form = document.getElementById('brainForm');
  const input = document.getElementById('brainQuestion');
  const box = document.getElementById('brainMessages');
  const restEl = document.getElementById('biaRestantes');
  if (form && input && box && form.dataset.ia === '1') {
    const submit = form.querySelector('button[type="submit"]');
    let busy = false;
    const add = (content, who, isMd) => {
      const el = document.createElement('div');
      el.className = `brain-message brain-${who}` + (isMd ? ' bia-md' : '');
      if (isMd) el.innerHTML = md(content); else el.textContent = content;
      box.appendChild(el);
      box.scrollTop = box.scrollHeight;
      return el;
    };
    (cfg.hist || []).forEach((h) => { add(h.q, 'user', false); add(h.a, 'bot', true); });
    const lock = (v) => {
      busy = v; setBusy(v);
      input.disabled = v; if (submit) submit.disabled = v;
      document.querySelectorAll('.brain-chips [data-q]').forEach((b) => { b.disabled = v; });
    };
    const ask = async (question) => {
      const q = String(question || '').trim();
      if (!q || busy) return;
      add(q, 'user', false);
      input.value = '';
      const wait = add('Consultando os dados da empresa…', 'bot', false);
      wait.classList.add('bia-wait');
      lock(true);
      const r = await post({ action: 'perguntar', question: q });
      wait.classList.remove('bia-wait');
      if (r.ok) { wait.classList.add('bia-md'); wait.innerHTML = md(r.answer); }
      else { wait.classList.add('bia-erro'); wait.textContent = r.answer || 'Não foi possível responder agora.'; }
      if (restEl && typeof r.restantes === 'number') restEl.textContent = String(r.restantes);
      box.scrollTop = box.scrollHeight;
      lock(false);
      input.focus();
    };
    form.addEventListener('submit', (e) => { e.preventDefault(); ask(input.value); });
    document.querySelectorAll('.brain-chips [data-q]').forEach((b) => b.addEventListener('click', () => ask(b.dataset.q)));
    const nova = document.getElementById('biaNova');
    if (nova) nova.addEventListener('click', async (e) => {
      e.preventDefault();
      if (busy) return;
      await post({ action: 'nova' }, 15000);
      box.querySelectorAll('.brain-message').forEach((m, i) => { if (i > 0) m.remove(); });
      input.focus();
    });
  }

  /* ---------- Análise do dia ---------- */
  const anBtn = document.getElementById('biaAnaliseBtn');
  const anOut = document.getElementById('biaAnaliseTexto');
  const anHora = document.getElementById('biaAnaliseHora');
  if (anOut && cfg.analise) { anOut.innerHTML = md(cfg.analise); anOut.hidden = false; }
  if (anBtn && anOut) {
    anBtn.addEventListener('click', async () => {
      if (anBtn.disabled) return;
      const again = !!cfg.analise;
      anBtn.disabled = true; setBusy(true);
      const label = anBtn.textContent;
      anBtn.textContent = 'Analisando…';
      anOut.hidden = false;
      anOut.classList.add('bia-wait');
      anOut.textContent = 'A IA está lendo os números de hoje (leva alguns segundos)…';
      const r = await post({ action: 'analise', force: again ? 1 : 0 });
      anOut.classList.remove('bia-wait');
      if (r.ok) {
        cfg.analise = r.answer;
        anOut.innerHTML = md(r.answer);
        if (anHora) anHora.textContent = 'Gerada às ' + (r.gerada_em || '');
        anBtn.textContent = 'Gerar de novo';
      } else {
        anOut.innerHTML = `<p class="bia-erro">${esc(r.answer || 'Não foi possível gerar agora.')}</p>`;
        anBtn.textContent = label;
      }
      anBtn.disabled = false; setBusy(false);
    });
  }

  /* ---------- Explicar com IA (alertas) ---------- */
  document.querySelectorAll('[data-bia-alert]').forEach((btn) => {
    btn.addEventListener('click', async () => {
      const id = btn.dataset.biaAlert;
      const out = document.querySelector(`[data-bia-out="${CSS.escape(id)}"]`);
      if (!out || btn.disabled) return;
      if (!out.hidden && out.dataset.loaded === '1') { out.hidden = true; return; }
      if (out.dataset.loaded === '1') { out.hidden = false; return; }
      btn.disabled = true; setBusy(true);
      out.hidden = false;
      out.classList.add('bia-wait');
      out.textContent = 'A IA está analisando este alerta…';
      const r = await post({ action: 'alerta', id: Number(id) });
      out.classList.remove('bia-wait');
      if (r.ok) {
        out.innerHTML = md(r.answer) + `<div class="bia-foot">✨ Explicação gerada pela IA${r.gerada_em ? ' em ' + esc(r.gerada_em) : ''}. Confira os números antes de decidir.</div>`;
        out.dataset.loaded = '1';
      } else {
        out.innerHTML = `<p class="bia-erro">${esc(r.answer || 'Não foi possível explicar agora.')}</p>`;
      }
      btn.disabled = false; setBusy(false);
    });
  });
})();
