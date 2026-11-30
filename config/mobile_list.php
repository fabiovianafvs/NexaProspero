<?php
declare(strict_types=1);
/**
 * Nexa Próspero - Modo aplicativo das listas no celular.
 *
 * A tela de computador continua igual; no celular a mesma página é aberta com
 * ?m=1 e mostra pesquisa + filtros em botões + cards (assets/nexa-mobile-list.*).
 * A troca é feita pelo navegador (tamanho da tela), só em GET.
 */

if (!function_exists('nexa_ml_is_mobile')) {
  /** A página foi aberta no modo aplicativo (m=1)? */
  function nexa_ml_is_mobile(): bool {
    return (string)($_GET['m'] ?? '') === '1' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET';
  }
}

if (!function_exists('nexa_ml_h')) {
  function nexa_ml_h($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
  }
}

if (!function_exists('nexa_ml_redirect_script')) {
  /**
   * Script que coloca/retira o m=1 conforme o tamanho da tela. Não age em POST
   * (para não perder um formulário com erro) nem quando $skip for verdadeiro
   * (ex.: formulário de cadastro aberto na própria página).
   */
  function nexa_ml_redirect_script(bool $skip = false): string {
    if ($skip || ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') return '';
    return '<script>(function(){try{'
      . "var mob=window.matchMedia('(max-width:760px), (pointer:coarse) and (max-height:500px)').matches;"
      . "var u=new URL(window.location.href),m=u.searchParams.get('m')==='1';"
      . "if(mob!==m){if(mob)u.searchParams.set('m','1');else u.searchParams.delete('m');window.location.replace(u.toString());}"
      . '}catch(e){}})();</script>';
  }
}

if (!function_exists('nexa_ml_assets')) {
  /** CSS e JS do modo aplicativo (com versão pela data do arquivo, para o navegador não usar cópia antiga). */
  function nexa_ml_assets(): string {
    $base = dirname(__DIR__) . '/assets/';
    $vCss = @filemtime($base . 'nexa-mobile-list.css') ?: 1;
    $vJs = @filemtime($base . 'nexa-mobile-list.js') ?: 1;
    return '<link rel="stylesheet" href="/assets/nexa-mobile-list.css?v=' . (int)$vCss . '">'
      . '<script src="/assets/nexa-mobile-list.js?v=' . (int)$vJs . '"></script>';
  }
}

if (!function_exists('nexa_ml_chips')) {
  /**
   * Botões de filtro. $multi = caixas (várias marcadas, nome com []); senão, escolha única.
   * $current: valor escolhido (string) ou lista de valores (multi).
   */
  function nexa_ml_chips(string $name, array $options, $current, bool $multi = false, string $id = ''): string {
    $selected = $multi ? array_map('strval', (array)$current) : [(string)$current];
    $html = '<div class="rm-chips' . (count($options) > 8 ? ' rm-scroll' : '') . '"' . ($id !== '' ? ' id="' . nexa_ml_h($id) . '"' : '') . '>';
    foreach ($options as $value => $label) {
      $value = (string)$value;
      $html .= '<label class="rm-chip" data-name="' . nexa_ml_h($value === '' ? '' : mb_strtolower((string)$label, 'UTF-8')) . '">'
        . '<input type="' . ($multi ? 'checkbox' : 'radio') . '" name="' . nexa_ml_h($name) . '" value="' . nexa_ml_h($value) . '"'
        . (in_array($value, $selected, true) ? ' checked' : '') . '><span>' . nexa_ml_h($label) . '</span></label>';
    }
    return $html . '</div>';
  }
}

if (!function_exists('nexa_ml_date_presets')) {
  /** Atalhos de período (Hoje, 7 dias, 30 dias, Este mês) para dois campos de data. */
  function nexa_ml_date_presets(string $from, string $to, bool $withAll = false): string {
    $html = '<div class="rm-chips" style="margin-bottom:2px">';
    $items = ['0' => 'Hoje', '7' => '7 dias', '30' => '30 dias', 'mes' => 'Este mês'];
    if ($withAll) $items['tudo'] = 'Sem data';
    foreach ($items as $preset => $label) {
      $html .= '<button type="button" class="rm-chip" data-date-preset="' . nexa_ml_h($preset) . '" data-from="' . nexa_ml_h($from) . '" data-to="' . nexa_ml_h($to) . '" style="border:0;background:none"><span>' . nexa_ml_h($label) . '</span></button>';
    }
    return $html . '</div>';
  }
}

if (!function_exists('nexa_ml_json')) {
  /** Dados dos cards dentro da página, protegidos para ficar dentro de <script>. */
  function nexa_ml_json(array $rows): string {
    $json = json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    return '<script type="application/json" id="rmData">' . ($json === false ? '[]' : $json) . '</script>';
  }
}
