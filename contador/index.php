<?php
declare(strict_types=1);
require __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/_layout.php';
require_once __DIR__ . '/_produtos.php';
require_once __DIR__ . '/../config/accounting_product_catalog.php';
require_once __DIR__ . '/../config/inventory_ui.php';
$accountantId = accountant_require_login();
$err = '';
$ok = '';

if (!empty($_GET['registered'])) $ok = 'Cadastro concluído. Agora informe o CNPJ das empresas que você atende para solicitar acesso.';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  try {
    accountant_check_csrf((string)($_POST['csrf'] ?? ''));
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'password') {
      $current = (string)($_POST['current_password'] ?? '');
      $new = (string)($_POST['new_password'] ?? '');
      $confirm = (string)($_POST['confirm_password'] ?? '');
      if (strlen($new) < 8) throw new RuntimeException('A nova senha deve possuir pelo menos 8 caracteres.');
      if ($new !== $confirm) throw new RuntimeException('A confirmação da nova senha não confere.');
      $st = $pdo->prepare('SELECT password_hash FROM accountants WHERE id=? AND is_active=1');
      $st->execute([$accountantId]);
      $hash = (string)($st->fetchColumn() ?: '');
      if ($hash === '' || !password_verify($current, $hash)) throw new RuntimeException('A senha atual está incorreta.');
      $pdo->prepare('UPDATE accountants SET password_hash=?,updated_at=NOW() WHERE id=?')
        ->execute([password_hash($new, PASSWORD_DEFAULT), $accountantId]);
      $ok = 'Senha alterada com sucesso.';
    } elseif ($action === 'request_access') {
      $companyRequested = accounting_request_access(
        $pdo,
        $accountantId,
        (string)($_POST['company_cnpj'] ?? ''),
        (string)($_POST['request_message'] ?? '')
      );
      $ok = 'Solicitação enviada para ' . (string)($companyRequested['display_name'] ?? $companyRequested['name'] ?? 'a empresa') . '. Aguarde a aprovação do administrador.';
    }
  } catch (Throwable $e) {
    $err = $e->getMessage();
  }
}

$companies = accounting_linked_companies($pdo, $accountantId);
$requests = [];
try { $requests = accounting_accountant_requests($pdo, $accountantId); } catch (Throwable $e) { $err = $err ?: $e->getMessage(); }
$pendingRequests = count(array_filter($requests, static fn(array $r): bool => strtoupper((string)($r['status'] ?? '')) === 'PENDENTE'));

$allowed = [];
foreach ($companies as $c) $allowed[(int)$c['id']] = $c;
$firstCompanyId = $allowed ? (int)array_key_first($allowed) : 0;
$selected = (int)($_GET['company'] ?? $_SESSION['accountant_company_id'] ?? $firstCompanyId);
if ($selected <= 0 || !isset($allowed[$selected])) $selected = $firstCompanyId;
if ($selected > 0) $_SESSION['accountant_company_id'] = $selected; else unset($_SESSION['accountant_company_id']);
$company = $selected > 0 ? ($allowed[$selected] ?? null) : null;

$defaultView = $companies ? 'closures' : 'requests';
$view = (string)($_GET['view'] ?? $defaultView);
if (!in_array($view, ['closures', 'documents', 'reports', 'inventory', 'catalog', 'products', 'requests', 'settings'], true)) $view = $defaultView;
if (!$companies && in_array($view, ['closures', 'documents', 'reports', 'inventory', 'catalog', 'products'], true)) $view = 'requests';

// Produtos (cadastro com a tributação): importação da tributação ajustada, em lotes (respostas em JSON).
$pcAction = $_SERVER['REQUEST_METHOD'] === 'POST' ? (string)($_POST['action'] ?? '') : '';
if (in_array($pcAction, ['catalog_upload', 'catalog_batch'], true)) {
  if (!headers_sent()) header('Content-Type: application/json; charset=UTF-8');
  try {
    accountant_check_csrf((string)($_POST['csrf'] ?? ''));
    $pcCompany = (int)($_POST['company'] ?? 0);
    if ($pcCompany <= 0 || !isset($allowed[$pcCompany])) throw new RuntimeException('Você não possui acesso a esta empresa.');
    @set_time_limit(120);
    if ($pcAction === 'catalog_upload') {
      $pcJob = acc_pc_import_upload($pdo, $pcCompany, $accountantId, (array)($_FILES['arquivo'] ?? []), !empty($_POST['clear_empty']), (string)($_POST['modo'] ?? ''));
      echo json_encode(['ok' => true, 'job' => $pcJob], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } else {
      $pcBatch = acc_pc_import_batch($pdo, $pcCompany, $accountantId, (string)($_POST['token'] ?? ''), max(0, (int)($_POST['offset'] ?? 0)));
      echo json_encode(['ok' => true, 'result' => $pcBatch], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
  } catch (Throwable $e) {
    http_response_code(422);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  }
  exit;
}

// Inventário: as mesmas telas e tabelas de Relatórios fiscais > Inventário do Nexa (config/inventory_ui.php).
$ivAction = $_SERVER['REQUEST_METHOD'] === 'POST' ? (string)($_POST['action'] ?? '') : '';
$ivQuery = $_GET; $ivPost = [];
if (in_array($ivAction, ['inv_generate', 'inv_save_costs', 'inv_finalize', 'inv_delete'], true)) {
  $ivCompany = (int)($_POST['company'] ?? 0);
  try {
    accountant_check_csrf((string)($_POST['csrf'] ?? ''));
    if ($ivCompany <= 0 || !isset($allowed[$ivCompany])) throw new RuntimeException('Você não possui acesso a esta empresa.');
    $ivRes = inventory_ui_handle($pdo, $ivCompany, $_POST, ['name' => accountant_name(), 'origin' => 'CONTADOR', 'accountant_id' => $accountantId]);
    if ($ivRes['type'] === 'json') {
      if (!headers_sent()) header('Content-Type: application/json; charset=UTF-8');
      echo json_encode(['ok' => true, 'data' => $ivRes['data']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
      exit;
    }
    $_SESSION['contador_inv_flash'] = (string)$ivRes['msg'];
    header('Location: ' . inventory_ui_url('index.php?company=' . $ivCompany . '&view=inventory', (array)$ivRes['q']));
    exit;
  } catch (Throwable $e) {
    if ($ivAction === 'inv_save_costs') {
      http_response_code(422);
      if (!headers_sent()) header('Content-Type: application/json; charset=UTF-8');
      echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
      exit;
    }
    $err = $e->getMessage();
    if ($ivAction === 'inv_generate') { $ivPost = $_POST; $ivQuery = ['novo' => 1]; }
    elseif ($ivAction === 'inv_finalize' && (int)($_POST['inventory_id'] ?? 0) > 0) $ivQuery = ['inv' => (int)$_POST['inventory_id']];
    else $ivQuery = [];
  }
}
if ($view === 'inventory' && $selected > 0) {
  if (!empty($_SESSION['contador_inv_flash'])) { $ok = (string)$_SESSION['contador_inv_flash']; unset($_SESSION['contador_inv_flash']); }
  if ((int)($_GET['pdf'] ?? 0) > 0) {
    try {
      $ivPdfId = (int)$_GET['pdf'];
      $ivInv = inventory_get($pdo, $selected, $ivPdfId);
      if (!$ivInv) throw new RuntimeException('Inventário não encontrado.');
      $ivPdf = inventory_pdf_content($pdo, $selected, $ivPdfId);
      $ivName = 'INVENTARIO_' . str_replace('-', '', (string)$ivInv['inventory_date']) . '_ID_' . $ivPdfId . '.pdf';
      while (ob_get_level() > 0) @ob_end_clean();
      header('Content-Type: application/pdf');
      header('Content-Disposition: ' . (!empty($_GET['download']) ? 'attachment' : 'inline') . '; filename="' . $ivName . '"');
      header('Content-Length: ' . strlen($ivPdf));
      header('Cache-Control: private, no-store, max-age=0');
      echo $ivPdf;
      exit;
    } catch (Throwable $e) {
      http_response_code(404);
      echo accountant_e($e->getMessage());
      exit;
    }
  }
}

// Produtos: lista com filtros e exportação (CSV/Excel) com os mesmos filtros.
$pcCols = []; $pcFilters = null; $pcJobs = [];
$pcResult = ['rows' => [], 'total' => 0, 'page' => 1, 'pages' => 1, 'per' => 100];
if ($view === 'catalog' && $selected > 0) {
  try {
    $pcCols = acc_pc_columns($pdo);
    $pcFilters = acc_pc_filters($pdo, $_GET);
    $pcExport = (string)($_GET['export'] ?? '');
    if (in_array($pcExport, ['csv', 'xlsx', 'eauditor'], true)) {
      @set_time_limit(300);
      $pcSlug = trim((string)preg_replace('/[^a-z0-9]+/', '_', strtolower((string)(function_exists('iconv') ? @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', (string)$company['name']) : $company['name']))), '_') ?: 'empresa';
      $pcFile = $pcExport === 'eauditor'
        ? 'template_itens_eauditoria_' . substr($pcSlug, 0, 40) . '_' . date('Ymd_His') . '.xlsx'
        : 'produtos_tributacao_' . substr($pcSlug, 0, 40) . '_' . date('Ymd_His') . '.' . $pcExport;
      if ($pcExport === 'eauditor') acc_pc_export_eauditor($pdo, $selected, $pcFilters, $pcFile);
      elseif ($pcExport === 'csv') acc_pc_export_csv($pdo, $selected, $pcFilters, $pcFile);
      else acc_pc_export_xlsx($pdo, $selected, $pcFilters, $pcFile);
      exit;
    }
    $pcResult = acc_pc_search($pdo, $selected, $pcFilters);
    $pcJobs = acc_pc_jobs($pdo, $selected, 8);
  } catch (Throwable $e) {
    $err = $err ?: $e->getMessage();
  }
}

$closures = [];
$filesByClosure = [];
if ($selected > 0 && $view === 'closures') {
  try {
    $st = $pdo->prepare("SELECT * FROM accounting_closures WHERE company_id=? AND status='CONCLUIDO' ORDER BY period_end DESC,created_at DESC,id DESC LIMIT 80");
    $st->execute([$selected]);
    $closures = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $filesByClosure = accounting_files_by_closure($pdo, $selected, array_column($closures, 'id'));
  } catch (Throwable $e) {
    $err = $err ?: $e->getMessage();
  }
}

$ini = accounting_validate_date((string)($_GET['ini'] ?? date('Y-m-01')), date('Y-m-01'));
$fim = accounting_validate_date((string)($_GET['fim'] ?? date('Y-m-d')), date('Y-m-d'));
if ($ini > $fim) [$ini, $fim] = [$fim, $ini];
$model = trim((string)($_GET['model'] ?? ''));
if (!in_array($model, ['', '55', '65'], true)) $model = '';
$series = trim((string)($_GET['series'] ?? ''));
$accessKey = accounting_digits((string)($_GET['access_key'] ?? ''));
$number = trim((string)($_GET['number'] ?? ''));
if ($number !== '' && !preg_match('/^\d+$/', $number)) $number = '';
$status = strtoupper(trim((string)($_GET['status'] ?? '')));
$movement = strtoupper(trim((string)($_GET['movement'] ?? 'TODOS')));
$movementOptions = accounting_document_movement_options();
if (!isset($movementOptions[$movement])) $movement = 'TODOS';
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 100;
$filters = ['ini'=>$ini,'fim'=>$fim,'model'=>$model,'series'=>$series,'access_key'=>$accessKey,'number'=>$number,'status'=>$status,'movement'=>$movement];
$documentResult = ['rows'=>[], 'total'=>0, 'page'=>1, 'per_page'=>$perPage, 'pages'=>1];
$documentTotals = ['documents_count'=>0,'total_document'=>0,'total_products'=>0,'total_icms'=>0,'total_pis'=>0,'total_cofins'=>0,'total_fcp_st'=>0,'total_cbs'=>0,'total_ibs_uf'=>0,'total_ibs_mun'=>0,'total_tributacao'=>0,'cfop'=>[],'icms'=>[],'pis'=>[],'cofins'=>[]];
$filterOptions = ['series'=>[], 'statuses'=>[]];
if ($view === 'documents' && $selected > 0) {
  try {
    $filterOptions = accounting_document_filter_options($pdo, $selected);
    $documentResult = accounting_search_documents($pdo, $selected, $filters, $page, $perPage);
    $documentTotals = accounting_document_totals($pdo, $selected, $filters);
  } catch (Throwable $e) {
    $err = $err ?: $e->getMessage();
  }
}
$docs = $documentResult['rows'];
$documentQueryBase = ['company'=>$selected,'view'=>'documents','ini'=>$ini,'fim'=>$fim,'model'=>$model,'series'=>$series,'access_key'=>$accessKey,'number'=>$number,'status'=>$status,'movement'=>$movement];
$documentUrl = static function(array $extra = []) use ($documentQueryBase): string { return '?' . http_build_query(array_merge($documentQueryBase, $extra)); };
$documentReportQuery = $documentQueryBase; unset($documentReportQuery['view']);
$documentPdfUrl = 'documentos_relatorio.php?' . http_build_query(array_merge($documentReportQuery,['format'=>'pdf']));
$documentPrintUrl = 'documentos_relatorio.php?' . http_build_query(array_merge($documentReportQuery,['format'=>'print']));
$documentXmlAllUrl = 'xml_download.php?' . http_build_query(array_merge($documentReportQuery,['mode'=>'all']));
$statusClass = static fn(string $value): string => strtolower(preg_replace('/[^A-Z0-9_-]+/i', '_', $value) ?: 'outro');

$productFilters = [
  'ini'=>$ini,
  'fim'=>$fim,
  'model'=>$model,
  'direction'=>strtoupper(trim((string)($_GET['direction'] ?? ''))),
  'q'=>trim((string)($_GET['product_q'] ?? '')),
  'ncm'=>preg_replace('/\D+/', '', (string)($_GET['ncm'] ?? '')) ?: '',
  'cest'=>preg_replace('/\D+/', '', (string)($_GET['cest'] ?? '')) ?: '',
  'cfop'=>preg_replace('/\D+/', '', (string)($_GET['cfop'] ?? '')) ?: '',
  'icms_cst'=>trim((string)($_GET['icms_cst'] ?? '')),
  'pis_cst'=>trim((string)($_GET['pis_cst'] ?? '')),
  'cofins_cst'=>trim((string)($_GET['cofins_cst'] ?? '')),
  'ibscbs_cst'=>trim((string)($_GET['ibscbs_cst'] ?? '')),
];
if (!in_array($productFilters['direction'], ['', 'ENTRADA', 'SAIDA'], true)) $productFilters['direction']='';
$productPage=max(1,(int)($_GET['product_page'] ?? 1));
$productResult=['rows'=>[],'total'=>0,'page'=>1,'per_page'=>150,'pages'=>1];
$productTotals=['items_count'=>0,'products_count'=>0,'quantity_total'=>0,'total_value'=>0,'total_icms'=>0,'total_pis'=>0,'total_cofins'=>0,'total_ibscbs'=>0];
$productOptions=['icms'=>[],'pis'=>[],'cofins'=>[],'ibscbs'=>[]];
if ($view==='products' && $selected>0) {
  try {
    $productOptions=accounting_product_filter_options($pdo,$selected);
    $productResult=accounting_search_product_items($pdo,$selected,$productFilters,$productPage,150);
    $productTotals=accounting_product_totals($pdo,$selected,$productFilters);
  } catch (Throwable $e) {
    $err=$err ?: $e->getMessage();
  }
}
$productRows=$productResult['rows'];

// Relatórios fiscais: os mesmos modelos de Relatórios fiscais > Documentos fiscais (relatorio_fiscal.php).
$reportSeries=[];$reportUfs=[];
if ($view==='reports' && $selected>0) {
  try {
    $st=$pdo->prepare("SELECT DISTINCT model,series FROM fiscal_documents WHERE company_id=? AND direction='SAIDA' AND model IN ('55','65','NFSE') AND COALESCE(series,'')<>'' ORDER BY CAST(series AS UNSIGNED),series");
    $st->execute([$selected]);
    $seriesModels=[];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) $seriesModels[(string)$r['series']][(string)$r['model']]=true;
    // Série só de NFS-e ganha a marca "(NFS-e)".
    foreach ($seriesModels as $sv=>$models) $reportSeries[$sv]=array_keys($models)===['NFSE'] ? ' (NFS-e)' : '';
    $st=$pdo->prepare("SELECT DISTINCT UPPER(state) uf FROM fiscal_document_participants WHERE company_id=? AND UPPER(role) IN ('DESTINATARIO','TOMADOR') AND COALESCE(state,'')<>'' ORDER BY 1");
    $st->execute([$selected]);
    $reportUfs=array_values(array_filter(array_map('strval',$st->fetchAll(PDO::FETCH_COLUMN) ?: []),static fn($v)=>(bool)preg_match('/^[A-Z]{2}$/',$v)));
  } catch (Throwable $e) { $err=$err ?: $e->getMessage(); }
}
$productQueryBase=array_merge(['company'=>$selected,'view'=>'products'],[
  'ini'=>$ini,'fim'=>$fim,'model'=>$model,'direction'=>$productFilters['direction'],'product_q'=>$productFilters['q'],
  'ncm'=>$productFilters['ncm'],'cest'=>$productFilters['cest'],'cfop'=>$productFilters['cfop'],
  'icms_cst'=>$productFilters['icms_cst'],'pis_cst'=>$productFilters['pis_cst'],'cofins_cst'=>$productFilters['cofins_cst'],'ibscbs_cst'=>$productFilters['ibscbs_cst'],
]);
$productUrl=static function(array $extra=[]) use($productQueryBase): string { return '?' . http_build_query(array_merge($productQueryBase,$extra)); };
$productExportUrl='produtos_exportar.php?' . http_build_query($productQueryBase);
?>
<!doctype html>
<html lang="pt-br">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Central do Contador Próspero</title>
<style>
:root{--p:#0b1f5b;--s:#2454d6;--a:#00b8ff;--line:#dbe4f0;--muted:#64748b}*{box-sizing:border-box}body{margin:0;font-family:"Segoe UI",system-ui,Arial,sans-serif;background:#f4f7fb;color:#0f172a}.top{position:sticky;top:0;z-index:20;background:linear-gradient(135deg,var(--p),var(--s));color:#fff;padding:14px 22px;box-shadow:0 12px 34px rgba(11,31,91,.18)}.topin{max-width:1380px;margin:auto;display:flex;align-items:center;justify-content:space-between;gap:14px}.brand{display:flex;align-items:center;gap:11px}.brand img{width:45px;height:45px;object-fit:contain;background:#fff;border-radius:14px;padding:5px}.brand strong{display:block;font-size:18px}.brand span{font-size:12px;color:#dff6ff}.user{text-align:right}.user a{color:#fff;text-decoration:none;font-weight:800;margin-left:12px}.page{max-width:1380px;margin:0 auto;padding:22px}.hero{display:flex;justify-content:space-between;gap:18px;align-items:flex-start;margin-bottom:16px}.hero h1{margin:0;color:var(--p);font-size:30px;letter-spacing:-.04em}.hero p{margin:6px 0 0;color:var(--muted)}.company-select{min-width:290px}.company-select select{width:100%;height:46px;border:1px solid var(--line);border-radius:14px;padding:0 12px;background:#fff;font:inherit;font-weight:750}.msg{padding:12px 14px;border-radius:14px;margin-bottom:14px}.msg.err{background:#fef2f2;color:#b91c1c;border:1px solid #fecaca}.msg.ok{background:#ecfdf5;color:#047857;border:1px solid #a7f3d0}.tabs{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:16px}.tabs a{padding:10px 13px;border-radius:12px;background:#fff;border:1px solid var(--line);color:#334155;text-decoration:none;font-weight:850}.tabs a.active{background:var(--p);color:#fff;border-color:var(--p)}.tabs .count{display:inline-flex;min-width:20px;height:20px;align-items:center;justify-content:center;margin-left:5px;border-radius:999px;background:#f59e0b;color:#fff;font-size:11px}.card{background:#fff;border:1px solid var(--line);border-radius:20px;padding:18px;box-shadow:0 10px 30px rgba(15,23,42,.04);margin-bottom:14px}.card h2{margin:0 0 12px;color:var(--p)}.card h3{margin:0;color:var(--p)}.kpis{display:grid;grid-template-columns:repeat(5,minmax(0,1fr));gap:12px;margin-bottom:14px}.kpi{background:#fff;border:1px solid var(--line);border-radius:18px;padding:16px;min-width:0}.kpi span{display:block;color:var(--muted);font-size:12px;font-weight:800}.kpi strong{display:block;margin-top:5px;font-size:21px;color:var(--p);word-break:break-word}.closure{border-top:1px solid #e5eaf2;padding:16px 0}.closure:first-of-type{border-top:0}.closure-head{display:flex;justify-content:space-between;gap:16px}.closure h3{margin:0;color:#0f172a}.closure p{margin:5px 0 0;color:var(--muted)}.badge,.request-status{display:inline-flex;padding:6px 9px;border-radius:999px;background:#ecfdf5;color:#047857;border:1px solid #a7f3d0;font-size:11px;font-weight:900}.request-status.pendente{background:#fff7ed;color:#c2410c;border-color:#fed7aa}.request-status.negado{background:#fef2f2;color:#b91c1c;border-color:#fecaca}.request-status.aprovado{background:#ecfdf5;color:#047857;border-color:#a7f3d0}.status-badge{display:inline-flex;max-width:180px;padding:5px 8px;border-radius:999px;background:#f1f5f9;color:#475569;font-size:11px;font-weight:900;white-space:nowrap}.status-badge.autorizada,.status-badge.importada{background:#dcfce7;color:#15803d}.status-badge.cancelada,.status-badge.rejeitada,.status-badge.erro_autorizacao{background:#fee2e2;color:#b91c1c}.files{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:8px;margin-top:12px}.file{display:block;padding:11px 12px;border:1px solid var(--line);border-radius:14px;text-decoration:none;color:#0f172a}.file:hover{border-color:var(--s);background:#f8fbff}.file.primary{background:linear-gradient(135deg,var(--p),var(--s));color:#fff;border-color:transparent}.file strong,.file span{display:block}.file span{font-size:11px;opacity:.72;margin-top:3px;word-break:break-word}.filters{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px;align-items:end}.filters label,.request-form label{display:block;font-size:12px;font-weight:850;margin-bottom:6px}.filters input,.filters select,.request-form input,.request-form textarea{width:100%;height:43px;border:1px solid var(--line);border-radius:12px;padding:0 10px;background:#fff;font:inherit}.request-form{display:grid;grid-template-columns:minmax(240px,.8fr) minmax(300px,1.2fr) auto;gap:10px;align-items:end}.request-form textarea{height:76px;padding:10px;resize:vertical}.filter-actions{display:flex;gap:8px;align-items:center}.btn{display:inline-flex;align-items:center;justify-content:center;height:43px;border:0;border-radius:12px;padding:0 14px;background:var(--s);color:#fff;font-weight:900;cursor:pointer;text-decoration:none;white-space:nowrap}.btn.secondary{background:#fff;color:#334155;border:1px solid var(--line)}.table-wrap{overflow:auto}.table{width:100%;border-collapse:collapse;min-width:1040px}.table.compact{min-width:580px}.table.requests{min-width:760px}.table th,.table td{padding:10px 9px;border-bottom:1px solid #e9eef5;text-align:left;font-size:13px;vertical-align:top}.table th{background:#f8fafc;color:#475569;position:sticky;top:0}.right{text-align:right!important}.key{display:block;max-width:270px;word-break:break-all;font-size:11px;color:#475569}.empty{padding:24px;text-align:center;color:var(--muted)}.settings{display:grid;grid-template-columns:1fr 1fr;gap:14px}.settings input{width:100%;height:43px;border:1px solid var(--line);border-radius:12px;padding:0 10px;margin-top:6px}.settings label{display:block;font-size:12px;font-weight:850;margin-top:8px}.settings .btn{margin-top:13px}.muted{color:var(--muted)}.note{margin-top:10px;padding:10px 12px;border-left:4px solid var(--a);background:#f8fafc;color:#475569;border-radius:0 12px 12px 0}.tax-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px}.group-card{background:#fff;border:1px solid var(--line);border-radius:20px;overflow:hidden;box-shadow:0 10px 30px rgba(15,23,42,.04)}.group-head{display:flex;justify-content:space-between;gap:10px;align-items:center;padding:15px 17px;border-bottom:1px solid #e9eef5;background:#f8fafc}.group-head span{font-size:12px;color:var(--muted);font-weight:800}.group-empty{padding:20px;color:var(--muted);text-align:center}.results-head{display:flex;justify-content:space-between;gap:12px;align-items:center;margin-bottom:12px}.results-head h2{margin:0}.pagination{display:flex;gap:6px;align-items:center;justify-content:flex-end;flex-wrap:wrap;margin-top:14px}.pagination a,.pagination span{display:inline-flex;min-width:38px;height:38px;align-items:center;justify-content:center;border:1px solid var(--line);border-radius:11px;background:#fff;color:#334155;text-decoration:none;font-weight:850}.pagination span.active{background:var(--p);color:#fff;border-color:var(--p)}@media(max-width:1050px){.kpis{grid-template-columns:repeat(3,minmax(0,1fr))}.filters{grid-template-columns:repeat(2,minmax(0,1fr))}.request-form{grid-template-columns:1fr 1fr}.request-form .request-action{grid-column:1/-1}}@media(max-width:800px){.hero,.closure-head{display:block}.company-select{margin-top:12px}.kpis{grid-template-columns:1fr 1fr}.tax-grid{grid-template-columns:1fr}.settings{grid-template-columns:1fr}.topin{align-items:flex-start}.user span{display:none}}@media(max-width:520px){.page{padding:14px}.filters,.kpis,.request-form{grid-template-columns:1fr}.filter-actions{display:grid;grid-template-columns:1fr 1fr}.user a{display:block;margin:4px 0 0}.results-head{display:block}.results-head .muted{margin-top:6px}.request-form .request-action{grid-column:auto}}
.document-kpis{grid-template-columns:repeat(5,minmax(0,1fr))}.document-kpis .tax-total{background:linear-gradient(135deg,#0b1f5b,#2454d6);border-color:transparent}.document-kpis .tax-total span,.document-kpis .tax-total strong{color:#fff}.product-table{min-width:1500px}.product-table tfoot th{background:#eef4ff;color:#0b1f5b}.product-kpis{grid-template-columns:repeat(5,minmax(0,1fr))}.btn.secondary{white-space:nowrap}@media(max-width:900px){.product-kpis{grid-template-columns:repeat(2,minmax(0,1fr))}.product-filters>div[style]{grid-column:span 1!important}}@media print{.top,.hero,.tabs,.filters,.product-kpis,.pagination,.results-head .btn,.msg,.note,.tax-grid{display:none!important}.page{max-width:none;padding:0}.card{box-shadow:none;border:0;padding:0}.product-table{min-width:0}.product-table th,.product-table td{font-size:8px;padding:4px}.table-wrap{overflow:visible;border:0}}<?= contador_shell_css() ?>
.page-wide{max-width:none}
.cx-main .tax-grid{gap:10px;grid-template-columns:repeat(auto-fit,minmax(320px,1fr))}
.cx-main .table.compact{min-width:0}
<?php if($view==='catalog'): ?><?= acc_pc_screen_css() ?><?php endif; ?>
<?php if($view==='inventory'): ?><?= inventory_ui_css() ?><?php endif; ?>
</style>
</head>
<body>
<?php
$viewTitles = ['closures'=>'Fechamentos contábeis','documents'=>'Documentos fiscais','reports'=>'Relatórios fiscais','inventory'=>'Inventário','catalog'=>'Produtos','products'=>'Produtos movimentados','requests'=>'Empresas e acessos','settings'=>'Minha conta'];
$viewDescriptions = [
  'closures'=>'Fechamentos contábeis publicados pela empresa, com os arquivos para download.',
  'documents'=>'Consulte documentos fiscais, totais tributários e baixe os XMLs.',
  'reports'=>'Relatórios fiscais no mesmo modelo emitido pelo sistema.',
  'inventory'=>'Inventário de estoque: gere, corrija os custos zerados ou errados e finalize. É o mesmo inventário da empresa no Nexa Próspero.',
  'catalog'=>'Todos os produtos da empresa com a tributação do cadastro. Exporte, ajuste no seu sistema de tributação e importe de volta.',
  'products'=>'Produtos que saíram ou entraram em NF-e e NFC-e no período, por NCM, CEST, CFOP e códigos tributários.',
  'requests'=>'Solicite acesso usando o CNPJ das empresas que você contabiliza e acompanhe a aprovação.',
  'settings'=>'Atualize sua senha de acesso à Central.',
];
$companyName = $company ? (string)$company['name'] : '';
contador_shell_open(['active'=>$view,'title'=>($viewTitles[$view] ?? 'Central do Contador') . ($companyName!=='' && !in_array($view,['requests','settings'],true) ? ' — ' . $companyName : ''),'companies'=>$companies,'cnpjs'=>contador_company_cnpjs($pdo,$companies),'selected'=>$selected,'pending'=>$pendingRequests,'company_view'=>$view]);
?>
<main class="page<?= in_array($view,['catalog','inventory'],true)?' page-wide':'' ?>">
  <div class="hero"><div><h1><?php if(in_array($view,['requests','settings'],true) || $companyName===''): ?><?= accountant_e($viewTitles[$view] ?? 'Central do Contador') ?><?php elseif(in_array($view,['catalog','products','inventory'],true)): ?><?= accountant_e($viewTitles[$view]) ?> — <?= accountant_e($companyName) ?><?php else: ?><?= accountant_e($companyName) ?><?php endif; ?></h1><p><?= accountant_e($viewDescriptions[$view] ?? '') ?></p></div></div>
  <?php if($err!==''): ?><div class="msg err"><?= accountant_e($err) ?></div><?php endif; ?>
  <?php if($ok!==''): ?><div class="msg ok"><?= accountant_e($ok) ?></div><?php endif; ?>

<?php if($view==='requests'): ?>
  <section class="card"><h2>Solicitar acesso a uma empresa</h2><p class="muted">Informe exatamente o CNPJ cadastrado nas configurações fiscais da empresa. A solicitação ficará pendente até o administrador autorizar.</p><form method="post" class="request-form"><input type="hidden" name="csrf" value="<?= accountant_e(accountant_csrf()) ?>"><input type="hidden" name="action" value="request_access"><div><label>CNPJ da empresa</label><input name="company_cnpj" inputmode="numeric" maxlength="18" placeholder="00.000.000/0000-00" required></div><div><label>Mensagem opcional</label><textarea name="request_message" maxlength="500" placeholder="Ex.: Sou responsável pela contabilidade desta empresa."></textarea></div><div class="request-action"><button class="btn" type="submit">Enviar solicitação</button></div></form></section>
  <section class="card"><div class="results-head"><h2>Minhas empresas e solicitações</h2><div class="muted"><?= count($companies) ?> acesso(s) ativo(s) · <?= $pendingRequests ?> pendente(s)</div></div><div class="table-wrap"><table class="table requests"><thead><tr><th>Empresa</th><th>CNPJ solicitado</th><th>Solicitado em</th><th>Situação</th><th>Observação</th></tr></thead><tbody><?php if(!$requests): ?><tr><td colspan="5" class="empty">Você ainda não solicitou acesso a nenhuma empresa.</td></tr><?php endif; ?><?php foreach($requests as $request): $requestStatus=strtoupper((string)($request['status'] ?? 'PENDENTE')); ?><tr><td><strong><?= accountant_e((string)($request['company_display_name'] ?: $request['company_name'])) ?></strong></td><td><?= accountant_e((string)$request['requested_cnpj']) ?></td><td><?= !empty($request['requested_at'])?date('d/m/Y H:i',strtotime((string)$request['requested_at'])):'—' ?></td><td><span class="request-status <?= accountant_e($statusClass($requestStatus)) ?>"><?= accountant_e($requestStatus) ?></span></td><td><?= accountant_e((string)($request['review_note'] ?: $request['request_message'] ?: '—')) ?></td></tr><?php endforeach; ?></tbody></table></div><div class="note">Quando a solicitação for aprovada, a empresa aparecerá automaticamente no seletor de empresa (botão no alto ou tecla F8) e os fechamentos/documentos liberados ficarão disponíveis.</div></section>

<?php elseif($view==='documents'): ?>
  <section class="card"><h2>Pesquisar NF-e e NFC-e</h2><form method="get" class="filters"><input type="hidden" name="company" value="<?= $selected ?>"><input type="hidden" name="view" value="documents"><div><label>Data inicial</label><input type="date" name="ini" value="<?= accountant_e($ini) ?>"></div><div><label>Data final</label><input type="date" name="fim" value="<?= accountant_e($fim) ?>"></div><div><label>Movimento</label><select name="movement"><?php foreach($movementOptions as $movementKey=>$movementLabel): ?><option value="<?= accountant_e($movementKey) ?>" <?= $movement===$movementKey?'selected':'' ?>><?= accountant_e($movementLabel) ?></option><?php endforeach; ?></select></div><div><label>Tipo</label><select name="model"><option value="">NF-e e NFC-e</option><option value="65" <?= $model==='65'?'selected':'' ?>>NFC-e</option><option value="55" <?= $model==='55'?'selected':'' ?>>NF-e</option></select></div><div><label>Série</label><select name="series"><option value="">Todas</option><?php foreach($filterOptions['series'] as $opt): ?><option value="<?= accountant_e($opt) ?>" <?= $series===$opt?'selected':'' ?>><?= accountant_e($opt) ?></option><?php endforeach; ?></select></div><div><label>Número da nota</label><input name="number" inputmode="numeric" value="<?= accountant_e($number) ?>" placeholder="Ex.: 1026"></div><div><label>Status</label><select name="status"><option value="">Todos</option><?php foreach($filterOptions['statuses'] as $opt): ?><option value="<?= accountant_e($opt) ?>" <?= $status===$opt?'selected':'' ?>><?= accountant_e($opt) ?></option><?php endforeach; ?></select></div><div style="grid-column:span 2"><label>Chave de acesso</label><input name="access_key" inputmode="numeric" value="<?= accountant_e($accessKey) ?>" maxlength="44" placeholder="Digite a chave completa ou parte dela"></div><div class="filter-actions"><button class="btn" type="submit">Pesquisar</button><a class="btn secondary" href="?company=<?= $selected ?>&view=documents">Limpar filtros</a></div></form><div class="note" style="margin-top:12px"><strong>Entradas</strong> consulta também as NF-e recebidas e importadas por XML. Entradas e Saídas desconsideram devoluções; use <strong>Todas as entradas</strong> ou <strong>Todas as saídas</strong> para incluí-las.</div></section>
  <div class="kpis document-kpis"><div class="kpi"><span>Documentos encontrados</span><strong><?= (int)$documentResult['total'] ?></strong></div><div class="kpi"><span>Total fiscal válido</span><strong>R$ <?= number_format((float)$documentTotals['total_document'],2,',','.') ?></strong></div><div class="kpi"><span>ICMS</span><strong>R$ <?= number_format((float)$documentTotals['total_icms'],2,',','.') ?></strong></div><div class="kpi"><span>FCP-ST</span><strong>R$ <?= number_format((float)($documentTotals['total_fcp_st']??0),2,',','.') ?></strong></div><div class="kpi"><span>PIS</span><strong>R$ <?= number_format((float)$documentTotals['total_pis'],2,',','.') ?></strong></div><div class="kpi"><span>COFINS</span><strong>R$ <?= number_format((float)$documentTotals['total_cofins'],2,',','.') ?></strong></div><div class="kpi"><span>CBS</span><strong>R$ <?= number_format((float)($documentTotals['total_cbs']??0),2,',','.') ?></strong></div><div class="kpi"><span>IBS UF</span><strong>R$ <?= number_format((float)($documentTotals['total_ibs_uf']??0),2,',','.') ?></strong></div><div class="kpi"><span>IBS Municipal</span><strong>R$ <?= number_format((float)($documentTotals['total_ibs_mun']??0),2,',','.') ?></strong></div><div class="kpi tax-total"><span>Tributação total</span><strong>R$ <?= number_format((float)($documentTotals['total_tributacao']??0),2,',','.') ?></strong></div></div>
  <div class="note" style="margin-bottom:14px">Os totais fiscais consideram somente documentos autorizados ou importados. Documentos cancelados, rejeitados, inutilizados e pré-notas continuam disponíveis na pesquisa, mas não compõem os totais.</div>
  <div class="tax-grid" style="margin-bottom:14px"><section class="group-card"><div class="group-head"><h3>Totais por CFOP</h3><span><?= count($documentTotals['cfop']) ?> grupo(s)</span></div><?php if(!$documentTotals['cfop']): ?><div class="group-empty">Nenhum CFOP encontrado nos filtros.</div><?php else: ?><div class="table-wrap"><table class="table compact"><thead><tr><th>CFOP</th><th class="right">Documentos</th><th class="right">Itens</th><th class="right">FCP-ST</th><th class="right">Total</th></tr></thead><tbody><?php foreach($documentTotals['cfop'] as $row): ?><tr><td><strong><?= accountant_e((string)$row['code']) ?></strong></td><td class="right"><?= (int)$row['documents_count'] ?></td><td class="right"><?= (int)$row['items_count'] ?></td><td class="right">R$ <?= number_format((float)($row['fcp_st_value']??0),2,',','.') ?></td><td class="right"><strong>R$ <?= number_format((float)$row['total_value'],2,',','.') ?></strong></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section><section class="group-card"><div class="group-head"><h3>CST/CSOSN de ICMS</h3><span><?= count($documentTotals['icms']) ?> grupo(s)</span></div><?php if(!$documentTotals['icms']): ?><div class="group-empty">Nenhum CST de ICMS encontrado.</div><?php else: ?><div class="table-wrap"><table class="table compact"><thead><tr><th>CST/CSOSN</th><th class="right">Itens</th><th class="right">Total</th><th class="right">Base</th><th class="right">ICMS</th></tr></thead><tbody><?php foreach($documentTotals['icms'] as $row): ?><tr><td><strong><?= accountant_e((string)$row['code']) ?></strong></td><td class="right"><?= (int)$row['items_count'] ?></td><td class="right">R$ <?= number_format((float)$row['total_value'],2,',','.') ?></td><td class="right">R$ <?= number_format((float)$row['base_calc'],2,',','.') ?></td><td class="right"><strong>R$ <?= number_format((float)$row['tax_amount'],2,',','.') ?></strong></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section><section class="group-card"><div class="group-head"><h3>CST de PIS</h3><span><?= count($documentTotals['pis']) ?> grupo(s)</span></div><?php if(!$documentTotals['pis']): ?><div class="group-empty">Nenhum CST de PIS encontrado.</div><?php else: ?><div class="table-wrap"><table class="table compact"><thead><tr><th>CST</th><th class="right">Itens</th><th class="right">Total</th><th class="right">Base</th><th class="right">PIS</th></tr></thead><tbody><?php foreach($documentTotals['pis'] as $row): ?><tr><td><strong><?= accountant_e((string)$row['code']) ?></strong></td><td class="right"><?= (int)$row['items_count'] ?></td><td class="right">R$ <?= number_format((float)$row['total_value'],2,',','.') ?></td><td class="right">R$ <?= number_format((float)$row['base_calc'],2,',','.') ?></td><td class="right"><strong>R$ <?= number_format((float)$row['tax_amount'],2,',','.') ?></strong></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section><section class="group-card"><div class="group-head"><h3>CST de COFINS</h3><span><?= count($documentTotals['cofins']) ?> grupo(s)</span></div><?php if(!$documentTotals['cofins']): ?><div class="group-empty">Nenhum CST de COFINS encontrado.</div><?php else: ?><div class="table-wrap"><table class="table compact"><thead><tr><th>CST</th><th class="right">Itens</th><th class="right">Total</th><th class="right">Base</th><th class="right">COFINS</th></tr></thead><tbody><?php foreach($documentTotals['cofins'] as $row): ?><tr><td><strong><?= accountant_e((string)$row['code']) ?></strong></td><td class="right"><?= (int)$row['items_count'] ?></td><td class="right">R$ <?= number_format((float)$row['total_value'],2,',','.') ?></td><td class="right">R$ <?= number_format((float)$row['base_calc'],2,',','.') ?></td><td class="right"><strong>R$ <?= number_format((float)$row['tax_amount'],2,',','.') ?></strong></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section></div>
  <section class="card"><div class="results-head"><div><h2>Documentos fiscais</h2><div class="muted">Página <?= (int)$documentResult['page'] ?> de <?= (int)$documentResult['pages'] ?> · <?= (int)$documentResult['total'] ?> registro(s) · <?= accountant_e(accounting_document_movement_label($movement)) ?></div></div><div style="display:flex;gap:8px;flex-wrap:wrap"><a class="btn secondary" href="?company=<?= $selected ?>&view=reports" title="Relação de documentos, CFOP e forma de pagamento e NFS-e no mesmo modelo do sistema">Relatórios fiscais (modelo do sistema)</a><a class="btn secondary" target="_blank" href="<?= accountant_e($documentPdfUrl) ?>">PDF desta pesquisa</a><a class="btn secondary" target="_blank" href="<?= accountant_e($documentPrintUrl) ?>">Imprimir esta pesquisa</a><a class="btn secondary" href="<?= accountant_e($documentXmlAllUrl) ?>" title="Baixar todos os XMLs encontrados pelos filtros atuais">Baixar todos os XMLs</a></div></div><div class="table-wrap"><table class="table"><thead><tr><th>Data</th><th>Movimento</th><th>Tipo</th><th>Número</th><th>Série</th><th>Participante</th><th>Status</th><th>Chave de acesso</th><th class="right">Total</th><th>Ação</th></tr></thead><tbody><?php if(!$docs): ?><tr><td colspan="10" class="empty">Nenhum documento fiscal encontrado com os filtros informados.</td></tr><?php endif; ?><?php foreach($docs as $doc): $dt=(string)($doc['issue_datetime'] ?? $doc['created_at'] ?? ''); $docStatus=strtoupper((string)($doc['status'] ?? '')); $docDirection=strtoupper((string)($doc['direction'] ?? '')); $docMovement=!empty($doc['_is_devolution'])?('Devolução '.($docDirection==='ENTRADA'?'de entrada':'de saída')):($docDirection==='ENTRADA'?'Entrada':'Saída'); ?><tr><td><?= $dt!==''?date('d/m/Y H:i',strtotime($dt)):'' ?></td><td><strong><?= accountant_e($docMovement) ?></strong></td><td><?= (string)$doc['model']==='55'?'NF-e':'NFC-e' ?></td><td><strong><?= accountant_e((string)$doc['number']) ?></strong></td><td><?= accountant_e((string)$doc['series']) ?></td><td><?= accountant_e((string)($doc['recipient_name'] ?: 'CONSUMIDOR FINAL')) ?><br><small><?= accountant_e((string)$doc['recipient_document']) ?></small></td><td><span class="status-badge <?= accountant_e($statusClass($docStatus)) ?>"><?= accountant_e($docStatus) ?></span></td><td><span class="key"><?= accountant_e((string)$doc['access_key']) ?></span></td><td class="right"><strong>R$ <?= number_format((float)$doc['total_document'],2,',','.') ?></strong></td><td><div style="display:flex;gap:6px;flex-wrap:wrap"><a class="btn secondary" href="documento.php?company=<?= $selected ?>&id=<?= (int)$doc['id'] ?><?= (($doc['_source'] ?? '')==='XML_ENTRADA')?'&source=xml':'' ?>">Detalhes</a><a class="btn secondary" href="xml_download.php?company=<?= $selected ?>&mode=single&id=<?= (int)$doc['id'] ?>&source=<?= (($doc['_source'] ?? '')==='XML_ENTRADA')?'xml':'document' ?>" title="Baixar o XML desta nota">Baixar XML</a></div></td></tr><?php endforeach; ?></tbody></table></div><?php if((int)$documentResult['pages'] > 1): $current=(int)$documentResult['page']; $pages=(int)$documentResult['pages']; ?><nav class="pagination" aria-label="Paginação"><?php if($current>1): ?><a href="<?= accountant_e($documentUrl(['page'=>$current-1])) ?>">‹</a><?php endif; ?><?php for($p=max(1,$current-2);$p<=min($pages,$current+2);$p++): ?><?php if($p===$current): ?><span class="active"><?= $p ?></span><?php else: ?><a href="<?= accountant_e($documentUrl(['page'=>$p])) ?>"><?= $p ?></a><?php endif; ?><?php endfor; ?><?php if($current<$pages): ?><a href="<?= accountant_e($documentUrl(['page'=>$current+1])) ?>">›</a><?php endif; ?></nav><?php endif; ?></section>


<?php elseif($view==='reports'): ?>
  <section class="card"><h2>Relatórios fiscais</h2><p class="muted">Os mesmos relatórios emitidos pela empresa em Relatórios fiscais &gt; Documentos fiscais e enviados nos fechamentos: mesmos cálculos, colunas e totais. Somente documentos de saída.</p>
    <form method="get" action="relatorio_fiscal.php" target="_blank" class="filters reports-filters"><input type="hidden" name="company" value="<?= $selected ?>">
      <div style="grid-column:span 2"><label>Relatório</label><select name="relatorio" id="rf-relatorio"><option value="documentos">Relação de documentos fiscais</option><option value="cfop">Documentos agrupados por CFOP</option><option value="cfop_pagamento">CFOP e forma de pagamento</option><option value="nfse">Relação de NFS-e (serviços)</option></select></div>
      <div><label>Data inicial</label><input type="date" name="ini" value="<?= accountant_e($ini) ?>" required></div>
      <div><label>Data final</label><input type="date" name="fim" value="<?= accountant_e($fim) ?>" required></div>
      <div id="rf-tipo"><label>Tipo</label><select name="tipo"><option value="">NF-e e NFC-e</option><option value="65">NFC-e</option><option value="55">NF-e</option></select></div>
      <div><label>Série</label><select name="serie"><option value="">Todas as séries</option><?php foreach($reportSeries as $sv=>$suffix): ?><option value="<?= accountant_e((string)$sv) ?>">Série <?= accountant_e((string)$sv . $suffix) ?></option><?php endforeach; ?></select></div>
      <div id="rf-situacao"><label>Situação</label><select name="situacao"><option value="">Autorizadas e canceladas</option><option value="AUTORIZADA">Somente autorizadas</option><option value="CANCELADA">Somente canceladas</option></select></div>
      <div><label>Destino</label><select name="destino"><?php foreach(fiscal_doc_report_destino_options() as $dv=>$dl): ?><option value="<?= accountant_e($dv) ?>"><?= accountant_e($dl) ?></option><?php endforeach; ?></select></div>
      <div><label>UF destino</label><select name="uf"><option value="">Todas</option><?php foreach($reportUfs as $uv): ?><option value="<?= accountant_e($uv) ?>"><?= accountant_e($uv) ?></option><?php endforeach; ?></select></div>
      <div style="display:flex;align-items:flex-end"><button class="btn" type="submit">Gerar PDF</button></div>
    </form>
    <div class="note" style="margin-top:12px">Os relatórios por CFOP consideram somente documentos autorizados (como no sistema). O PDF abre em uma nova aba, pronto para imprimir ou salvar.</div>
  </section>
  <script>(function(){var r=document.getElementById('rf-relatorio'),t=document.getElementById('rf-tipo'),s=document.getElementById('rf-situacao');function sync(){var v=r.value;if(t)t.style.display=v==='nfse'?'none':'';if(s)s.style.display=(v==='documentos'||v==='nfse')?'':'none';}r.addEventListener('change',sync);sync();})();</script>

<?php elseif($view==='inventory'): ?>
<?php if($selected>0) { try { inventory_ui_render(['pdo'=>$pdo,'company'=>$selected,'base'=>'index.php?company='.$selected.'&view=inventory','hidden'=>['csrf'=>accountant_csrf(),'company'=>$selected],'pdf'=>static fn(int $id, bool $download): string => 'index.php?company='.$selected.'&view=inventory&pdf='.$id.($download?'&download=1':''),'query'=>$ivQuery,'post'=>$ivPost,'other_side'=>'pela empresa no Nexa Próspero']); } catch (Throwable $e) { echo '<div class="msg err">'.accountant_e($e->getMessage()).'</div>'; } } ?>

<?php elseif($view==='catalog'): ?>
<?php if($pcFilters!==null) acc_pc_screen(['pdo'=>$pdo,'company'=>$selected,'cols'=>$pcCols,'filters'=>$pcFilters,'result'=>$pcResult,'jobs'=>$pcJobs,'csrf'=>accountant_csrf()]); ?>

<?php elseif($view==='products'): ?>
  <section class="card"><h2>Pesquisar produtos movimentados nos documentos fiscais</h2><p class="muted">A pesquisa considera somente NF-e e NFC-e autorizadas ou importadas no período. Use os códigos tributários para identificar produtos monofásicos, tributados, isentos ou sujeitos a tratamentos específicos.</p><form method="get" class="filters product-filters"><input type="hidden" name="company" value="<?= $selected ?>"><input type="hidden" name="view" value="products"><div><label>Data inicial</label><input type="date" name="ini" value="<?= accountant_e($ini) ?>"></div><div><label>Data final</label><input type="date" name="fim" value="<?= accountant_e($fim) ?>"></div><div><label>Documento</label><select name="model"><option value="">NF-e e NFC-e</option><option value="55" <?= $model==='55'?'selected':'' ?>>NF-e</option><option value="65" <?= $model==='65'?'selected':'' ?>>NFC-e</option></select></div><div><label>Movimento</label><select name="direction"><option value="">Entradas e saídas</option><option value="SAIDA" <?= $productFilters['direction']==='SAIDA'?'selected':'' ?>>Saída</option><option value="ENTRADA" <?= $productFilters['direction']==='ENTRADA'?'selected':'' ?>>Entrada</option></select></div><div style="grid-column:span 2"><label>Produto</label><input name="product_q" value="<?= accountant_e($productFilters['q']) ?>" placeholder="Código, código do fornecedor, EAN ou nome do produto"></div><div><label>NCM</label><input name="ncm" value="<?= accountant_e($productFilters['ncm']) ?>" maxlength="8" inputmode="numeric"></div><div><label>CEST</label><input name="cest" value="<?= accountant_e($productFilters['cest']) ?>" maxlength="12" inputmode="numeric"></div><div><label>CFOP</label><input name="cfop" value="<?= accountant_e($productFilters['cfop']) ?>" maxlength="4" inputmode="numeric"></div><div><label>CST/CSOSN ICMS</label><select name="icms_cst"><option value="">Todos</option><?php foreach($productOptions['icms'] as $opt): ?><option value="<?= accountant_e($opt) ?>" <?= $productFilters['icms_cst']===$opt?'selected':'' ?>><?= accountant_e($opt) ?></option><?php endforeach; ?></select></div><div><label>CST PIS</label><select name="pis_cst"><option value="">Todos</option><?php foreach($productOptions['pis'] as $opt): ?><option value="<?= accountant_e($opt) ?>" <?= $productFilters['pis_cst']===$opt?'selected':'' ?>><?= accountant_e($opt) ?></option><?php endforeach; ?></select></div><div><label>CST COFINS</label><select name="cofins_cst"><option value="">Todos</option><?php foreach($productOptions['cofins'] as $opt): ?><option value="<?= accountant_e($opt) ?>" <?= $productFilters['cofins_cst']===$opt?'selected':'' ?>><?= accountant_e($opt) ?></option><?php endforeach; ?></select></div><div><label>CST IBS/CBS</label><select name="ibscbs_cst"><option value="">Todos</option><?php foreach($productOptions['ibscbs'] as $opt): ?><option value="<?= accountant_e($opt) ?>" <?= $productFilters['ibscbs_cst']===$opt?'selected':'' ?>><?= accountant_e($opt) ?></option><?php endforeach; ?></select></div><div class="filter-actions"><button class="btn" type="submit">Pesquisar</button><a class="btn secondary" href="?company=<?= $selected ?>&view=products">Limpar filtros</a></div></form></section>
  <div class="kpis product-kpis"><div class="kpi"><span>Linhas encontradas</span><strong><?= (int)$productTotals['items_count'] ?></strong></div><div class="kpi"><span>Produtos distintos</span><strong><?= (int)$productTotals['products_count'] ?></strong></div><div class="kpi"><span>Quantidade total</span><strong><?= number_format((float)$productTotals['quantity_total'],4,',','.') ?></strong></div><div class="kpi"><span>Total dos produtos</span><strong>R$ <?= number_format((float)$productTotals['total_value'],2,',','.') ?></strong></div><div class="kpi"><span>PIS + COFINS</span><strong>R$ <?= number_format(((float)$productTotals['total_pis']+(float)$productTotals['total_cofins']),2,',','.') ?></strong></div></div>
  <section class="card"><div class="results-head"><div><h2>Produtos movimentados</h2><div class="muted">Página <?= (int)$productResult['page'] ?> de <?= (int)$productResult['pages'] ?> · <?= (int)$productResult['total'] ?> registro(s)</div></div><div style="display:flex;gap:8px;flex-wrap:wrap"><a class="btn secondary" href="<?= accountant_e($productExportUrl) ?>">Exportar CSV completo</a><button class="btn secondary" type="button" onclick="window.print()">Imprimir página</button></div></div><div class="table-wrap"><table class="table product-table"><thead><tr><th>Data/documento</th><th>Código</th><th>NCM</th><th>CEST</th><th>Produto</th><th>CFOP</th><th>CST ICMS</th><th>CST PIS</th><th>CST COFINS</th><th>CST IBS/CBS</th><th class="right">Quantidade</th><th class="right">Valor unit.</th><th class="right">Total</th></tr></thead><tbody><?php if(!$productRows): ?><tr><td colspan="13" class="empty">Nenhum produto encontrado com os filtros informados.</td></tr><?php endif; ?><?php foreach($productRows as $row): $dt=(string)($row['issue_datetime']??$row['created_at']??''); ?><tr><td><?= $dt!==''?date('d/m/Y',strtotime($dt)):'' ?><br><small><?= (string)$row['model']==='55'?'NF-e':'NFC-e' ?> <?= accountant_e((string)$row['series']) ?>/<?= accountant_e((string)$row['number']) ?> · <?= strtoupper((string)$row['direction'])==='ENTRADA'?'Entrada':'Saída' ?></small></td><td><strong><?= accountant_e((string)($row['product_code']?:$row['supplier_product_code'])) ?></strong><br><small><?= accountant_e((string)$row['ean']) ?></small></td><td><?= accountant_e((string)$row['ncm']) ?></td><td><?= accountant_e((string)$row['cest']) ?></td><td><strong><?= accountant_e((string)$row['description']) ?></strong><br><small><?= accountant_e((string)$row['unidade']) ?></small></td><td><?= accountant_e((string)$row['cfop']) ?></td><td><?= accountant_e((string)$row['icms_cst']) ?></td><td><?= accountant_e((string)$row['pis_cst']) ?></td><td><?= accountant_e((string)$row['cofins_cst']) ?></td><td><?= accountant_e((string)$row['ibscbs_cst']) ?><?php if((string)$row['ibscbs_class']!==''): ?><br><small><?= accountant_e((string)$row['ibscbs_class']) ?></small><?php endif; ?></td><td class="right"><?= number_format((float)$row['quantity'],4,',','.') ?></td><td class="right">R$ <?= number_format((float)$row['unit_value'],4,',','.') ?></td><td class="right"><strong>R$ <?= number_format((float)$row['line_total'],2,',','.') ?></strong></td></tr><?php endforeach; ?></tbody><tfoot><tr><th colspan="10">Totais da pesquisa</th><th class="right"><?= number_format((float)$productTotals['quantity_total'],4,',','.') ?></th><th></th><th class="right">R$ <?= number_format((float)$productTotals['total_value'],2,',','.') ?></th></tr></tfoot></table></div><?php if((int)$productResult['pages']>1): $current=(int)$productResult['page'];$pages=(int)$productResult['pages']; ?><nav class="pagination" aria-label="Paginação dos produtos"><?php if($current>1): ?><a href="<?= accountant_e($productUrl(['product_page'=>$current-1])) ?>">‹</a><?php endif; ?><?php for($p=max(1,$current-2);$p<=min($pages,$current+2);$p++): ?><?php if($p===$current): ?><span class="active"><?= $p ?></span><?php else: ?><a href="<?= accountant_e($productUrl(['product_page'=>$p])) ?>"><?= $p ?></a><?php endif; ?><?php endfor; ?><?php if($current<$pages): ?><a href="<?= accountant_e($productUrl(['product_page'=>$current+1])) ?>">›</a><?php endif; ?></nav><?php endif; ?></section>

<?php elseif($view==='settings'): ?>
  <section class="card"><h2>Alterar minha senha</h2><div class="settings"><div><p class="muted">A alteração vale para todas as empresas vinculadas ao seu usuário.</p><div class="note">Use uma senha exclusiva, com pelo menos oito caracteres.</div></div><form method="post" action="?view=settings"><input type="hidden" name="csrf" value="<?= accountant_e(accountant_csrf()) ?>"><input type="hidden" name="action" value="password"><label>Senha atual</label><input type="password" name="current_password" required><label>Nova senha</label><input type="password" name="new_password" minlength="8" required><label>Confirmar nova senha</label><input type="password" name="confirm_password" minlength="8" required><button class="btn" type="submit">Alterar senha</button></form></div></section>

<?php else: ?>
  <div class="kpis" style="grid-template-columns:repeat(3,minmax(0,1fr))"><div class="kpi"><span>Empresas vinculadas</span><strong><?= count($companies) ?></strong></div><div class="kpi"><span>Fechamentos disponíveis</span><strong><?= count($closures) ?></strong></div><div class="kpi"><span>Último período</span><strong><?= $closures?date('d/m/Y',strtotime((string)$closures[0]['period_end'])):'—' ?></strong></div></div><section class="card"><h2>Fechamentos publicados</h2><?php if(!$closures): ?><div class="empty">A empresa ainda não publicou nenhum fechamento para a contabilidade.</div><?php endif; ?><?php foreach($closures as $closure): $closureId=(int)$closure['id']; ?><article class="closure"><div class="closure-head"><div><span class="badge">Disponível</span><h3><?= date('d/m/Y',strtotime((string)$closure['period_start'])) ?> a <?= date('d/m/Y',strtotime((string)$closure['period_end'])) ?></h3><p><?= accountant_e(accounting_model_label((string)$closure['document_model'])) ?> · Série <?= accountant_e((string)$closure['series']!==''?(string)$closure['series']:'todas') ?> · <?= (int)$closure['documents_count'] ?> documento(s)</p></div><div><strong>R$ <?= number_format((float)$closure['documents_total'],2,',','.') ?></strong></div></div><?php if(!empty($closure['notes'])): ?><div class="note"><?= nl2br(accountant_e((string)$closure['notes'])) ?></div><?php endif; ?><div class="files"><?php foreach(($filesByClosure[$closureId] ?? []) as $file): ?><a class="file <?= (string)$file['file_type']==='PACOTE'?'primary':'' ?>" href="download.php?id=<?= (int)$file['id'] ?>"><strong><?= accountant_e((string)$file['display_name']) ?></strong><span><?= accountant_e((string)$file['file_name']) ?> · <?= accountant_e(accounting_human_size((int)$file['file_size'])) ?></span></a><?php endforeach; ?></div></article><?php endforeach; ?></section>
<?php endif; ?>
</main>
<?php contador_shell_close(); ?>
</body>
</html>
