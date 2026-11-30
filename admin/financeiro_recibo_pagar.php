<?php
declare(strict_types=1);

/**
 * Recibo de pagamento (Contas a Pagar) em meia folha A4, para o favorecido assinar.
 * ?ids=12,13 = baixas (finance_settlements PAGAR). Um recibo por favorecido.
 * &vias=2 = duas vias (empresa + favorecido) na mesma folha. &auto=1 = abre a impressão.
 * Somente leitura; tudo filtrado pela empresa.
 */

require __DIR__ . '/_bootstrap.php';
require __DIR__ . '/_chrome.php';
require __DIR__ . '/_finance.php';
require_once __DIR__ . '/../config/finance_payable_receipt.php';

$cid = function_exists('finance_operational_company_id') ? finance_operational_company_id($pdo) : (int)COMPANY_ID;
$crossContext = function_exists('finance_multi_company_cross_context') && finance_multi_company_cross_context($pdo);
$ids = fpr_ids_from_string((string)($_GET['ids'] ?? ''));
$vias = (int)($_GET['vias'] ?? 1) === 2 ? 2 : 1;
$auto = !empty($_GET['auto']);
$backHref = 'financeiro_contas_pagar.php';
$back = (int)($_GET['back'] ?? 0);
if ($back > 0) $backHref .= '?edit=' . $back;
$url = static function (string $u) use ($crossContext): string {
  return ($crossContext && function_exists('multi_company_context_url')) ? multi_company_context_url($u) : $u;
};

$receipts = [];
$loadError = '';
try {
  $receipts = $ids ? fpr_load($pdo, $cid, $ids) : [];
} catch (Throwable $e) {
  $loadError = $e->getMessage();
  error_log('[NEXA RECIBO PAGAR] empresa=' . $cid . ' ' . $loadError);
}

if (!$receipts) {
  http_response_code(404);
  finance_admin_start('Recibo de pagamento', 'fin_pagar');
  finance_page_header('Recibo de pagamento', 'A baixa foi registrada, mas o recibo não pôde ser montado.');
  echo '<div class="msg err">' . ($loadError !== '' ? 'Falha ao montar o recibo: ' . fpr_h($loadError) : 'Baixa não encontrada, estornada ou de outra empresa.') . ' A baixa não é desfeita por isso.</div>';
  echo '<div style="margin-top:12px"><a class="btn btn-primary" href="' . fpr_h($url($backHref)) . '">Voltar ao Contas a Pagar</a></div>';
  finance_admin_end();
  exit;
}

$company = fpr_company($pdo, $cid);
$companyLine = trim(implode(' · ', array_filter([
  $company['doc'] !== '' ? 'CNPJ/CPF ' . fpr_doc_format($company['doc']) : '',
  $company['address'],
  trim($company['city'] . ($company['uf'] !== '' ? '/' . $company['uf'] : ''), '/'),
  $company['phone'],
])));
$city = $company['city'] !== '' ? $company['city'] . ', ' : '';

$render = static function (array $r, string $via) use ($company, $companyLine, $city): void {
  $total = (float)$r['total'];
  ?>
  <section class="rcp">
    <header class="rcp-head">
      <div class="rcp-company">
        <strong><?= fpr_h($company['name'] !== '' ? $company['name'] : 'Empresa') ?></strong>
        <?php if ($company['trade'] !== '' && $company['trade'] !== $company['name']): ?><small><?= fpr_h($company['trade']) ?></small><?php endif; ?>
        <?php if ($companyLine !== ''): ?><small><?= fpr_h($companyLine) ?></small><?php endif; ?>
      </div>
      <div class="rcp-title">
        <h2>RECIBO</h2>
        <small>Nº <?= fpr_h($r['number']) ?><?= $via !== '' ? ' · ' . fpr_h($via) : '' ?></small>
        <div class="rcp-value">R$ <?= fpr_money($total) ?></div>
      </div>
    </header>

    <p class="rcp-text">
      Recebi(emos) de <b><?= fpr_h($company['name'] !== '' ? $company['name'] : 'a empresa') ?></b><?= $company['doc'] !== '' ? ', CNPJ/CPF ' . fpr_h(fpr_doc_format($company['doc'])) : '' ?>,
      a importância de <b>R$ <?= fpr_money($total) ?></b> (<?= fpr_h(fpr_extenso($total)) ?>),
      referente ao pagamento do(s) título(s) abaixo, pelo que firmo(amos) o presente recibo.
    </p>

    <table class="rcp-table">
      <thead><tr><th>Título</th><th>Descrição</th><th>Doc.</th><th>Parc.</th><th>Venc.</th><th class="n">Valor pago</th></tr></thead>
      <tbody>
      <?php foreach ($r['rows'] as $row):
        $extras = [];
        if ((float)$row['fine_amount'] > 0) $extras[] = 'multa ' . fpr_money($row['fine_amount']);
        if ((float)$row['interest_amount'] > 0) $extras[] = 'juros ' . fpr_money($row['interest_amount']);
        if ((float)$row['discount_amount'] > 0) $extras[] = 'desc. ' . fpr_money($row['discount_amount']);
      ?>
        <tr>
          <td>#<?= (int)$row['title_id'] ?></td>
          <td><?= fpr_h($row['description'] ?? '') ?><?php if ($extras): ?><small> (<?= fpr_h(implode(', ', $extras)) ?>)</small><?php endif; ?></td>
          <td><?= fpr_h($row['document_number'] ?? '') ?></td>
          <td><?= fpr_h($row['installment'] ?? '') ?></td>
          <td><?= !empty($row['due_date']) ? fpr_h(date('d/m/Y', strtotime((string)$row['due_date']))) : '' ?></td>
          <td class="n">R$ <?= fpr_money($row['paid']) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>

    <div class="rcp-info">
      <span><b>Forma de pagamento:</b> <?= fpr_h(implode(' · ', array_map(static fn($k, $v) => $k . ' R$ ' . fpr_money($v), array_keys($r['payments']), $r['payments']))) ?></span>
      <?php if ($r['notes']): ?><span><b>Obs.:</b> <?= fpr_h(implode(' / ', $r['notes'])) ?></span><?php endif; ?>
    </div>

    <div class="rcp-foot">
      <div class="rcp-date"><?= fpr_h($city . fpr_date_long((string)$r['date'])) ?>.</div>
      <div class="rcp-sign">
        <div class="rcp-line"></div>
        <span class="rcp-sign-label">Assinatura do favorecido</span>
        <strong><?= fpr_h($r['person']['name'] !== '' ? $r['person']['name'] : 'Favorecido') ?></strong>
        <small><?= $r['person']['doc'] !== '' ? 'CPF/CNPJ ' . fpr_h($r['person']['doc']) : 'CPF/CNPJ: ______________________' ?></small>
      </div>
    </div>
  </section>
  <?php
};

// Meias folhas na ordem de impressão (2 por folha A4).
$halves = [];
foreach ($receipts as $r) {
  if ($vias === 2) { $halves[] = [$r, '1ª via — Empresa']; $halves[] = [$r, '2ª via — Favorecido']; }
  else $halves[] = [$r, ''];
}
$idsParam = implode(',', $ids);
$base = 'financeiro_recibo_pagar.php?ids=' . rawurlencode($idsParam) . ($back > 0 ? '&back=' . $back : '');

finance_admin_start('Recibo de pagamento', 'fin_pagar');
finance_page_header('Recibo de pagamento', count($receipts) > 1 ? count($receipts) . ' recibos (um por favorecido). Imprima e colha a assinatura.' : 'Imprima e colha a assinatura do favorecido.', [
  ['href' => $url($backHref), 'label' => 'Voltar ao Contas a Pagar', 'class' => 'btn'],
]);
?>
<style>
.rcp-toolbar{display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-bottom:12px}.rcp-toolbar .btn.active{background:#0B1F5B;color:#fff;border-color:#0B1F5B}
.rcp-stage{background:#eef2f7;border:1px solid #dbe4f0;border-radius:18px;padding:16px;overflow:auto}
.rcp-sheet{box-shadow:0 12px 35px rgba(15,23,42,.12);margin:0 auto 16px}
@media print{@page{size:A4 portrait;margin:0}body *{visibility:hidden!important}#rcpStage,#rcpStage *{visibility:visible!important}#rcpStage{position:absolute;left:0;top:0;padding:0;border:0;border-radius:0;background:#fff;overflow:visible}#rcpStage .rcp-sheet{box-shadow:none;margin:0;page-break-after:always;break-after:page}}
</style>
<style id="rcpCss">
.rcp-sheet{width:210mm;max-width:100%;background:#fff}
.rcp-half{height:148mm;box-sizing:border-box;padding:11mm 13mm 9mm;overflow:hidden}
.rcp-half+.rcp-half{border-top:1px dashed #94a3b8}
.rcp{font-family:Arial,Helvetica,sans-serif;color:#111827;font-size:11px;height:100%;display:flex;flex-direction:column;box-sizing:border-box}
.rcp-head{display:flex;justify-content:space-between;gap:14px;border-bottom:2px solid #0B1F5B;padding-bottom:6px}
.rcp-company strong{display:block;font-size:14px}.rcp-company small{display:block;color:#475569;font-size:9.5px;margin-top:2px}
.rcp-title{text-align:right;white-space:nowrap}.rcp-title h2{margin:0;font-size:20px;letter-spacing:.12em;color:#0B1F5B}.rcp-title small{display:block;color:#475569;font-size:9.5px}
.rcp-value{margin-top:4px;border:2px solid #0B1F5B;border-radius:6px;padding:4px 10px;font-size:15px;font-weight:900}
.rcp-text{margin:9px 0 7px;line-height:1.55;font-size:11.5px;text-align:justify}
.rcp .rcp-table{min-width:0!important;width:100%!important;table-layout:fixed;border-collapse:collapse;background:#fff}
.rcp .rcp-table th,.rcp .rcp-table td{font-size:10px!important;padding:3px 5px!important;white-space:normal!important;line-height:1.3;text-align:left;vertical-align:top;border:1px solid #e2e8f0}
.rcp .rcp-table th{font-size:8.5px!important;background:#f1f5f9;border-color:#cbd5e1;text-transform:uppercase}
.rcp .rcp-table th:nth-child(1){width:13mm}.rcp .rcp-table th:nth-child(3){width:20mm}.rcp .rcp-table th:nth-child(4){width:13mm}.rcp .rcp-table th:nth-child(5){width:20mm}.rcp .rcp-table th:nth-child(6){width:26mm}
.rcp .rcp-table .n{text-align:right!important;white-space:nowrap!important}.rcp-table small{color:#64748b}
.rcp-info{display:grid;gap:2px;margin-top:6px;font-size:10px}
.rcp-foot{margin-top:auto;display:flex;justify-content:space-between;align-items:flex-end;gap:20px;padding-top:16mm}
.rcp-date{font-size:11px;padding-bottom:9mm}.rcp-sign{width:58%;text-align:center}
.rcp-line{border-top:1px solid #111827;margin-bottom:2mm}
.rcp-sign .rcp-sign-label{display:block;color:#64748b;font-size:8.5px;margin-bottom:2.5mm}
.rcp-sign strong{display:block;font-size:11px;margin-bottom:1.5mm}.rcp-sign small{display:block;color:#475569;font-size:9.5px}
</style>
<div class="rcp-toolbar">
  <a class="btn <?= $vias === 1 ? 'active' : '' ?>" href="<?= fpr_h($url($base . '&vias=1')) ?>">1 via (meia folha)</a>
  <a class="btn <?= $vias === 2 ? 'active' : '' ?>" href="<?= fpr_h($url($base . '&vias=2')) ?>">2 vias na mesma folha</a>
  <button class="btn btn-primary" type="button" onclick="rcpPrint()">🖨 Imprimir</button>
  <span class="finance-muted">Na impressão: papel A4, retrato, margens "Nenhuma" ou "Padrão" e escala 100%.</span>
</div>
<div class="rcp-stage" id="rcpStage">
<?php foreach (array_chunk($halves, 2) as $pair): ?>
  <div class="rcp-sheet">
    <?php foreach ($pair as [$r, $via]): ?><div class="rcp-half"><?php $render($r, $via); ?></div><?php endforeach; ?>
  </div>
<?php endforeach; ?>
</div>
<script>
/* Imprime numa página separada (iframe) só com o recibo: sem o menu, o zoom e as margens do painel. */
function rcpPrint(){
  var old = document.getElementById('rcpPrintFrame'); if (old) old.remove();
  var f = document.createElement('iframe');
  f.id = 'rcpPrintFrame';
  f.setAttribute('aria-hidden', 'true');
  f.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0;visibility:hidden';
  document.body.appendChild(f);
  var css = document.getElementById('rcpCss').textContent;
  var html = '<!doctype html><html><head><meta charset="utf-8"><title>Recibo</title><style>' + css
    + '@page{size:A4 portrait;margin:0}html,body{margin:0;padding:0;background:#fff;zoom:1}'
    + '.rcp-sheet{width:210mm!important;max-width:none!important;height:296mm;overflow:hidden;page-break-after:always;break-after:page}'
    + '.rcp-sheet:last-child{page-break-after:auto;break-after:auto}'
    + '*{-webkit-print-color-adjust:exact;print-color-adjust:exact}</style></head><body>'
    + document.getElementById('rcpStage').innerHTML + '</body></html>';
  var d = f.contentWindow.document; d.open(); d.write(html); d.close();
  setTimeout(function(){ try { f.contentWindow.focus(); f.contentWindow.print(); } catch (e) { window.print(); } }, 250);
}
/* Ctrl+P também usa a página limpa. */
window.addEventListener('keydown', function(e){
  if ((e.ctrlKey || e.metaKey) && (e.key === 'p' || e.key === 'P')) { e.preventDefault(); rcpPrint(); }
});
<?php if ($auto): ?>window.addEventListener('load', function(){ setTimeout(rcpPrint, 350); });<?php endif; ?>
document.addEventListener('keydown', function(e){
  if (e.key === 'Escape') { e.preventDefault(); window.location.href = <?= json_encode($url($backHref), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>; }
});
</script>
<?php finance_admin_end(); ?>
