<?php
declare(strict_types=1);
// Central do Contador: os MESMOS relatórios de Relatórios fiscais > Documentos fiscais (e do fechamento contábil),
// gerados em PDF com os mesmos cálculos (fiscal_doc_report_build / fiscal_nfse_report_build) e o mesmo leiaute.
require __DIR__ . '/_bootstrap.php';
require_once dirname(__DIR__) . '/config/fiscal_document_reports.php';
require_once dirname(__DIR__) . '/config/fiscal_pdf_reports.php';

$accountantId = accountant_require_login();
$companyId = (int)($_GET['company'] ?? $_SESSION['accountant_company_id'] ?? 0);
$allowed = [];
foreach (accounting_linked_companies($pdo, $accountantId) as $linkedCompany) $allowed[(int)$linkedCompany['id']] = $linkedCompany;
if ($companyId <= 0 || !isset($allowed[$companyId])) {
  http_response_code(403);
  exit('Você não possui acesso a esta empresa.');
}
$_SESSION['accountant_company_id'] = $companyId;

$ini = accounting_validate_date((string)($_GET['ini'] ?? date('Y-m-01')), date('Y-m-01'));
$fim = accounting_validate_date((string)($_GET['fim'] ?? date('Y-m-d')), date('Y-m-d'));
if ($ini > $fim) [$ini, $fim] = [$fim, $ini];
$report = (string)($_GET['relatorio'] ?? 'documentos');
if (!in_array($report, ['documentos', 'cfop', 'cfop_pagamento', 'nfse'], true)) $report = 'documentos';
$model = (string)($_GET['tipo'] ?? '');
if (!in_array($model, ['', '55', '65'], true)) $model = '';
$series = trim((string)($_GET['serie'] ?? ''));
$opts = [
  // Como na tela: os relatórios por CFOP só consideram documentos autorizados.
  'status' => in_array($report, ['documentos', 'nfse'], true) ? (string)($_GET['situacao'] ?? '') : 'AUTORIZADA',
  'destino' => (string)($_GET['destino'] ?? ''),
  'uf' => (string)($_GET['uf'] ?? ''),
];

try {
  $period = str_replace('-', '', $ini) . '_' . str_replace('-', '', $fim);
  if ($report === 'nfse') {
    $data = fiscal_nfse_report_build($pdo, $companyId, $ini, $fim, $series, $opts);
    $pdf = fiscal_pdf_nfse($data);
    $name = 'RELACAO_NFSE_' . $period . '.pdf';
  } else {
    $data = fiscal_doc_report_build($pdo, $companyId, $ini, $fim, $model, $series, $opts);
    if ($report === 'cfop') { $pdf = fiscal_pdf_cfop($data); $name = 'DOCUMENTOS_CFOP_' . $period . '.pdf'; }
    elseif ($report === 'cfop_pagamento') { $pdf = fiscal_pdf_cfop_payment($data); $name = 'CFOP_PAGAMENTO_' . $period . '.pdf'; }
    else { $pdf = fiscal_pdf_documents($data); $name = 'RELACAO_DOCUMENTOS_' . $period . '.pdf'; }
  }
} catch (Throwable $e) {
  http_response_code(500);
  exit(accountant_e($e->getMessage()));
}
while (ob_get_level() > 0) @ob_end_clean();
header('Content-Type: application/pdf');
header('Content-Disposition: inline; filename="' . $name . '"');
header('Content-Length: ' . strlen($pdf));
header('Cache-Control: private, no-store, max-age=0');
echo $pdf;
