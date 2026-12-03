<?php
declare(strict_types=1);

/**
 * Inventário de estoque — telas compartilhadas entre Relatórios fiscais > Inventário (Nexa) e a
 * Central do Contador > Inventário. As duas leem e gravam as MESMAS tabelas (fiscal_inventories /
 * fiscal_inventory_items): o que um lado gera aparece no outro.
 *
 * Uso na página (depois de conferir login, permissão e empresa):
 *   - POST: conferir o CSRF da própria área e chamar inventory_ui_handle($pdo, $empresa, $_POST, $actor).
 *     Resposta 'json' (salvar custos) = devolver em JSON; 'redirect' = voltar para a lista/inventário com a mensagem.
 *   - Tela: inventory_ui_css() no <head>/<style> e inventory_ui_render([...]).
 * Parâmetros da tela na URL: novo=1 (gerar), inv=ID (editar/consultar); sem nada = lista.
 */

require_once __DIR__ . '/inventory_module.php';

if (!function_exists('inventory_ui_e')) {
  function inventory_ui_e($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
}
if (!function_exists('inventory_ui_url')) {
  function inventory_ui_url(string $base, array $q = []): string {
    $q = array_filter($q, static fn($v) => $v !== null && $v !== '');
    if (!$q) return $base;
    return $base . (strpos($base, '?') === false ? '?' : '&') . http_build_query($q);
  }
}
if (!function_exists('inventory_ui_cost_text')) {
  /** Custo para o campo de edição: vírgula decimal, sem milhar, 2 a 4 casas. */
  function inventory_ui_cost_text(float $v): string {
    $s = number_format($v, 4, ',', '');
    return preg_replace('/(,\d\d)(\d*?)0+$/', '$1$2', $s) ?? $s;
  }
}

if (!function_exists('inventory_ui_handle')) {
  /**
   * Ações das telas de inventário. $actor = ['name'=>..., 'origin'=>'NEXA'|'CONTADOR', 'user_id'=>?, 'accountant_id'=>?].
   * @return array{type:string,data?:array,q?:array,msg?:string}
   */
  function inventory_ui_handle(PDO $pdo, int $companyId, array $post, array $actor): array {
    $action = (string)($post['action'] ?? '');
    $actorName = (string)($actor['name'] ?? '');
    if ($action === 'inv_generate') {
      @set_time_limit(0);
      $origin = strtoupper((string)($actor['origin'] ?? 'NEXA')) === 'CONTADOR' ? 'CONTADOR' : 'NEXA';
      $id = inventory_generate($pdo, $companyId, [
        'name' => (string)($post['name'] ?? ''),
        'inventory_date' => (string)($post['inventory_date'] ?? ''),
        'stock_filter' => (string)($post['stock_filter'] ?? 'positivos'),
        'cost_method' => (string)($post['cost_method'] ?? 'average'),
        'book_number' => max(1, (int)($post['book_number'] ?? 1)),
        'initial_page' => max(1, (int)($post['initial_page'] ?? 1)),
        'initial_sheet' => max(1, (int)($post['initial_sheet'] ?? ($post['initial_page'] ?? 1))),
        'excluded_groups' => (array)($post['excluded_groups'] ?? []),
        'notes' => trim((string)($post['notes'] ?? '')),
        'status' => 'EM_EDICAO',
        'generated_origin' => $origin,
        'generated_by_name' => $actorName,
        'generated_by_accountant_id' => (int)($actor['accountant_id'] ?? 0),
      ], $origin === 'NEXA' && (int)($actor['user_id'] ?? 0) > 0 ? (int)$actor['user_id'] : null);
      $msg = inventory_edit_ready($pdo)
        ? (inventory_qty_ready($pdo) ? 'Inventário gerado. Confira e corrija os custos e as quantidades; quando terminar, clique em Finalizar.' : 'Inventário gerado. Confira e corrija os custos; quando terminar, clique em Finalizar.')
        : 'Inventário gerado e gravado.';
      return ['type' => 'redirect', 'q' => ['inv' => $id], 'msg' => $msg];
    }
    if ($action === 'inv_save_costs') {
      $id = (int)($post['inventory_id'] ?? 0);
      $changes = json_decode((string)($post['changes'] ?? ''), true);
      if ($id <= 0 || !is_array($changes)) throw new RuntimeException('Alterações inválidas.');
      $data = inventory_update_costs($pdo, $companyId, $id, $changes, $actorName);
      $data['items'] = (object)$data['items'];
      return ['type' => 'json', 'data' => $data];
    }
    if ($action === 'inv_finalize') {
      $id = (int)($post['inventory_id'] ?? 0);
      inventory_finalize($pdo, $companyId, $id, $actorName);
      return ['type' => 'redirect', 'q' => ['inv' => $id], 'msg' => 'Inventário finalizado. A partir de agora ele não pode mais ser editado.'];
    }
    if ($action === 'inv_delete') {
      if ((string)($post['consent'] ?? '') !== '1') throw new RuntimeException('Para excluir, marque que está ciente de que o inventário não poderá ser revisto e será preciso gerar outro.');
      inventory_delete_checked($pdo, $companyId, (int)($post['inventory_id'] ?? 0));
      return ['type' => 'redirect', 'q' => [], 'msg' => 'Inventário excluído.'];
    }
    throw new RuntimeException('Ação inválida.');
  }
}

if (!function_exists('inventory_ui_css')) {
  function inventory_ui_css(): string {
    return <<<'CSS'
.iv{--iv-line:#dbe4f0;--iv-muted:#64748b;--iv-blue:#2454d6;--iv-dark:#0b1f5b;color:#0f172a;font-size:13px}
.iv *{box-sizing:border-box}
.iv-card{background:#fff;border:1px solid var(--iv-line);border-radius:12px;padding:12px 14px;margin-bottom:12px}
.iv-head{display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;margin-bottom:10px}
.iv-head h2{margin:0;font-size:16px}
.iv-head .iv-sub{color:var(--iv-muted);font-size:12px;margin-top:2px}
.iv-actions{display:flex;gap:6px;flex-wrap:wrap;align-items:center}
.iv .iv-btn{display:inline-flex;align-items:center;gap:5px;min-height:30px;padding:5px 11px;border-radius:8px;border:1px solid var(--iv-line);background:#fff;color:#0f172a;font:inherit;font-weight:650;font-size:12.5px;text-decoration:none;cursor:pointer;white-space:nowrap;width:auto;box-shadow:none}
.iv .iv-btn:hover{border-color:var(--iv-blue);color:var(--iv-blue)}
.iv .iv-btn.pri{background:var(--iv-blue);border-color:var(--iv-blue);color:#fff}
.iv .iv-btn.pri:hover{background:#1d46b8;color:#fff}
.iv .iv-btn.ok{background:#059669;border-color:#059669;color:#fff}
.iv .iv-btn.ok:hover{background:#047857;color:#fff}
.iv .iv-btn.del{color:#b91c1c;border-color:#fecaca}
.iv .iv-btn.del:hover{background:#fef2f2;border-color:#ef4444;color:#b91c1c}
.iv .iv-btn.sm{min-height:26px;padding:3px 8px;font-size:12px}
.iv .iv-btn[disabled]{opacity:.5;cursor:not-allowed}
.iv-wrap{overflow:auto;border:1px solid var(--iv-line);border-radius:10px}
.iv table.iv-table{width:100%;border-collapse:collapse;min-width:760px;margin:0;background:#fff}
.iv-table th{position:sticky;top:0;z-index:1;background:#f1f5f9;color:#334155;font-size:11px;text-transform:uppercase;letter-spacing:.02em;text-align:left;padding:7px 8px;border-bottom:1px solid var(--iv-line);white-space:nowrap}
.iv-table td{padding:6px 8px;border-bottom:1px solid #eef2f7;vertical-align:middle}
.iv-table tr:hover td{background:#f8fbff}
.iv-table .r{text-align:right;white-space:nowrap}
.iv-table .nw{white-space:nowrap}
.iv-table td small{display:block;color:var(--iv-muted);font-size:11px}
.iv-badge{display:inline-block;padding:2px 8px;border-radius:999px;font-size:11px;font-weight:750;white-space:nowrap}
.iv-badge.ed{background:#fef3c7;color:#92400e}
.iv-badge.fin{background:#dcfce7;color:#166534}
.iv-badge.muted{background:#f1f5f9;color:#475569}
.iv-empty{padding:22px;text-align:center;color:var(--iv-muted)}
.iv-note{padding:9px 12px;border-radius:10px;background:#fffbeb;border:1px solid #fcd34d;color:#92400e;margin-bottom:10px}
.iv-info{padding:9px 12px;border-radius:10px;background:#eff6ff;border:1px solid #bfdbfe;color:#1e3a8a;margin-bottom:10px}
.iv-kpis{display:grid;grid-template-columns:repeat(5,minmax(0,1fr));gap:8px;margin-bottom:12px}
.iv-kpi{background:#fff;border:1px solid var(--iv-line);border-radius:10px;padding:8px 11px}
.iv-kpi span{display:block;font-size:11px;color:var(--iv-muted);text-transform:uppercase;font-weight:700}
.iv-kpi strong{display:block;font-size:17px;margin-top:2px}
.iv-kpi.warn strong{color:#b45309}
.iv-meta{display:grid;grid-template-columns:repeat(6,minmax(0,1fr));gap:8px;margin-top:10px}
.iv-meta div{padding:7px 9px;border:1px solid #e2e8f0;border-radius:9px;background:#f8fafc}
.iv-meta span{display:block;font-size:10.5px;text-transform:uppercase;color:var(--iv-muted);font-weight:750}
.iv-meta strong{display:block;margin-top:2px;font-size:12.5px}
.iv-form{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px}
.iv-form label{display:block;font-weight:700;font-size:12px;margin-bottom:3px}
.iv .iv-form input:not([type=checkbox]),.iv .iv-form select,.iv .iv-form textarea{width:100%!important;height:34px!important;min-height:0!important;padding:5px 9px!important;border:1px solid #cbd5e1;border-radius:8px!important;font:inherit;background:#fff;margin:0!important;box-shadow:none}
.iv .iv-form textarea{height:58px!important}
.iv-form small{display:block;color:var(--iv-muted);font-size:11px;margin-top:3px}
.iv-form .span2{grid-column:span 2}.iv-form .span4{grid-column:1/-1}
.iv-groups{display:grid;grid-template-columns:repeat(auto-fill,minmax(190px,1fr));gap:6px;max-height:230px;overflow:auto;padding:8px;border:1px solid var(--iv-line);border-radius:10px;background:#f8fafc}
.iv-groups label{display:flex;gap:7px;align-items:center;padding:6px 8px;border:1px solid #e2e8f0;border-radius:8px;background:#fff;font-weight:600;margin:0;cursor:pointer}
.iv .iv-groups input{width:16px;height:16px;min-height:0;flex:0 0 16px;margin:0}
.iv-form-end{grid-column:1/-1;display:flex;justify-content:flex-end;gap:8px}
.iv-tools{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-bottom:8px}
.iv .iv-tools input[type=search]{min-width:240px;flex:1 1 260px;max-width:420px;width:auto!important;height:32px!important;min-height:0!important;padding:5px 9px!important;border:1px solid #cbd5e1;border-radius:8px!important;font:inherit;margin:0!important}
.iv-chips{display:flex;gap:4px}
.iv .iv-chip{border:1px solid var(--iv-line);background:#fff;border-radius:999px;padding:4px 10px;font:inherit;font-size:12px;font-weight:650;cursor:pointer;width:auto;min-height:0}
.iv .iv-chip.on{background:var(--iv-dark);border-color:var(--iv-dark);color:#fff}
.iv-save{font-size:12px;font-weight:700;color:var(--iv-muted)}
.iv-save.ok{color:#059669}.iv-save.busy{color:var(--iv-blue)}.iv-save.err{color:#b91c1c}
.iv input.iv-cost{width:118px!important;max-width:118px!important;height:28px!important;min-height:0!important;padding:3px 7px!important;text-align:right;border:1px solid #cbd5e1;border-radius:7px!important;font:inherit;font-weight:700;background:#fff;margin:0!important;box-shadow:none}
.iv .iv-cost:focus,.iv input.iv-in:focus{outline:2px solid #93c5fd;border-color:var(--iv-blue)}
.iv input.iv-in{width:100%!important;max-width:120px!important;height:28px!important;min-height:0!important;padding:3px 7px!important;text-align:right;border:1px solid #cbd5e1;border-radius:7px!important;font:inherit;font-weight:700;background:#fff;margin:0!important;box-shadow:none}
.iv input.iv-in.bad{border-color:#ef4444;background:#fef2f2}
.iv input.iv-in.dirty{background:#eff6ff}
.iv tr.zero input.iv-in[data-f=cost]{border-color:#f59e0b;background:#fffbeb}
.iv table.iv-grid{table-layout:fixed;width:100%;min-width:0}
.iv-grid th{position:sticky;overflow:hidden;text-overflow:ellipsis}
.iv-grid td{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.iv-grid td.wrap{white-space:normal;overflow-wrap:anywhere}
.iv-grid td.r .iv-orig{white-space:normal}
.iv-rsz{position:absolute;top:0;right:0;width:7px;height:100%;cursor:col-resize;user-select:none}
.iv-rsz:hover,.iv-rsz.on{background:rgba(36,84,214,.25)}
.iv-colsbox{position:relative;margin-left:auto}
.iv-colpop{position:absolute;right:0;top:calc(100% + 4px);z-index:20;background:#fff;border:1px solid var(--iv-line);border-radius:10px;box-shadow:0 12px 30px rgba(15,23,42,.18);padding:10px 12px;min-width:200px;display:grid;gap:5px}
.iv-colpop[hidden]{display:none!important}
.iv-colpop label{display:flex;align-items:center;gap:7px;font-weight:600;margin:0;cursor:pointer;white-space:nowrap}
.iv .iv-colpop input{width:15px!important;height:15px!important;min-height:0!important;margin:0!important;flex:0 0 15px}
.iv-colpop small{color:var(--iv-muted);font-size:11px;max-width:220px}
.iv tr.edited td{background:#f0fdf4}
.iv tr.zero td.iv-c-total{color:#b45309}
.iv .iv-use{border:0;background:none;padding:0;color:var(--iv-blue);font:inherit;cursor:pointer;text-decoration:underline dotted;width:auto;min-height:0}
.iv .iv-orig[hidden]{display:none!important}
.iv .iv-orig{display:block;color:#047857;font-size:11px;margin-top:2px;white-space:nowrap}
.iv .iv-undo{border:0;background:none;padding:0 0 0 4px;color:#b91c1c;font:inherit;font-size:11px;cursor:pointer;text-decoration:underline;width:auto;min-height:0}
.iv-count{color:var(--iv-muted);font-size:12px}
.iv-modal{position:fixed;inset:0;z-index:9000;background:rgba(15,23,42,.45);display:flex;align-items:center;justify-content:center;padding:16px}
.iv-modal[hidden]{display:none!important}
.iv-modal-box{background:#fff;border-radius:14px;max-width:500px;width:100%;padding:18px 20px;box-shadow:0 24px 60px rgba(15,23,42,.3)}
.iv-modal-box h3{margin:0 0 8px;font-size:17px}
.iv-modal-box p{margin:0 0 10px;color:#334155;line-height:1.45}
.iv-consent{display:flex;gap:9px;align-items:flex-start;padding:10px;border:1px solid #fecaca;background:#fef2f2;border-radius:10px;color:#7f1d1d;font-weight:600;line-height:1.4;cursor:pointer;margin:0 0 12px}
.iv .iv-consent input{width:18px;height:18px;min-height:0;flex:0 0 18px;margin:1px 0 0}
.iv-modal-end{display:flex;justify-content:flex-end;gap:8px}
@media(max-width:1100px){.iv-meta{grid-template-columns:repeat(3,minmax(0,1fr))}.iv-form{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media(max-width:760px){.iv-kpis{grid-template-columns:repeat(2,minmax(0,1fr))}.iv-meta{grid-template-columns:1fr 1fr}.iv-form{grid-template-columns:1fr}.iv-form .span2{grid-column:auto}}
CSS;
  }
}

if (!function_exists('inventory_ui_hidden')) {
  function inventory_ui_hidden(array $hidden): string {
    $h = '';
    foreach ($hidden as $k => $v) $h .= '<input type="hidden" name="' . inventory_ui_e($k) . '" value="' . inventory_ui_e($v) . '">';
    return $h;
  }
}

if (!function_exists('inventory_ui_render')) {
  /**
   * $o: pdo, company, base (URL da tela), hidden (campos ocultos dos POSTs: csrf, company...),
   *     pdf (callable(int $id, bool $download): string), query ($_GET), post (dados do formulário com erro).
   */
  function inventory_ui_render(array $o): void {
    $pdo = $o['pdo'];
    $cid = (int)$o['company'];
    $base = (string)$o['base'];
    $q = (array)($o['query'] ?? $_GET);
    $invId = (int)($q['inv'] ?? 0);
    echo '<div class="iv" data-iv-base="' . inventory_ui_e($base) . '">';
    if ($invId > 0) {
      $inv = inventory_get($pdo, $cid, $invId);
      if (!$inv) {
        echo '<div class="iv-card iv-empty">Inventário não encontrado (pode ter sido excluído). <a href="' . inventory_ui_e($base) . '">Voltar à lista</a></div>';
      } else {
        inventory_ui_render_edit($o, $inv, inventory_items($pdo, $cid, $invId));
      }
    } elseif (!empty($q['novo'])) {
      inventory_ui_render_form($o);
    } else {
      inventory_ui_render_list($o);
    }
    inventory_ui_render_modals($o);
    echo '</div>';
    inventory_ui_render_js();
  }
}

if (!function_exists('inventory_ui_by')) {
  function inventory_ui_by(array $r): string {
    $name = trim((string)($r['generated_by_label'] ?? ''));
    $origin = strtoupper((string)($r['generated_origin'] ?? ''));
    $tag = $origin === 'CONTADOR' ? 'Contador' : ($origin === 'FECHAMENTO' ? 'Fechamento contábil' : '');
    $out = inventory_ui_e($name !== '' ? $name : '—');
    if ($tag !== '') $out .= '<small>' . inventory_ui_e($tag) . '</small>';
    return $out;
  }
}

if (!function_exists('inventory_ui_render_list')) {
  function inventory_ui_render_list(array $o): void {
    $pdo = $o['pdo']; $cid = (int)$o['company']; $base = (string)$o['base']; $pdf = $o['pdf'];
    $rows = inventory_list($pdo, $cid, 200);
    $ready = inventory_edit_ready($pdo);
    echo '<div class="iv-card">';
    echo '<div class="iv-head"><div><h2>Inventários gerados</h2><div class="iv-sub">' . count($rows) . ' inventário(s). O que for gerado aqui ou ' . inventory_ui_e((string)($o['other_side'] ?? 'na outra tela')) . ' aparece nas duas.</div></div>';
    echo '<div class="iv-actions"><a class="iv-btn pri" href="' . inventory_ui_e(inventory_ui_url($base, ['novo' => 1])) . '">+ Gerar inventário</a></div></div>';
    if (!$ready) echo '<div class="iv-note">Para corrigir os custos antes de finalizar, aplique a atualização <strong>Inventário - edição do custo v1</strong> no Atualizador do Banco. Até lá, todo inventário gerado já sai finalizado.</div>';
    echo '<div class="iv-wrap"><table class="iv-table"><thead><tr>'
      . '<th>Gerado em</th><th>Usuário</th><th>Nome do inventário</th><th>Data do inventário</th><th>Situação</th>'
      . '<th class="r">Produtos</th><th class="r">Valor total</th><th>Ações</th></tr></thead><tbody>';
    if (!$rows) echo '<tr><td colspan="8" class="iv-empty">Nenhum inventário gerado. Use <strong>+ Gerar inventário</strong>.</td></tr>';
    foreach ($rows as $r) {
      $id = (int)$r['id'];
      $editing = $ready && (string)$r['status'] === 'EM_EDICAO';
      $gen = (string)($r['generated_at'] ?? '');
      $extra = [];
      if ((int)($r['edited_count'] ?? 0) > 0) $extra[] = (int)$r['edited_count'] . ' custo(s) corrigido(s)';
      if ((int)($r['zero_cost_count'] ?? 0) > 0) $extra[] = (int)$r['zero_cost_count'] . ' sem custo';
      echo '<tr>';
      echo '<td class="nw">' . ($gen !== '' ? inventory_ui_e(date('d/m/Y H:i', strtotime($gen))) : '') . '</td>';
      echo '<td>' . inventory_ui_by($r) . '</td>';
      echo '<td><strong>' . inventory_ui_e((string)$r['name']) . '</strong>' . ($extra ? '<small>' . inventory_ui_e(implode(' · ', $extra)) . '</small>' : '') . '</td>';
      echo '<td class="nw">' . inventory_ui_e(date('d/m/Y', strtotime((string)$r['inventory_date']))) . '</td>';
      echo '<td>' . ($editing ? '<span class="iv-badge ed">Em edição</span>' : '<span class="iv-badge fin">Finalizado</span>') . '</td>';
      echo '<td class="r">' . (int)$r['item_count'] . '</td>';
      echo '<td class="r"><strong>R$ ' . number_format((float)$r['total_value'], 2, ',', '.') . '</strong></td>';
      echo '<td><div class="iv-actions">';
      echo '<a class="iv-btn sm' . ($editing ? ' pri' : '') . '" href="' . inventory_ui_e(inventory_ui_url($base, ['inv' => $id])) . '">' . ($editing ? 'Editar' : 'Consultar') . '</a>';
      if ($editing) echo '<button type="button" class="iv-btn sm ok" data-iv-fin="' . $id . '" data-iv-name="' . inventory_ui_e((string)$r['name']) . '">Finalizar</button>';
      echo '<a class="iv-btn sm" target="_blank" href="' . inventory_ui_e($pdf($id, false)) . '">PDF</a>';
      echo '<button type="button" class="iv-btn sm del" data-iv-del="' . $id . '" data-iv-name="' . inventory_ui_e((string)$r['name']) . '">Excluir</button>';
      echo '</div></td></tr>';
    }
    echo '</tbody></table></div></div>';
  }
}

if (!function_exists('inventory_ui_render_form')) {
  function inventory_ui_render_form(array $o): void {
    $pdo = $o['pdo']; $cid = (int)$o['company']; $base = (string)$o['base'];
    $p = (array)($o['post'] ?? []);
    $groups = inventory_product_groups($pdo, $cid);
    $date = (string)($p['inventory_date'] ?? date('Y-m-t', strtotime('first day of last month')));
    $stock = (string)($p['stock_filter'] ?? 'positivos');
    $cost = (string)($p['cost_method'] ?? 'average');
    $excluded = array_map('strval', (array)($p['excluded_groups'] ?? []));
    $stockLabels = ['todos' => 'Todo o estoque', 'positivos' => 'Somente estoque positivo', 'negativos' => 'Somente estoque negativo'];
    $costLabels = ['average' => 'Custo médio', 'last' => 'Último custo'];
    echo '<div class="iv-card"><div class="iv-head"><div><h2>Gerar inventário</h2><div class="iv-sub">A data precisa ser o último dia do mês. O sistema grava as quantidades e os custos dessa data; depois você confere e corrige os custos e clica em Finalizar.</div></div>';
    echo '<div class="iv-actions"><a class="iv-btn" href="' . inventory_ui_e($base) . '">Voltar à lista</a></div></div>';
    echo '<form method="post" action="' . inventory_ui_e($base) . '" class="iv-form" data-iv-gen data-no-processing>' . inventory_ui_hidden((array)$o['hidden']) . '<input type="hidden" name="action" value="inv_generate">';
    echo '<div class="span2"><label>Nome do inventário</label><input name="name" maxlength="120" value="' . inventory_ui_e((string)($p['name'] ?? '')) . '" placeholder="Ex.: Inventário anual ' . inventory_ui_e(date('Y', strtotime($date))) . '"><small>Em branco = "Inventário" + a data.</small></div>';
    echo '<div><label>Data do inventário</label><input type="date" name="inventory_date" value="' . inventory_ui_e($date) . '" required><small>Último dia do mês.</small></div>';
    echo '<div><label>Estoque a considerar</label><select name="stock_filter">';
    foreach ($stockLabels as $k => $l) echo '<option value="' . inventory_ui_e($k) . '"' . ($stock === $k ? ' selected' : '') . '>' . inventory_ui_e($l) . '</option>';
    echo '</select></div>';
    echo '<div><label>Critério de valorização</label><select name="cost_method">';
    foreach ($costLabels as $k => $l) echo '<option value="' . inventory_ui_e($k) . '"' . ($cost === $k ? ' selected' : '') . '>' . inventory_ui_e($l) . '</option>';
    echo '</select></div>';
    echo '<div><label>Número do livro</label><input type="number" name="book_number" min="1" value="' . max(1, (int)($p['book_number'] ?? 1)) . '"></div>';
    echo '<div><label>Página inicial</label><input type="number" name="initial_page" min="1" value="' . max(1, (int)($p['initial_page'] ?? 1)) . '"><small>A final é calculada.</small></div>';
    echo '<div><label>Folha inicial</label><input type="number" name="initial_sheet" min="1" value="' . max(1, (int)($p['initial_sheet'] ?? ($p['initial_page'] ?? 1))) . '"><small>A final é calculada.</small></div>';
    echo '<div class="span4"><label>Observações</label><textarea name="notes" placeholder="Ex.: inventário anual, conferência realizada, critérios especiais...">' . inventory_ui_e((string)($p['notes'] ?? '')) . '</textarea></div>';
    echo '<div class="span4"><label>Grupos que NÃO devem sair no inventário</label>';
    if (!$groups) echo '<small>Nenhum grupo de produto cadastrado.</small>';
    else {
      echo '<div class="iv-groups">';
      foreach ($groups as $g) echo '<label><input type="checkbox" name="excluded_groups[]" value="' . inventory_ui_e($g) . '"' . (in_array($g, $excluded, true) ? ' checked' : '') . '><span>' . inventory_ui_e($g) . '</span></label>';
      echo '</div>';
    }
    echo '</div>';
    echo '<div class="iv-form-end"><a class="iv-btn" href="' . inventory_ui_e($base) . '">Cancelar</a><button class="iv-btn pri" type="submit">Gerar inventário</button></div>';
    echo '</form></div>';
    echo '<div class="iv-note"><strong>Importante:</strong> quando não houver histórico de estoque ou de custo de algum produto, o sistema grava o valor atual disponível e mostra um aviso no inventário.</div>';
  }
}

if (!function_exists('inventory_ui_render_edit')) {
  function inventory_ui_render_edit(array $o, array $inv, array $items): void {
    $pdo = $o['pdo']; $base = (string)$o['base']; $pdf = $o['pdf'];
    $id = (int)$inv['id'];
    $ready = inventory_edit_ready($pdo);
    $editing = $ready && inventory_status($inv) === 'EM_EDICAO';
    $stockLabels = ['todos' => 'Todo o estoque', 'positivos' => 'Somente positivo', 'negativos' => 'Somente negativo'];
    $costLabels = ['average' => 'Custo médio', 'last' => 'Último custo'];
    $excluded = json_decode((string)($inv['excluded_groups_json'] ?? '[]'), true);
    if (!is_array($excluded)) $excluded = [];
    $qtyEdit = $editing && inventory_qty_ready($pdo);
    $edited = 0; $zero = 0;
    foreach ($items as $it) {
      $origCost = $it['original_cost'] ?? null;
      $origQty = $it['original_quantity'] ?? null;
      if (($origCost !== null && (float)$origCost !== (float)$it['valuation_cost']) || ($origQty !== null && (float)$origQty !== (float)$it['quantity'])) $edited++;
      if ((float)$it['valuation_cost'] <= 0) $zero++;
    }
    $gen = (string)($inv['generated_at'] ?? '');
    $origin = strtoupper((string)($inv['generated_origin'] ?? ''));
    $by = trim((string)($inv['generated_by_label'] ?? ''));
    $byTxt = $by !== '' ? ' por ' . $by . ($origin === 'CONTADOR' ? ' (Contador)' : '') : '';

    echo '<div class="iv-card" data-iv-edit="' . $id . '"' . ($editing ? ' data-iv-editable="1"' : '') . '>';
    echo '<div class="iv-head"><div><h2>' . inventory_ui_e((string)$inv['name']) . ' ' . ($editing ? '<span class="iv-badge ed">Em edição</span>' : '<span class="iv-badge fin">Finalizado</span>') . '</h2>';
    echo '<div class="iv-sub">Data do inventário <strong>' . inventory_ui_e(date('d/m/Y', strtotime((string)$inv['inventory_date']))) . '</strong> · gerado em ' . ($gen !== '' ? inventory_ui_e(date('d/m/Y H:i', strtotime($gen))) : '—') . inventory_ui_e($byTxt);
    if (!$editing && !empty($inv['finalized_at'])) echo ' · finalizado em ' . inventory_ui_e(date('d/m/Y H:i', strtotime((string)$inv['finalized_at']))) . (trim((string)($inv['finalized_by_name'] ?? '')) !== '' ? ' por ' . inventory_ui_e((string)$inv['finalized_by_name']) : '');
    echo '</div></div><div class="iv-actions">';
    if ($editing) echo '<button type="button" class="iv-btn ok" data-iv-fin="' . $id . '" data-iv-name="' . inventory_ui_e((string)$inv['name']) . '">✔ Finalizar</button>';
    echo '<a class="iv-btn" target="_blank" href="' . inventory_ui_e($pdf($id, false)) . '">Abrir PDF</a>';
    echo '<a class="iv-btn" href="' . inventory_ui_e($pdf($id, true)) . '">Baixar PDF</a>';
    echo '<button type="button" class="iv-btn del" data-iv-del="' . $id . '" data-iv-name="' . inventory_ui_e((string)$inv['name']) . '">Excluir</button>';
    echo '<a class="iv-btn" href="' . inventory_ui_e($base) . '">Voltar à lista</a></div></div>';

    if ($editing) {
      echo '<div class="iv-info">Confira o <strong>Custo usado</strong>' . ($qtyEdit ? ' e a <strong>Quantidade</strong>' : '') . ' de cada produto e corrija o que estiver zerado ou errado — cada alteração é salva sozinha (Enter vai para a linha de baixo). Clique no último custo ou no custo médio para usá-lo. Quando terminar, clique em <strong>Finalizar</strong>: depois disso o inventário não pode mais ser editado.</div>';
      if (!$qtyEdit) echo '<div class="iv-note">Para corrigir também a quantidade, aplique a atualização <strong>Inventário - edição do custo v2</strong> no Atualizador do Banco.</div>';
    } elseif (!$ready) {
      echo '<div class="iv-note">Para corrigir custos e quantidades, aplique as atualizações <strong>Inventário - edição do custo v1</strong> e <strong>v2</strong> no Atualizador do Banco.</div>';
    } elseif (empty($inv['finalized_at']) && !inventory_qty_ready($pdo)) {
      echo '<div class="iv-note">Este inventário foi gravado antes da edição de custos. Para liberar a correção, aplique a atualização <strong>Inventário - edição do custo v2</strong> no Atualizador do Banco.</div>';
    }
    if (!empty($inv['warning_message'])) echo '<div class="iv-note"><strong>Atenção ao histórico:</strong> ' . inventory_ui_e((string)$inv['warning_message']) . '</div>';

    echo '<div class="iv-kpis">';
    echo '<div class="iv-kpi"><span>Produtos</span><strong>' . (int)$inv['item_count'] . '</strong></div>';
    echo '<div class="iv-kpi"><span>Quantidade total</span><strong data-iv-k="qty">' . number_format((float)$inv['total_quantity'], 4, ',', '.') . '</strong></div>';
    echo '<div class="iv-kpi"><span>Valor total</span><strong data-iv-k="total">R$ ' . number_format((float)$inv['total_value'], 2, ',', '.') . '</strong></div>';
    echo '<div class="iv-kpi"><span>Produtos corrigidos</span><strong data-iv-k="edited">' . $edited . '</strong></div>';
    echo '<div class="iv-kpi' . ($zero > 0 ? ' warn' : '') . '" data-iv-kz><span>Sem custo</span><strong data-iv-k="zero">' . $zero . '</strong></div>';
    echo '</div>';

    echo '<div class="iv-meta">';
    echo '<div><span>Estoque</span><strong>' . inventory_ui_e($stockLabels[(string)$inv['stock_filter']] ?? (string)$inv['stock_filter']) . '</strong></div>';
    echo '<div><span>Valorização</span><strong>' . inventory_ui_e($costLabels[(string)$inv['cost_method']] ?? (string)$inv['cost_method']) . '</strong></div>';
    echo '<div><span>Livro</span><strong>' . (int)$inv['book_number'] . '</strong></div>';
    echo '<div><span>Páginas</span><strong>' . (int)$inv['initial_page'] . ' a ' . (int)($inv['final_page'] ?: $inv['initial_page']) . '</strong></div>';
    echo '<div><span>Folhas</span><strong>' . (int)($inv['initial_sheet'] ?: $inv['initial_page']) . ' a ' . (int)($inv['final_sheet'] ?: ($inv['initial_sheet'] ?: $inv['initial_page'])) . '</strong></div>';
    echo '<div><span>Grupos excluídos</span><strong>' . ($excluded ? inventory_ui_e(implode(', ', array_map('strval', $excluded))) : 'Nenhum') . '</strong></div>';
    echo '</div>';
    if (trim((string)($inv['notes'] ?? '')) !== '') echo '<div class="iv-info" style="margin:10px 0 0">' . nl2br(inventory_ui_e((string)$inv['notes'])) . '</div>';
    echo '</div>';

    $cols = inventory_ui_grid_columns();
    echo '<div class="iv-card">';
    echo '<div class="iv-tools"><input type="search" data-iv-q placeholder="Pesquisar por código, produto, grupo ou NCM" autocomplete="off">';
    echo '<div class="iv-chips"><button type="button" class="iv-chip on" data-iv-f="">Todos</button><button type="button" class="iv-chip" data-iv-f="zero">Sem custo</button><button type="button" class="iv-chip" data-iv-f="edited">Corrigidos</button></div>';
    echo '<span class="iv-count" data-iv-count>' . count($items) . ' produto(s)</span>';
    if ($editing) echo '<span class="iv-save" data-iv-save>As alterações são salvas automaticamente.</span>';
    echo '<div class="iv-colsbox"><button type="button" class="iv-btn sm" data-iv-cols>☷ Colunas</button><div class="iv-colpop" hidden><strong>Mostrar as colunas</strong>';
    foreach ($cols as $k => $c) echo '<label><input type="checkbox" data-iv-colchk="' . inventory_ui_e($k) . '"' . ($k === 'name' ? ' disabled' : '') . ' checked> ' . inventory_ui_e($c['label']) . '</label>';
    echo '<small>Arraste a borda do título da coluna para mudar a largura.</small><button type="button" class="iv-btn sm" data-iv-colreset>Restaurar padrão</button></div></div>';
    echo '</div>';
    echo '<div class="iv-wrap" style="max-height:70vh"><table class="iv-table iv-grid"><colgroup>';
    foreach ($cols as $k => $c) echo '<col data-col="' . inventory_ui_e($k) . '"' . ($c['w'] ? ' style="width:' . (int)$c['w'] . 'px"' : '') . '>';
    echo '</colgroup><thead><tr>';
    foreach ($cols as $k => $c) echo '<th data-col="' . inventory_ui_e($k) . '"' . ($c['r'] ? ' class="r"' : '') . '>' . inventory_ui_e($c['label']) . '<span class="iv-rsz" aria-hidden="true"></span></th>';
    echo '</tr></thead><tbody>';
    if (!$items) echo '<tr><td colspan="' . count($cols) . '" class="iv-empty">Nenhum produto neste inventário.</td></tr>';
    $cell = static function (string $field, float $value, ?float $orig, int $dec, string $prefix, bool $editable): string {
      $isEdited = $orig !== null && $orig !== $value;
      $fmt = static fn(float $v): string => number_format($v, $dec, ',', '.');
      $plain = static fn(float $v): string => $field === 'qty' ? inventory_ui_qty_text($v) : inventory_ui_cost_text($v);
      if (!$editable) {
        $h = '<strong>' . $prefix . $fmt($value) . '</strong>';
        if ($isEdited) $h .= '<span class="iv-orig">corrigido (gerado: ' . $prefix . inventory_ui_e($fmt((float)$orig)) . ')</span>';
        return $h;
      }
      return '<input class="iv-in" data-f="' . $field . '" inputmode="decimal" value="' . inventory_ui_e($plain($value)) . '" aria-label="' . ($field === 'qty' ? 'Quantidade' : 'Custo usado') . '">'
        . '<span class="iv-orig" data-f="' . $field . '"' . ($isEdited ? '' : ' hidden') . '>gerado: ' . $prefix . '<b data-o>' . ($orig !== null ? inventory_ui_e($fmt($orig)) : '') . '</b><button type="button" class="iv-undo" data-f="' . $field . '" data-v="' . ($orig !== null ? inventory_ui_e($plain($orig)) : '') . '">desfazer</button></span>';
    };
    foreach ($items as $it) {
      $iid = (int)$it['id'];
      $cost = (float)$it['valuation_cost'];
      $qty = (float)$it['quantity'];
      $orig = ($it['original_cost'] ?? null) !== null ? (float)$it['original_cost'] : null;
      $origQ = ($it['original_quantity'] ?? null) !== null ? (float)$it['original_quantity'] : null;
      $isEdited = ($orig !== null && $orig !== $cost) || ($origQ !== null && $origQ !== $qty);
      $search = mb_strtolower(implode(' ', [(string)$it['product_code'], (string)$it['product_name'], (string)$it['product_group'], (string)$it['ncm']]), 'UTF-8');
      $cls = trim(($cost <= 0 ? 'zero ' : '') . ($isEdited ? 'edited' : ''));
      echo '<tr data-id="' . $iid . '" data-s="' . inventory_ui_e($search) . '"' . ($cls !== '' ? ' class="' . $cls . '"' : '') . '>';
      echo '<td>' . inventory_ui_e((string)$it['product_code']) . '</td>';
      echo '<td class="wrap"><strong>' . inventory_ui_e((string)$it['product_name']) . '</strong>' . (trim((string)$it['ncm']) !== '' ? '<small>NCM ' . inventory_ui_e((string)$it['ncm']) . '</small>' : '') . '</td>';
      echo '<td>' . inventory_ui_e((string)$it['product_group']) . '</td>';
      echo '<td>' . inventory_ui_e((string)$it['unit']) . '</td>';
      echo '<td class="r">' . $cell('qty', $qty, $origQ, 4, '', $qtyEdit) . '</td>';
      foreach (['last_cost', 'average_cost'] as $k) {
        $v = (float)$it[$k];
        $txt = 'R$ ' . number_format($v, 4, ',', '.');
        echo '<td class="r">' . ($editing && $v > 0 ? '<button type="button" class="iv-use" data-v="' . inventory_ui_e(inventory_ui_cost_text($v)) . '" title="Usar este custo">' . $txt . '</button>' : $txt) . '</td>';
      }
      echo '<td class="r">' . $cell('cost', $cost, $orig, 4, 'R$ ', $editing) . '</td>';
      echo '<td class="r iv-c-total"><strong>R$ ' . number_format((float)$it['total_value'], 2, ',', '.') . '</strong></td>';
      $src = (string)$it['stock_source'] . '/' . (string)$it['cost_source'];
      echo '<td><span class="iv-badge ' . (strpos($src, 'ATUAL') !== false ? 'muted' : 'fin') . '" title="Estoque/custo: HISTORICO/MOVIMENTO = da data do inventário; ATUAL = valor atual do cadastro">' . inventory_ui_e($src) . '</span></td>';
      echo '</tr>';
    }
    echo '</tbody></table></div></div>';
  }
}

if (!function_exists('inventory_ui_grid_columns')) {
  /** Colunas da grade de itens: chave => rótulo, largura padrão (0 = o que sobrar) e alinhamento à direita. */
  function inventory_ui_grid_columns(): array {
    return [
      'code' => ['label' => 'Código', 'w' => 80, 'r' => false],
      'name' => ['label' => 'Produto', 'w' => 0, 'r' => false],
      'group' => ['label' => 'Grupo', 'w' => 110, 'r' => false],
      'unit' => ['label' => 'Un.', 'w' => 50, 'r' => false],
      'qty' => ['label' => 'Quantidade', 'w' => 120, 'r' => true],
      'last' => ['label' => 'Último custo', 'w' => 105, 'r' => true],
      'avg' => ['label' => 'Custo médio', 'w' => 105, 'r' => true],
      'cost' => ['label' => 'Custo usado', 'w' => 130, 'r' => true],
      'total' => ['label' => 'Total', 'w' => 115, 'r' => true],
      'origin' => ['label' => 'Origem', 'w' => 115, 'r' => false],
    ];
  }
}
if (!function_exists('inventory_ui_qty_text')) {
  /** Quantidade para o campo de edição: vírgula decimal, sem milhar, sem zeros sobrando. */
  function inventory_ui_qty_text(float $v): string {
    $s = number_format($v, 4, ',', '');
    $s = rtrim(rtrim($s, '0'), ',');
    return $s === '-0' || $s === '' ? '0' : $s;
  }
}

if (!function_exists('inventory_ui_render_modals')) {
  function inventory_ui_render_modals(array $o): void {
    $base = (string)$o['base'];
    $hidden = inventory_ui_hidden((array)$o['hidden']);
    echo '<div class="iv-modal" id="ivFinModal" hidden><div class="iv-modal-box" role="dialog" aria-modal="true">';
    echo '<form method="post" action="' . inventory_ui_e($base) . '">' . $hidden . '<input type="hidden" name="action" value="inv_finalize"><input type="hidden" name="inventory_id" value="">';
    echo '<h3>Finalizar inventário</h3><p data-iv-mname></p><p>Depois de finalizado, <strong>não será mais possível editar os custos</strong>. Ele poderá ser consultado, impresso ou excluído.</p>';
    echo '<div class="iv-modal-end"><button type="button" class="iv-btn" data-iv-mclose>Cancelar</button><button type="submit" class="iv-btn ok">Finalizar inventário</button></div></form></div></div>';
    echo '<div class="iv-modal" id="ivDelModal" hidden><div class="iv-modal-box" role="dialog" aria-modal="true">';
    echo '<form method="post" action="' . inventory_ui_e($base) . '">' . $hidden . '<input type="hidden" name="action" value="inv_delete"><input type="hidden" name="inventory_id" value="">';
    echo '<h3>Excluir inventário</h3><p data-iv-mname></p>';
    echo '<label class="iv-consent"><input type="checkbox" name="consent" value="1" data-iv-consent><span>Estou ciente de que, ao excluir, <u>não será possível rever este inventário da mesma forma</u> (quantidades, custos e correções feitas serão perdidos) e será necessário gerar outro inventário.</span></label>';
    echo '<div class="iv-modal-end"><button type="button" class="iv-btn" data-iv-mclose>Cancelar</button><button type="submit" class="iv-btn del" data-iv-delbtn disabled>Excluir definitivamente</button></div></form></div></div>';
  }
}

if (!function_exists('inventory_ui_render_js')) {
  function inventory_ui_render_js(): void {
    ?>
<script>
(function(){
  var root=document.querySelector('.iv[data-iv-base]'); if(!root) return;
  var base=root.getAttribute('data-iv-base');
  function fmt(n,d){return Number(n).toLocaleString('pt-BR',{minimumFractionDigits:d,maximumFractionDigits:d});}
  function costText(n){var s=Number(n).toFixed(4).replace('.',',');return s.replace(/(,\d\d)(\d*?)0+$/,'$1$2');}
  function parse(v){v=String(v||'').replace(/R\$|\s/g,'');if(v==='')return null;if(v.indexOf(',')>=0)v=v.replace(/\./g,'').replace(',','.');if(!/^\d{1,12}(\.\d{1,6})?$/.test(v))return null;return Math.round(parseFloat(v)*10000)/10000;}
  // Modais (finalizar / excluir com ciência)
  function openModal(id,invId,name){var m=document.getElementById(id);if(!m)return;m.querySelector('input[name="inventory_id"]').value=invId;var n=m.querySelector('[data-iv-mname]');if(n)n.textContent=name?('"'+name+'"'):'';var c=m.querySelector('[data-iv-consent]');if(c){c.checked=false;m.querySelector('[data-iv-delbtn]').disabled=true;}m.hidden=false;}
  document.querySelectorAll('.iv-modal').forEach(function(m){m.addEventListener('click',function(e){if(e.target===m||e.target.hasAttribute('data-iv-mclose'))m.hidden=true;});var c=m.querySelector('[data-iv-consent]');if(c)c.addEventListener('change',function(){m.querySelector('[data-iv-delbtn]').disabled=!c.checked;});m.querySelector('form').addEventListener('submit',function(){var b=m.querySelector('button[type=submit]');setTimeout(function(){b.disabled=true;b.textContent='Aguarde...';},0);leaving=true;});});
  document.addEventListener('keydown',function(e){if(e.key==='Escape')document.querySelectorAll('.iv-modal').forEach(function(m){m.hidden=true;});});
  var leaving=false;
  document.addEventListener('click',function(e){
    var f=e.target.closest('[data-iv-fin]');if(f){e.preventDefault();flush(function(ok){if(ok)openModal('ivFinModal',f.getAttribute('data-iv-fin'),f.getAttribute('data-iv-name'));});return;}
    var d=e.target.closest('[data-iv-del]');if(d){e.preventDefault();openModal('ivDelModal',d.getAttribute('data-iv-del'),d.getAttribute('data-iv-name'));}
  });
  var gen=root.querySelector('form[data-iv-gen]');
  if(gen)gen.addEventListener('submit',function(){var b=gen.querySelector('button[type=submit]');setTimeout(function(){b.disabled=true;b.textContent='Gerando o inventário... aguarde';},0);});
  // Grade: esconder colunas e mudar a largura (guardado no navegador).
  var grid=root.querySelector('table.iv-grid'),GK='nexa_inv_grid_v1';
  if(grid){
    var defs={};grid.querySelectorAll('colgroup col').forEach(function(c){defs[c.getAttribute('data-col')]=c.style.width||'';});
    var keys=Object.keys(defs),pref={hidden:[],w:{}};
    try{var sv=JSON.parse(localStorage.getItem(GK)||'null');if(sv&&typeof sv==='object'){pref.hidden=Array.isArray(sv.hidden)?sv.hidden:[];pref.w=sv.w&&typeof sv.w==='object'?sv.w:{};}}catch(e){}
    var st=document.createElement('style');document.head.appendChild(st);
    var cg=grid.querySelector('colgroup');
    function savePref(){try{localStorage.setItem(GK,JSON.stringify(pref));}catch(e){}}
    function layout(){
      var css=[];cg.innerHTML='';
      keys.forEach(function(k,i){
        if(k!=='name'&&pref.hidden.indexOf(k)>=0){css.push('.iv-grid th:nth-child('+(i+1)+'),.iv-grid td:nth-child('+(i+1)+'){display:none}');return;}
        var c=document.createElement('col');c.setAttribute('data-col',k);var w=pref.w[k]?pref.w[k]+'px':defs[k];if(w)c.style.width=w;cg.appendChild(c);
      });
      st.textContent=css.join('\n');
      root.querySelectorAll('[data-iv-colchk]').forEach(function(ch){ch.checked=pref.hidden.indexOf(ch.getAttribute('data-iv-colchk'))<0;});
    }
    layout();
    var cb=root.querySelector('[data-iv-cols]'),pop=root.querySelector('.iv-colpop');
    if(cb)cb.addEventListener('click',function(e){e.stopPropagation();pop.hidden=!pop.hidden;});
    document.addEventListener('click',function(e){if(pop&&!pop.hidden&&!e.target.closest('.iv-colsbox'))pop.hidden=true;});
    root.querySelectorAll('[data-iv-colchk]').forEach(function(ch){ch.addEventListener('change',function(){var k=ch.getAttribute('data-iv-colchk');pref.hidden=pref.hidden.filter(function(x){return x!==k;});if(!ch.checked)pref.hidden.push(k);savePref();layout();});});
    var rs=root.querySelector('[data-iv-colreset]');if(rs)rs.addEventListener('click',function(){pref={hidden:[],w:{}};savePref();layout();});
    grid.querySelectorAll('.iv-rsz').forEach(function(h){h.addEventListener('mousedown',function(e){
      e.preventDefault();e.stopPropagation();var th=h.parentNode,k=th.getAttribute('data-col'),x0=e.clientX,w0=th.getBoundingClientRect().width,
        z=th.offsetWidth?w0/th.offsetWidth:1;h.classList.add('on');
      function mv(ev){var w=Math.max(28,Math.round((w0+(ev.clientX-x0))/(z||1)));pref.w[k]=w;var c=cg.querySelector('col[data-col="'+k+'"]');if(c)c.style.width=w+'px';}
      function up(){document.removeEventListener('mousemove',mv);document.removeEventListener('mouseup',up);h.classList.remove('on');savePref();}
      document.addEventListener('mousemove',mv);document.addEventListener('mouseup',up);
    });});
  }
  // Edição do custo e da quantidade
  var card=root.querySelector('[data-iv-edit]');
  var editable=card&&card.hasAttribute('data-iv-editable');
  var invId=card?card.getAttribute('data-iv-edit'):'';
  var rows=Array.prototype.slice.call(root.querySelectorAll('tr[data-id]'));
  var q=root.querySelector('[data-iv-q]'),cnt=root.querySelector('[data-iv-count]'),filt='';
  function apply(){var t=(q&&q.value||'').trim().toLowerCase(),n=0;rows.forEach(function(r){var ok=(!t||r.getAttribute('data-s').indexOf(t)>=0)&&(!filt||(filt==='zero'?r.classList.contains('zero'):r.classList.contains('edited')));r.hidden=!ok;if(ok)n++;});if(cnt)cnt.textContent=n+' produto(s)';}
  if(q)q.addEventListener('input',apply);
  root.querySelectorAll('[data-iv-f]').forEach(function(b){b.addEventListener('click',function(){filt=b.getAttribute('data-iv-f');root.querySelectorAll('[data-iv-f]').forEach(function(x){x.classList.toggle('on',x===b);});apply();});});
  var queue={},busy=false,timer=null,waiters=[],failed=false;
  if(!editable)return;
  var save=root.querySelector('[data-iv-save]'),hidden={};
  root.querySelectorAll('#ivFinModal input[type=hidden]').forEach(function(i){if(i.name!=='action'&&i.name!=='inventory_id')hidden[i.name]=i.value;});
  function qtyText(n){var s=Number(n).toFixed(4).replace('.',',').replace(/0+$/,'').replace(/,$/,'');return s==='-0'||s===''?'0':s;}
  function parseQty(v){v=String(v||'').replace(/\s/g,'');var neg=v.charAt(0)==='-';if(neg)v=v.slice(1);var n=parse(v);return n===null?null:(neg?-n:n);}
  function status(t,c){if(!save)return;save.textContent=t;save.className='iv-save '+(c||'');}
  function pending(){return busy||Object.keys(queue).length>0;}
  function schedule(){clearTimeout(timer);timer=setTimeout(send,450);status('Salvando...','busy');}
  function done(ok){var w=waiters;waiters=[];w.forEach(function(fn){fn(ok);});}
  function flush(cb){if(!pending()){cb(!failed);return;}waiters.push(cb);clearTimeout(timer);send();}
  function setOrig(r,f,orig,cur){var o=r.querySelector('.iv-orig[data-f="'+f+'"]');if(!o)return false;var ed=orig!==null&&orig!==cur;o.hidden=!ed;if(orig!==null){o.querySelector('[data-o]').textContent=fmt(orig,4);o.querySelector('.iv-undo').setAttribute('data-v',f==='qty'?qtyText(orig):costText(orig));}return ed;}
  function send(){
    if(busy)return; var keys=Object.keys(queue); if(!keys.length){done(!failed);return;}
    var batch=queue; queue={}; busy=true; status('Salvando...','busy');
    var fd=new FormData(); for(var k in hidden)fd.append(k,hidden[k]); fd.append('action','inv_save_costs'); fd.append('inventory_id',invId); fd.append('changes',JSON.stringify(batch));
    fetch(base,{method:'POST',body:fd,credentials:'same-origin',headers:{'X-Requested-With':'XMLHttpRequest','Accept':'application/json'}})
      .then(function(r){return r.json().catch(function(){throw new Error('Resposta inválida do servidor (HTTP '+r.status+').');});})
      .then(function(j){
        busy=false;
        if(!j||!j.ok)throw new Error((j&&j.error)||'Não foi possível salvar.');
        failed=false;
        var items=j.data.items||{};
        Object.keys(items).forEach(function(id){var r=root.querySelector('tr[data-id="'+id+'"]');if(!r)return;var it=items[id],pend=queue[id]||{};
          var ic=r.querySelector('input.iv-in[data-f=cost]'),iq=r.querySelector('input.iv-in[data-f=qty]');
          if(ic&&!('cost' in pend)){ic.value=costText(it.cost);ic.classList.remove('dirty','bad');}
          if(iq&&!('qty' in pend)){iq.value=qtyText(it.qty);iq.classList.remove('dirty','bad');}
          r.querySelector('.iv-c-total strong').textContent='R$ '+fmt(it.total,2);
          var e1=setOrig(r,'cost',it.original,it.cost),e2=setOrig(r,'qty',it.original_qty,it.qty);
          r.classList.toggle('edited',e1||e2);r.classList.toggle('zero',it.cost<=0);});
        var k=function(n){return root.querySelector('[data-iv-k="'+n+'"]');};
        k('total').textContent='R$ '+fmt(j.data.total_value,2);k('qty').textContent=fmt(j.data.total_quantity,4);k('edited').textContent=j.data.edited_count;k('zero').textContent=j.data.zero_cost_count;
        var kz=root.querySelector('[data-iv-kz]');if(kz)kz.classList.toggle('warn',j.data.zero_cost_count>0);
        if(Object.keys(queue).length){send();return;}
        status('Todas as alterações foram salvas ✓','ok');done(true);
      })
      .catch(function(e){busy=false;failed=true;for(var id in batch){for(var f in batch[id]){if(!(queue[id]&&f in queue[id])){var r=root.querySelector('tr[data-id="'+id+'"] input.iv-in[data-f="'+f+'"]');if(r)r.classList.add('bad');}}}status('Erro: '+e.message+' Corrija o valor e tente de novo.','err');done(false);});
  }
  function change(inp){
    var r=inp.closest('tr'),f=inp.getAttribute('data-f'),v=f==='qty'?parseQty(inp.value):parse(inp.value);
    if(v===null){inp.classList.add('bad');status(f==='qty'?'Quantidade inválida. Use números, ex.: 10 ou 2,5.':'Custo inválido. Use números, ex.: 12,50.','err');return;}
    inp.classList.remove('bad');inp.classList.add('dirty');var id=r.getAttribute('data-id');queue[id]=queue[id]||{};queue[id][f]=String(v);schedule();
  }
  root.addEventListener('change',function(e){if(e.target.classList.contains('iv-in'))change(e.target);});
  root.addEventListener('keydown',function(e){if(e.key!=='Enter'||!e.target.classList.contains('iv-in'))return;e.preventDefault();var f=e.target.getAttribute('data-f');var list=rows.filter(function(r){return !r.hidden;}).map(function(r){return r.querySelector('input.iv-in[data-f="'+f+'"]');});var i=list.indexOf(e.target);if(i>=0&&list[i+1]){list[i+1].focus();list[i+1].select();}else e.target.blur();});
  root.addEventListener('click',function(e){var b=e.target.closest('.iv-use,.iv-undo');if(!b)return;var f=b.getAttribute('data-f')||'cost';var inp=b.closest('tr').querySelector('input.iv-in[data-f="'+f+'"]');if(!inp)return;inp.value=b.getAttribute('data-v');change(inp);});
  window.addEventListener('beforeunload',function(e){if(!leaving&&pending()){e.preventDefault();e.returnValue='';}});
})();
</script>
    <?php
  }
}
