<?php
declare(strict_types=1);

// Padrão visual das telas de Compras (mesmo padrão do CRM): tela larga, título, botões, links de
// navegação, filtros, cartões, abas, totais e tabelas iguais em todas as telas, e impressão compacta.
// Cada tela continua com o seu CSS (prefixos cl-, cc-, cm-, c33, c36, cr37, ch38, c32-, cx-, cpe-,
// cr-, cp-, compras-); este CSS vem com especificidade maior (.cmp.cmp) e só ajusta a aparência.
// Uso: compras_ui_topbar('Título', 'menu') no lugar de admin_topbar e a classe "cmp" no bloco da tela.
require_once __DIR__ . '/_tela_impressao.php';

if (!function_exists('compras_ui_css')) {
  function compras_ui_css(): string {
    $card = ':is(.cl-box,.cc-box,.cm-card,.c33-card,.c36-card,.cr37-card,.ch38-card,.c32-card,.cx-card,.cpe-card,.cr-card,.cp-card,.compras-filter,.compras-note)';
    $btn = ':is(button:not(.ntg-head-label):not(.cl-modal-x),.cl-btn,.cc-btn,.c33-btn,.cx-btn,.cpe-btn,.cr-btn,.cp-btn,.cm-action,input[type=submit])';
    $btn2 = ':is(.cl-btn-alt,.cl-secondary,.cx-link,.cr-link,.cp-link,.c32-links a,.c33-row.c33-hide a,.cm-tab,.cl-step)';
    $nav = ':is(.c33-row.c33-hide,.c32-links,.cmp-navp)';
    return '<style id="compras-ui">'
      // Tela e títulos
      . '.cmp.cmp{width:auto;max-width:none;margin:6px 0 0;padding:0 4px;color:#0f172a;box-sizing:border-box;font-family:inherit;font-size:14px;line-height:1.4}'
      . '.cmp.cmp [hidden]{display:none!important}.cmp.cmp.cmp-print-head{margin:0;padding:0}'
      . '.cmp.cmp h1{font-size:21px;line-height:1.2;margin:2px 0 8px;color:var(--admin-primary,#0b1f5b);letter-spacing:-.01em}'
      . '.cmp.cmp h2{font-size:15px;margin:0 0 8px;color:#0b1f5b}'
      . '.cmp.cmp>p{margin:0 0 8px;font-size:13px;color:#475569}'
      // Links de navegação (Voltar, Listas, Imprimir…) viram botões pequenos numa linha
      . '.cmp.cmp>p:has(>a){font-size:0;display:flex;flex-wrap:wrap;gap:6px;align-items:center}'
      . '.cmp.cmp ' . $nav . '{display:flex;flex-wrap:wrap;gap:6px;align-items:center;margin:0 0 10px;font-size:0}'
      // Cartões
      . '.cmp.cmp ' . $card . '{background:#fff;border:1px solid #dbe4f0;border-radius:12px;padding:12px;margin:0 0 10px;box-shadow:none}'
      // Botões
      . '.cmp.cmp ' . $btn . '{display:inline-flex;align-items:center;justify-content:center;gap:6px;min-height:36px;padding:0 14px;border-radius:9px;border:1px solid #1769aa;background:#1769aa;color:#fff;font:inherit;font-size:13px;font-weight:800;line-height:1.1;cursor:pointer;text-decoration:none;white-space:nowrap;box-shadow:none;width:auto}'
      . '.cmp.cmp ' . $btn . ':hover{filter:brightness(.95)}'
      . '.cmp.cmp ' . $btn . ':disabled{opacity:.5;cursor:not-allowed;filter:none}'
      . '.cmp.cmp.cmp :is(.cc-danger,.cr-btn.danger,.cmp-danger){background:#fff1f2;color:#b42318;border-color:#fecdd3}'
      . '.cmp.cmp>p>a,.cmp.cmp ' . $btn2 . ',.cmp.cmp td:last-child>a:only-child,.cmp.cmp :is(.cl-filters,.compras-filter,.c33-row,.c36-form,.cr37-fields,.ch38-filter,.cp-row,.cc-inline)>a{display:inline-flex;align-items:center;justify-content:center;gap:6px;min-height:32px;padding:0 12px;border-radius:9px;border:1px solid #b8c5d3;background:#fff;color:#1e293b;font-size:12.5px;font-weight:800;text-decoration:none;white-space:nowrap;cursor:pointer;line-height:1.1}'
      . '.cmp.cmp :is(.cpe-btn,.cl-btn,.cc-btn,.cr-btn,.cp-btn,.cx-btn,button[type=submit])~a:not([class*=btn]){display:inline-flex;align-items:center;min-height:32px;padding:0 12px;border-radius:9px;border:1px solid #b8c5d3;background:#fff;color:#1e293b;font-size:12.5px;font-weight:800;text-decoration:none;white-space:nowrap;margin-left:6px}'
      . '.cmp.cmp td:last-child>a:only-child{min-height:28px;padding:0 10px;font-size:12px}'
      . '.cmp.cmp>.card:has(>.compras-filter){background:none;border:0;box-shadow:none;padding:0;margin:0}'
      . '.cmp.cmp>p>a:hover,.cmp.cmp ' . $btn2 . ':hover,.cmp.cmp td:last-child>a:only-child:hover{background:#eef4ff;border-color:#93b4dd}'
      // Abas (etapas da lista e do comparativo)
      . '.cmp.cmp :is(.cl-steps,.cm-tabs){display:flex;flex-wrap:wrap;gap:6px;margin:0 0 10px}'
      . '.cmp.cmp :is(.cm-tab,.cl-step){border-radius:999px;min-height:32px;padding:0 13px;background:#fff;color:#0f172a;border-color:#dbe4f0}'
      . '.cmp.cmp.cmp :is(.cm-tab,.cl-step)[aria-selected=true]{background:linear-gradient(135deg,#071b55,#2454d6);color:#fff;border-color:transparent}'
      // Filtros e campos
      . '.cmp.cmp :is(.cl-filters,.compras-filter,.c33-row,.c36-form,.cr37-fields,.ch38-filter,.cp-row,.cc-inline){display:flex;flex-wrap:wrap;gap:8px 10px;align-items:flex-end}'
      . '.cmp.cmp label{font-size:12px;font-weight:700;color:#475569}'
      . '.cmp.cmp :is(.cl-filters,.compras-filter,.c33-row,.c36-form,.cr37-fields,.ch38-filter,.cp-row,.cc-inline) label{margin:0}'
      . '.cmp.cmp :is(.cl-filters,.compras-filter,.c33-row,.c36-form,.cr37-fields,.ch38-filter,.cp-row,.cc-inline) label:has(>input,>select){display:flex;flex-direction:column;gap:4px}'
      . '.cmp.cmp :is(input:not([type=checkbox]):not([type=radio]):not([type=hidden]):not([type=submit]):not([type=range]):not([type=color]),select,textarea){min-height:36px;border:1px solid #b9c6d5;border-radius:8px;padding:6px 9px;font:inherit;font-size:13px;background:#fff;color:#0f172a;box-sizing:border-box;box-shadow:none}'
      . '.cmp.cmp textarea{min-height:90px}'
      // Totais (KPIs) compactos
      . '.cmp.cmp :is(.c33-kpis,.c36-kpis){display:grid;grid-template-columns:repeat(auto-fill,minmax(170px,1fr));gap:8px;margin:0 0 10px}'
      . '.cmp.cmp :is(.c33-kpi,.c36-kpi,.metric>div){background:#fff;border:1px solid #dbe4f0;border-radius:12px;padding:7px 12px;margin:0;box-shadow:none}'
      . '.cmp.cmp :is(.c33-kpi,.c36-kpi,.metric>div){display:block!important;font-size:11px!important;font-weight:800;color:#64748b;text-transform:uppercase;letter-spacing:.02em;line-height:1.3}'
      . '.cmp.cmp :is(.c33-kpi,.c36-kpi,.metric>div) span{display:block;font-size:11px!important;margin:0!important}'
      . '.cmp.cmp :is(.c33-kpi,.c36-kpi,.metric>div) strong{display:block!important;font-size:18px!important;line-height:1.25;color:#0b1f5b;margin:1px 0 0!important;padding:0!important;text-transform:none;letter-spacing:0}'
      // Tabelas (as do grid com "Colunas" seguem o padrão do próprio grid)
      . '.cmp.cmp table:not(.ntg-table){width:100%;border-collapse:collapse;font-size:13px}'
      . '.cmp.cmp table:not(.ntg-table) th{background:#f7faff;color:#243b70;font-size:11px;text-transform:uppercase;letter-spacing:.02em;font-weight:900;padding:8px;border-bottom:1px solid #dbe4f0;white-space:nowrap}'
      . '.cmp.cmp table:not(.ntg-table) td{padding:7px 8px;border-bottom:1px solid #e9eff8;vertical-align:middle}'
      . '.cmp.cmp table:not(.ntg-table) tbody tr:nth-child(even)>td{background:#f8fafd}'
      . '.cmp.cmp table:not(.ntg-table) tbody tr:hover>td{background:#eef4ff}'
      // Avisos
      . '.cmp.cmp :is(.cc-alert,.cpe-alert,.cr-alert,.cx-alert,.c32-warning,.c32-ok){padding:8px 11px;border-radius:9px;margin:0 0 10px}'
      // Impressão: só o conteúdo, cabeçalho e rodapé padrão, sem botões, filtros e navegação
      . nexa_tela_print_css('.cmp')
      . '@media print{'
      . '.cmp.cmp ' . $btn . ',.cmp.cmp ' . $btn2 . ',.cmp.cmp>p:has(>a),.cmp.cmp ' . $nav . ',.cmp.cmp :is(.cl-filters,.compras-filter,.c33-row,.c36-form,.cr37-fields,.ch38-filter,.cp-row,.cc-inline,.cl-steps,.cm-tabs,.compras-grid-tools),.cmp.cmp form:not(:has(table)),.ntg-auto-bar,.ntg-pref-state{display:none!important}'
      . '.cmp.cmp ' . $card . '{border:0;padding:0;margin:0 0 6px;border-radius:0}'
      . '.cmp.cmp h1{font-size:11pt;margin:0 0 3px}.cmp.cmp h2{font-size:9pt;margin:4px 0 2px;border-bottom:1px solid #666}.cmp.cmp p{font-size:7.5pt;margin:0 0 3px}'
      . '.cmp.cmp :is(.c33-kpis,.c36-kpis){display:flex;flex-wrap:wrap;gap:2px 14px;border:1px solid #999;padding:3px 6px;margin:0 0 5px}.cmp.cmp :is(.c33-kpi,.c36-kpi){border:0;padding:0;display:flex;gap:4px;align-items:baseline}.cmp.cmp :is(.c33-kpi,.c36-kpi) *{font-size:8pt!important}'
      . '.cmp.cmp table{font-size:7.5pt!important;min-width:0!important;width:100%!important}.cmp.cmp :is(th,td){padding:2px 4px!important;font-size:7.5pt!important;line-height:1.25;border-bottom:.5px solid #bbb!important;position:static!important}'
      . '.cmp.cmp th{background:#e5e7eb!important;color:#111!important;font-size:7pt!important;border-bottom:1px solid #666!important}'
      . '.cmp.cmp [class*="scroll"],.cmp.cmp [class*="table-wrap"],.cmp.cmp [class*="tablewrap"],.cmp.cmp .c36-grid,.cmp.cmp .compras-data{overflow:visible!important;max-height:none!important}'
      . '.cmp.cmp :is(input,select,textarea){border:0!important;padding:0!important;min-height:0!important;background:none!important;font-size:7.5pt!important}'
      // Grid com "Colunas": ocupa a largura da folha, sem alças, ordenação e coluna de ações
      . '.cmp.cmp .ntg-wrap{overflow:visible!important;max-height:none!important;border:0!important;width:auto!important}'
      . '.cmp.cmp .ntg-table{width:100%!important;table-layout:auto!important;min-width:0!important}'
      . '.cmp.cmp .ntg-table :is(th,td){width:auto!important;min-width:0!important;max-width:none!important;height:auto!important;white-space:normal!important;overflow:visible!important;text-overflow:clip!important}'
      . '.cmp.cmp .ntg-table tr{height:auto!important}.cmp.cmp .ntg-table :is(th,td)>*{min-height:0!important}'
      . '.cmp.cmp :is(.ntg-drag,.ntg-resizer,.ntg-sort,.ntg-actions,.ntg-sel,.ntg-toolbar){display:none!important}'
      . '.cmp.cmp .ntg-head-label{font:inherit!important;padding:0!important;background:none!important;border:0!important;color:inherit!important;min-height:0!important;text-transform:inherit}'
      . '.cmp.cmp:not(.cmp-print-head)::after{content:"Emitido por Software Nexa Próspero";display:block;text-align:right;font-size:6.5pt;font-style:italic;color:#444;border-top:.5px solid #999;margin-top:6px;padding-top:2px}'
      . '}'
      . '.cmp.cmp.cmp .cmp-danger:hover{background:#ffe4e6}'
      . '</style>'
      // Botões de remover/excluir/cancelar ficam vermelhos (contorno), como nas outras telas.
      . '<script>document.addEventListener("DOMContentLoaded",function(){document.querySelectorAll(".cmp button,.cmp a[class*=btn],.cmp input[type=submit]").forEach(function(b){var t=(b.textContent||b.value||"").trim();if(/^(remover|excluir|cancelar|apagar|recusar|reprovar)\b/i.test(t))b.classList.add("cmp-danger");});});</script>';
  }
}

if (!function_exists('compras_ui_topbar')) {
  /** No lugar de admin_topbar(): tela larga, CSS padrão de Compras e cabeçalho do impresso. */
  function compras_ui_topbar(string $title, string $active = 'compras'): void {
    $GLOBALS['ADMIN_LAYOUT_WIDE'] = true;
    admin_topbar($title, $active);
    echo compras_ui_css();
    $pdo = $GLOBALS['pdo'] ?? null;
    if ($pdo instanceof PDO && defined('COMPANY_ID')) {
      echo '<div class="cmp cmp-print-head">';
      nexa_tela_print_head($pdo, (int)COMPANY_ID, $title);
      echo '</div>';
    }
  }
}
