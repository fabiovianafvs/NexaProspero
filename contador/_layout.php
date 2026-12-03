<?php
declare(strict_types=1);

/**
 * Central do Contador — moldura das telas com menu lateral à esquerda (mesmo modelo do menu do Nexa):
 * menu fixo no computador (pode ser recolhido pelo botão ☰, lembrado no navegador) e gaveta no celular.
 * Uso: depois do <body>, contador_shell_open([...]); no fim, contador_shell_close(); CSS em contador_shell_css().
 */

if (!function_exists('contador_shell_menu')) {
  /** Itens do menu: view => rótulo. As telas da empresa só aparecem com empresa liberada. */
  function contador_shell_menu(bool $hasCompanies): array {
    $items = [];
    if ($hasCompanies) {
      $items['closures'] = 'Fechamentos contábeis';
      $items['documents'] = 'Documentos fiscais';
      $items['reports'] = 'Relatórios fiscais';
      $items['inventory'] = 'Inventário';
      $items['catalog'] = 'Produtos';
      $items['products'] = 'Produtos movimentados';
    }
    $items['requests'] = 'Empresas e acessos';
    $items['settings'] = 'Minha conta';
    return $items;
  }
}

if (!function_exists('contador_shell_pending')) {
  /** Solicitações de acesso pendentes do contador (número no menu "Empresas e acessos"). */
  function contador_shell_pending(PDO $pdo, int $accountantId): int {
    try {
      $n = 0;
      foreach (accounting_accountant_requests($pdo, $accountantId) as $r) if (strtoupper((string)($r['status'] ?? '')) === 'PENDENTE') $n++;
      return $n;
    } catch (Throwable $e) {
      return 0;
    }
  }
}

if (!function_exists('contador_company_cnpjs')) {
  /** CNPJ de cada empresa liberada (para pesquisar no seletor F8). Só as empresas já conferidas. */
  function contador_company_cnpjs(PDO $pdo, array $companies): array {
    $ids = array_values(array_filter(array_map(static fn($c) => (int)($c['id'] ?? 0), $companies)));
    if (!$ids) return [];
    try {
      $st = $pdo->prepare('SELECT company_id, MAX(company_cnpj) cnpj FROM fiscal_company_config WHERE company_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') GROUP BY company_id');
      $st->execute($ids);
      $out = [];
      foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) $out[(int)$r['company_id']] = preg_replace('/\D+/', '', (string)$r['cnpj']) ?: '';
      return $out;
    } catch (Throwable $e) {
      return [];
    }
  }
}

if (!function_exists('contador_shell_css')) {
  function contador_shell_css(): string {
    return <<<'CSS'
.cx-side{position:fixed;inset:0 auto 0 0;width:264px;z-index:60;display:flex;flex-direction:column;background:linear-gradient(180deg,#0b1f5b,#2454d6 52%,#1e40af);color:#fff;box-shadow:18px 0 54px rgba(15,23,42,.16);transition:transform .22s ease}
.cx-side-head{display:flex;align-items:center;justify-content:space-between;gap:10px;padding:18px 16px 14px;border-bottom:1px solid rgba(255,255,255,.12)}
.cx-brand{display:flex;align-items:center;gap:12px;color:#fff;text-decoration:none;min-width:0}
.cx-logo{width:44px;height:44px;border-radius:15px;background:#fff;display:grid;place-items:center;overflow:hidden;box-shadow:0 12px 28px rgba(0,0,0,.18);flex:0 0 auto}
.cx-logo img{width:100%;height:100%;object-fit:contain;padding:3px}
.cx-brand strong{display:block;font-size:15px;line-height:1.1}
.cx-brand small{display:block;margin-top:3px;font-size:11px;color:rgba(255,255,255,.72);font-weight:700}
.cx-side-close{display:none;width:36px;height:36px;border:1px solid rgba(255,255,255,.2);border-radius:12px;background:rgba(255,255,255,.1);color:#fff;font-size:22px;line-height:1;cursor:pointer}
.cx-nav{padding:12px 10px 18px;overflow:auto;display:flex;flex-direction:column;gap:6px;flex:1}
.cx-nav a{display:flex;align-items:center;gap:8px;padding:11px 12px;border-radius:14px;color:rgba(255,255,255,.92);background:rgba(255,255,255,.055);border:1px solid rgba(255,255,255,.08);text-decoration:none;font-weight:850;font-size:14px;line-height:1.2}
.cx-nav a:hover{background:rgba(255,255,255,.13);color:#fff}
.cx-nav a.active{background:rgba(255,255,255,.2);color:#fff;box-shadow:inset 4px 0 0 #00b8ff}
.cx-nav .cx-count{margin-left:auto;display:inline-flex;min-width:20px;height:20px;align-items:center;justify-content:center;border-radius:999px;background:#f59e0b;color:#fff;font-size:11px;padding:0 6px}
.cx-nav .cx-sub{display:block;padding:12px 10px 2px;color:rgba(255,255,255,.55);font-size:10px;text-transform:uppercase;font-weight:950;letter-spacing:.07em}
.cx-nav a.cx-logout{margin-top:auto;color:#fee2e2;background:rgba(239,68,68,.14);border-color:rgba(254,202,202,.2)}
.cx-main{margin-left:264px;min-height:100vh;transition:margin-left .22s ease}
.cx-top{position:sticky;top:0;z-index:40;display:flex;align-items:center;gap:12px;padding:7px 18px;min-height:54px;background:#fff;border-bottom:1px solid #dbe4f0;box-shadow:0 6px 20px rgba(15,23,42,.05)}
.cx-burger{width:40px;height:40px;border:1px solid #dbe4f0;border-radius:12px;background:#fff;color:#0b1f5b;font-size:20px;cursor:pointer;display:grid;place-items:center;flex:0 0 auto}
.cx-burger:hover{background:#f1f5ff}
.cx-top-title{font-weight:900;color:#0b1f5b;font-size:16px;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.cx-top-right{margin-left:auto;display:flex;align-items:center;gap:12px;min-width:0}
.cx-company-btn{display:inline-flex;align-items:center;gap:8px;height:40px;max-width:380px;border:1px solid #dbe4f0;border-radius:12px;padding:0 8px 0 12px;background:#fff;font:inherit;font-weight:800;color:#0f172a;cursor:pointer}
.cx-company-btn:hover{border-color:#2454d6;background:#f5f8ff}
.cx-company-btn span{overflow:hidden;text-overflow:ellipsis;white-space:nowrap;min-width:0}
.cx-company-btn small{color:#64748b;font-weight:800;font-size:11px}
.cx-company-btn kbd,.cx-modal kbd{font:inherit;font-size:11px;font-weight:900;color:#1e3a8a;background:#e8efff;border:1px solid #c7d7fb;border-radius:6px;padding:2px 6px}
.cx-modal{position:fixed;inset:0;z-index:200;background:rgba(15,23,42,.45);display:flex;align-items:flex-start;justify-content:center;padding:9vh 14px 14px}
.cx-modal[hidden]{display:none}
.cx-modal-box{width:min(560px,100%);max-height:78vh;display:flex;flex-direction:column;background:#fff;border-radius:18px;box-shadow:0 30px 80px rgba(15,23,42,.35);overflow:hidden}
.cx-modal-head{display:flex;align-items:center;justify-content:space-between;gap:10px;padding:14px 16px;border-bottom:1px solid #e5edf8}
.cx-modal-head strong{color:#0b1f5b;font-size:16px}
.cx-modal-head button{width:34px;height:34px;border:1px solid #dbe4f0;border-radius:10px;background:#fff;font-size:20px;line-height:1;cursor:pointer}
.cx-modal-search{margin:12px 16px 8px;height:42px;border:1px solid #cdd9ec;border-radius:12px;padding:0 12px;font:inherit;font-size:15px}
.cx-modal-search:focus{outline:none;border-color:#2454d6;box-shadow:0 0 0 3px rgba(36,84,214,.14)}
.cx-company-list{overflow:auto;padding:4px 8px 8px}
.cx-company-list a{display:flex;align-items:center;gap:10px;padding:10px 12px;border-radius:12px;color:#0f172a;text-decoration:none}
.cx-company-list a b{flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-weight:800}
.cx-company-list a small{color:#64748b;font-size:12px;white-space:nowrap}
.cx-company-list a.cur b:after{content:" · atual";color:#047857;font-size:12px}
.cx-company-list a.on,.cx-company-list a:hover{background:#eaf1ff}
.cx-company-list a[hidden],.cx-company-list .cx-none[hidden]{display:none}
.cx-company-list .cx-none{padding:16px;color:#64748b;text-align:center}
.cx-modal-foot{padding:9px 16px;border-top:1px solid #e5edf8;color:#64748b;font-size:12px}
.cx-user{font-size:13px;color:#475569;font-weight:700;white-space:nowrap}
.cx-overlay{display:none}
/* Telas largas e compactas: aproveitam toda a largura (dentro da moldura). */
.cx-main .page{max-width:none;margin:0;padding:12px 18px 18px}
.cx-main .hero,.cx-main .head{margin-bottom:10px;gap:12px}
.cx-main .hero h1,.cx-main .head h1{font-size:22px;letter-spacing:-.02em}
.cx-main .hero p,.cx-main .head p{margin-top:2px;font-size:13px}
.cx-main .card{padding:14px 16px;border-radius:16px;margin-bottom:10px}
.cx-main .card h2{font-size:18px;margin-bottom:8px}
.cx-main .kpis{grid-template-columns:repeat(auto-fit,minmax(125px,1fr));gap:8px;margin-bottom:10px}
.cx-main .kpi{padding:10px 12px;border-radius:14px}
.cx-main .kpi strong{font-size:18px;margin-top:3px}
.cx-main .note{font-size:12.5px;padding:8px 10px;margin-top:8px}
.cx-main .btn{height:36px;font-size:13px;padding:0 12px;border-radius:10px}
.cx-main .filters{grid-template-columns:repeat(auto-fill,minmax(165px,1fr));gap:8px}
.cx-main .filters label{margin-bottom:4px}
.cx-main .filters input,.cx-main .filters select{height:36px;font-size:13.5px;border-radius:10px}
.cx-main .table th,.cx-main .table td{padding:7px 8px;font-size:12.5px}
.cx-main .group-head{padding:9px 14px}
.cx-main .group-head h3{font-size:15px}
.cx-main .group-empty{padding:12px;font-size:13px}
.cx-main .results-head{margin-bottom:8px}
.cx-main .results-head h2{font-size:18px}
.cx-main .closure{padding:12px 0}
.cx-main .card>p.muted{font-size:13px;margin:0 0 8px}
.cx-main .grid{grid-template-columns:repeat(auto-fill,minmax(230px,1fr));gap:8px}
.cx-main .field{padding:8px 10px;border-radius:12px}
@media(min-width:921px){
  body.cx-collapsed .cx-side{transform:translateX(-106%)}
  body.cx-collapsed .cx-main{margin-left:0}
}
@media(max-width:920px){
  .cx-side{transform:translateX(-106%);width:min(300px,86vw)}
  .cx-side-close{display:grid;place-items:center}
  .cx-main{margin-left:0}
  body.cx-open .cx-side{transform:translateX(0)}
  body.cx-open .cx-overlay{display:block;position:fixed;inset:0;z-index:55;background:rgba(15,23,42,.42)}
  .cx-user{display:none}
  .cx-company-btn{max-width:58vw}
  .cx-company-btn small,.cx-company-btn kbd{display:none}
}
@media(max-width:520px){.cx-top{padding:8px 10px;gap:8px}.cx-top-title{display:none}}
@media print{.cx-side,.cx-top,.cx-overlay{display:none!important}.cx-main{margin-left:0!important}}
CSS;
  }
}

if (!function_exists('contador_shell_open')) {
  /**
   * $o: active (view do menu), title (título da barra), companies (empresas liberadas), selected (empresa),
   * pending (solicitações pendentes), company_view (tela para onde o seletor de empresa leva).
   */
  function contador_shell_open(array $o): void {
    $e = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $companies = (array)($o['companies'] ?? []);
    $selected = (int)($o['selected'] ?? 0);
    $active = (string)($o['active'] ?? '');
    $pending = (int)($o['pending'] ?? 0);
    $companyView = (string)($o['company_view'] ?? 'closures');
    $items = contador_shell_menu((bool)$companies);
    $companyViews = ['closures', 'documents', 'reports', 'inventory', 'catalog', 'products'];
    echo '<div class="cx-overlay" data-cx-close></div>';
    echo '<aside class="cx-side" aria-label="Menu da Central do Contador">';
    echo '<div class="cx-side-head"><a class="cx-brand" href="index.php' . ($selected > 0 ? '?company=' . $selected : '') . '"><span class="cx-logo"><img src="/assets/logo-nexa-v6-2.png" alt="Nexa Próspero"></span><span><strong>Central do Contador</strong><small>Próspero · área contábil e fiscal</small></span></a><button class="cx-side-close" type="button" aria-label="Fechar menu" data-cx-close>×</button></div>';
    echo '<nav class="cx-nav">';
    $subShown = false;
    foreach ($items as $view => $label) {
      if (!$subShown && in_array($view, $companyViews, true)) { echo '<span class="cx-sub">Empresa</span>'; $subShown = true; }
      if ($view === 'requests') echo '<span class="cx-sub">Conta</span>';
      $href = 'index.php?' . (in_array($view, $companyViews, true) && $selected > 0 ? 'company=' . $selected . '&' : '') . 'view=' . $view;
      $count = $view === 'requests' && $pending > 0 ? '<span class="cx-count">' . $pending . '</span>' : '';
      echo '<a class="' . ($view === $active ? 'active' : '') . '" href="' . $e($href) . '">' . $e($label) . $count . '</a>';
    }
    echo '<a class="cx-logout" href="logout.php">Sair</a></nav></aside>';
    echo '<div class="cx-main"><header class="cx-top"><button class="cx-burger" type="button" aria-label="Abrir ou recolher o menu" data-cx-toggle>☰</button>';
    echo '<div class="cx-top-title">' . $e($o['title'] ?? 'Central do Contador') . '</div><div class="cx-top-right">';
    $modal = '';
    if ($companies) {
      $cnpjs = (array)($o['cnpjs'] ?? []);
      $target = in_array($companyView, $companyViews, true) ? $companyView : 'closures';
      $curName = 'Escolher empresa';
      foreach ($companies as $c) if ((int)$c['id'] === $selected) $curName = (string)($c['name'] ?? '');
      echo '<button type="button" class="cx-company-btn" data-cx-company title="Trocar a empresa (F8)"><small>Empresa</small><span>' . $e($curName) . '</span><kbd>F8</kbd></button>';
      $fmt = static function (string $d): string {
        return strlen($d) === 14 ? substr($d, 0, 2) . '.' . substr($d, 2, 3) . '.' . substr($d, 5, 3) . '/' . substr($d, 8, 4) . '-' . substr($d, 12, 2) : $d;
      };
      $modal .= '<div class="cx-modal" id="cxCompanyModal" hidden><div class="cx-modal-box" role="dialog" aria-modal="true" aria-label="Selecionar empresa">';
      $modal .= '<div class="cx-modal-head"><strong>Selecionar a empresa para trabalhar</strong><button type="button" data-cx-mclose aria-label="Fechar">×</button></div>';
      $modal .= '<input class="cx-modal-search" id="cxCompanySearch" type="search" placeholder="Pesquisar pelo nome ou CNPJ" autocomplete="off">';
      $modal .= '<div class="cx-company-list" id="cxCompanyList">';
      foreach ($companies as $c) {
        $id = (int)$c['id'];
        $cnpj = (string)($cnpjs[$id] ?? '');
        $search = mb_strtolower((string)($c['name'] ?? '')) . ' ' . $cnpj . ' ' . $fmt($cnpj);
        $modal .= '<a href="index.php?company=' . $id . '&amp;view=' . $e($target) . '" data-s="' . $e($search) . '" class="' . ($id === $selected ? 'cur' : '') . '"><b>' . $e($c['name'] ?? '') . '</b>' . ($cnpj !== '' ? '<small>' . $e($fmt($cnpj)) . '</small>' : '') . '</a>';
      }
      $modal .= '<div class="cx-none" hidden>Nenhuma empresa encontrada.</div></div>';
      $modal .= '<div class="cx-modal-foot"><kbd>↑</kbd> <kbd>↓</kbd> escolher · <kbd>Enter</kbd> abrir · <kbd>Esc</kbd> fechar · <kbd>F8</kbd> abre esta janela em qualquer tela</div></div></div>';
    }
    $name = function_exists('accountant_name') ? accountant_name() : '';
    if ($name !== '') echo '<span class="cx-user">' . $e($name) . '</span>';
    echo '</div></header>' . $modal;
  }
}

if (!function_exists('contador_shell_close')) {
  function contador_shell_close(): void {
    echo '</div>';
    echo <<<'JS'
<script>
(function(){
  var b=document.body,desk=window.matchMedia('(min-width:921px)');
  try{if(localStorage.getItem('nexa_contador_menu')==='0')b.classList.add('cx-collapsed');}catch(e){}
  document.querySelectorAll('[data-cx-toggle]').forEach(function(btn){btn.addEventListener('click',function(){
    if(desk.matches){var c=b.classList.toggle('cx-collapsed');try{localStorage.setItem('nexa_contador_menu',c?'0':'1');}catch(e){}}
    else b.classList.toggle('cx-open');
  });});
  document.querySelectorAll('[data-cx-close]').forEach(function(el){el.addEventListener('click',function(){b.classList.remove('cx-open');});});
  document.addEventListener('keydown',function(e){if(e.key==='Escape')b.classList.remove('cx-open');});
  // Seletor de empresa (F8)
  var m=document.getElementById('cxCompanyModal');
  if(m){
    var q=document.getElementById('cxCompanySearch'),items=[].slice.call(m.querySelectorAll('#cxCompanyList a')),none=m.querySelector('.cx-none'),idx=-1;
    var norm=function(t){return String(t||'').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g,'');};
    var shown=function(){return items.filter(function(a){return !a.hidden;});};
    var mark=function(i){var v=shown();v.forEach(function(a){a.classList.remove('on');});if(!v.length){idx=-1;return;}idx=Math.max(0,Math.min(i,v.length-1));v[idx].classList.add('on');v[idx].scrollIntoView({block:'nearest'});};
    var filter=function(){var t=norm(q.value).trim(),d=t.replace(/\D+/g,'');items.forEach(function(a){var s=norm(a.dataset.s);a.hidden=t!==''&&s.indexOf(t)<0&&!(d.length>=3&&s.replace(/\D+/g,'').indexOf(d)>=0);});none.hidden=shown().length>0;var cur=shown().findIndex(function(a){return a.classList.contains('cur');});mark(t===''&&cur>=0?cur:0);};
    var open=function(){b.classList.remove('cx-open');m.hidden=false;q.value='';filter();setTimeout(function(){q.focus();},10);};
    var close=function(){m.hidden=true;};
    document.querySelectorAll('[data-cx-company]').forEach(function(x){x.addEventListener('click',open);});
    m.querySelector('[data-cx-mclose]').addEventListener('click',close);
    m.addEventListener('click',function(e){if(e.target===m)close();});
    q.addEventListener('input',filter);
    document.addEventListener('keydown',function(e){
      if(e.key==='F8'){e.preventDefault();if(m.hidden)open();else close();return;}
      if(m.hidden)return;
      if(e.key==='Escape'){e.preventDefault();close();}
      else if(e.key==='ArrowDown'){e.preventDefault();mark(idx+1);}
      else if(e.key==='ArrowUp'){e.preventDefault();mark(idx-1);}
      else if(e.key==='Enter'){var v=shown();if(v[idx]){e.preventDefault();location.href=v[idx].href;}}
    });
  }
})();
</script>
JS;
  }
}
