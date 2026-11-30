<?php
declare(strict_types=1);

require __DIR__ . '/_bootstrap.php';
require __DIR__ . '/_chrome.php';
require_once __DIR__ . '/../config/fiscal_module.php';
require_once __DIR__ . '/../config/cplus5_migration.php';

if (!in_array(auth_role(), ['company_admin', 'platform_admin'], true)) {
  http_response_code(403);
  exit('A migração do CPlus5 é restrita ao administrador da empresa.');
}
if (defined('MULTI_COMPANY_CONTEXT_VALID') && MULTI_COMPANY_CONTEXT_VALID === true && defined('MULTI_COMPANY_CONTEXT_ID') && (int)MULTI_COMPANY_CONTEXT_ID !== (int)COMPANY_ID) {
  http_response_code(403);
  exit('Volte para a empresa de entrada (sem F11) antes de migrar o CPlus5.');
}

$cid = (int)COMPANY_ID;
$userId = (int)(auth_user_id() ?? 0);
if (session_status() !== PHP_SESSION_ACTIVE) @session_start();
if (empty($_SESSION['mc5_csrf'])) $_SESSION['mc5_csrf'] = bin2hex(random_bytes(24));
$csrf = (string)$_SESSION['mc5_csrf'];
$schema = mc5_schema_ready($pdo);

// Kit de extração (roda no servidor da loja): pasta tools/migracao_cplus5 em .zip.
if (isset($_GET['kit'])) {
  $base = realpath(__DIR__ . '/../tools/migracao_cplus5');
  if (!$base || !class_exists('ZipArchive')) { http_response_code(500); exit('Kit indisponível no servidor.'); }
  $tmp = tempnam(sys_get_temp_dir(), 'mc5kit');
  $zip = new ZipArchive();
  $zip->open($tmp, ZipArchive::OVERWRITE);
  $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS));
  foreach ($it as $f) {
    if (!$f->isFile()) continue;
    $rel = substr($f->getPathname(), strlen($base) + 1);
    $zip->addFile($f->getPathname(), 'Migracao_CPlus5_Nexa/' . str_replace('\\', '/', $rel));
  }
  $zip->close();
  header('Content-Type: application/zip');
  header('Content-Disposition: attachment; filename="Kit_Migracao_CPlus5_Nexa.zip"');
  header('Content-Length: ' . filesize($tmp));
  readfile($tmp);
  @unlink($tmp);
  exit;
}

$isAjax = $_SERVER['REQUEST_METHOD'] === 'POST' && in_array((string)($_POST['action'] ?? ''), ['upload_chunk', 'run_step'], true);
if ($isAjax) {
  header('Content-Type: application/json; charset=utf-8');
  header('Cache-Control: no-store, private');
  try {
    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) throw new RuntimeException('Sessão expirada. Recarregue a página.');
    if (!$schema['ok']) throw new RuntimeException('Aplique antes a migração "Migração CPlus5 v1" no Atualizador do Banco.');
    @set_time_limit(120);
    $job = mc5_job_current($pdo, $cid, true, $userId);
    if ($_POST['action'] === 'upload_chunk') {
      $r = mc5_receive_chunk($pdo, $cid, $job, (string)($_POST['name'] ?? ''), (int)($_POST['index'] ?? -1), (int)($_POST['total'] ?? 0), (int)($_POST['size'] ?? 0), (array)($_FILES['chunk'] ?? []));
      echo json_encode(['ok' => true] + $r, JSON_UNESCAPED_UNICODE);
    } else {
      $step = (string)($_POST['step'] ?? '');
      $budget = (string)($_POST['speed'] ?? '') === 'normal' ? 6.0 : 3.0;
      $state = mc5_run_step($pdo, $cid, $job, $step, $budget, $userId);
      $state['messages'] = array_slice((array)($state['messages'] ?? []), -30);
      echo json_encode(['ok' => true, 'state' => $state], JSON_UNESCAPED_UNICODE);
    }
  } catch (Throwable $e) {
    http_response_code(422);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
  }
  exit;
}

$msg = '';
$err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  try {
    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) throw new RuntimeException('Sessão expirada. Recarregue a página.');
    if (!$schema['ok']) throw new RuntimeException('Aplique antes a migração "Migração CPlus5 v1" no Atualizador do Banco.');
    $job = mc5_job_current($pdo, $cid, true, $userId);
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'save_config') {
      $job['config'] = mc5_config_from_post($pdo, $cid, $job, $_POST);
      mc5_job_save($pdo, $cid, $job);
      $msg = 'Vínculos salvos.';
    } elseif ($action === 'save_scope') {
      $notes = mc5_scope_apply($job, $_POST);
      mc5_job_save($pdo, $cid, $job);
      $msg = trim('Escolha do que importar salva. ' . implode(' ', $notes));
    } elseif ($action === 'discard') {
      mc5_job_discard($pdo, $cid, $job);
      $msg = 'Pacote descartado. O que já foi importado continua no Nexa; um pacote novo não duplica esses registros.';
    } elseif ($action === 'reset_step') {
      $step = (string)($_POST['step'] ?? '');
      if (isset(mc5_steps()[$step]) && ($job['steps'][$step]['status'] ?? '') === 'CONCLUIDA') {
        // Reabrir só volta o andamento: o de/para impede duplicar o que já entrou.
        unset($job['steps'][$step]);
        mc5_job_save($pdo, $cid, $job);
        $msg = 'Etapa liberada para rodar de novo (só entram os registros que ainda não foram importados).';
      }
    }
  } catch (Throwable $e) {
    $err = $e->getMessage();
  }
}

$job = $schema['ok'] ? mc5_job_current($pdo, $cid, false) : null;
$files = (array)($job['files'] ?? []);
$cfg = (array)($job['config'] ?? []);
$scope = mc5_scope($cfg);
$stepStates = (array)($job['steps'] ?? []);
$taxCodes = $job && $scope['produtos'] && !empty($files['produtos']['rows']) ? mc5_distinct($cid, $job, 'produtos', 'COD_TRIBUTACAO', 'DESCRICAO_TRIBUTACAO') : [];
$natRec = $job && $scope['receber'] !== 'nao' && !empty($files['receber']['rows']) ? mc5_distinct($cid, $job, 'receber', 'NATUREZA_CODIGO', 'NATUREZA_NOME', $cfg) : [];
$natPag = $job && $scope['pagar'] !== 'nao' && !empty($files['pagar']['rows']) ? mc5_distinct($cid, $job, 'pagar', 'NATUREZA_CODIGO', 'NATUREZA_NOME', $cfg) : [];
$taxProfiles = $taxCodes ? fiscal_tax_profiles($pdo, $cid, false, 'PRODUCT') : [];
$taxMap = $taxCodes ? product_import_tax_mapping_for_source($pdo, $cid, MC5_SOURCE) : [];
$charts = ($natRec || $natPag) ? mc5_chart_accounts($pdo, $cid) : [];
$entryOps = [];
if ($job && $scope['entradas'] && !empty($files['entradas']['rows'])) {
  try { $entryOps = fiscal_operations($pdo, $cid, 'ENTRADA'); } catch (Throwable $e) {}
  if (empty($cfg['entry_operation_id']) && $entryOps) $cfg['entry_operation_id'] = (int)$entryOps[0]['id'];
}
if (!isset($cfg['keep_numbers'])) $cfg['keep_numbers'] = 1;
$blockers = [];
if ($job) foreach (array_keys(mc5_steps()) as $s) $blockers[$s] = mc5_step_blockers($pdo, $cid, $job, $s);
$summary = ($job && $stepStates) ? mc5_summary($pdo, $cid, $job) : null;

$extratoConta = (int)($_GET['extrato'] ?? 0);
$extrato = [];
$extratoContas = [];
if ($schema['ok']) {
  try {
    $st = $pdo->prepare('SELECT bank_account_id, MAX(conta_nome) nome, COUNT(*) n FROM migr_extrato WHERE company_id=? AND source_system=? GROUP BY bank_account_id ORDER BY nome');
    $st->execute([$cid, MC5_SOURCE]);
    $extratoContas = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    if ($extratoConta > 0) {
      $st = $pdo->prepare('SELECT * FROM migr_extrato WHERE company_id=? AND source_system=? AND bank_account_id=? ORDER BY data, id LIMIT 3000');
      $st->execute([$cid, MC5_SOURCE, $extratoConta]);
      $extrato = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
  } catch (Throwable $e) {}
}

$stepLabel = ['ANDAMENTO' => 'Em andamento', 'CONCLUIDA' => 'Concluída'];
$sheetRows = static function (string $k) use ($files): int { return (int)($files[$k]['rows'] ?? 0); };
// Quantos registros cada opção traz (para o cliente ver o tamanho de cada escolha).
$scopeCounts = [];
if ($job && $files) {
  foreach (['receber', 'pagar'] as $k) {
    if (!$sheetRows($k)) continue;
    $all = 0; $open = 0;
    foreach (mc5_csv_read($cid, $job, $k) as $r) { $all++; $sit = strtoupper(trim((string)($r['SITUACAO'] ?? ''))); if ($sit === 'ABERTO' || $sit === 'PARCIAL') $open++; }
    $scopeCounts[$k] = ['todos' => $all, 'abertos' => $open];
  }
  if ($sheetRows('os')) {
    $all = []; $open = [];
    foreach (mc5_csv_read($cid, $job, 'os') as $r) { $id = (string)($r['ID_OS_ORIGEM'] ?? ''); $all[$id] = 1; if (strtoupper(trim((string)($r['SITUACAO'] ?? ''))) === 'ABERTA') $open[$id] = 1; }
    $scopeCounts['os'] = ['todas' => count($all), 'abertas' => count($open)];
  }
  if ($sheetRows('pedidos')) {
    $ids = [];
    foreach (mc5_csv_read($cid, $job, 'pedidos') as $r) $ids[(string)($r['ID_VENDA_ORIGEM'] ?? '')] = 1;
    $scopeCounts['pedidos'] = count($ids);
  }
  if ($sheetRows('entradas')) {
    $ids = [];
    foreach (mc5_csv_read($cid, $job, 'entradas') as $r) $ids[(string)($r['ID_ENTRADA_ORIGEM'] ?? '')] = 1;
    $scopeCounts['entradas'] = count($ids);
  }
}
$fmtN = static function (int $n): string { return number_format($n, 0, ',', '.'); };
admin_topbar('Migração do CPlus5', 'importacao');
?>
<style>
.mc5-wrap{width:100%;max-width:none;margin:0;padding:4px 0 22px;display:grid;grid-template-columns:minmax(0,1fr);gap:16px;box-sizing:border-box}.mc5-wrap>*{min-width:0}.mc5-card{min-width:0;box-sizing:border-box}.mc5-grid2>*,.mc5-opts>*{min-width:0}.mc5-scroll{max-width:100%}.mc5-wrap .mc5-table{min-width:0}.mc5-wrap .mc5-table.mc5-wide{min-width:720px}.mc5-table.mc5-fixed{table-layout:fixed}.mc5-fixed td,.mc5-fixed th{white-space:normal!important}.mc5-fixed td{overflow-wrap:anywhere}.mc5-table select,.mc5-opt select,.mc5-wrap select{max-width:100%;min-width:0}.mc5-card{background:#fff;border:1px solid #e2e8f0;border-radius:18px;padding:20px;box-shadow:0 10px 28px rgba(15,23,42,.06)}.mc5-card h2{margin:0 0 8px;color:#0b1f5b;font-size:20px}.mc5-muted{color:#64748b;line-height:1.55}.mc5-actions{display:flex;gap:9px;flex-wrap:wrap;align-items:center;margin-top:12px}.mc5-btn{border:1px solid #cbd5e1;border-radius:12px;padding:10px 15px;background:#fff;color:#0f172a;font-weight:800;cursor:pointer;text-decoration:none;display:inline-flex;align-items:center;gap:7px}.mc5-btn.primary{background:#0b1f5b;border-color:#0b1f5b;color:#fff}.mc5-btn.danger{background:#fff;border-color:#fecaca;color:#991b1b}.mc5-btn:disabled{opacity:.45;cursor:not-allowed}.mc5-msg{padding:12px 15px;border-radius:14px}.mc5-msg.ok{background:#ecfdf5;color:#065f46;border:1px solid #a7f3d0}.mc5-msg.err{background:#fef2f2;color:#991b1b;border:1px solid #fecaca}.mc5-msg.warn{background:#fffbeb;color:#92400e;border:1px solid #fde68a}.mc5-table{width:100%;border-collapse:collapse}.mc5-table th,.mc5-table td{padding:9px 10px;border-bottom:1px solid #e2e8f0;text-align:left;vertical-align:top;font-size:14px}.mc5-table th{background:#f8fafc;color:#334155;font-size:12px;text-transform:uppercase;letter-spacing:.02em}.mc5-scroll{overflow:auto;border:1px solid #e2e8f0;border-radius:14px}.mc5-step{display:inline-flex;align-items:center;justify-content:center;width:28px;height:28px;border-radius:50%;background:#dbeafe;color:#1d4ed8;font-weight:900;margin-right:8px}.mc5-pill{display:inline-block;padding:3px 9px;border-radius:999px;font-size:12px;font-weight:800;background:#f1f5f9;color:#475569}.mc5-pill.ok{background:#dcfce7;color:#166534}.mc5-pill.run{background:#dbeafe;color:#1d4ed8}.mc5-pill.bad{background:#fee2e2;color:#991b1b}.mc5-bar{height:10px;background:#e2e8f0;border-radius:99px;overflow:hidden;min-width:140px}.mc5-bar>div{height:100%;background:#0b1f5b;width:0;transition:width .25s}.mc5-grid2{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px}.mc5-small{font-size:12px;color:#64748b}.mc5-table select{width:100%;padding:7px;border:1px solid #cbd5e1;border-radius:9px}.mc5-opts{display:grid;grid-template-columns:repeat(auto-fill,minmax(250px,1fr));gap:10px;margin-top:12px}.mc5-opt{display:flex;gap:9px;align-items:flex-start;padding:12px;border:1px solid #dbe4f0;border-radius:14px;background:#f8fbff;cursor:pointer}.mc5-opt select{width:100%;margin-top:6px;padding:7px;border:1px solid #cbd5e1;border-radius:9px}.mc5-opt.locked{border-color:#bfdbfe;background:#eff6ff}.mc5-forced{display:block;color:#1d4ed8;font-weight:700}.mc5-errs{max-height:220px;overflow:auto;font-size:12px;color:#991b1b;margin:6px 0 0;padding-left:18px}@media(max-width:850px){.mc5-grid2{grid-template-columns:minmax(0,1fr)}}
</style>
<div class="mc5-wrap">
  <div class="mc5-actions" style="margin:0"><a class="mc5-btn" href="importacao.php">← Central de Importações</a></div>
  <?php if ($msg !== ''): ?><div class="mc5-msg ok"><?= mc5_h($msg) ?></div><?php endif; ?>
  <?php if ($err !== ''): ?><div class="mc5-msg err"><?= mc5_h($err) ?></div><?php endif; ?>

  <section class="mc5-card">
    <h2>Migração completa do CPlus5</h2>
    <p class="mc5-muted">Traz clientes, fornecedores, produtos, contas a receber e a pagar, caixas e bancos, pedidos, ordens de serviço, entradas de notas e o estoque do CPlus5. A importação roda em lotes pequenos, com pausa entre eles, para não pesar o sistema de quem já está usando. Se a internet cair ou a página fechar, é só voltar e continuar: nada é importado duas vezes.</p>
    <div class="mc5-msg warn" style="margin-top:10px"><strong>Como gerar as planilhas:</strong> baixe o kit, copie para o servidor onde está o banco do CPlus5 e clique em <em>Gerar_Planilhas_CPlus5.bat</em>. Ele só lê o banco (nada é alterado no CPlus5) e cria um arquivo .zip na Área de Trabalho para enviar aqui.<?php if (auth_role() === 'platform_admin'): ?> Antes de migrar, gere um <a href="backup_banco.php" style="color:inherit;font-weight:900">backup do Nexa</a>.<?php endif; ?></div>
    <div class="mc5-actions"><a class="mc5-btn primary" href="importacao_cplus5.php?kit=1">⬇ Baixar kit de extração</a></div>
  </section>

  <?php if (!$schema['ok']): ?>
    <div class="mc5-msg err">Falta preparar o banco: aplique <strong>Migração CPlus5 v1</strong><?= !$schema['person_map'] ? ' e a <strong>V11.45 (importação de clientes e contas a receber)</strong>' : '' ?> no Atualizador do Banco.</div>
  <?php else: ?>

  <section class="mc5-card">
    <h2><span class="mc5-step">1</span>Enviar as planilhas</h2>
    <p class="mc5-muted">Envie o .zip gerado pelo kit (ou planilhas .csv soltas com os mesmos nomes, por exemplo depois de corrigir alguma no Excel). Arquivos grandes vão em partes.</p>
    <div class="mc5-actions">
      <input type="file" id="mc5Files" multiple accept=".zip,.csv">
      <button class="mc5-btn primary" type="button" id="mc5Upload">Enviar</button>
      <span id="mc5UploadInfo" class="mc5-small"></span>
    </div>
    <?php if ($job): ?>
      <div class="mc5-scroll" style="margin-top:14px"><table class="mc5-table">
        <thead><tr><th>Planilha</th><th>Conteúdo</th><th>Linhas</th><th>Situação</th></tr></thead><tbody>
        <?php foreach (mc5_files() as $key => $def): $f = $files[$key] ?? null; ?>
          <tr><td><code><?= mc5_h($def[0]) ?></code></td><td><?= mc5_h($def[1]) ?></td><td><?= $f ? number_format((int)$f['rows'], 0, ',', '.') : '—' ?></td>
            <td><?php if (!$f): ?><span class="mc5-pill">Não enviada</span><?php elseif (!empty($f['missing'])): ?><span class="mc5-pill bad">Faltam colunas: <?= mc5_h(implode(', ', (array)$f['missing'])) ?></span><?php else: ?><span class="mc5-pill ok">Recebida</span><?php endif; ?></td></tr>
        <?php endforeach; ?>
        </tbody></table></div>
      <form method="post" class="mc5-actions" onsubmit="return confirm('Descartar o pacote enviado? O que já foi importado continua no Nexa.')">
        <input type="hidden" name="csrf" value="<?= mc5_h($csrf) ?>"><button class="mc5-btn danger" name="action" value="discard">Descartar pacote</button>
      </form>
    <?php endif; ?>
  </section>

  <?php if ($job && $files): ?>
  <section class="mc5-card" id="mc5Scope">
    <h2><span class="mc5-step">2</span>O que importar</h2>
    <p class="mc5-muted">Escolha o que o cliente quer levar do CPlus5. O que ficar de fora não entra no Nexa. Algumas escolhas puxam outras: contas a receber, pedidos e O.S. precisam dos clientes; contas a pagar e entradas precisam dos fornecedores; estoque, pedidos, O.S. e entradas precisam dos produtos.</p>
    <div class="mc5-actions" style="margin-top:6px">
      <button class="mc5-btn" type="button" data-preset="tudo">Tudo (migração completa)</button>
      <button class="mc5-btn" type="button" data-preset="essencial">Só o essencial: cadastros, títulos e O.S. em aberto e saldo do estoque</button>
    </div>
    <form method="post" id="mc5ScopeForm">
      <input type="hidden" name="csrf" value="<?= mc5_h($csrf) ?>"><input type="hidden" name="action" value="save_scope">
      <div class="mc5-opts">
        <?php
        $chk = static function (string $k, string $title, string $hint, bool $showRows = true) use ($scope, $sheetRows, $fmtN, $files): void {
          $rows = $showRows ? $sheetRows($k) : 0; ?>
          <label class="mc5-opt" data-opt="<?= mc5_h($k) ?>"><input type="checkbox" name="scope[<?= mc5_h($k) ?>]" value="1" <?= $scope[$k] ? 'checked' : '' ?>>
            <span><strong><?= mc5_h($title) ?></strong><br><span class="mc5-small"><?= mc5_h($hint) ?><?= $rows ? ' · ' . $fmtN($rows) . ' na planilha' : (empty($files[$k]) ? ' · planilha não enviada' : '') ?></span><span class="mc5-small mc5-forced" data-role="forced"></span></span></label>
        <?php };
        $sel = static function (string $k, string $title, array $options) use ($scope): void { ?>
          <label class="mc5-opt" data-opt="<?= mc5_h($k) ?>"><span style="width:100%"><strong><?= mc5_h($title) ?></strong>
            <select name="scope[<?= mc5_h($k) ?>]"><?php foreach ($options as $v => $label): ?><option value="<?= mc5_h($v) ?>" <?= $scope[$k] === $v ? 'selected' : '' ?>><?= mc5_h($label) ?></option><?php endforeach; ?></select></span></label>
        <?php };
        $cnt = static function (string $k, string $opt) use ($scopeCounts, $fmtN): string { return isset($scopeCounts[$k][$opt]) ? ' (' . $fmtN((int)$scopeCounts[$k][$opt]) . ')' : ''; };
        $chk('clientes', 'Clientes', 'Cadastro completo dos clientes');
        $chk('fornecedores', 'Fornecedores', 'Cadastro completo dos fornecedores');
        $chk('produtos', 'Produtos', 'Grupo, NCM, tributação, custo e preço');
        $sel('receber', 'Contas a receber', ['todos' => 'Abertos e quitados' . $cnt('receber', 'todos'), 'abertos' => 'Só os em aberto' . $cnt('receber', 'abertos'), 'nao' => 'Não importar']);
        $sel('pagar', 'Contas a pagar', ['todos' => 'Abertos e quitados' . $cnt('pagar', 'todos'), 'abertos' => 'Só os em aberto' . $cnt('pagar', 'abertos'), 'nao' => 'Não importar']);
        $sel('os', 'Ordens de serviço', ['todas' => 'Todas' . $cnt('os', 'todas'), 'abertas' => 'Só as em aberto' . $cnt('os', 'abertas'), 'nao' => 'Não importar']);
        $sel('estoque', 'Estoque', ['kardex' => 'Saldo atual + histórico de movimentações', 'saldo' => 'Só o saldo atual de cada produto', 'nao' => 'Não importar']);
        $chk('contas', 'Caixas, bancos e extrato', 'Saldo atual como saldo inicial; extrato só para consulta');
        $chk('pedidos', 'Pedidos (vendas)', 'Histórico de vendas com os itens' . (isset($scopeCounts['pedidos']) ? ' · ' . $fmtN((int)$scopeCounts['pedidos']) . ' vendas' : ''), !isset($scopeCounts['pedidos']));
        $chk('entradas', 'Entradas de notas', 'Notas de compra com o XML' . (isset($scopeCounts['entradas']) ? ' · ' . $fmtN((int)$scopeCounts['entradas']) . ' entradas' : ''), !isset($scopeCounts['entradas']));
        ?>
      </div>
      <?php if (!empty($stepStates)): ?><p class="mc5-small" style="margin:10px 0 0">Mudar a escolha de uma etapa já iniciada faz a etapa recomeçar do início — sem duplicar o que já entrou. O que já foi importado não é apagado. O modo do estoque não muda depois que a etapa de estoque começou.</p><?php endif; ?>
      <div class="mc5-actions"><button class="mc5-btn primary" type="submit">Salvar o que importar</button></div>
    </form>
  </section>
  <?php endif; ?>

  <?php if ($job && ($taxCodes || $natRec || $natPag || $entryOps || ($scope['pedidos'] && !empty($files['pedidos']['rows'])))): ?>
  <section class="mc5-card">
    <h2><span class="mc5-step">3</span>Vínculos</h2>
    <p class="mc5-muted">Diga ao Nexa como cada código do CPlus5 deve entrar. Os vínculos ficam salvos.</p>
    <form method="post">
      <input type="hidden" name="csrf" value="<?= mc5_h($csrf) ?>"><input type="hidden" name="action" value="save_config">
      <?php if ($taxCodes): ?>
        <h3 style="margin:14px 0 6px;color:#0b1f5b">Tributação dos produtos (regra de ICMS do CPlus5)</h3>
        <?php if (!$taxProfiles): ?><div class="mc5-msg err">Cadastre ao menos uma tributação de produto em Fiscal &gt; Tributações.</div><?php endif; ?>
        <div class="mc5-scroll"><table class="mc5-table mc5-fixed"><thead><tr><th style="width:110px">Código</th><th>No CPlus5</th><th>Produtos</th><th style="width:42%">Tributação no Nexa</th></tr></thead><tbody>
        <?php foreach ($taxCodes as $code => $info): if ($code === '') continue; ?>
          <tr><td><code><?= mc5_h($code) ?></code></td><td><?= mc5_h($info['name']) ?></td><td><?= (int)$info['count'] ?></td><td><select name="tax_map[<?= mc5_h($code) ?>]"><option value="0">— Escolha —</option><?php foreach ($taxProfiles as $p): ?><option value="<?= (int)$p['id'] ?>" <?= (int)($taxMap[$code] ?? 0) === (int)$p['id'] ? 'selected' : '' ?>><?= mc5_h(trim((string)($p['code'] ?? '') . ' - ' . (string)$p['name'], ' -')) ?></option><?php endforeach; ?></select></td></tr>
        <?php endforeach; ?></tbody></table></div>
      <?php endif; ?>
      <div class="mc5-grid2">
      <?php foreach (['receber' => [$natRec, 'Contas a Receber'], 'pagar' => [$natPag, 'Contas a Pagar']] as $kind => [$nats, $title]): if (!$nats) continue; ?>
        <div>
          <h3 style="margin:14px 0 6px;color:#0b1f5b">Plano de contas — <?= mc5_h($title) ?></h3>
          <div class="mc5-scroll"><table class="mc5-table mc5-fixed"><thead><tr><th>Natureza no CPlus5</th><th style="width:84px">Títulos</th><th style="width:50%">Conta no Nexa</th></tr></thead><tbody>
            <tr><td><strong>Padrão</strong><br><span class="mc5-small">para naturezas sem vínculo e títulos sem natureza</span></td><td></td><td><select name="chart_<?= $kind ?>_default"><option value="0">— Escolha —</option><?php foreach ($charts as $c): ?><option value="<?= (int)$c['id'] ?>" <?= (int)($cfg['chart_' . $kind . '_default'] ?? 0) === (int)$c['id'] ? 'selected' : '' ?>><?= mc5_h($c['code'] . ' - ' . $c['name']) ?></option><?php endforeach; ?></select></td></tr>
            <?php foreach ($nats as $code => $info): if ($code === '') continue; ?>
              <tr><td><?= mc5_h($code . ' - ' . $info['name']) ?></td><td><?= (int)$info['count'] ?></td><td><select name="chart_<?= $kind ?>[<?= mc5_h($code) ?>]"><option value="0">Usar o padrão</option><?php foreach ($charts as $c): ?><option value="<?= (int)$c['id'] ?>" <?= (int)($cfg['chart_' . $kind][$code] ?? 0) === (int)$c['id'] ? 'selected' : '' ?>><?= mc5_h($c['code'] . ' - ' . $c['name']) ?></option><?php endforeach; ?></select></td></tr>
            <?php endforeach; ?>
          </tbody></table></div>
        </div>
      <?php endforeach; ?>
      </div>
      <div class="mc5-grid2" style="margin-top:12px">
        <?php if ($entryOps): ?><label><strong>Operação fiscal das entradas de notas</strong><br><select name="entry_operation_id" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:10px;margin-top:6px"><?php foreach ($entryOps as $op): ?><option value="<?= (int)$op['id'] ?>" <?= (int)($cfg['entry_operation_id'] ?? 0) === (int)$op['id'] ? 'selected' : '' ?>><?= mc5_h(($op['code'] ?? '') . ' - ' . $op['name']) ?></option><?php endforeach; ?></select></label><?php endif; ?>
        <label style="display:flex;gap:9px;align-items:flex-start;padding:12px;border:1px solid #dbe4f0;border-radius:14px;background:#f8fbff"><input type="checkbox" name="keep_numbers" value="1" <?= !empty($cfg['keep_numbers']) ? 'checked' : '' ?>><span><strong>Manter os números do CPlus5</strong><br><span class="mc5-small">Pedidos, O.S. e cadastro de pessoas ficam com o mesmo número do CPlus5 quando ele estiver livre no Nexa.</span></span></label>
      </div>
      <?php if ($scope['pedidos'] && !empty($files['pedidos']['rows'])): ?>
        <label style="display:block;margin-top:12px"><strong>Vendas que estão em aberto no CPlus5</strong> <span class="mc5-small">(pré-vendas nunca finalizadas)</span><br>
          <select name="open_sales" style="width:100%;max-width:560px;padding:9px;border:1px solid #cbd5e1;border-radius:10px;margin-top:6px">
            <?php foreach (['cancelar' => 'Importar como canceladas (histórico, não reservam estoque) — recomendado', 'manter' => 'Importar em aberto (aparecem como pedidos pendentes e reservam estoque)', 'pular' => 'Não importar'] as $k => $label): ?><option value="<?= $k ?>" <?= ($cfg['open_sales'] ?? 'cancelar') === $k ? 'selected' : '' ?>><?= mc5_h($label) ?></option><?php endforeach; ?>
          </select></label>
      <?php endif; ?>
      <div class="mc5-actions"><button class="mc5-btn primary" type="submit">Salvar vínculos</button><a class="mc5-btn" href="fiscal_tributacoes.php" target="_blank">Tributações</a><a class="mc5-btn" href="financeiro_plano_contas.php" target="_blank">Plano de contas</a></div>
    </form>
  </section>
  <?php endif; ?>

  <?php if ($job && $files): ?>
  <section class="mc5-card">
    <h2><span class="mc5-step">4</span>Importar</h2>
    <p class="mc5-muted">As etapas rodam nesta ordem. <strong>Leve</strong> usa lotes curtos com pausa maior (indicado em horário de uso); <strong>Normal</strong> termina mais rápido. Durante a etapa de estoque, evite vender no Nexa os produtos que estão sendo migrados.</p>
    <div class="mc5-actions">
      <label class="mc5-small">Velocidade <select id="mc5Speed" style="padding:7px;border-radius:9px;border:1px solid #cbd5e1"><option value="leve">Leve</option><option value="normal">Normal</option></select></label>
      <button class="mc5-btn primary" type="button" id="mc5RunAll">▶ Importar todas as etapas em sequência</button>
      <button class="mc5-btn" type="button" id="mc5Pause" disabled>⏸ Pausar</button>
      <span id="mc5RunInfo" class="mc5-small"></span>
    </div>
    <div class="mc5-scroll" style="margin-top:12px"><table class="mc5-table mc5-wide">
      <thead><tr><th>Etapa</th><th>Andamento</th><th>Resultado</th><th></th></tr></thead><tbody>
      <?php foreach (mc5_steps() as $step => $def): $s = (array)($stepStates[$step] ?? []); $tot = (int)($s['total'] ?? 0); $off = (int)($s['offset'] ?? 0); $pct = $tot > 0 ? min(100, (int)round($off * 100 / $tot)) : (($s['status'] ?? '') === 'CONCLUIDA' ? 100 : 0);
        $on = mc5_step_enabled($cfg, $step); $scopeLabel = mc5_step_scope_label($cfg, $step);
        if (!$on): ?>
        <tr data-step="<?= mc5_h($step) ?>" data-off="1" style="opacity:.55">
          <td><strong><?= mc5_h($def[0]) ?></strong><br><span class="mc5-small">Fora da escolha do que importar.</span></td>
          <td><span class="mc5-pill" data-role="status">Não será importada</span></td><td class="mc5-small" data-role="counts"><?php if ($s): ?>Já importados antes: <?= (int)($s['created'] ?? 0) ?><?php endif; ?></td><td></td>
        </tr>
        <?php continue; endif; ?>
        <tr data-step="<?= mc5_h($step) ?>">
          <td><strong><?= mc5_h($def[0]) ?></strong><br><span class="mc5-small"><?= mc5_h($def[2]) ?></span><?php if ($scopeLabel !== ''): ?><br><span class="mc5-pill run" style="margin-top:4px"><?= mc5_h($scopeLabel) ?></span><?php endif; ?>
            <?php if (!empty($blockers[$step]) && ($s['status'] ?? '') !== 'CONCLUIDA'): ?><div class="mc5-small" style="color:#92400e;margin-top:4px" data-role="blockers">⚠ <?= mc5_h(implode(' ', $blockers[$step])) ?></div><?php endif; ?></td>
          <td style="min-width:170px"><span class="mc5-pill <?= ($s['status'] ?? '') === 'CONCLUIDA' ? 'ok' : (($s['status'] ?? '') === 'ANDAMENTO' ? 'run' : '') ?>" data-role="status"><?= mc5_h($stepLabel[$s['status'] ?? ''] ?? 'Pendente') ?></span>
            <div class="mc5-bar" style="margin-top:7px"><div data-role="bar" style="width:<?= $pct ?>%"></div></div><span class="mc5-small" data-role="pct"><?= $tot > 0 ? number_format($off, 0, ',', '.') . ' de ' . number_format($tot, 0, ',', '.') : '' ?></span></td>
          <td class="mc5-small" data-role="counts"><?php if ($s): ?>Incluídos: <?= (int)($s['created'] ?? 0) ?> · Já existiam: <?= (int)($s['existing'] ?? 0) ?> · Ignorados: <?= (int)($s['skipped'] ?? 0) ?> · Erros: <?= (int)($s['errors'] ?? 0) ?><?php endif; ?>
            <?php if (!empty($s['check'])): ?><br><strong><?= (int)$s['check']['differences'] === 0 ? '✅ Estoque igual ao do CPlus5 em ' . (int)$s['check']['products'] . ' produtos.' : '⚠ ' . (int)$s['check']['differences'] . ' produto(s) com estoque diferente do CPlus5.' ?></strong><?php endif; ?>
            <?php if (!empty($s['messages'])): ?><details><summary>Ver avisos (<?= count((array)$s['messages']) ?>)</summary><ul class="mc5-errs"><?php foreach ((array)$s['messages'] as $m): ?><li><?= mc5_h($m) ?></li><?php endforeach; ?></ul></details><?php endif; ?></td>
          <td style="white-space:nowrap"><?php if (($s['status'] ?? '') === 'CONCLUIDA'): ?><form method="post" onsubmit="return confirm('Rodar esta etapa de novo? Só entram os registros que ainda não foram importados.')"><input type="hidden" name="csrf" value="<?= mc5_h($csrf) ?>"><input type="hidden" name="step" value="<?= mc5_h($step) ?>"><button class="mc5-btn" name="action" value="reset_step">Rodar de novo</button></form><?php else: ?><button class="mc5-btn" type="button" data-role="run" <?= !empty($blockers[$step]) ? 'disabled' : '' ?>>Importar etapa</button><?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody></table></div>
  </section>
  <?php endif; ?>

  <?php if ($summary): ?>
  <section class="mc5-card">
    <h2><span class="mc5-step">5</span>Conferência</h2>
    <div class="mc5-scroll"><table class="mc5-table"><thead><tr><th>Item</th><th>No CPlus5 (planilha)</th><th>No Nexa</th></tr></thead><tbody>
      <?php foreach (['receber' => 'Contas a receber em aberto', 'pagar' => 'Contas a pagar em aberto'] as $k => $label): if (empty($summary[$k])) continue; $ok = abs($summary[$k]['sheet_open'] - $summary[$k]['nexa_open']) < 0.01; ?>
        <tr><td><?= mc5_h($label) ?></td><td>R$ <?= number_format($summary[$k]['sheet_open'], 2, ',', '.') ?></td><td><?= $ok ? '✅' : '⚠' ?> R$ <?= number_format($summary[$k]['nexa_open'], 2, ',', '.') ?></td></tr>
      <?php endforeach; ?>
      <?php $names = ['pessoa' => 'Pessoas', 'produto' => 'Produtos', 'conta' => 'Caixas e bancos', 'receber' => 'Títulos a receber', 'pagar' => 'Títulos a pagar', 'pedido' => 'Pedidos', 'os' => 'Ordens de serviço', 'entrada' => 'Entradas com XML', 'kardex' => 'Lançamentos de estoque'];
      foreach ($names as $k => $label): if (!isset($summary['counts'][$k])) continue; ?>
        <tr><td><?= mc5_h($label) ?></td><td><?= number_format($summary['counts'][$k]['n'], 0, ',', '.') ?></td><td><?= number_format($summary['counts'][$k]['ok'], 0, ',', '.') ?></td></tr>
      <?php endforeach; ?>
    </tbody></table></div>
  </section>
  <?php endif; ?>

  <?php if ($extratoContas): ?>
  <section class="mc5-card">
    <h2>Extrato do CPlus5 (consulta)</h2>
    <p class="mc5-muted">Lançamentos das contas como estavam no CPlus5. Não mexem no saldo do Nexa.</p>
    <div class="mc5-actions"><?php foreach ($extratoContas as $c): ?><a class="mc5-btn <?= (int)$c['bank_account_id'] === $extratoConta ? 'primary' : '' ?>" href="importacao_cplus5.php?extrato=<?= (int)$c['bank_account_id'] ?>#extrato"><?= mc5_h($c['nome']) ?> (<?= (int)$c['n'] ?>)</a><?php endforeach; ?></div>
    <?php if ($extrato): $saldo = 0.0; ?>
      <div class="mc5-scroll" id="extrato" style="margin-top:12px;max-height:520px"><table class="mc5-table"><thead><tr><th>Data</th><th>Histórico</th><th>Documento</th><th>Pessoa</th><th>Valor</th><th>Saldo</th></tr></thead><tbody>
      <?php foreach ($extrato as $e): if (($e['situacao'] ?? '') !== 'CANCELADO') $saldo += (float)$e['valor']; ?>
        <tr><td><?= $e['data'] ? mc5_h(date('d/m/Y', strtotime((string)$e['data']))) : '' ?></td><td><?= mc5_h($e['historico']) ?><?= ($e['situacao'] ?? '') === 'CANCELADO' ? ' <span class="mc5-pill bad">cancelado</span>' : '' ?></td><td><?= mc5_h($e['documento']) ?></td><td><?= mc5_h($e['pessoa']) ?></td><td style="color:<?= (float)$e['valor'] < 0 ? '#991b1b' : '#166534' ?>">R$ <?= number_format((float)$e['valor'], 2, ',', '.') ?></td><td>R$ <?= number_format($saldo, 2, ',', '.') ?></td></tr>
      <?php endforeach; ?></tbody></table></div>
    <?php endif; ?>
  </section>
  <?php endif; ?>
  <?php endif; ?>
</div>
<script>
(function(){
  const csrf=<?= json_encode($csrf) ?>;
  const order=<?= json_encode(array_keys(mc5_steps())) ?>;
  const sleep=ms=>new Promise(r=>setTimeout(r,ms));
  async function post(fd,retry){
    fd.set('csrf',csrf);
    try{
      const r=await fetch('importacao_cplus5.php',{method:'POST',body:fd,credentials:'same-origin',headers:{'X-Requested-With':'XMLHttpRequest'}});
      let d=null;try{d=await r.json();}catch(e){}
      if(!r.ok||!d||!d.ok)throw Object.assign(new Error((d&&d.error)||'Falha na comunicação com o servidor.'),{fatal:!!(d&&d.error)});
      return d;
    }catch(e){
      if(!e.fatal&&(retry||0)<3){await sleep(2000*((retry||0)+1));return post(fd,(retry||0)+1);}
      throw e;
    }
  }
  // Envio em partes de 1,5 MB.
  const up=document.getElementById('mc5Upload'),input=document.getElementById('mc5Files'),info=document.getElementById('mc5UploadInfo');
  if(up)up.addEventListener('click',async()=>{
    const files=Array.from(input.files||[]);
    if(!files.length){alert('Escolha o .zip ou as planilhas .csv.');return;}
    up.disabled=true;
    try{
      for(const f of files){
        const size=1.5*1024*1024,total=Math.max(1,Math.ceil(f.size/size));
        for(let i=0;i<total;i++){
          info.textContent='Enviando '+f.name+'... '+Math.round((i/total)*100)+'%';
          const fd=new FormData();fd.set('action','upload_chunk');fd.set('name',f.name);fd.set('index',String(i));fd.set('total',String(total));fd.set('size',String(f.size));
          fd.set('chunk',f.slice(i*size,Math.min(f.size,(i+1)*size)),'parte');
          await post(fd,0);
        }
      }
      info.textContent='Recebido. Conferindo...';location.reload();
    }catch(e){info.textContent='';alert(e.message||String(e));}finally{up.disabled=false;}
  });
  // Importação em lotes.
  let running=false,paused=false;
  const pauseBtn=document.getElementById('mc5Pause'),runInfo=document.getElementById('mc5RunInfo');
  function row(step){return document.querySelector('tr[data-step="'+step+'"]');}
  function paint(step,s){
    const tr=row(step);if(!tr)return;
    const tot=Number(s.total||0),off=Number(s.offset||0),pct=tot>0?Math.min(100,Math.round(off*100/tot)):(s.done?100:0);
    tr.querySelector('[data-role=bar]').style.width=pct+'%';
    tr.querySelector('[data-role=pct]').textContent=tot>0?(off.toLocaleString('pt-BR')+' de '+tot.toLocaleString('pt-BR')):'';
    const st=tr.querySelector('[data-role=status]');st.textContent=s.done?'Concluída':'Em andamento';st.className='mc5-pill '+(s.done?'ok':'run');
    const c=tr.querySelector('[data-role=counts]');
    let html='Incluídos: '+Number(s.created||0)+' · Já existiam: '+Number(s.existing||0)+' · Ignorados: '+Number(s.skipped||0)+' · Erros: '+Number(s.errors||0);
    if(s.check)html+='<br><strong>'+(Number(s.check.differences)===0?'✅ Estoque igual ao do CPlus5 em '+Number(s.check.products)+' produtos.':'⚠ '+Number(s.check.differences)+' produto(s) com estoque diferente do CPlus5.')+'</strong>';
    if(Array.isArray(s.messages)&&s.messages.length)html+='<details><summary>Ver avisos ('+s.messages.length+')</summary><ul class="mc5-errs">'+s.messages.map(m=>'<li>'+String(m).replace(/[&<>"]/g,ch=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[ch]))+'</li>').join('')+'</ul></details>';
    c.innerHTML=html;
  }
  async function runStep(step){
    const speed=document.getElementById('mc5Speed').value;
    const wait=speed==='normal'?300:1500;
    while(!paused){
      const fd=new FormData();fd.set('action','run_step');fd.set('step',step);fd.set('speed',speed);
      const d=await post(fd,0);
      paint(step,d.state||{});
      if(d.state&&d.state.done)return true;
      await sleep(wait);
    }
    return false;
  }
  // Escolha do que importar alterada e não salva: não deixa importar nem salvar vínculos.
  let scopeDirty=false;
  function scopeGuard(){
    if(!scopeDirty)return true;
    alert('Você mudou "O que importar" e ainda não salvou.\nClique em "Salvar o que importar" antes de continuar.');
    const sec=document.getElementById('mc5Scope');if(sec)sec.scrollIntoView({behavior:'smooth'});
    return false;
  }
  async function start(steps){
    if(running||!scopeGuard())return;running=true;paused=false;pauseBtn.disabled=false;
    document.querySelectorAll('[data-role=run],#mc5RunAll').forEach(b=>b.disabled=true);
    try{
      for(const step of steps){
        const tr=row(step);
        if(tr&&(tr.dataset.off==='1'||tr.querySelector('[data-role=status]').textContent==='Concluída'))continue;
        runInfo.textContent='Importando: '+(tr?tr.querySelector('strong').textContent:step)+'...';
        const ok=await runStep(step);
        if(!ok){runInfo.textContent='Pausado. Clique em importar para continuar de onde parou.';return;}
      }
      runInfo.textContent='Pronto.';setTimeout(()=>location.reload(),800);
    }catch(e){runInfo.textContent='';alert(e.message||String(e));setTimeout(()=>location.reload(),300);}
    finally{running=false;pauseBtn.disabled=true;}
  }
  if(pauseBtn)pauseBtn.addEventListener('click',()=>{paused=true;pauseBtn.disabled=true;runInfo.textContent='Pausando depois do lote atual...';});
  const all=document.getElementById('mc5RunAll');
  if(all)all.addEventListener('click',()=>{
    if(!scopeGuard())return;
    const on=order.map(row).filter(tr=>tr&&tr.dataset.off!=='1').map(tr=>'• '+tr.querySelector('strong').textContent);
    const off=order.map(row).filter(tr=>tr&&tr.dataset.off==='1').map(tr=>'• '+tr.querySelector('strong').textContent);
    if(confirm('Vai importar para esta empresa:\n'+on.join('\n')+(off.length?'\n\nNÃO vai importar:\n'+off.join('\n'):'')+'\n\nContinuar?'))start(order);
  });
  document.querySelectorAll('[data-role=run]').forEach(b=>b.addEventListener('click',()=>{const tr=b.closest('tr');if(confirm('Importar a etapa "'+tr.querySelector('strong').textContent+'"?'))start([tr.dataset.step]);}));
  // O que importar: atalhos e dependências (o servidor confere de novo ao salvar).
  const sf=document.getElementById('mc5ScopeForm');
  if(sf){
    const f=k=>sf.querySelector('[name="scope['+k+']"]');
    const on=k=>{const el=f(k);return el.type==='checkbox'?el.checked:el.value!=='nao';};
    const needs={
      clientes:[['receber','contas a receber'],['pedidos','pedidos'],['os','O.S.']],
      fornecedores:[['pagar','contas a pagar'],['entradas','entradas']],
      produtos:[['pedidos','pedidos'],['os','O.S.'],['entradas','entradas'],['estoque','estoque']]
    };
    function deps(){
      Object.keys(needs).forEach(k=>{
        const by=needs[k].filter(([d])=>on(d)).map(([,l])=>l);
        const box=f(k),lab=box.closest('.mc5-opt');
        if(by.length)box.checked=true;
        box.dataset.locked=by.length?'1':'';
        lab.classList.toggle('locked',!!by.length);
        lab.querySelector('[data-role=forced]').textContent=by.length?('Necessário para '+by.join(', ')+'.').replace('..','.'):'';
      });
    }
    sf.addEventListener('change',()=>{deps();scopeDirty=true;});
    sf.addEventListener('submit',()=>{scopeDirty=false;});
    document.querySelectorAll('form').forEach(fm=>{if(fm!==sf&&fm.querySelector('[name=action][value=save_config]'))fm.addEventListener('submit',e=>{if(!scopeGuard())e.preventDefault();});});
    sf.querySelectorAll('input[type=checkbox]').forEach(b=>b.addEventListener('click',e=>{if(b.dataset.locked==='1'&&!b.checked){e.preventDefault();b.checked=true;}}));
    const presets={
      tudo:{clientes:1,fornecedores:1,produtos:1,contas:1,pedidos:1,entradas:1,receber:'todos',pagar:'todos',os:'todas',estoque:'kardex'},
      essencial:{clientes:1,fornecedores:1,produtos:1,contas:0,pedidos:0,entradas:0,receber:'abertos',pagar:'abertos',os:'abertas',estoque:'saldo'}
    };
    document.querySelectorAll('[data-preset]').forEach(b=>b.addEventListener('click',()=>{
      const p=presets[b.dataset.preset];
      Object.keys(p).forEach(k=>{const el=f(k);if(el.type==='checkbox')el.checked=!!p[k];else el.value=p[k];});
      deps();scopeDirty=true;
    }));
    deps();
  }
  window.addEventListener('beforeunload',e=>{if(running&&!paused){e.preventDefault();e.returnValue='';}});
})();
</script>
<?php admin_footer(); ?>
