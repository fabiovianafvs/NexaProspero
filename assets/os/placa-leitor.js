/*
 * Leitura da placa por foto (pesquisa da O.S. Mobile).
 * Com Agentes de IA na empresa: a foto reduzida vai para admin/os_placa_ler.php (mais precisa).
 * Sem IA: lê no próprio aparelho com Tesseract.js (baixado da internet na primeira vez).
 * Uso: NexaPlaca.ligar({botao, campo, arquivo, url, csrf, ia})
 */
(function () {
  'use strict';
  var TESSERACT_URL = 'https://cdn.jsdelivr.net/npm/tesseract.js@5/dist/tesseract.min.js';
  var PLACA = /^[A-Z]{3}[0-9][A-Z0-9][0-9]{2}$/;
  var LETRA = { '0': 'O', '1': 'I', '2': 'Z', '4': 'A', '5': 'S', '6': 'G', '7': 'T', '8': 'B' };
  var NUMERO = { O: '0', Q: '0', D: '0', U: '0', I: '1', L: '1', J: '1', Z: '2', A: '4', S: '5', G: '6', T: '7', B: '8' };

  // Reduz a foto (celular tira fotos de 4 a 12 MB) e devolve um JPEG.
  function reduzir(file, max) {
    return new Promise(function (ok, erro) {
      var img = new Image();
      var url = URL.createObjectURL(file);
      img.onload = function () {
        var esc = Math.min(1, max / Math.max(img.width, img.height));
        var c = document.createElement('canvas');
        c.width = Math.round(img.width * esc); c.height = Math.round(img.height * esc);
        c.getContext('2d').drawImage(img, 0, 0, c.width, c.height);
        URL.revokeObjectURL(url);
        c.toBlob(function (b) { b ? ok({ blob: b, canvas: c }) : erro(new Error('Não foi possível ler a foto.')); }, 'image/jpeg', 0.85);
      };
      img.onerror = function () { URL.revokeObjectURL(url); erro(new Error('Não foi possível abrir a foto.')); };
      img.src = url;
    });
  }

  // Corrige trocas comuns do OCR pela posição (letras nas 3 primeiras, números onde a placa tem número).
  // Devolve {placa, trocas} ou null; mais de 2 trocas = provavelmente não é placa.
  function corrigir(s) {
    if (s.length !== 7) return null;
    var out = '', trocas = 0;
    for (var i = 0; i < 7; i++) {
      var ch = s[i], novo;
      if (i < 3) novo = /[A-Z]/.test(ch) ? ch : (LETRA[ch] || '');
      else if (i === 4) novo = /[A-Z0-9]/.test(ch) ? ch : '';
      else novo = /[0-9]/.test(ch) ? ch : (NUMERO[ch] || '');
      if (!novo) return null;
      if (novo !== ch) trocas++;
      out += novo;
    }
    return PLACA.test(out) && trocas <= 2 ? { placa: out, trocas: trocas } : null;
  }

  // Procura a placa no texto lido: fica com a que precisou de menos correções
  // (linha com exatamente 7 caracteres conta a favor).
  function acharPlaca(texto) {
    var bruto = String(texto || '').toUpperCase();
    var tentativas = bruto.split(/\n+/).map(function (l) { return l.replace(/[^A-Z0-9]/g, ''); });
    tentativas.push(bruto.replace(/[^A-Z0-9]/g, ''));
    var melhor = null;
    tentativas.forEach(function (linha, idx) {
      var s = linha.replace(/BRASIL|BRAZIL|MERCOSUL/g, '');
      for (var i = 0; i + 7 <= s.length; i++) {
        var c = corrigir(s.substr(i, 7));
        if (!c) continue;
        var nota = c.trocas - (s.length === 7 ? 0.5 : 0) + (idx === tentativas.length - 1 ? 0.25 : 0);
        if (!melhor || nota < melhor.nota) melhor = { placa: c.placa, nota: nota };
      }
    });
    return melhor ? melhor.placa : '';
  }

  var carregando = null;
  function carregarTesseract() {
    if (window.Tesseract) return Promise.resolve(window.Tesseract);
    if (carregando) return carregando;
    carregando = new Promise(function (ok, erro) {
      var s = document.createElement('script');
      s.src = TESSERACT_URL; s.async = true;
      s.onload = function () { window.Tesseract ? ok(window.Tesseract) : erro(new Error('Leitor indisponível.')); };
      s.onerror = function () { carregando = null; erro(new Error('Sem internet para baixar o leitor de placa.')); };
      document.head.appendChild(s);
    });
    return carregando;
  }

  // Preto e branco com contraste alto ajuda o OCR com o fundo da placa Mercosul.
  function realcar(canvas) {
    var c = document.createElement('canvas');
    c.width = canvas.width; c.height = canvas.height;
    var ctx = c.getContext('2d');
    ctx.drawImage(canvas, 0, 0);
    var d = ctx.getImageData(0, 0, c.width, c.height), px = d.data, soma = 0, n = px.length / 4;
    for (var i = 0; i < px.length; i += 4) { var g = 0.299 * px[i] + 0.587 * px[i + 1] + 0.114 * px[i + 2]; px[i] = g; soma += g; }
    var media = soma / n;
    for (var j = 0; j < px.length; j += 4) { var v = px[j] < media * 0.85 ? 0 : 255; px[j] = px[j + 1] = px[j + 2] = v; }
    ctx.putImageData(d, 0, 0);
    return c;
  }

  function lerNoAparelho(canvas, aviso) {
    aviso('Preparando o leitor (na primeira vez pode demorar)...');
    return carregarTesseract().then(function (T) {
      return T.createWorker('eng').then(function (w) {
        return w.setParameters({ tessedit_char_whitelist: 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789-', tessedit_pageseg_mode: '11' })
          .then(function () { aviso('Lendo a placa...'); return w.recognize(canvas); })
          .then(function (r1) {
            var p = acharPlaca(r1.data && r1.data.text);
            if (p) return p;
            return w.recognize(realcar(canvas)).then(function (r2) { return acharPlaca(r2.data && r2.data.text); });
          })
          .then(function (p) { w.terminate(); return p; }, function (e) { w.terminate(); throw e; });
      });
    });
  }

  function lerNaIA(blob, opt) {
    var fd = new FormData();
    fd.append('csrf', opt.csrf);
    fd.append('foto', blob, 'placa.jpg');
    return fetch(opt.url, { method: 'POST', body: fd, credentials: 'same-origin' })
      .then(function (r) { return r.json().catch(function () { return { ok: false, message: 'Falha na comunicação com o servidor.' }; }); })
      .then(function (d) {
        if (d && d.ok) return { placa: d.placa || '', mensagem: d.message || '' };
        if (d && d.ia === false) return null; // IA desligada: lê no aparelho
        throw new Error((d && d.message) || 'Não foi possível ler a placa.');
      });
  }

  function ligar(opt) {
    var botao = opt.botao, campo = opt.campo, arquivo = opt.arquivo;
    if (!botao || !campo || !arquivo) return;
    var textoOriginal = botao.innerHTML;
    function aviso(t) { botao.setAttribute('aria-label', t); botao.title = t; if (opt.status) opt.status.textContent = t; }
    function fim(t) { botao.disabled = false; botao.classList.remove('lendo'); botao.innerHTML = textoOriginal; if (opt.status) opt.status.textContent = t || ''; }
    botao.addEventListener('click', function () { arquivo.value = ''; arquivo.click(); });
    arquivo.addEventListener('change', function () {
      var f = arquivo.files && arquivo.files[0];
      if (!f) return;
      botao.disabled = true; botao.classList.add('lendo'); aviso('Lendo a placa...');
      reduzir(f, 1600).then(function (img) {
        var viaIA = opt.ia ? lerNaIA(img.blob, opt) : Promise.resolve(null);
        return viaIA.then(function (r) {
          if (r) return r;
          return lerNoAparelho(img.canvas, aviso).then(function (p) {
            return { placa: p, mensagem: p ? '' : 'Não consegui ler a placa. Aproxime a câmera da placa e tente de novo, ou digite.' };
          });
        });
      }).then(function (r) {
        if (r.placa) {
          campo.value = r.placa;
          campo.focus();
          campo.classList.add('placa-lida');
          setTimeout(function () { campo.classList.remove('placa-lida'); }, 1600);
          fim('Placa ' + r.placa + ' lida. Confira e toque em Filtrar.');
        } else {
          fim('');
          alert(r.mensagem || 'Não consegui ler a placa.');
        }
      }).catch(function (e) { fim(''); alert(e && e.message ? e.message : 'Não foi possível ler a placa.'); });
    });
  }

  window.NexaPlaca = { ligar: ligar, acharPlaca: acharPlaca };
})();
