<?php
declare(strict_types=1);
/**
 * Nexa Próspero — Relatório de estoque.
 * Abre sem consultar; ao Filtrar lista os produtos com quantidade, custo
 * (custo ou custo médio), venda, totais e margens. Também imprime a folha de
 * contagem (código, produto, estoque e linha para anotar).
 * Somente leitura, sempre na empresa de login (sem F11).
 */
require __DIR__ . '/_bootstrap.php';
require __DIR__ . '/_chrome.php';
require __DIR__ . '/_finance.php';

$cid = (int)COMPANY_ID;
if (defined('MULTI_COMPANY_CONTEXT_VALID') && MULTI_COMPANY_CONTEXT_VALID === true
    && defined('MULTI_COMPANY_CONTEXT_ID') && (int)MULTI_COMPANY_CONTEXT_ID !== $cid) {
  access_render_denied('O Relatório de estoque não está disponível no contexto Multiempresa (F11). Entre diretamente na empresa.');
  exit;
}
if (!function_exists('access_has_permission') || !access_has_permission($pdo, $cid, 'relatorio_estoque')) {
  access_render_denied('Seu perfil não possui autorização para o Relatório de estoque.');
  exit;
}

function rest_col(PDO $pdo, string $col): bool {
  static $cache = [];
  if (!isset($cache[$col])) {
    try {
      $st = $pdo->prepare("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'produtos' AND column_name = ?");
      $st->execute([$col]);
      $cache[$col] = (int)$st->fetchColumn() > 0;
    } catch (Throwable $e) { $cache[$col] = false; }
  }
  return $cache[$col];
}
function rest_qty($v): string {
  $v = (float)$v;
  return number_format($v, abs($v - round($v)) > 0.0001 ? 3 : 0, ',', '.');
}
function rest_money($v): string { return 'R$ ' . number_format((float)$v, 2, ',', '.'); }
function rest_pct(?float $v): string { return $v === null ? '—' : number_format($v, 1, ',', '.') . '%'; }

$hideCost = function_exists('access_product_cost_hidden') && access_product_cost_hidden($pdo, $cid);
$hasStock = rest_col($pdo, 'estoque_atual');
$hasCost = rest_col($pdo, 'custo') && !$hideCost;
$hasAvgCost = rest_col($pdo, 'custo_medio') && !$hideCost;
$hasNumber = rest_col($pdo, 'numero_cadastro');
$hasUnit = rest_col($pdo, 'unidade_estoque');
$hasService = rest_col($pdo, 'is_service');
$hasMin = rest_col($pdo, 'estoque_minimo');
$hasMax = rest_col($pdo, 'estoque_maximo');

$hasImage = rest_col($pdo, 'imagem');
$hasBarcode = rest_col($pdo, 'codigo_barras');
$hasReference = rest_col($pdo, 'referencia');

// Modo celular (m=1): mesma consulta, exibida como aplicativo (filtros + cards).
// O próprio navegador acrescenta/retira o m=1 conforme o tamanho da tela.
$mobile = (string)($_GET['m'] ?? '') === '1';
$requested = isset($_GET['filtrar']) || isset($_GET['print']);
$q = trim((string)($_GET['q'] ?? ''));
$stockFilter = in_array((string)($_GET['estoque'] ?? ''), ['todos','positivos','negativos','zerados','positivos_zerados','abaixo_minimo'], true) ? (string)$_GET['estoque'] : 'todos';
$statusFilter = in_array((string)($_GET['situacao'] ?? ''), ['ativos','inativos','todos'], true) ? (string)$_GET['situacao'] : 'ativos';
$costMode = ((string)($_GET['custo'] ?? '') === 'medio' && $hasAvgCost) ? 'medio' : 'custo';
$selectedCats = array_values(array_unique(array_filter(array_map(static fn($c) => trim((string)$c), (array)($_GET['cat'] ?? [])), static fn($c) => $c !== '')));

$cats = [];
try {
  $st = $pdo->prepare("SELECT categoria FROM produtos WHERE company_id = ? AND categoria IS NOT NULL AND categoria <> '' GROUP BY categoria ORDER BY categoria");
  $st->execute([$cid]);
  $cats = $st->fetchAll(PDO::FETCH_COLUMN) ?: [];
} catch (Throwable $e) {}

$rows = [];
$summary = ['itens' => 0, 'qtd' => 0.0, 'custo' => 0.0, 'venda' => 0.0, 'abaixo_min' => 0.0, 'compra_qtd' => 0.0, 'compra_custo' => 0.0];
$limit = 5000;
$err = '';
if ($requested && !$hasStock) $err = 'O controle de estoque não está ativo nesta empresa (coluna de estoque ausente).';
if ($requested && $hasStock) {
  $where = ['p.company_id = ?'];
  $params = [$cid];
  if ($statusFilter === 'ativos') $where[] = 'p.ativo = 1';
  elseif ($statusFilter === 'inativos') $where[] = 'p.ativo = 0';
  if ($hasService) $where[] = 'COALESCE(p.is_service,0) = 0';
  $stockExpr = 'COALESCE(p.estoque_atual,0)';
  if ($stockFilter === 'positivos') $where[] = "{$stockExpr} > 0";
  elseif ($stockFilter === 'negativos') $where[] = "{$stockExpr} < 0";
  elseif ($stockFilter === 'zerados') $where[] = "{$stockExpr} = 0";
  elseif ($stockFilter === 'positivos_zerados') $where[] = "{$stockExpr} >= 0";
  elseif ($stockFilter === 'abaixo_minimo') $where[] = $hasMin ? "COALESCE(p.estoque_minimo,0) > 0 AND {$stockExpr} < COALESCE(p.estoque_minimo,0)" : '1 = 0';
  if ($selectedCats) {
    $where[] = 'p.categoria IN (' . implode(',', array_fill(0, count($selectedCats), '?')) . ')';
    array_push($params, ...$selectedCats);
  }
  if ($q !== '') {
    $like = '%' . $q . '%';
    $parts = ['p.nome LIKE ?', 'CAST(p.id AS CHAR) = ?'];
    $params[] = $like; $params[] = $q;
    if ($hasNumber) { $parts[] = 'p.numero_cadastro = ?'; $params[] = $q; }
    if ($hasBarcode) { $parts[] = 'p.codigo_barras = ?'; $params[] = $q; }
    if ($hasReference) { $parts[] = 'p.referencia LIKE ?'; $params[] = $like; }
    $where[] = '(' . implode(' OR ', $parts) . ')';
  }
  $costExpr = '0';
  if ($costMode === 'medio') $costExpr = $hasCost ? 'CASE WHEN COALESCE(p.custo_medio,0) > 0 THEN p.custo_medio ELSE COALESCE(p.custo,0) END' : 'COALESCE(p.custo_medio,0)';
  elseif ($hasCost) $costExpr = 'COALESCE(p.custo,0)';
  $avgFallback = ($costMode === 'medio' && $hasCost) ? 'CASE WHEN COALESCE(p.custo_medio,0) > 0 THEN 0 ELSE 1 END' : '0';
  $whereSql = implode(' AND ', $where);
  // Mínimo/máximo do cadastro; quantidade de compra = o que falta para chegar ao máximo.
  $minExpr = $hasMin ? 'COALESCE(p.estoque_minimo,0)' : '0';
  $maxExpr = $hasMax ? 'COALESCE(p.estoque_maximo,0)' : '0';
  $buyExpr = "CASE WHEN {$maxExpr} > 0 AND {$stockExpr} < {$maxExpr} THEN {$maxExpr} - {$stockExpr} ELSE 0 END";
  $belowExpr = "CASE WHEN {$minExpr} > 0 AND {$stockExpr} < {$minExpr} THEN 1 ELSE 0 END";
  try {
    $st = $pdo->prepare("SELECT COUNT(*) itens, COALESCE(SUM({$stockExpr}),0) qtd, COALESCE(SUM({$stockExpr} * ({$costExpr})),0) custo, COALESCE(SUM({$stockExpr} * COALESCE(p.preco,0)),0) venda,
      COALESCE(SUM({$belowExpr}),0) abaixo_min, COALESCE(SUM({$buyExpr}),0) compra_qtd, COALESCE(SUM(({$buyExpr}) * ({$costExpr})),0) compra_custo FROM produtos p WHERE {$whereSql}");
    $st->execute($params);
    $summary = array_map('floatval', $st->fetch(PDO::FETCH_ASSOC) ?: $summary);
    $sql = "SELECT p.id, " . ($hasNumber ? 'p.numero_cadastro' : 'NULL') . " AS numero_cadastro, p.nome, p.categoria, " . ($hasUnit ? 'p.unidade_estoque' : "'UN'") . " AS unidade,
        {$stockExpr} AS qtd, ({$costExpr}) AS custo_unit, COALESCE(p.preco,0) AS preco, {$avgFallback} AS custo_fallback,
        {$minExpr} AS minimo, {$maxExpr} AS maximo, ({$buyExpr}) AS compra,
        " . ($hasImage ? 'p.imagem' : "''") . " AS imagem, " . ($hasBarcode ? 'p.codigo_barras' : "''") . " AS codigo_barras, " . ($hasReference ? 'p.referencia' : "''") . " AS referencia
      FROM produtos p WHERE {$whereSql} ORDER BY p.nome ASC LIMIT " . ($limit + 1);
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
  } catch (Throwable $e) {
    error_log('[Nexa Relatório de estoque] ' . $e->getMessage());
    $err = 'Não foi possível consultar o estoque. Tente novamente.';
    $rows = [];
  }
}
$truncated = count($rows) > $limit;
if ($truncated) $rows = array_slice($rows, 0, $limit);
$code = static fn(array $r): string => trim((string)($r['numero_cadastro'] ?? '')) !== '' && (string)$r['numero_cadastro'] !== '0' ? (string)$r['numero_cadastro'] : (string)(int)$r['id'];

$query = static function (array $extra = []) use ($q, $stockFilter, $statusFilter, $costMode, $selectedCats): string {
  $p = ['filtrar' => 1, 'q' => $q, 'estoque' => $stockFilter, 'situacao' => $statusFilter, 'custo' => $costMode];
  if ($selectedCats) $p['cat'] = $selectedCats;
  return 'relatorio_estoque.php?' . http_build_query(array_merge($p, $extra));
};

// Folha de contagem para impressão.
if ((string)($_GET['print'] ?? '') === 'contagem') {
  $company = '';
  try { $st = $pdo->prepare('SELECT name FROM companies WHERE id = ?'); $st->execute([$cid]); $company = (string)($st->fetchColumn() ?: ''); } catch (Throwable $e) {}
  $filterText = ['Estoque: ' . ['todos'=>'todos','positivos'=>'somente positivos','negativos'=>'somente negativos','zerados'=>'somente zerados','positivos_zerados'=>'positivos e zerados','abaixo_minimo'=>'abaixo do mínimo'][$stockFilter]];
  if ($selectedCats) $filterText[] = 'Categorias: ' . implode(', ', $selectedCats);
  if ($q !== '') $filterText[] = 'Busca: ' . $q;
  ?><!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><title>Contagem de estoque</title>
  <style>
    *{box-sizing:border-box}body{font-family:Arial,Helvetica,sans-serif;color:#111;margin:18px;font-size:12px}
    h1{font-size:18px;margin:0 0 2px}.meta{color:#444;margin-bottom:10px;font-size:11px}
    table{width:100%;border-collapse:collapse}th{text-align:left;border-bottom:2px solid #111;padding:6px 4px;font-size:11px;text-transform:uppercase}
    td{padding:8px 4px;border-bottom:1px solid #bbb;vertical-align:bottom}td.num,th.num{text-align:right}
    td.line{width:150px}td.line span{display:block;border-bottom:1px solid #111;height:16px}
    tr{page-break-inside:avoid}.foot{margin-top:24px;display:flex;gap:40px;font-size:11px}.foot div{flex:1;border-top:1px solid #111;padding-top:4px;text-align:center}
    @media print{body{margin:8mm}.noprint{display:none}}
  </style></head><body>
  <div class="noprint" style="margin-bottom:10px"><button onclick="window.print()">Imprimir</button></div>
  <h1>Contagem de estoque</h1>
  <div class="meta"><?= finance_h($company) ?> · <?= date('d/m/Y H:i') ?> · <?= count($rows) ?> produto(s) · <?= finance_h(implode(' · ', $filterText)) ?><?= $truncated ? ' · mostrando os primeiros ' . $limit : '' ?></div>
  <table><thead><tr><th style="width:90px">Código</th><th>Produto</th><th style="width:50px">Un.</th><th class="num" style="width:90px">Estoque</th><th style="width:150px">Contagem</th></tr></thead><tbody>
  <?php foreach ($rows as $r): ?><tr><td><?= finance_h($code($r)) ?></td><td><?= finance_h($r['nome']) ?></td><td><?= finance_h($r['unidade']) ?></td><td class="num"><?= rest_qty($r['qtd']) ?></td><td class="line"><span></span></td></tr><?php endforeach; ?>
  </tbody></table>
  <div class="foot"><div>Contado por</div><div>Conferido por</div><div>Data</div></div>
  <script>window.addEventListener('load',function(){setTimeout(function(){window.print()},300)});</script>
  </body></html><?php
  exit;
}

$totalMarginCost = $summary['custo'] > 0.009 ? ($summary['venda'] - $summary['custo']) / $summary['custo'] * 100 : null;
$totalMarginSale = $summary['venda'] > 0.009 ? ($summary['venda'] - $summary['custo']) / $summary['venda'] * 100 : null;

finance_admin_start('Relatório de estoque', 'relatorio_estoque');
?>
<script>
/* Celular (tela estreita, ou celular deitado) abre o modo aplicativo; computador, a tabela. */
(function(){
  try{
    var mob=window.matchMedia('(max-width:760px), (pointer:coarse) and (max-height:500px)').matches;
    var u=new URL(window.location.href), m=u.searchParams.get('m')==='1';
    if(mob!==m){ if(mob) u.searchParams.set('m','1'); else u.searchParams.delete('m'); window.location.replace(u.toString()); }
  }catch(e){}
})();
</script>
<?php if ($mobile):
  $activeFilters = ($stockFilter !== 'todos' ? 1 : 0) + ($statusFilter !== 'ativos' ? 1 : 0) + ($costMode === 'medio' ? 1 : 0) + ($selectedCats ? 1 : 0);
  $mobileRows = [];
  foreach ($rows as $r) {
    $img = trim((string)($r['imagem'] ?? ''));
    $mobileRows[] = [
      'i' => (int)$r['id'],
      'c' => $code($r),
      'n' => (string)$r['nome'],
      'g' => (string)($r['categoria'] ?? ''),
      'u' => (string)($r['unidade'] ?? ''),
      'q' => (float)$r['qtd'],
      'cu' => $hideCost ? null : (float)$r['custo_unit'],
      'p' => (float)$r['preco'],
      'f' => (int)$r['custo_fallback'] === 1 ? 1 : 0,
      'mi' => (float)$r['minimo'],
      'ma' => (float)$r['maximo'],
      'cp' => (float)$r['compra'],
      'im' => $img !== '' ? '/uploads/products/' . rawurlencode($img) : '',
      'b' => trim((string)($r['codigo_barras'] ?? '')),
      'r' => trim((string)($r['referencia'] ?? '')),
    ];
  }
  $chips = static function (string $name, array $options, string $current): void {
    echo '<div class="rm-chips">';
    foreach ($options as $v => $l) {
      echo '<label class="rm-chip"><input type="radio" name="' . finance_h($name) . '" value="' . finance_h($v) . '"' . ($current === $v ? ' checked' : '') . '><span>' . finance_h($l) . '</span></label>';
    }
    echo '</div>';
  };
?>
<style>
.rm-app{--rm-pri:var(--admin-primary,#0b1f5b);--rm-line:#e2e8f0;--rm-mut:#64748b;max-width:560px;margin:0 auto;padding:6px 0 0;color:#0f172a}
.rm-app *{box-sizing:border-box}
.rm-head h1{margin:6px 2px 2px;font-size:26px;letter-spacing:-.03em;color:var(--rm-pri)}
.rm-head p{margin:0 2px 12px;color:var(--rm-mut);font-size:14px}
.rm-app.is-results .rm-head{display:none}
.rm-search{display:flex;align-items:center;gap:8px;background:#fff;border:1px solid #cbd5e1;border-radius:16px;padding:0 6px 0 14px;height:52px;box-shadow:0 6px 18px rgba(2,6,23,.06)}
.rm-search span{font-size:18px;opacity:.6}
.rm-search input{flex:1;border:0!important;outline:0;background:transparent!important;height:50px!important;min-height:50px!important;font-size:16px!important;padding:0!important;margin:0!important;box-shadow:none!important;min-width:0}
.rm-search input::-webkit-search-cancel-button{display:none}
.rm-search .rm-x{border:0;background:#f1f5f9;border-radius:12px;width:38px;height:38px;font-size:18px;color:#475569;cursor:pointer}
.rm-search .rm-go{border:0;background:var(--rm-pri);color:#fff;border-radius:12px;height:40px;padding:0 14px;font-weight:800;font-size:14px;cursor:pointer}
.rm-app.is-home .rm-search .rm-go{display:none}
.rm-sheet{background:#fff;border:1px solid var(--rm-line);border-radius:20px;padding:14px;margin-top:12px}
.rm-sheet-top{display:none}
.rm-group{margin-bottom:14px}
.rm-group>b{display:block;font-size:12px;text-transform:uppercase;letter-spacing:.04em;color:var(--rm-mut);margin:0 0 7px 2px}
.rm-chips{display:flex;flex-wrap:wrap;gap:7px}
.rm-chip{position:relative;margin:0!important;cursor:pointer}
.rm-chip input{position:absolute;opacity:0;pointer-events:none;width:1px;height:1px}
.rm-chip span{display:inline-flex;align-items:center;min-height:38px;padding:0 14px;border-radius:999px;border:1px solid #cbd5e1;background:#f8fafc;font-size:14px;font-weight:700;color:#334155}
.rm-chip input:checked+span{background:var(--rm-pri);border-color:var(--rm-pri);color:#fff}
.rm-catsearch{width:100%;height:42px!important;min-height:42px!important;border-radius:12px!important;margin:0 0 8px!important;font-size:15px!important}
.rm-cats{max-height:210px;overflow:auto;padding:2px}
.rm-actions{display:flex;gap:10px;position:sticky;bottom:0;background:#fff;padding-top:10px}
.rm-btn{flex:1;display:inline-flex;align-items:center;justify-content:center;height:52px;border-radius:16px;font-size:16px;font-weight:850;text-decoration:none;cursor:pointer;border:1px solid #cbd5e1;background:#fff;color:#0f172a}
.rm-btn.pri{flex:2;border:0;background:linear-gradient(135deg,var(--admin-primary,#0b1f5b),var(--admin-secondary,#1d4ed8));color:#fff;box-shadow:0 10px 24px rgba(11,31,91,.25)}
.rm-note{font-size:12.5px;color:var(--rm-mut);margin:10px 2px}
/* Resultados: filtros viram uma gaveta que sobe de baixo */
.rm-app.is-results .rm-sheet{position:fixed;left:0;right:0;bottom:0;z-index:130;margin:0;border-radius:24px 24px 0 0;max-height:86dvh;overflow:auto;transform:translateY(105%);transition:transform .22s ease;box-shadow:0 -18px 50px rgba(2,6,23,.25);padding-bottom:max(14px,env(safe-area-inset-bottom))}
.rm-app.is-results.sheet-open .rm-sheet{transform:none}
.rm-app.is-results .rm-sheet-top{display:flex;align-items:center;justify-content:space-between;margin-bottom:10px}
.rm-sheet-top strong{font-size:18px}
.rm-sheet-top button{border:0;background:#f1f5f9;border-radius:12px;height:38px;padding:0 14px;font-weight:800;cursor:pointer}
.rm-backdrop{display:none;position:fixed;inset:0;background:rgba(15,23,42,.45);z-index:125}
.rm-app.sheet-open .rm-backdrop{display:block}
.rm-kpis{display:flex;gap:8px;overflow-x:auto;margin:12px -2px 4px;padding:2px 2px 6px;scrollbar-width:none}
.rm-kpis::-webkit-scrollbar{display:none}
.rm-kpi{flex:0 0 auto;background:#fff;border:1px solid var(--rm-line);border-radius:12px;padding:6px 10px;min-width:96px}
.rm-kpi small{display:block;font-size:10px;font-weight:800;color:var(--rm-mut);text-transform:uppercase;letter-spacing:.03em}
.rm-kpi strong{font-size:14px;white-space:nowrap}
.rm-kpis-buy{margin-top:0}
.rm-totals{display:none}
.rm-app.totals-open .rm-totals{display:block}
.rm-totbtn{border:1px solid #cbd5e1;background:#fff;border-radius:10px;height:36px;padding:0 10px;font-weight:800;font-size:13px;color:var(--rm-pri);cursor:pointer;white-space:nowrap}
.rm-app.totals-open .rm-totbtn{background:var(--rm-pri);border-color:var(--rm-pri);color:#fff}
.rm-toolbar .rm-tl{display:flex;align-items:center;gap:8px;min-width:0}
.rm-toolbar #rmCount{white-space:nowrap}
.rm-toolbar select{flex:0 1 auto;min-width:0;max-width:44vw}
.rm-kpi.buy{border-color:#fdba74;background:#fff7ed}.rm-kpi.buy strong{color:#c2410c}
.rm-card.low .rm-stock{background:#fff7ed;color:#c2410c}
.rm-buy{display:flex;flex-wrap:wrap;gap:6px;margin-top:7px}
.rm-buy span{font-size:12px;font-weight:700;color:#475569;background:#f1f5f9;border-radius:8px;padding:3px 8px}
.rm-buy span.go{background:#c2410c;color:#fff}
.rm-toolbar{display:flex;align-items:center;justify-content:space-between;gap:8px;margin:12px 2px 8px;font-size:13px;color:var(--rm-mut);font-weight:700}
.rm-toolbar select{width:auto;height:36px!important;min-height:36px!important;border-radius:10px!important;font-size:13px!important;padding:0 8px!important;margin:0!important}
.rm-list{display:grid;gap:8px}
.rm-card{background:#fff;border:1px solid var(--rm-line);border-radius:16px;padding:10px;box-shadow:0 4px 12px rgba(2,6,23,.04);cursor:pointer;-webkit-tap-highlight-color:transparent}
.rm-card:active{transform:scale(.99)}
.rm-main{display:flex;gap:10px;align-items:center}
.rm-main img{width:48px;height:48px;border-radius:12px;object-fit:cover;background:#f1f5f9;flex:0 0 48px}
.rm-info{flex:1;min-width:0}
.rm-info strong{display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;font-size:14.5px;line-height:1.25}
.rm-info small{display:block;color:var(--rm-mut);font-size:12px;margin-top:2px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.rm-price{font-size:12.5px;color:#334155;margin-top:3px}
.rm-price b{color:#0f172a}
.rm-stock{flex:0 0 auto;min-width:62px;text-align:center;border-radius:12px;padding:6px 8px;background:#ecfdf5;color:#047857}
.rm-stock b{display:block;font-size:18px;line-height:1.1}
.rm-stock small{font-size:11px;font-weight:800}
.rm-card.neg .rm-stock{background:#fef2f2;color:#b91c1c}
.rm-card.zero .rm-stock{background:#f1f5f9;color:#64748b}
.rm-more{display:none;margin-top:10px;padding-top:10px;border-top:1px dashed var(--rm-line)}
.rm-card.open .rm-more{display:block}
.rm-dl{display:grid;grid-template-columns:1fr 1fr;gap:8px 12px;margin:0}
.rm-dl div{min-width:0}
.rm-dl dt{font-size:11px;color:var(--rm-mut);font-weight:800;text-transform:uppercase}
.rm-dl dd{margin:0;font-weight:800;font-size:14px;overflow-wrap:anywhere}
.rm-dl .neg{color:#b91c1c}
.rm-open{display:flex;align-items:center;justify-content:center;margin-top:10px;height:44px;border-radius:12px;background:#eff6ff;color:var(--rm-pri);font-weight:850;text-decoration:none}
.rm-empty{background:#fff;border:1px dashed #cbd5e1;border-radius:16px;padding:26px 16px;text-align:center;color:var(--rm-mut)}
.rm-bar{position:fixed;left:0;right:0;bottom:0;z-index:120;display:flex;gap:10px;padding:10px 12px max(10px,env(safe-area-inset-bottom));background:rgba(255,255,255,.96);border-top:1px solid var(--rm-line);backdrop-filter:blur(8px)}
.rm-bar .rm-btn{height:48px}
.rm-bar .rm-btn i{font-style:normal;display:inline-grid;place-items:center;min-width:22px;height:22px;border-radius:999px;background:#fff;color:var(--rm-pri);font-size:12px;margin-left:6px;padding:0 6px}
.rm-alert{background:#fff7ed;border:1px solid #fed7aa;color:#9a3412;border-radius:14px;padding:10px 12px;font-size:13px;margin:6px 0}
</style>

<div class="rm-app <?= $requested ? 'is-results' : 'is-home' ?>" id="rmApp">
  <div class="rm-head"><h1>Estoque</h1><p>Pesquise um produto e veja saldo, preço e custo.</p></div>
  <?php if ($err !== ''): ?><div class="rm-alert"><?= finance_h($err) ?></div><?php endif; ?>

  <form method="get" id="rmForm" autocomplete="off">
    <input type="hidden" name="filtrar" value="1">
    <input type="hidden" name="m" value="1">
    <div class="rm-search">
      <span aria-hidden="true">🔍</span>
      <input type="search" name="q" id="rmQ" value="<?= finance_h($q) ?>" placeholder="Nome, código, referência ou cód. barras" enterkeyhint="search">
      <button type="button" class="rm-x" id="rmQClear" aria-label="Limpar pesquisa"<?= $q === '' ? ' hidden' : '' ?>>×</button>
      <button type="submit" class="rm-go">Buscar</button>
    </div>

    <div class="rm-sheet" id="rmSheet">
      <div class="rm-sheet-top"><strong>Filtros</strong><button type="button" data-rm-close>Fechar</button></div>
      <div class="rm-group"><b>Estoque</b><?php $chips('estoque', ['todos'=>'Todos','positivos'=>'Positivos','negativos'=>'Negativos','zerados'=>'Zerados','positivos_zerados'=>'Positivos e zerados','abaixo_minimo'=>'Abaixo do mínimo'], $stockFilter); ?></div>
      <div class="rm-group"><b>Situação</b><?php $chips('situacao', ['ativos'=>'Ativos','inativos'=>'Inativos','todos'=>'Todos'], $statusFilter); ?></div>
      <?php if ($hasAvgCost): ?><div class="rm-group"><b>Custo</b><?php $chips('custo', ['custo'=>'Custo','medio'=>'Custo médio'], $costMode); ?></div><?php endif; ?>
      <div class="rm-group"><b>Categorias <span id="rmCatsCount"><?= $selectedCats ? '(' . count($selectedCats) . ')' : '' ?></span></b>
        <?php if (!$cats): ?><div class="rm-note">Nenhuma categoria cadastrada.</div><?php else: ?>
          <?php if (count($cats) > 8): ?><input type="search" class="rm-catsearch" id="rmCatSearch" placeholder="Procurar categoria"><?php endif; ?>
          <div class="rm-chips rm-cats">
            <?php foreach ($cats as $c): ?><label class="rm-chip" data-cat="<?= finance_h(mb_strtolower((string)$c)) ?>"><input type="checkbox" name="cat[]" value="<?= finance_h($c) ?>" <?= in_array((string)$c, $selectedCats, true) ? 'checked' : '' ?>><span><?= finance_h($c) ?></span></label><?php endforeach; ?>
          </div>
        <?php endif; ?>
      </div>
      <div class="rm-actions">
        <a class="rm-btn" href="relatorio_estoque.php?m=1">Limpar</a>
        <button class="rm-btn pri" type="submit">Filtrar</button>
      </div>
    </div>
  </form>

  <?php if ($requested && $err === ''): ?>
    <div class="rm-totals" id="rmTotals">
    <div class="rm-kpis">
      <div class="rm-kpi"><small>Produtos</small><strong><?= number_format($summary['itens'], 0, ',', '.') ?></strong></div>
      <div class="rm-kpi"><small>Quantidade</small><strong><?= rest_qty($summary['qtd']) ?></strong></div>
      <?php if (!$hideCost): ?><div class="rm-kpi"><small>Total custo</small><strong><?= rest_money($summary['custo']) ?></strong></div><?php endif; ?>
      <div class="rm-kpi"><small>Total venda</small><strong><?= rest_money($summary['venda']) ?></strong></div>
      <?php if (!$hideCost): ?>
      <div class="rm-kpi"><small>Margem s/ custo</small><strong><?= rest_pct($totalMarginCost) ?></strong></div>
      <div class="rm-kpi"><small>Margem s/ venda</small><strong><?= rest_pct($totalMarginSale) ?></strong></div>
      <?php endif; ?>
    </div>
    <?php if ($hasMin || $hasMax): ?><div class="rm-kpis rm-kpis-buy">
      <?php if ($hasMin): ?><div class="rm-kpi buy"><small>Abaixo do mínimo</small><strong><?= number_format($summary['abaixo_min'], 0, ',', '.') ?></strong></div><?php endif; ?>
      <?php if ($hasMax): ?><div class="rm-kpi buy"><small>Qtd. a comprar</small><strong><?= rest_qty($summary['compra_qtd']) ?></strong></div>
      <?php if (!$hideCost): ?><div class="rm-kpi buy"><small>Custo da compra</small><strong><?= rest_money($summary['compra_custo']) ?></strong></div><?php endif; ?><?php endif; ?>
    </div><?php endif; ?>
    </div>
    <?php if ($truncated): ?><div class="rm-alert">Mostrando os primeiros <?= $limit ?> produtos. Os totais consideram todos. Use os filtros para reduzir a lista.</div><?php endif; ?>
    <div class="rm-toolbar">
      <span class="rm-tl"><button type="button" class="rm-totbtn" id="rmTotBtn" aria-expanded="false">📊 Ver totais</button><span id="rmCount"><?= number_format(count($rows), 0, ',', '.') ?> itens</span></span>
      <select id="rmSort" aria-label="Ordenar">
        <option value="nome">Nome (A–Z)</option>
        <option value="qtd_desc">Maior estoque</option>
        <option value="qtd_asc">Menor estoque</option>
        <option value="preco_desc">Maior preço</option>
        <option value="total_desc">Maior valor em estoque</option>
        <?php if ($hasMax): ?><option value="compra_desc">Maior qtd. a comprar</option><?php endif; ?>
      </select>
    </div>
    <div class="rm-list" id="rmList"></div>
    <div id="rmMore" style="height:1px"></div>
    <?php if ($hideCost): ?><p class="rm-note">Seu perfil não visualiza preço de custo: custos e margens não são exibidos.</p><?php endif; ?>

    <div class="rm-bar">
      <button type="button" class="rm-btn pri" id="rmOpenFilters">Filtros<?= $activeFilters ? '<i>' . $activeFilters . '</i>' : '' ?></button>
      <?php if ($rows): ?><a class="rm-btn" href="<?= finance_h($query(['print' => 'contagem'])) ?>" target="_blank">🖨️ Contagem</a><?php endif; ?>
    </div>
    <div class="rm-backdrop" data-rm-close></div>
    <script type="application/json" id="rmData"><?= json_encode($mobileRows, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_PARTIAL_OUTPUT_ON_ERROR) ?></script>
  <?php endif; ?>
</div>

<script>
(function(){
  document.body.classList.add('admin-compact-mobile');
  var app=document.getElementById('rmApp'); if(!app) return;
  var form=document.getElementById('rmForm'), q=document.getElementById('rmQ'), qx=document.getElementById('rmQClear');
  q.addEventListener('input',function(){ qx.hidden=q.value===''; });
  qx.addEventListener('click',function(){ q.value=''; qx.hidden=true; q.focus(); });

  // Categorias: procurar e contar marcadas
  var cs=document.getElementById('rmCatSearch'), cc=document.getElementById('rmCatsCount');
  if(cs) cs.addEventListener('input',function(){ var t=cs.value.trim().toLowerCase(); app.querySelectorAll('[data-cat]').forEach(function(l){ l.style.display=!t||l.dataset.cat.indexOf(t)>-1?'':'none'; }); });
  app.addEventListener('change',function(e){ if(e.target.name==='cat[]'&&cc){ var n=app.querySelectorAll('input[name="cat[]"]:checked').length; cc.textContent=n?'('+n+')':''; } });

  // Gaveta de filtros (modo resultados)
  var openBtn=document.getElementById('rmOpenFilters');
  if(openBtn) openBtn.addEventListener('click',function(){ app.classList.add('sheet-open'); });
  app.querySelectorAll('[data-rm-close]').forEach(function(b){ b.addEventListener('click',function(){ app.classList.remove('sheet-open'); }); });

  var tb=document.getElementById('rmTotBtn');
  if(tb) tb.addEventListener('click',function(){ var o=app.classList.toggle('totals-open'); tb.textContent=o?'📊 Ocultar':'📊 Ver totais'; tb.setAttribute('aria-expanded',o?'true':'false'); });
  var dataEl=document.getElementById('rmData'); if(!dataEl) return;
  var rows=[]; try{ rows=JSON.parse(dataEl.textContent)||[]; }catch(e){}
  var list=document.getElementById('rmList'), more=document.getElementById('rmMore'), sortSel=document.getElementById('rmSort');
  var nf2=new Intl.NumberFormat('pt-BR',{minimumFractionDigits:2,maximumFractionDigits:2});
  var nf1=new Intl.NumberFormat('pt-BR',{minimumFractionDigits:1,maximumFractionDigits:1});
  function money(v){ return 'R$ '+nf2.format(v||0); }
  function qty(v){ v=+v||0; return new Intl.NumberFormat('pt-BR',{minimumFractionDigits:0,maximumFractionDigits:Math.abs(v-Math.round(v))>0.0001?3:0}).format(v); }
  function pct(v){ return v===null?'—':nf1.format(v)+'%'; }
  function esc(s){ return String(s==null?'':s).replace(/[&<>"']/g,function(c){ return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }
  var hasCost=<?= $hideCost ? 'false' : 'true' ?>;

  function card(r){
    var low=r.mi>0&&r.q<r.mi;
    var cls=r.q<0?' neg':(low?' low':(r.q===0?' zero':''));
    var buy='';
    if(r.mi>0||r.ma>0||r.cp>0){
      buy='<div class="rm-buy">'+(r.mi>0?'<span>Mín '+qty(r.mi)+'</span>':'')+(r.ma>0?'<span>Máx '+qty(r.ma)+'</span>':'')
        +(r.cp>0?'<span class="go">Comprar '+qty(r.cp)+' '+esc(r.u||'UN')+'</span>':'')+'</div>';
    }
    var sub='#'+esc(r.c)+(r.g?' · '+esc(r.g):'');
    var price='Venda <b>'+money(r.p)+'</b>'+(hasCost?' · Custo <b>'+money(r.cu)+(r.f?'*':'')+'</b>':'');
    var det='';
    if(hasCost&&r.cp>0) det+='<div style="grid-column:1/-1"><dt>Custo da compra</dt><dd>'+money(r.cp*r.cu)+'</dd></div>';
    if(hasCost){
      var mc=r.cu>0.0001?(r.p-r.cu)/r.cu*100:null, ms=r.p>0.0001?(r.p-r.cu)/r.p*100:null;
      det+='<div><dt>Total custo</dt><dd>'+money(r.q*r.cu)+'</dd></div>';
      det+='<div><dt>Total venda</dt><dd>'+money(r.q*r.p)+'</dd></div>';
      det+='<div><dt>Margem s/ custo</dt><dd class="'+(mc!==null&&mc<0?'neg':'')+'">'+pct(mc)+'</dd></div>';
      det+='<div><dt>Margem s/ venda</dt><dd class="'+(ms!==null&&ms<0?'neg':'')+'">'+pct(ms)+'</dd></div>';
    } else {
      det+='<div><dt>Total venda</dt><dd>'+money(r.q*r.p)+'</dd></div>';
    }
    if(r.b) det+='<div><dt>Cód. barras</dt><dd>'+esc(r.b)+'</dd></div>';
    if(r.r) det+='<div><dt>Referência</dt><dd>'+esc(r.r)+'</dd></div>';
    if(r.f) det+='<div style="grid-column:1/-1"><dt>Obs.</dt><dd style="font-weight:600">* Sem custo médio: usado o custo do cadastro</dd></div>';
    return '<article class="rm-card'+cls+'">'
      +'<div class="rm-main"><img loading="lazy" alt="" src="'+esc(r.im||'/assets/no-image.svg')+'" onerror="this.src=\'/assets/no-image.svg\'">'
      +'<div class="rm-info"><strong>'+esc(r.n)+'</strong><small>'+sub+'</small><div class="rm-price">'+price+'</div></div>'
      +'<div class="rm-stock"><b>'+qty(r.q)+'</b><small>'+(low?'▼ ':'')+esc(r.u||'UN')+'</small></div></div>'+buy
      +'<div class="rm-more"><dl class="rm-dl">'+det+'</dl><a class="rm-open" href="produto_form.php?id='+(+r.i)+'">Abrir cadastro do produto</a></div>'
      +'</article>';
  }

  var view=rows.slice(), shown=0, step=40;
  function renderMore(){
    if(shown>=view.length) return;
    var html=''; var end=Math.min(view.length,shown+step);
    for(var i=shown;i<end;i++) html+=card(view[i]);
    list.insertAdjacentHTML('beforeend',html); shown=end;
  }
  function reset(){
    list.innerHTML=''; shown=0;
    if(!view.length){ list.innerHTML='<div class="rm-empty">Nenhum produto encontrado com esses filtros.<br>Toque em <b>Filtros</b> para mudar a pesquisa.</div>'; return; }
    renderMore();
  }
  function sortBy(k){
    var col=new Intl.Collator('pt-BR',{sensitivity:'base',numeric:true});
    view=rows.slice();
    if(k==='qtd_desc') view.sort(function(a,b){ return b.q-a.q; });
    else if(k==='qtd_asc') view.sort(function(a,b){ return a.q-b.q; });
    else if(k==='preco_desc') view.sort(function(a,b){ return b.p-a.p; });
    else if(k==='compra_desc') view.sort(function(a,b){ return b.cp-a.cp; });
    else if(k==='total_desc') view.sort(function(a,b){ return b.q*b.p-a.q*a.p; });
    else view.sort(function(a,b){ return col.compare(a.n,b.n); });
    reset();
  }
  sortSel.addEventListener('change',function(){ sortBy(sortSel.value); window.scrollTo({top:0,behavior:'smooth'}); });
  list.addEventListener('click',function(e){ if(e.target.closest('a')) return; var c=e.target.closest('.rm-card'); if(c) c.classList.toggle('open'); });
  if('IntersectionObserver' in window){ new IntersectionObserver(function(en){ if(en[0].isIntersecting) renderMore(); },{rootMargin:'600px'}).observe(more); }
  else { window.addEventListener('scroll',function(){ if(window.innerHeight+window.scrollY>document.body.offsetHeight-800) renderMore(); }); }
  reset();
})();
</script>
<?php else: ?>
<style>
.rest-filter{display:grid;grid-template-columns:minmax(170px,1.2fr) 170px minmax(160px,1fr) 140px 120px max-content;gap:10px;align-items:end}
.rest-filter label,.rest-filter .rest-field{display:grid;gap:4px;margin:0!important;font-size:12px;font-weight:800;color:#334155;min-width:0}
.rest-filter input:not([type=checkbox]),.rest-filter select,.rest-cats>summary{height:44px!important;min-height:44px!important;margin:0!important;box-sizing:border-box}
.rest-actions{display:flex;gap:8px;align-items:flex-end;flex-wrap:nowrap}
.rest-actions .btn{height:44px!important;min-height:44px!important;display:inline-flex;align-items:center;margin:0!important;font-size:13px!important;font-weight:800;white-space:nowrap}
.rest-cats{position:relative}
.rest-cats>summary{list-style:none;display:flex;align-items:center;justify-content:space-between;gap:8px;border:1px solid #cbd5e1;border-radius:10px;padding:0 12px;background:#fff;cursor:pointer;font-weight:700;color:#0f172a;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.rest-cats>summary::-webkit-details-marker{display:none}
.rest-cats-panel{position:absolute;z-index:60;top:calc(100% + 4px);left:0;min-width:260px;max-width:360px;max-height:320px;overflow:auto;background:#fff;border:1px solid #cbd5e1;border-radius:12px;box-shadow:0 14px 38px #0f172a2b;padding:8px}
.rest-cats-panel label{display:flex!important;gap:8px;align-items:center;padding:4px 2px;font-weight:700;font-size:12.5px;cursor:pointer}
.rest-cats-panel input{width:auto;margin:0}
.rest-cats-tools{display:flex;gap:6px;justify-content:space-between;border-bottom:1px solid #e2e8f0;padding-bottom:6px;margin-bottom:6px}
.rest-cats-tools input{flex:1;height:30px;min-height:30px;padding:2px 8px;font-size:12px}
.rest-kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(118px,1fr));gap:8px;margin-bottom:10px}
.rest-kpi.buy{border-color:#fdba74;background:#fff7ed}.rest-kpi.buy strong{color:#c2410c}
.rest-table td.rest-buy{color:#c2410c;font-weight:900}
.rest-table td.rest-low{color:#c2410c;font-weight:800}
.rest-kpi{background:#fff;border:1px solid #dbe4f0;border-radius:12px;padding:6px 10px;display:flex;flex-direction:column;gap:2px;min-width:0}
.rest-kpi small{color:#64748b;font-weight:800;font-size:10.5px;line-height:1.2;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.rest-kpi strong{font-size:15px;line-height:1.25;color:#0f172a;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.rest-table td.rest-neg{color:#b91c1c;font-weight:800}
.rest-table td.rest-zero{color:#94a3b8}
.rest-note{font-size:11.5px;color:#64748b;margin:6px 0 0}
@media(max-width:1200px){.rest-filter{grid-template-columns:repeat(2,minmax(0,1fr))}}
</style>
<?php finance_page_header('Relatório de estoque', ''); ?>
<?php if ($err !== ''): ?><div class="msg err"><?= finance_h($err) ?></div><?php endif; ?>

<div class="finance-card">
  <form method="get" class="rest-filter" id="restFilter">
    <input type="hidden" name="filtrar" value="1">
    <label>Produto<input name="q" value="<?= finance_h($q) ?>" placeholder="Código, nome, referência ou código de barras"></label>
    <label>Estoque<select name="estoque">
      <?php foreach (['todos'=>'Todos','positivos'=>'Somente positivos','negativos'=>'Somente negativos','zerados'=>'Somente zerados','positivos_zerados'=>'Positivos e zerados','abaixo_minimo'=>'Abaixo do mínimo'] as $v => $l): ?><option value="<?= $v ?>" <?= $stockFilter === $v ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?>
    </select></label>
    <div class="rest-field"><span>Categorias</span><details class="rest-cats"><summary><span id="restCatsLabel"><?= $selectedCats ? finance_h(count($selectedCats) === 1 ? $selectedCats[0] : count($selectedCats) . ' categorias') : 'Todas as categorias' ?></span><span>▾</span></summary>
      <div class="rest-cats-panel">
        <div class="rest-cats-tools"><input type="search" placeholder="Procurar categoria" id="restCatsSearch"><button type="button" class="btn btn-sm" id="restCatsClear">Limpar</button></div>
        <?php if (!$cats): ?><div class="rest-note">Nenhuma categoria cadastrada.</div><?php endif; ?>
        <?php foreach ($cats as $c): ?><label data-cat="<?= finance_h(mb_strtolower((string)$c)) ?>"><input type="checkbox" name="cat[]" value="<?= finance_h($c) ?>" <?= in_array((string)$c, $selectedCats, true) ? 'checked' : '' ?>><?= finance_h($c) ?></label><?php endforeach; ?>
      </div>
    </details></div>
    <label>Custo<select name="custo"><option value="custo" <?= $costMode === 'custo' ? 'selected' : '' ?>>Custo</option><?php if ($hasAvgCost): ?><option value="medio" <?= $costMode === 'medio' ? 'selected' : '' ?>>Custo médio</option><?php endif; ?></select></label>
    <label>Situação<select name="situacao"><option value="ativos" <?= $statusFilter === 'ativos' ? 'selected' : '' ?>>Ativos</option><option value="inativos" <?= $statusFilter === 'inativos' ? 'selected' : '' ?>>Inativos</option><option value="todos" <?= $statusFilter === 'todos' ? 'selected' : '' ?>>Todos</option></select></label>
    <div class="rest-actions">
      <button class="btn btn-primary" type="submit">Filtrar</button>
      <?php if ($requested && $rows): ?><a class="btn" href="<?= finance_h($query(['print' => 'contagem'])) ?>" target="_blank" title="Folha com código, produto, estoque e linha para anotar a contagem">🖨️ Imprimir contagem</a><?php endif; ?>
      <a class="btn" href="relatorio_estoque.php">Limpar</a>
    </div>
  </form>
  <?php if ($hideCost): ?><p class="rest-note">Seu perfil não visualiza preço de custo: custos e margens não são exibidos.</p><?php endif; ?>
</div>

<?php if (!$requested): ?>
  <div class="finance-card"><div class="finance-empty">Escolha os filtros e clique em <strong>Filtrar</strong> para consultar o estoque.</div></div>
<?php elseif ($err === ''): ?>
  <div class="rest-kpis">
    <div class="rest-kpi"><small>Produtos</small><strong><?= number_format($summary['itens'], 0, ',', '.') ?></strong></div>
    <div class="rest-kpi"><small>Quantidade</small><strong><?= rest_qty($summary['qtd']) ?></strong></div>
    <?php if (!$hideCost): ?><div class="rest-kpi"><small>Total custo</small><strong><?= rest_money($summary['custo']) ?></strong></div><?php endif; ?>
    <div class="rest-kpi"><small>Total venda</small><strong><?= rest_money($summary['venda']) ?></strong></div>
    <?php if (!$hideCost): ?>
    <div class="rest-kpi"><small>Margem s/ custo</small><strong><?= rest_pct($totalMarginCost) ?></strong></div>
    <div class="rest-kpi"><small>Margem s/ venda</small><strong><?= rest_pct($totalMarginSale) ?></strong></div>
    <?php endif; ?>
    <?php if ($hasMin): ?><div class="rest-kpi buy"><small>Abaixo do mínimo</small><strong><?= number_format($summary['abaixo_min'], 0, ',', '.') ?></strong></div><?php endif; ?>
    <?php if ($hasMax): ?><div class="rest-kpi buy"><small>Qtd. a comprar</small><strong><?= rest_qty($summary['compra_qtd']) ?></strong></div>
    <?php if (!$hideCost): ?><div class="rest-kpi buy"><small>Custo da compra</small><strong><?= rest_money($summary['compra_custo']) ?></strong></div><?php endif; ?><?php endif; ?>
  </div>
  <div class="finance-card">
    <?php if ($truncated): ?><div class="msg err">Mostrando os primeiros <?= $limit ?> produtos. Os totais acima consideram todos os <?= number_format($summary['itens'], 0, ',', '.') ?>. Use os filtros para reduzir a lista.</div><?php endif; ?>
    <?php require_once __DIR__ . '/../config/grid_preferences.php'; echo nexa_grid_assets(); ?>
    <table class="rest-table"<?= nexa_grid_auto_attrs($pdo, 'auto_relatorio_estoque') ?>>
      <thead><tr><th>Código</th><th>Produto</th><th>Categoria</th><th>Un.</th><th class="num">Quantidade</th><th class="num">Mínimo</th><th class="num">Máximo</th><th class="num" title="Quanto falta para chegar ao estoque máximo">Qtd. compra</th><?php if (!$hideCost): ?><th class="num">Custo unitário</th><th class="num">Total custo</th><?php endif; ?><th class="num">Valor de venda</th><th class="num">Total venda</th><?php if (!$hideCost): ?><th class="num">Margem s/ custo</th><th class="num">Margem s/ venda</th><?php endif; ?></tr></thead>
      <tbody>
      <?php if (!$rows): ?><tr><td colspan="<?= $hideCost ? 10 : 14 ?>">Nenhum produto encontrado com esses filtros.</td></tr><?php endif; ?>
      <?php foreach ($rows as $r):
        $qty = (float)$r['qtd']; $cost = (float)$r['custo_unit']; $price = (float)$r['preco'];
        $mCost = $cost > 0.0001 ? ($price - $cost) / $cost * 100 : null;
        $mSale = $price > 0.0001 ? ($price - $cost) / $price * 100 : null;
        $fallback = (int)$r['custo_fallback'] === 1;
        $min = (float)$r['minimo']; $max = (float)$r['maximo']; $buy = (float)$r['compra'];
        $below = $min > 0 && $qty < $min;
      ?>
        <tr>
          <td data-sort="<?= finance_h(str_pad($code($r), 12, '0', STR_PAD_LEFT)) ?>"><a href="produto_form.php?id=<?= (int)$r['id'] ?>">#<?= finance_h($code($r)) ?></a></td>
          <td title="<?= finance_h($r['nome']) ?>"><?= finance_h($r['nome']) ?></td>
          <td><?= finance_h($r['categoria'] ?? '') ?></td>
          <td><?= finance_h($r['unidade'] ?? '') ?></td>
          <td class="num <?= $qty < 0 ? 'rest-neg' : ($below ? 'rest-low' : ($qty == 0.0 ? 'rest-zero' : '')) ?>" data-sort="<?= $qty ?>"<?= $below ? ' title="Abaixo do mínimo"' : '' ?>><?= rest_qty($qty) ?><?= $below ? ' ▼' : '' ?></td>
          <td class="num <?= $min > 0 ? '' : 'rest-zero' ?>" data-sort="<?= $min ?>"><?= $min > 0 ? rest_qty($min) : '—' ?></td>
          <td class="num <?= $max > 0 ? '' : 'rest-zero' ?>" data-sort="<?= $max ?>"><?= $max > 0 ? rest_qty($max) : '—' ?></td>
          <td class="num <?= $buy > 0 ? 'rest-buy' : 'rest-zero' ?>" data-sort="<?= $buy ?>"><?= $buy > 0 ? rest_qty($buy) : '—' ?></td>
          <?php if (!$hideCost): ?>
          <td class="num" data-sort="<?= $cost ?>"<?= $fallback ? ' title="Sem custo médio: usado o custo do cadastro"' : '' ?>><?= rest_money($cost) ?><?= $fallback ? '*' : '' ?></td>
          <td class="num" data-sort="<?= $qty * $cost ?>"><?= rest_money($qty * $cost) ?></td>
          <?php endif; ?>
          <td class="num" data-sort="<?= $price ?>"><?= rest_money($price) ?></td>
          <td class="num" data-sort="<?= $qty * $price ?>"><?= rest_money($qty * $price) ?></td>
          <?php if (!$hideCost): ?>
          <td class="num <?= $mCost !== null && $mCost < 0 ? 'rest-neg' : '' ?>" data-sort="<?= $mCost ?? -99999 ?>"><?= rest_pct($mCost) ?></td>
          <td class="num <?= $mSale !== null && $mSale < 0 ? 'rest-neg' : '' ?>" data-sort="<?= $mSale ?? -99999 ?>"><?= rest_pct($mSale) ?></td>
          <?php endif; ?>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <p class="rest-note">Margem s/ custo = (venda − custo) ÷ custo. Margem s/ venda = (venda − custo) ÷ venda. Qtd. compra = máximo − estoque (só para produtos com máximo cadastrado). ▼ = abaixo do mínimo. Serviços não entram.<?= $costMode === 'medio' ? ' * Produto sem custo médio: usado o custo do cadastro.' : '' ?></p>
  </div>
<?php endif; ?>
<script>
(function(){
  var box=document.querySelector('.rest-cats');if(!box)return;
  var label=document.getElementById('restCatsLabel'),search=document.getElementById('restCatsSearch'),clear=document.getElementById('restCatsClear');
  function refresh(){var c=Array.from(box.querySelectorAll('input[name="cat[]"]:checked')).map(function(i){return i.value});label.textContent=c.length?(c.length===1?c[0]:c.length+' categorias'):'Todas as categorias'}
  box.addEventListener('change',refresh);
  search&&search.addEventListener('input',function(){var t=search.value.trim().toLowerCase();box.querySelectorAll('label[data-cat]').forEach(function(l){l.style.display=!t||l.dataset.cat.indexOf(t)>-1?'':'none'})});
  clear&&clear.addEventListener('click',function(){box.querySelectorAll('input[name="cat[]"]').forEach(function(i){i.checked=false});refresh()});
  document.addEventListener('click',function(e){if(box.open&&!box.contains(e.target))box.open=false});
})();
</script>
<?php endif; ?>
<?php finance_admin_end(); ?>
