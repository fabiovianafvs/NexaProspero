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
.cx-top{position:sticky;top:0;z-index:40;display:flex;align-items:center;gap:12px;padding:10px 20px;min-height:62px;background:#fff;border-bottom:1px solid #dbe4f0;box-shadow:0 6px 20px rgba(15,23,42,.05)}
.cx-burger{width:40px;height:40px;border:1px solid #dbe4f0;border-radius:12px;background:#fff;color:#0b1f5b;font-size:20px;cursor:pointer;display:grid;place-items:center;flex:0 0 auto}
.cx-burger:hover{background:#f1f5ff}
.cx-top-title{font-weight:900;color:#0b1f5b;font-size:16px;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.cx-top-right{margin-left:auto;display:flex;align-items:center;gap:12px;min-width:0}
.cx-company{display:flex;align-items:center;gap:8px;margin:0}
.cx-company label{font-size:12px;color:#64748b;font-weight:800}
.cx-company select{height:40px;max-width:330px;border:1px solid #dbe4f0;border-radius:12px;padding:0 10px;background:#fff;font:inherit;font-weight:750;color:#0f172a}
.cx-user{font-size:13px;color:#475569;font-weight:700;white-space:nowrap}
.cx-overlay{display:none}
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
  .cx-company label{display:none}
  .cx-company select{max-width:52vw}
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
    $companyViews = ['closures', 'documents', 'reports', 'catalog', 'products'];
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
    if ($companies) {
      echo '<form class="cx-company" method="get" action="index.php"><label for="cxCompany">Empresa</label><input type="hidden" name="view" value="' . $e(in_array($companyView, $companyViews, true) ? $companyView : 'closures') . '"><select id="cxCompany" name="company" onchange="this.form.submit()">';
      foreach ($companies as $c) echo '<option value="' . (int)$c['id'] . '"' . ((int)$c['id'] === $selected ? ' selected' : '') . '>' . $e($c['name'] ?? '') . '</option>';
      echo '</select></form>';
    }
    $name = function_exists('accountant_name') ? accountant_name() : '';
    if ($name !== '') echo '<span class="cx-user">' . $e($name) . '</span>';
    echo '</div></header>';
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
})();
</script>
JS;
  }
}
