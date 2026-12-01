<?php
declare(strict_types=1);

// Impressão compacta das telas do painel (padrão do CRM e da Trilha de Implantação):
// cabeçalho de uma linha (empresa | título | detalhes e data de emissão), rodapé pequeno
// "Emitido por Software Nexa Próspero" e o CSS que tira menu, botões e filtros do papel.
// Uso: na tela, nexa_tela_print_head(...) logo no início do conteúdo e nexa_tela_print_foot() no fim;
// o CSS vem de nexa_tela_print_css('.seletor-do-conteudo') dentro do <style> da tela.

if (!function_exists('nexa_tela_print_company')) {
  function nexa_tela_print_company(PDO $pdo, int $companyId): string {
    static $cache = [];
    if (isset($cache[$companyId])) return $cache[$companyId];
    $name = '';
    try {
      $st = $pdo->prepare("SELECT COALESCE(NULLIF(fantasy_name,''),name) FROM companies WHERE id=? LIMIT 1");
      $st->execute([$companyId]);
      $name = (string)($st->fetchColumn() ?: '');
    } catch (Throwable $e) {
      try { $st = $pdo->prepare('SELECT name FROM companies WHERE id=? LIMIT 1'); $st->execute([$companyId]); $name = (string)($st->fetchColumn() ?: ''); } catch (Throwable $e2) { $name = ''; }
    }
    return $cache[$companyId] = $name;
  }
}

if (!function_exists('nexa_tela_print_head')) {
  /** Cabeçalho que só aparece no papel. $sub = filtros/período da tela (opcional). */
  function nexa_tela_print_head(PDO $pdo, int $companyId, string $title, string $sub = ''): void {
    $h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    echo '<div class="ntp-head"><div class="ntp-l"><b>' . $h(nexa_tela_print_company($pdo, $companyId)) . '</b></div>'
      . '<div class="ntp-c">' . $h($title) . '</div>'
      . '<div class="ntp-r">' . ($sub !== '' ? $h($sub) . '<br>' : '') . 'Emitido em ' . $h(date('d/m/Y H:i')) . '</div></div>';
  }
}

if (!function_exists('nexa_tela_print_foot')) {
  function nexa_tela_print_foot(): void {
    echo '<div class="ntp-foot">Emitido por Software Nexa Próspero</div>';
  }
}

if (!function_exists('nexa_tela_print_css')) {
  /**
   * CSS comum. $content = seletor do bloco da tela que vai para o papel (o resto da página some).
   * A tela completa o CSS com as regras dos próprios cartões e tabelas.
   */
  function nexa_tela_print_css(string $content): string {
    $c = $content;
    return '@media screen{.ntp-head,.ntp-foot{display:none!important}}'
      . '@media print{'
      . 'html{zoom:1!important}html,body{height:auto!important;min-height:0!important;overflow:visible!important;background:#fff!important}'
      . 'body>*:not(.container),.container>*:not(' . $c . '),.no-print,.topbar,.admin-topbar,.admin-sidebar,.admin-side-menu,.nexa-chat-btn,.nexa-chat-panel,.admin-menu-overlay,.admin-footer,dialog{display:none!important}'
      . '.container{margin:0!important;padding:0!important;max-width:none!important;width:auto!important}'
      . $c . '{max-width:none!important;width:auto!important;margin:0!important;padding:0!important;font-family:Arial,Helvetica,sans-serif;color:#111;font-size:8pt}'
      . '.ntp-head{display:grid;grid-template-columns:1fr auto 1fr;gap:8px;align-items:end;border-bottom:1.5px solid #111;padding:0 0 3px;margin:0 0 5px;font-family:Arial,Helvetica,sans-serif;color:#111}'
      . '.ntp-head b{font-size:10.5pt}.ntp-c{text-align:center;font-size:10pt;font-weight:900}.ntp-r{text-align:right;font-size:7pt;line-height:1.3}'
      . '.ntp-foot{display:block!important;text-align:right;font-size:6.5pt;font-style:italic;color:#444;border-top:.5px solid #999;margin-top:6px;padding-top:2px;break-inside:avoid;font-family:Arial,Helvetica,sans-serif}'
      . 'a{color:inherit!important;text-decoration:none!important}'
      . '*{-webkit-print-color-adjust:exact;print-color-adjust:exact;box-shadow:none!important}'
      . 'table{break-inside:auto}tr{break-inside:avoid;page-break-inside:avoid}thead{display:table-header-group}'
      . '@page{size:A4 landscape;margin:7mm}'
      . '}';
  }
}
