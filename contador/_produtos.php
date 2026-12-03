<?php
declare(strict_types=1);

/**
 * Central do Contador — tela "Produtos" (cadastro com a tributação). Regras em config/accounting_product_catalog.php.
 * Grid no padrão do Nexa: colunas que se escolhe, arrasta (⠿) e ajusta a largura (lembrado no navegador),
 * ordenação e filtro por coluna (no servidor), exportação CSV/Excel e importação em lotes de 150 com andamento.
 */

if (!function_exists('acc_pc_screen_css')) {
  function acc_pc_screen_css(): string {
    return <<<'CSS'
.pc-bar{display:flex;flex-wrap:wrap;gap:10px;align-items:flex-end}
.pc-bar>div{display:flex;flex-direction:column;gap:5px}
.pc-bar label{font-size:12px;font-weight:850}
.pc-bar input,.pc-bar select{height:40px;border:1px solid var(--line);border-radius:12px;padding:0 10px;background:#fff;font:inherit;font-size:14px}
.pc-bar .pc-q{flex:1 1 260px;max-width:420px}
.pc-bar .pc-actions{flex-direction:row;gap:8px}
.pc-bar .btn{height:40px;font-size:14px}
.pc-chips{display:flex;flex-wrap:wrap;gap:6px;margin-top:10px}
.pc-chip{display:inline-flex;align-items:center;gap:6px;padding:5px 10px;border-radius:999px;background:#eef4ff;border:1px solid #c7d7fb;color:#1e3a8a;font-size:12px;font-weight:800;text-decoration:none}
.pc-chip b{font-weight:950}
.pc-chip:hover{background:#dbe7ff}
.pc-head{display:flex;justify-content:space-between;gap:12px;align-items:center;flex-wrap:wrap;margin-bottom:10px}
.pc-head h2{margin:0}
.pc-tools{display:flex;gap:8px;flex-wrap:wrap;align-items:center}
.pc-tools .btn{height:38px;padding:0 12px;font-size:13px}
.pc-cols{position:relative}
.pc-cols>summary{list-style:none;cursor:pointer}
.pc-cols>summary::-webkit-details-marker{display:none}
.pc-cols-panel{position:absolute;right:0;top:calc(100% + 6px);z-index:30;width:420px;max-width:86vw;background:#fff;border:1px solid var(--line);border-radius:14px;box-shadow:0 16px 38px rgba(15,35,80,.2);padding:12px}
.pc-cols-panel strong{display:block;color:var(--p);margin-bottom:8px}
.pc-cols-list{display:grid;grid-template-columns:1fr 1fr;gap:4px 12px;max-height:340px;overflow:auto}
.pc-cols-list label{display:flex;gap:7px;align-items:center;font-size:13px;font-weight:650;cursor:pointer}
.pc-cols-list input{width:15px;height:15px;flex:0 0 15px;margin:0}
.pc-cols-panel small{display:block;color:var(--muted);margin-top:8px}
.pc-cols-panel .btn{height:32px;font-size:12px;margin-top:8px}
.pc-wrap{overflow:auto;max-height:calc(100vh - 250px);min-height:220px;border:1px solid #e5edf8;border-radius:14px}
.pc-grid{border-collapse:separate;border-spacing:0;table-layout:fixed;font-size:12.5px;width:max-content}
.pc-grid th,.pc-grid td{padding:7px 9px;border-bottom:1px solid #e9eff8;border-right:1px solid #f1f5f9;text-align:left;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;vertical-align:middle}
.pc-grid thead th{position:sticky;top:0;z-index:5;background:#f7faff;color:#243b70;font-size:11px;text-transform:uppercase;letter-spacing:.02em;font-weight:900;overflow:hidden}
.pc-grid thead th.pc-narrow{padding-left:4px;padding-right:4px}
.pc-grid th.pc-narrow .pc-drag,.pc-grid th.pc-narrow .pc-sort i{display:none}
.pc-grid th.pc-tiny .pc-sort{display:none}
.pc-grid td.pc-tight{padding-left:4px;padding-right:4px}
.pc-grid tbody tr:nth-child(even) td{background:#f3f7fd}
.pc-grid tbody tr:hover td{background:#e3ecfa}
.pc-grid .pc-num{text-align:right}
.pc-grid td.pc-num{font-variant-numeric:tabular-nums}
.pc-grid .pc-hide{display:none}
.pc-grid td.pc-empty{color:#b6c2d3}
.pc-grid td.pc-neg{color:#dc2626;font-weight:900}
.pc-grid td.pc-prod{font-weight:750;color:#0b1f5b}
.pc-grid td.pc-default{color:#7c8aa5;font-style:italic}
.pc-th{display:flex;align-items:center;gap:3px;min-width:0}
.pc-drag{cursor:grab;color:#94a3b8;font-size:12px;padding:0 1px;border-radius:4px;flex:0 0 auto}
.pc-drag:hover{color:#2454d6;background:#e8efff}
.pc-sort{flex:1;min-width:0;display:flex;align-items:center;gap:4px;color:inherit;text-decoration:none;overflow:hidden;text-overflow:ellipsis}
.pc-sort i{font-style:normal;color:#94a3b8;font-size:11px}
.pc-sort.on i{color:#2454d6}
.pc-filter{flex:0 0 auto}
.pc-filter>summary{list-style:none;width:22px;height:22px;display:grid;place-items:center;border-radius:6px;color:#7b8aa6;cursor:pointer}
.pc-filter>summary::-webkit-details-marker{display:none}
.pc-filter>summary:hover,.pc-filter[open]>summary{background:#e8efff;color:#163da8}
.pc-filter.has>summary{background:#e8efff;color:#163da8;box-shadow:inset 0 -2px 0 #2454d6}
.pc-filter svg{width:13px;height:13px}
.pc-pop{position:fixed;z-index:80;width:250px;padding:12px;background:#fff;border:1px solid #d9e3f2;border-radius:12px;box-shadow:0 16px 38px rgba(15,35,80,.22);text-transform:none;letter-spacing:normal;font-weight:600;color:#0f172a;font-size:12px;white-space:normal}
.pc-pop b{display:block;color:#18336f;margin-bottom:7px}
.pc-pop input{width:100%;height:34px;border:1px solid #ccd8ea;border-radius:8px;padding:0 9px;font:inherit}
.pc-pop small{display:block;color:var(--muted);margin-top:6px;line-height:1.35}
.pc-pop div{display:flex;gap:7px;margin-top:9px}
.pc-pop button{flex:1;height:32px;border-radius:9px;border:1px solid var(--line);background:#fff;font-weight:850;cursor:pointer}
.pc-pop button.go{background:var(--s);border-color:var(--s);color:#fff}
.pc-resize{position:absolute;top:0;right:0;width:7px;height:100%;cursor:col-resize;z-index:6;touch-action:none}
.pc-resize:after{content:"";position:absolute;top:22%;bottom:22%;left:3px;width:1px;background:#c8d4e8}
.pc-resize:hover:after{background:#2454d6;width:2px}
.pc-grid thead th.pc-drop{box-shadow:inset 3px 0 0 #2454d6}
.pc-legend{margin-top:10px;font-size:12px;color:var(--muted)}
.pc-import>summary{cursor:pointer;list-style:none;font-weight:900;color:var(--p);font-size:17px}
.pc-import>summary::-webkit-details-marker{display:none}
.pc-import>summary:before{content:"▸ ";color:var(--s)}
.pc-import[open]>summary:before{content:"▾ "}
[data-pc-steps][hidden]{display:none!important}
.pc-steps{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:10px;margin:12px 0}
.pc-steps div{background:#f8fafc;border:1px solid var(--line);border-radius:14px;padding:11px 12px;font-size:13px;color:#334155}
.pc-steps b{display:block;color:var(--p);margin-bottom:3px}
.pc-up{display:flex;flex-wrap:wrap;gap:12px;align-items:center}
.pc-up input[type=file]{max-width:100%;font:inherit}
.pc-up label.chk{display:flex;gap:7px;align-items:center;font-size:13px}
.pc-up label.chk input{width:16px;height:16px;margin:0}
.pc-box{margin-top:14px;border:1px solid var(--line);border-radius:14px;padding:14px;background:#fbfdff}
.pc-box h3{margin:0 0 10px}
.pc-kp{display:grid;grid-template-columns:repeat(6,minmax(0,1fr));gap:8px;margin-bottom:10px}
.pc-kp div{background:#fff;border:1px solid var(--line);border-radius:12px;padding:9px 10px}
.pc-kp span{display:block;font-size:11px;color:var(--muted);font-weight:800}
.pc-kp strong{display:block;font-size:19px;color:var(--p)}
.pc-kp .ok strong{color:#047857}.pc-kp .warn strong{color:#b45309}.pc-kp .bad strong{color:#b91c1c}
.pc-tags{display:flex;flex-wrap:wrap;gap:6px;margin:6px 0 10px}
.pc-tags span{padding:4px 9px;border-radius:999px;background:#eef2f7;font-size:12px;font-weight:750}
.pc-tags span.chg{background:#fff7ed;color:#9a3412}
.pc-mini{width:100%;border-collapse:collapse;font-size:12.5px}
.pc-mini th,.pc-mini td{padding:6px 8px;border-bottom:1px solid #e9eef5;text-align:left}
.pc-mini th{background:#f8fafc;color:#475569}
.pc-mini td.de{color:#b91c1c;text-decoration:line-through}
.pc-mini td.para{color:#047857;font-weight:850}
.pc-bar-out{height:14px;border-radius:999px;background:#e5edf8;overflow:hidden;margin:10px 0 6px}
.pc-bar-in{height:100%;width:0;background:linear-gradient(90deg,#2454d6,#00b8ff);transition:width .25s}
.pc-st{font-size:13px;color:#334155}
.pc-msg-err{color:#b91c1c;font-weight:800}
.pc-hist{margin-top:16px}
.pc-hist h3{margin:0 0 8px;font-size:15px}
@media(max-width:900px){.pc-steps{grid-template-columns:1fr}.pc-kp{grid-template-columns:repeat(2,minmax(0,1fr))}.pc-wrap{max-height:none}}
@media print{.pc-bar,.pc-tools,.pc-import,.pagination,.pc-chips,.pc-legend,.pc-filter,.pc-drag,.pc-resize{display:none!important}.pc-wrap{max-height:none;overflow:visible;border:0}.pc-grid{font-size:8px;width:100%!important}.pc-grid th,.pc-grid td{padding:3px 4px}}
CSS;
  }
}

if (!function_exists('acc_pc_screen')) {
  /** Monta a tela. $c: pdo, company (id), cols, filters, result, jobs, csrf. */
  function acc_pc_screen(array $c): void {
    $e = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $pdo = $c['pdo'];
    $cid = (int)$c['company'];
    $cols = (array)$c['cols'];
    $f = (array)$c['filters'];
    $res = (array)$c['result'];
    $jobs = (array)$c['jobs'];
    $importReady = acc_pc_import_ready($pdo);
    $pc = acc_pc_product_cols($pdo);
    $base = ['company' => $cid, 'view' => 'catalog', 'q' => $f['q'], 'estoque' => $f['estoque'], 'situacao' => $f['situacao'], 'tipo' => $f['tipo'], 'por_pagina' => $f['per'], 'sort' => $f['sort'], 'dir' => $f['dir'], 'f' => $f['f']];
    $url = static function (array $chg = []) use ($base): string {
      $q = array_merge($base, $chg);
      foreach ($q as $k => $v) if ($v === null || $v === '' || $v === []) unset($q[$k]);
      return 'index.php?' . http_build_query($q);
    };
    $stockLabels = ['todos' => 'Todos', 'positivos' => 'Só os positivos', 'negativos' => 'Só os negativos', 'zerados_positivos' => 'Zerados e positivos'];
    $hint = ['code' => 'Começa com… Vários: separe por vírgula. "vazio" = sem valor.', 'num' => 'Ex.: 10, >0, <0, <=5. "vazio" = zero.', 'rate' => 'Ex.: 0,9 ou >0. "vazio" = zero.', 'text' => 'Contém…'];
    $widths = ['produto' => 300, 'ean' => 130, 'tributacao' => 170, 'is_rate_specific' => 125, 'cfop_fora' => 110, 'ibs_cbs_mode' => 120, 'is_class' => 105, 'ibs_cbs_class' => 95, 'ibs_cbs_cst' => 95, 'situacao' => 80, 'tipo' => 80, 'estoque' => 85, 'codigo' => 80, 'id' => 70, 'ncm' => 90, 'cest' => 80];
    $funnel = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 5h16l-6.2 7.1v5.3l-3.6 1.8v-7.1L4 5z" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linejoin="round"/></svg>';
    ?>
  <section class="card">
    <form method="get" action="index.php" id="pcForm" class="pc-bar">
      <input type="hidden" name="company" value="<?= $cid ?>"><input type="hidden" name="view" value="catalog">
      <input type="hidden" name="sort" value="<?= $e($f['sort']) ?>"><input type="hidden" name="dir" value="<?= $e($f['dir']) ?>">
      <div class="pc-q"><label for="pcQ">Pesquisar</label><input id="pcQ" name="q" value="<?= $e($f['q']) ?>" placeholder="Nome, código, código de barras ou NCM"></div>
      <?php if ($pc['stock']): ?><div><label for="pcEst">Estoque</label><select id="pcEst" name="estoque"><?php foreach ($stockLabels as $k => $l): ?><option value="<?= $k ?>" <?= $f['estoque'] === $k ? 'selected' : '' ?>><?= $e($l) ?></option><?php endforeach; ?></select></div><?php endif; ?>
      <?php if ($pc['active']): ?><div><label for="pcSit">Situação</label><select id="pcSit" name="situacao"><option value="todos">Todos</option><option value="ativos" <?= $f['situacao'] === 'ativos' ? 'selected' : '' ?>>Ativos</option><option value="inativos" <?= $f['situacao'] === 'inativos' ? 'selected' : '' ?>>Inativos</option></select></div><?php endif; ?>
      <?php if ($pc['service']): ?><div><label for="pcTipo">Tipo</label><select id="pcTipo" name="tipo"><option value="todos">Produtos e serviços</option><option value="produtos" <?= $f['tipo'] === 'produtos' ? 'selected' : '' ?>>Só produtos</option><option value="servicos" <?= $f['tipo'] === 'servicos' ? 'selected' : '' ?>>Só serviços</option></select></div><?php endif; ?>
      <div><label for="pcPer">Por página</label><select id="pcPer" name="por_pagina"><?php foreach ([50, 100, 200, 500] as $n): ?><option value="<?= $n ?>" <?= (int)$f['per'] === $n ? 'selected' : '' ?>><?= $n ?></option><?php endforeach; ?></select></div>
      <div class="pc-actions"><button class="btn" type="submit">Pesquisar</button><a class="btn secondary" href="index.php?company=<?= $cid ?>&amp;view=catalog">Limpar filtros</a></div>
    </form>
    <?php if ($f['f']): ?><div class="pc-chips"><?php foreach ($f['f'] as $k => $v): $rest = $f['f']; unset($rest[$k]); ?><a class="pc-chip" href="<?= $e($url(['f' => $rest])) ?>" title="Tirar este filtro"><?= $e($cols[$k][0] ?? $k) ?>: <b><?= $e($v) ?></b> ✕</a><?php endforeach; ?></div><?php endif; ?>
  </section>

  <section class="card">
    <div class="pc-head">
      <div><h2>Produtos</h2><div class="muted"><?= number_format((int)$res['total'], 0, ',', '.') ?> produto(s) · página <?= (int)$res['page'] ?> de <?= (int)$res['pages'] ?><?= $f['estoque'] !== 'todos' ? ' · estoque: ' . $e(mb_strtolower($stockLabels[$f['estoque']])) : '' ?></div></div>
      <div class="pc-tools">
        <a class="btn secondary" href="<?= $e($url(['export' => 'csv'])) ?>" title="Todos os produtos da pesquisa, todas as colunas (separador ;)">⬇ Exportar CSV</a>
        <a class="btn secondary" href="<?= $e($url(['export' => 'xlsx'])) ?>" title="Todos os produtos da pesquisa, todas as colunas">⬇ Exportar Excel</a>
        <a class="btn secondary" href="<?= $e($url(['export' => 'eauditor'])) ?>" title="Planilha no modelo do e-Auditor (Código Prod, Descrição, NCM, EX) com os produtos da pesquisa (serviços ficam fora)">⬇ Exportar e-Auditor</a>
        <a class="btn" href="#pcImport" id="pcOpenImport" data-pc-mode="">⬆ Importar tributação</a>
        <a class="btn" href="#pcImport" id="pcOpenEaud" data-pc-mode="eauditor" title="Importa a planilha que voltou do e-Auditor">⬆ Importar e-Auditor</a>
        <details class="pc-cols"><summary class="btn secondary">☷ Colunas</summary><div class="pc-cols-panel"><strong>Colunas visíveis</strong><div class="pc-cols-list" id="pcColsList"></div><button type="button" class="btn secondary" id="pcColsReset">Restaurar padrão</button><small>Clique no título para ordenar · arraste ⠿ para mudar de lugar · ajuste a largura pela borda do título. A exportação sai sempre com todas as colunas.</small></div></details>
      </div>
    </div>
    <div class="pc-wrap"><table class="pc-grid" id="pcGrid"><thead><tr>
      <?php foreach ($cols as $k => $col): [$label, , $type, , $hidden] = $col; $isNum = in_array($type, ['num', 'rate'], true); $on = $f['sort'] === $k; $fv = (string)($f['f'][$k] ?? ''); ?>
      <th data-col="<?= $e($k) ?>" data-w="<?= (int)max($widths[$k] ?? 0, round(mb_strlen($label) * 8.4 + 72)) ?>"<?= $hidden ? ' data-hidden="1"' : '' ?> class="<?= $isNum ? 'pc-num' : '' ?>"><div class="pc-th"><span class="pc-drag" draggable="true" title="Arraste para mudar a coluna de lugar">⠿</span><a class="pc-sort<?= $on ? ' on' : '' ?>" href="<?= $e($url(['sort' => $k, 'dir' => $on && $f['dir'] === 'asc' ? 'desc' : 'asc', 'pagina' => null])) ?>" title="Ordenar por <?= $e($label) ?>"><?= $e($label) ?> <i><?= $on ? ($f['dir'] === 'desc' ? '▼' : '▲') : '↕' ?></i></a><details class="pc-filter<?= $fv !== '' ? ' has' : '' ?>"><summary title="Filtrar <?= $e($label) ?>"><?= $funnel ?></summary><div class="pc-pop"><b>Filtrar: <?= $e($label) ?></b><input form="pcForm" name="f[<?= $e($k) ?>]" value="<?= $e($fv) ?>" autocomplete="off" placeholder="<?= $type === 'text' ? 'Contém…' : 'Valor' ?>"><small><?= $e($hint[$type] ?? '') ?></small><div><button type="submit" form="pcForm" class="go">Aplicar</button><button type="button" data-pc-clear>Limpar</button></div></div></details></div><span class="pc-resize" title="Arraste para ajustar a largura"></span></th>
      <?php endforeach; ?>
    </tr></thead><tbody>
      <?php if (!$res['rows']): ?><tr><td class="empty" colspan="<?= count($cols) ?>">Nenhum produto encontrado com os filtros informados.</td></tr><?php endif; ?>
      <?php foreach ($res['rows'] as $row): $noTax = !empty($cols['tributacao']) && str_starts_with((string)($row['tributacao'] ?? ''), 'Não'); ?><tr>
        <?php foreach ($cols as $k => $col): $type = $col[2]; $v = $row[$k] ?? ''; $txt = acc_pc_fmt($v, $type); $cls = in_array($type, ['num', 'rate'], true) ? 'pc-num' : '';
          if ($k === 'produto') $cls .= ' pc-prod';
          if ($k === 'estoque' && (float)$v < 0) $cls .= ' pc-neg';
          if ($noTax && $col[3] !== '') $cls .= ' pc-default';
          if ($txt === '' ) $cls .= ' pc-empty'; ?>
        <td data-col="<?= $e($k) ?>" class="<?= trim($cls) ?>"<?= $k === 'produto' ? ' title="' . $e($txt) . '"' : '' ?>><?= $txt === '' ? '—' : $e($txt) ?></td>
        <?php endforeach; ?>
      </tr><?php endforeach; ?>
    </tbody></table></div>
    <div class="pc-legend">Produto sem tributação gravada no cadastro aparece em <i style="color:#7c8aa5">cinza itálico</i>: são os valores padrão que o Nexa usa na emissão. Ligue as colunas "ID", "Código de barras", "Tributação no cadastro" e outras em ☷ Colunas.</div>
    <?php if ((int)$res['pages'] > 1): $cur = (int)$res['page']; $pages = (int)$res['pages']; ?>
      <nav class="pagination" aria-label="Paginação dos produtos"><?php if ($cur > 1): ?><a href="<?= $e($url(['pagina' => 1])) ?>">«</a><a href="<?= $e($url(['pagina' => $cur - 1])) ?>">‹</a><?php endif; ?><?php for ($p = max(1, $cur - 2); $p <= min($pages, $cur + 2); $p++): ?><?php if ($p === $cur): ?><span class="active"><?= $p ?></span><?php else: ?><a href="<?= $e($url(['pagina' => $p])) ?>"><?= $p ?></a><?php endif; ?><?php endfor; ?><?php if ($cur < $pages): ?><a href="<?= $e($url(['pagina' => $cur + 1])) ?>">›</a><a href="<?= $e($url(['pagina' => $pages])) ?>">»</a><?php endif; ?></nav>
    <?php endif; ?>
  </section>

  <details class="card pc-import" id="pcImport">
    <summary id="pcImpTitle">Importar tributação ajustada</summary>
    <?php if (!$importReady): ?>
      <div class="note" style="border-left-color:#f59e0b">A importação ainda não está disponível nesta instalação: falta aplicar a atualização do banco <strong>"Central do Contador - Produtos v1"</strong>. A lista e a exportação já funcionam.</div>
    <?php else: ?>
    <div class="pc-steps" data-pc-steps="">
      <div><b>1. Exporte</b>Use "Exportar CSV" ou "Exportar Excel" (pode filtrar antes). Sai com todas as colunas.</div>
      <div><b>2. Ajuste</b>Rode no seu sistema de tributação. Mantenha as colunas <b style="display:inline">ID</b> e/ou <b style="display:inline">Código</b> e os títulos das colunas.</div>
      <div><b>3. Importe</b>Envie o arquivo aqui: o Nexa mostra o que vai mudar e só grava depois que você confirmar, de 150 em 150.</div>
    </div>
    <div class="pc-steps" data-pc-steps="eauditor" hidden>
      <div><b>1. Exporte</b>Use "Exportar e-Auditor" (pode filtrar antes): sai a planilha no modelo do e-Auditor com Código Prod, Descrição e NCM.</div>
      <div><b>2. Envie ao e-Auditor</b>Mantenha a coluna <b style="display:inline">Código Prod</b> e o cabeçalho. O e-Auditor revisa a NCM (e o que mais devolver).</div>
      <div><b>3. Importe a volta</b>Envie aqui a planilha que voltou: o Nexa acha cada produto pelo Código Prod, mostra o que muda e grava de 150 em 150.</div>
    </div>
    <form id="pcUpForm" class="pc-up" enctype="multipart/form-data">
      <input type="hidden" name="modo" id="pcUpMode" value="">
      <input type="file" name="arquivo" accept=".csv,.xlsx,.xlsm,.txt" required>
      <label class="chk"><input type="checkbox" name="clear_empty" value="1"> Célula em branco apaga o valor do cadastro</label>
      <button class="btn" type="submit" id="pcUpBtn">Conferir arquivo</button>
    </form>
    <div class="muted" style="font-size:12px;margin-top:8px" data-pc-steps="eauditor" hidden>Planilha do e-Auditor: a <b>NCM</b> é gravada (se vier uma coluna "NCM sugerida/correta", vale ela); Descrição e EX são só informação (o nome do produto não muda e o Nexa não guarda o EX TIPI). Se a planilha voltar com outras colunas de tributação (CEST, CST, CFOP, cClassTrib…), elas também entram.</div>
    <div class="muted" style="font-size:12px;margin-top:8px">Sem marcar a opção, célula em branco mantém o valor atual. São gravadas só estas colunas: NCM, CEST, CFOP, CFOP fora do estado, CST PIS, CST COFINS, CST ICMS, CSOSN, CST IBS/CBS, cClassTrib, % CBS, % IBS, % Município, Alíquotas IBS/CBS<?= acc_pc_is_ready($pdo) ? ' e as do Imposto Seletivo' : '' ?>. Nome, estoque e as outras colunas não são alterados. Cada alteração fica registrada com o valor anterior.</div>
    <div class="pc-box" id="pcPreview" hidden></div>
    <div class="pc-box" id="pcProgress" hidden><h3 id="pcProgTitle">Importando…</h3><div class="pc-bar-out"><div class="pc-bar-in" id="pcProgBar"></div></div><div class="pc-st" id="pcProgText"></div><div id="pcProgErrors"></div></div>
    <?php endif; ?>
    <?php if ($jobs): ?>
    <div class="pc-hist"><h3>Últimas importações</h3><div class="table-wrap"><table class="pc-mini"><thead><tr><th>Data</th><th>Arquivo</th><th>Contador</th><th class="right">Linhas</th><th class="right">Alterados</th><th class="right">Sem alteração</th><th class="right">Não gravados</th><th class="right">Campos alterados</th><th>Situação</th></tr></thead><tbody>
      <?php foreach ($jobs as $j): $stt = (string)$j['status']; ?>
      <tr><td><?= $e(date('d/m/Y H:i', strtotime((string)$j['created_at']))) ?></td><td><?= $e($j['original_name']) ?></td><td><?= $e($j['accountant_name'] ?? '') ?></td><td class="right"><?= (int)$j['rows_total'] ?></td><td class="right"><?= (int)$j['rows_changed'] ?></td><td class="right"><?= (int)$j['rows_unchanged'] ?></td><td class="right"><?= (int)$j['rows_skipped'] ?></td><td class="right"><?= (int)$j['fields_changed'] ?></td><td><?= $e($stt === 'CONCLUIDO' ? 'Concluída' : ($stt === 'IMPORTANDO' ? 'Interrompida em ' . (int)$j['rows_done'] . ' de ' . (int)$j['rows_total'] : 'Conferida, não importada')) ?></td></tr>
      <?php endforeach; ?>
    </tbody></table></div></div>
    <?php endif; ?>
  </details>
  <script>
  (function(){
    'use strict';
    var table=document.getElementById('pcGrid'); if(!table) return;
    var KEY='nexa_contador_produtos_grid_v1';
    var ths=[].slice.call(table.tHead.rows[0].cells);
    var cols=ths.map(function(th){return th.dataset.col;});
    var labels={},defW={},hiddenDef=[];
    ths.forEach(function(th){labels[th.dataset.col]=th.querySelector('.pc-sort').childNodes[0].textContent.trim();defW[th.dataset.col]=Number(th.dataset.w)||90;if(th.dataset.hidden)hiddenDef.push(th.dataset.col);});
    var prefs={};try{prefs=JSON.parse(localStorage.getItem(KEY)||'{}')||{};}catch(e){}
    var order=Array.isArray(prefs.order)?prefs.order.filter(function(c){return cols.indexOf(c)>=0;}):[];
    cols.forEach(function(c,i){if(order.indexOf(c)<0){var prev=cols.slice(0,i).reverse().find(function(x){return order.indexOf(x)>=0;});order.splice(prev?order.indexOf(prev)+1:0,0,c);}});
    var known=Array.isArray(prefs.known)?prefs.known:[];
    var visible=Array.isArray(prefs.visible)?prefs.visible.filter(function(c){return cols.indexOf(c)>=0;}):cols.filter(function(c){return hiddenDef.indexOf(c)<0;});
    cols.forEach(function(c){if(known.length&&known.indexOf(c)<0&&hiddenDef.indexOf(c)<0&&visible.indexOf(c)<0)visible.push(c);});
    if(!visible.length)visible=cols.filter(function(c){return hiddenDef.indexOf(c)<0;});
    var widths=prefs.widths&&typeof prefs.widths==='object'?prefs.widths:{};
    function save(){try{localStorage.setItem(KEY,JSON.stringify({order:order,visible:visible,widths:widths,known:cols}));}catch(e){}}
    function w(c){var n=Number(widths[c]);return n>=28&&n<=700?n:defW[c];}
    // Reordenar move as células no HTML; só quando a ordem muda (mover durante o ajuste de largura soltava o mouse).
    function applyOrder(){
      [].forEach.call(table.rows,function(tr){
        var map={};[].forEach.call(tr.cells,function(td){if(td.dataset.col)map[td.dataset.col]=td;});
        if(!Object.keys(map).length)return;
        order.forEach(function(c){if(map[c])tr.appendChild(map[c]);});
      });
    }
    function apply(){
      var sum=0;
      cols.forEach(function(c){var on=visible.indexOf(c)>=0;if(on)sum+=w(c);table.querySelectorAll('[data-col="'+c+'"]').forEach(function(el){el.classList.toggle('pc-hide',!on);});var th=table.tHead.querySelector('th[data-col="'+c+'"]');if(th){th.style.width=w(c)+'px';th.classList.toggle('pc-narrow',w(c)<90);th.classList.toggle('pc-tiny',w(c)<46);}table.querySelectorAll('td[data-col="'+c+'"]').forEach(function(td){td.classList.toggle('pc-tight',w(c)<60);});});
      table.style.width=sum+'px';
      var empty=table.querySelector('td.empty');if(empty)empty.colSpan=visible.length;
    }
    // Colunas
    var list=document.getElementById('pcColsList');
    function buildList(){list.innerHTML='';order.forEach(function(c){var l=document.createElement('label');var i=document.createElement('input');i.type='checkbox';i.checked=visible.indexOf(c)>=0;i.addEventListener('change',function(){if(!i.checked&&visible.length===1){i.checked=true;return;}visible=i.checked?visible.concat([c]):visible.filter(function(x){return x!==c;});apply();save();});l.appendChild(i);l.appendChild(document.createTextNode(labels[c]));list.appendChild(l);});}
    document.getElementById('pcColsReset').addEventListener('click',function(){order=cols.slice();visible=cols.filter(function(c){return hiddenDef.indexOf(c)<0;});widths={};buildList();applyOrder();apply();save();});
    document.addEventListener('pointerdown',function(e){document.querySelectorAll('.pc-cols[open]').forEach(function(d){if(!d.contains(e.target))d.open=false;});document.querySelectorAll('.pc-filter[open]').forEach(function(d){if(!d.contains(e.target))d.open=false;});});
    // Arrastar e largura
    ths.forEach(function(th){
      var c=th.dataset.col,drag=th.querySelector('.pc-drag'),rs=th.querySelector('.pc-resize');
      drag.addEventListener('dragstart',function(e){e.dataTransfer.setData('text/plain',c);e.dataTransfer.effectAllowed='move';});
      th.addEventListener('dragover',function(e){e.preventDefault();th.classList.add('pc-drop');});
      th.addEventListener('dragleave',function(){th.classList.remove('pc-drop');});
      th.addEventListener('drop',function(e){e.preventDefault();th.classList.remove('pc-drop');var src=e.dataTransfer.getData('text/plain');if(!src||src===c||cols.indexOf(src)<0)return;order=order.filter(function(x){return x!==src;});order.splice(order.indexOf(c),0,src);applyOrder();apply();buildList();save();});
      rs.addEventListener('pointerdown',function(ev){ev.preventDefault();ev.stopPropagation();var x0=ev.clientX,w0=w(c);rs.setPointerCapture(ev.pointerId);
        function mv(e){widths[c]=Math.max(28,Math.min(700,Math.round(w0+e.clientX-x0)));apply();}
        function up(){rs.removeEventListener('pointermove',mv);rs.removeEventListener('pointerup',up);save();}
        rs.addEventListener('pointermove',mv);rs.addEventListener('pointerup',up);});
      // Filtro: abre em posição fixa (a rolagem da tabela não esconde).
      var d=th.querySelector('.pc-filter');
      d.addEventListener('toggle',function(){if(!d.open)return;document.querySelectorAll('.pc-filter[open]').forEach(function(o){if(o!==d)o.open=false;});var pop=d.querySelector('.pc-pop'),r=d.querySelector('summary').getBoundingClientRect();pop.style.left=Math.max(8,Math.min(r.right-250,window.innerWidth-260))+'px';pop.style.top=(r.bottom+6)+'px';var inp=pop.querySelector('input');if(inp)setTimeout(function(){inp.focus();inp.select();},20);});
      var clr=th.querySelector('[data-pc-clear]');clr.addEventListener('click',function(){var inp=d.querySelector('input');inp.value='';document.getElementById('pcForm').requestSubmit?document.getElementById('pcForm').requestSubmit():document.getElementById('pcForm').submit();});
    });
    document.querySelector('.pc-wrap').addEventListener('scroll',function(){document.querySelectorAll('.pc-filter[open]').forEach(function(d){d.open=false;});});
    // Filtros vazios não vão para o endereço.
    document.getElementById('pcForm').addEventListener('submit',function(){document.querySelectorAll('input[form="pcForm"]').forEach(function(i){if(!i.value.trim())i.disabled=true;});});
    buildList();applyOrder();apply();
    // Importar tributação / Importar e-Auditor: o mesmo painel, com o modo do arquivo.
    [document.getElementById('pcOpenImport'),document.getElementById('pcOpenEaud')].forEach(function(b){
      if(!b)return;
      b.addEventListener('click',function(){
        var mode=b.dataset.pcMode||'',d=document.getElementById('pcImport');
        var m=document.getElementById('pcUpMode');
        if(m&&m.value!==mode){m.value=mode;var f=document.getElementById('pcUpForm');if(f){var fi=f.querySelector('input[type=file]');if(fi)fi.value='';}var pv=document.getElementById('pcPreview');if(pv){pv.hidden=true;pv.innerHTML='';}}
        var t=document.getElementById('pcImpTitle');if(t)t.textContent=mode==='eauditor'?'Importar planilha do e-Auditor':'Importar tributação ajustada';
        [].forEach.call(document.querySelectorAll('[data-pc-steps]'),function(el){el.hidden=(el.dataset.pcSteps||'')!==mode;});
        if(d)d.open=true;
      });
    });
  })();
  <?php if ($importReady): ?>
  (function(){
    'use strict';
    var form=document.getElementById('pcUpForm'); if(!form) return;
    var CSRF=<?= json_encode((string)$c['csrf']) ?>, COMPANY=<?= $cid ?>;
    var prev=document.getElementById('pcPreview'),prog=document.getElementById('pcProgress');
    var esc=function(s){return String(s==null?'':s).replace(/[&<>"']/g,function(m){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m];});};
    var nf=function(n){return Number(n||0).toLocaleString('pt-BR');};
    function post(fd){fd.set('csrf',CSRF);fd.set('company',String(COMPANY));return fetch('index.php',{method:'POST',body:fd,credentials:'same-origin',headers:{'X-Requested-With':'XMLHttpRequest'}}).then(function(r){return r.json().catch(function(){return {ok:false,error:'Resposta inválida do servidor ('+r.status+').'};});});}
    form.addEventListener('submit',function(ev){
      ev.preventDefault();
      var btn=document.getElementById('pcUpBtn');btn.disabled=true;btn.textContent='Conferindo…';
      prev.hidden=false;prog.hidden=true;prev.innerHTML='<div class="pc-st">Lendo o arquivo e comparando com o cadastro…</div>';
      var fd=new FormData(form);fd.set('action','catalog_upload');
      post(fd).then(function(j){
        btn.disabled=false;btn.textContent='Conferir arquivo';
        if(!j.ok){prev.innerHTML='<div class="pc-msg-err">'+esc(j.error||'Não foi possível conferir o arquivo.')+'</div>';return;}
        var s=j.job.summary||{},h='';
        h+='<h3>Conferência de '+esc(j.job.name)+'</h3>';
        h+='<div class="pc-kp"><div><span>Linhas</span><strong>'+nf(s.total)+'</strong></div><div class="ok"><span>Produtos achados</span><strong>'+nf(s.found)+'</strong></div><div class="warn"><span>Com alteração</span><strong>'+nf(s.changes)+'</strong></div><div><span>Sem alteração</span><strong>'+nf(s.unchanged)+'</strong></div><div class="bad"><span>Não encontrados</span><strong>'+nf(s.not_found)+'</strong></div><div class="bad"><span>Com erro</span><strong>'+nf(s.errors)+'</strong></div></div>';
        h+='<div class="muted" style="font-size:12px">Colunas que serão gravadas:</div><div class="pc-tags">'+(s.columns||[]).map(function(c){return '<span>'+esc(c)+'</span>';}).join('')+'</div>';
        if((s.ignored||[]).length)h+='<div class="muted" style="font-size:12px">Colunas só de informação (não mudam nada): '+s.ignored.map(esc).join(', ')+'</div>';
        var bf=s.by_field||{},keys=Object.keys(bf);
        if(keys.length)h+='<div class="muted" style="font-size:12px;margin-top:8px">Produtos com alteração em cada campo:</div><div class="pc-tags">'+keys.map(function(k){return '<span class="chg">'+esc(k)+': '+nf(bf[k])+'</span>';}).join('')+'</div>';
        if((s.samples||[]).length)h+='<div class="table-wrap"><table class="pc-mini"><thead><tr><th>Código</th><th>Produto</th><th>Campo</th><th>Hoje</th><th>Vai ficar</th></tr></thead><tbody>'+s.samples.map(function(r){return '<tr><td>'+esc(r.codigo)+'</td><td>'+esc(r.produto)+'</td><td>'+esc(r.campo)+'</td><td class="de">'+(r.de===''?'(vazio)':esc(r.de))+'</td><td class="para">'+(r.para===''?'(vazio)':esc(r.para))+'</td></tr>';}).join('')+'</tbody></table></div>'+(s.samples.length>=40?'<div class="muted" style="font-size:12px">Mostrando as 40 primeiras alterações.</div>':'');
        if((s.error_list||[]).length)h+='<div style="margin-top:10px"><strong class="pc-msg-err">Linhas que não serão importadas</strong><table class="pc-mini"><thead><tr><th>Linha</th><th>Motivo</th></tr></thead><tbody>'+s.error_list.map(function(r){return '<tr><td>'+esc(r.linha)+'</td><td>'+esc(r.msg)+'</td></tr>';}).join('')+'</tbody></table></div>';
        if(Number(s.changes||0)>0)h+='<div style="margin-top:12px;display:flex;gap:8px;flex-wrap:wrap"><button class="btn" type="button" id="pcGo">Importar as alterações de '+nf(s.changes)+' produto(s)</button><button class="btn secondary" type="button" id="pcCancel">Cancelar</button></div>';
        else h+='<div class="note">Nada para gravar: o arquivo está igual ao cadastro.</div>';
        prev.innerHTML=h;
        var go=document.getElementById('pcGo');if(go)go.addEventListener('click',function(){if(!confirm('Gravar a tributação de '+nf(s.changes)+' produto(s) nesta empresa? A importação é feita de 150 em 150 linhas.'))return;run(j.job.token,Number(j.job.rows_total||0));});
        var cc=document.getElementById('pcCancel');if(cc)cc.addEventListener('click',function(){prev.hidden=true;prev.innerHTML='';form.reset();});
      }).catch(function(e){btn.disabled=false;btn.textContent='Conferir arquivo';prev.innerHTML='<div class="pc-msg-err">Falha de conexão ao enviar o arquivo. Tente de novo.</div>';});
    });
    function batch(token,offset,tries){
      var fd=new FormData();fd.set('action','catalog_batch');fd.set('token',token);fd.set('offset',String(offset));
      return post(fd).then(function(j){if(!j.ok)throw new Error(j.error||'Falha no lote.');return j.result;}).catch(function(e){
        if(tries<3){document.getElementById('pcProgTitle').textContent='Conexão interrompida. Repetindo o mesmo lote com segurança…';return new Promise(function(ok){setTimeout(ok,1500*(tries+1));}).then(function(){return batch(token,offset,tries+1);});}
        throw e;
      });
    }
    function run(token,total){
      var bar=document.getElementById('pcProgBar'),txt=document.getElementById('pcProgText'),tit=document.getElementById('pcProgTitle'),errBox=document.getElementById('pcProgErrors');
      var go=document.getElementById('pcGo');if(go)go.disabled=true;var cc=document.getElementById('pcCancel');if(cc)cc.disabled=true;
      prog.hidden=false;bar.style.width='0%';errBox.innerHTML='';tit.textContent='Importando… 0 de '+nf(total);
      var errs=[],offset=0;
      (function step(){
        batch(token,offset,0).then(function(r){
          var pct=r.total>0?Math.min(100,Math.round(r.next_offset/r.total*100)):100;
          bar.style.width=pct+'%';
          tit.textContent=r.done?'Importação concluída.':'Importando… '+nf(r.next_offset)+' de '+nf(r.total)+' linhas';
          txt.textContent=pct+'% · produtos alterados: '+nf(r.changed)+' · sem alteração: '+nf(r.unchanged)+' · não gravados: '+nf(r.skipped)+' · campos alterados: '+nf(r.fields);
          (r.errors||[]).forEach(function(x){errs.push(x);});
          if(r.done){
            if(errs.length)errBox.innerHTML='<table class="pc-mini"><thead><tr><th>Linha</th><th>Não gravado</th></tr></thead><tbody>'+errs.slice(0,50).map(function(x){return '<tr><td>'+esc(x.linha)+'</td><td>'+esc(x.msg)+'</td></tr>';}).join('')+'</tbody></table>';
            errBox.innerHTML+='<div style="margin-top:10px"><a class="btn" href="'+esc(location.pathname+location.search.replace(/#.*$/,''))+'">Atualizar a lista</a></div>';
            return;
          }
          if(r.next_offset<=offset){tit.textContent='Importação interrompida.';txt.innerHTML='<span class="pc-msg-err">O lote não avançou. Atualize a página e confira o histórico.</span>';return;}
          offset=r.next_offset;step();
        }).catch(function(e){tit.textContent='Importação interrompida.';txt.innerHTML='<span class="pc-msg-err">'+esc(e&&e.message?e.message:String(e))+'</span> Os lotes já gravados ficam gravados. Envie o arquivo de novo para continuar: o que já está igual não muda.';});
      })();
    }
  })();
  <?php endif; ?>
  </script>
    <?php
  }
}
