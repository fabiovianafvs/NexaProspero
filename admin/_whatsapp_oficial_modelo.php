<?php
declare(strict_types=1);

/**
 * Seletor de modelo aprovado da API Oficial do WhatsApp (Meta), usado em WhatsApp > API Oficial,
 * Campanhas, Cobranças e Atendimento. O comportamento fica em assets/whatsapp-oficial-modelo.js.
 *
 * waof_picker('campo', $modelos, $selecionado, $variaveis) gera campos campo[name], campo[lang],
 * campo[header][] e campo[body][] — lidos no servidor por wa_of_selection_normalize($_POST['campo']).
 */

if (!function_exists('waof_h')) {
  function waof_h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
}

if (!function_exists('waof_assets')) {
  /** CSS e JS do seletor (uma vez por página). */
  function waof_assets(): string {
    static $done = false;
    if ($done) return '';
    $done = true;
    return '<style>
.waof-pick{display:grid;gap:8px;border:1px solid #d1fae5;background:#f0fdf4;border-radius:12px;padding:10px}
.waof-pick select{width:100%}
.waof-vars{display:grid;gap:6px}
.waof-pick .waof-var{display:grid;grid-template-columns:110px minmax(0,1fr);gap:8px;align-items:center;font-size:13px;margin:0}
.waof-pick .waof-var span{font-weight:800;color:#065f46;font-family:ui-monospace,monospace;font-size:12px}
.waof-pick .waof-var input{width:100%;box-sizing:border-box;padding:6px 8px;border:1px solid #cbd5e1;border-radius:8px;font:inherit}
.waof-chips{display:flex;gap:4px;flex-wrap:wrap}
.waof-chips button{border:1px solid #a7f3d0;background:#fff;border-radius:999px;padding:2px 8px;font-size:11.5px;cursor:pointer;color:#065f46}
.waof-chips button:hover{background:#d1fae5}
.waof-prev{background:#fff;border:1px solid #e2e8f0;border-radius:10px;padding:8px 10px;font-size:13px;line-height:1.45;white-space:normal;color:#111b21}
.waof-prev:empty{display:none}
.waof-foot{color:#667781}
.waof-btns{display:flex;gap:6px;flex-wrap:wrap;margin-top:6px}.waof-btns span{border:1px solid #cbd5e1;border-radius:8px;padding:2px 8px;color:#0369a1;font-size:12px}
.waof-mut{color:#64748b;font-size:12.5px}
.waof-doc{color:#0369a1;font-size:12px}
@media(max-width:640px){.waof-pick .waof-var{grid-template-columns:1fr}}
</style><script src="/assets/whatsapp-oficial-modelo.js?v=20261201-1"></script>';
  }
}

if (!function_exists('waof_picker')) {
  /**
   * @param string     $base      nome do campo (ex.: "tpl", "steps[2][tpl]")
   * @param array      $templates modelos de wa_of_templates()
   * @param array|null $selected  seleção salva (wa_of_selection_normalize)
   * @param array      $vars      variáveis do sistema que podem ir nos campos: ['{{nome}}' => 'Nome', ...]
   * @param array      $opts      'empty' (texto da opção vazia), 'default_body' (sugestão), 'hint'
   */
  function waof_picker(string $base, array $templates, ?array $selected, array $vars = [], array $opts = []): string {
    $out = waof_assets();
    $sel = $selected ? ['name' => (string)$selected['name'], 'lang' => (string)$selected['lang'], 'body' => array_values((array)($selected['body'] ?? [])), 'header' => array_values((array)($selected['header'] ?? []))] : null;
    $out .= '<div class="waof-pick" data-base="' . waof_h($base) . '" data-selected="' . waof_h(json_encode($sel, JSON_UNESCAPED_UNICODE)) . '" data-default-body="' . waof_h(json_encode(array_values((array)($opts['default_body'] ?? [])), JSON_UNESCAPED_UNICODE)) . '">';
    $out .= '<select data-waof-select><option value="">' . waof_h($opts['empty'] ?? '— Escolha o modelo aprovado —') . '</option>';
    $found = false;
    $cats = ['MARKETING' => 'marketing', 'UTILITY' => 'utilidade', 'AUTHENTICATION' => 'autenticação'];
    foreach ($templates as $t) {
      $isSel = $sel && $sel['name'] === ($t['name'] ?? '') && $sel['lang'] === ($t['lang'] ?? '');
      if ($isSel) $found = true;
      $label = $t['name'] . ' (' . $t['lang'] . ')' . (isset($cats[$t['category'] ?? '']) ? ' · ' . $cats[$t['category']] : '');
      $out .= '<option value="' . waof_h($t['name'] . '|' . $t['lang']) . '"' . ($isSel ? ' selected' : '') . ' data-tpl="' . waof_h(json_encode($t, JSON_UNESCAPED_UNICODE)) . '">' . waof_h($label) . '</option>';
    }
    // Modelo escolhido antes e que sumiu da lista (desativado, recusado ou lista não atualizada).
    if ($sel && !$found) {
      $ghost = ['name' => $sel['name'], 'lang' => $sel['lang'], 'body' => '', 'body_vars' => array_map('strval', range(1, max(1, count($sel['body'])))), 'header_vars' => [], 'header_format' => 'NONE', 'footer' => '', 'buttons' => []];
      if (!$sel['body']) $ghost['body_vars'] = [];
      $out .= '<option value="' . waof_h($sel['name'] . '|' . $sel['lang']) . '" selected data-tpl="' . waof_h(json_encode($ghost, JSON_UNESCAPED_UNICODE)) . '">' . waof_h($sel['name'] . ' (' . $sel['lang'] . ') — não está na lista de aprovados') . '</option>';
    }
    $out .= '</select>';
    $out .= '<input type="hidden" data-waof-name name="' . waof_h($base) . '[name]" value="' . waof_h($sel['name'] ?? '') . '">';
    $out .= '<input type="hidden" data-waof-lang name="' . waof_h($base) . '[lang]" value="' . waof_h($sel['lang'] ?? '') . '">';
    $out .= '<div class="waof-vars" data-waof-vars></div>';
    if ($vars) {
      $out .= '<div class="waof-chips"><span class="waof-mut">Inserir no campo:</span>';
      foreach ($vars as $tok => $label) $out .= '<button type="button" data-waof-var="' . waof_h($tok) . '" title="' . waof_h($tok) . '">' . waof_h($label) . '</button>';
      $out .= '</div>';
    }
    if (!empty($opts['hint'])) $out .= '<div class="waof-mut">' . $opts['hint'] . '</div>';
    $out .= '<div class="waof-prev" data-waof-prev></div></div>';
    return $out;
  }
}
