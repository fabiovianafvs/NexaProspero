<?php
declare(strict_types=1);

/**
 * Desfaz o que a Migração do CPlus5 importou numa empresa (Central de Importações >
 * Migração completa do CPlus5). Só apaga registros que a migração CRIOU (achados pelo
 * de/para migr_source_map); o que já existia no Nexa e o que foi usado depois no Nexa
 * (baixa com movimento no banco, boleto, nota fiscal, pagamento etc.) fica de fora e é listado.
 *
 * Etapas (padrão: todas menos os cadastros):
 *   estoque  = lançamentos de estoque da migração (o estoque do produto volta ao que era antes)
 *   entradas = entradas de notas com XML criadas pela migração
 *   os       = ordens de serviço
 *   pedidos  = pedidos (vendas) e itens
 *   pagar    = contas a pagar (e as baixas históricas sem movimento)
 *   receber  = contas a receber (e as baixas históricas sem movimento)
 *   contas   = caixas e bancos criados pela migração + extrato de consulta
 * Clientes, fornecedores e produtos NÃO são apagados (importar de novo não duplica).
 *
 * Uso (no servidor, como root):
 *   php tools/mc5_limpar_migracao.php                         -> lista as empresas com migração
 *   php tools/mc5_limpar_migracao.php --empresa=slug          -> mostra o que seria apagado (não apaga)
 *   php tools/mc5_limpar_migracao.php --empresa=slug --confirmar
 *   --etapas=receber,pagar   -> só essas etapas
 */

if (PHP_SAPI !== 'cli') {
  http_response_code(403);
  exit("Execução permitida somente por linha de comando.\n");
}

$root = dirname(__DIR__);
require_once $root . '/config/nexa_env.php';
require $root . '/config/pdo.php';

const L5_SOURCE = 'CPLUS5';
const L5_STEPS = ['estoque', 'entradas', 'os', 'pedidos', 'pagar', 'receber', 'contas'];

$opt = getopt('', ['empresa:', 'etapas:', 'confirmar']);
$confirm = isset($opt['confirmar']);
$dbName = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();

function l5_out(string $s = ''): void { echo $s . "\n"; }
function l5_n(int $n): string { return number_format($n, 0, ',', '.'); }

function l5_table_exists(PDO $pdo, string $t): bool {
  static $c = [];
  if (!isset($c[$t])) {
    $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
    $st->execute([$t]);
    $c[$t] = (int)$st->fetchColumn() > 0;
  }
  return $c[$t];
}

function l5_has_col(PDO $pdo, string $t, string $col): bool {
  static $c = [];
  $k = $t . '.' . $col;
  if (!isset($c[$k])) {
    $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?');
    $st->execute([$t, $col]);
    $c[$k] = (int)$st->fetchColumn() > 0;
  }
  return $c[$k];
}

/** de/para da migração: source_id => target_id (só os ligados a um registro). */
function l5_map(PDO $pdo, int $cid, string $entity): array {
  $st = $pdo->prepare('SELECT source_id, target_id FROM migr_source_map WHERE company_id=? AND source_system=? AND entity=? AND target_id>0');
  $st->execute([$cid, L5_SOURCE, $entity]);
  $out = [];
  foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(string)$r['source_id']] = (int)$r['target_id'];
  return $out;
}

/** Ids (de $ids) que aparecem em $table.$col da empresa. */
function l5_used(PDO $pdo, int $cid, string $table, string $col, array $ids, string $extra = ''): array {
  $used = [];
  foreach (array_chunk(array_values(array_unique($ids)), 500) as $chunk) {
    $ph = implode(',', array_fill(0, count($chunk), '?'));
    $st = $pdo->prepare("SELECT DISTINCT `$col` FROM `$table` WHERE company_id=? AND `$col` IN ($ph)" . $extra);
    $st->execute(array_merge([$cid], $chunk));
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $v) $used[(int)$v] = true;
  }
  return $used;
}

/**
 * Procura em TODAS as tabelas da empresa referências aos ids (coluna com um dos nomes dados).
 * Devolve id => tabela onde apareceu. Tabelas da própria migração ficam fora ($ignore).
 */
function l5_refs(PDO $pdo, int $cid, array $ids, array $colNames, array $ignore, ?callable $accept = null): array {
  if (!$ids) return [];
  $ph = implode(',', array_fill(0, count($colNames), '?'));
  $st = $pdo->prepare("SELECT c.TABLE_NAME AS tname, c.COLUMN_NAME AS cname FROM information_schema.COLUMNS c
    JOIN information_schema.COLUMNS k ON k.TABLE_SCHEMA=c.TABLE_SCHEMA AND k.TABLE_NAME=c.TABLE_NAME AND k.COLUMN_NAME='company_id'
    JOIN information_schema.TABLES t ON t.TABLE_SCHEMA=c.TABLE_SCHEMA AND t.TABLE_NAME=c.TABLE_NAME AND t.TABLE_TYPE='BASE TABLE'
    WHERE c.TABLE_SCHEMA=DATABASE() AND c.COLUMN_NAME IN ($ph)");
  $st->execute($colNames);
  $out = [];
  foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $t = (string)$r['tname'];
    if (in_array($t, $ignore, true) || strpos($t, 'migr_') === 0) continue;
    if ($accept && !$accept($t, (string)$r['cname'])) continue;
    foreach (l5_used($pdo, $cid, $t, (string)$r['cname'], $ids) as $id => $_) if (!isset($out[$id])) $out[$id] = $t;
  }
  return $out;
}

function l5_delete(PDO $pdo, int $cid, string $table, string $col, array $ids, string $extra = ''): int {
  if (!$ids || !l5_table_exists($pdo, $table)) return 0;
  $n = 0;
  foreach (array_chunk(array_values(array_unique($ids)), 500) as $chunk) {
    $ph = implode(',', array_fill(0, count($chunk), '?'));
    $st = $pdo->prepare("DELETE FROM `$table` WHERE company_id=? AND `$col` IN ($ph)" . $extra);
    $st->execute(array_merge([$cid], $chunk));
    $n += $st->rowCount();
  }
  return $n;
}

function l5_unmap(PDO $pdo, int $cid, array $entities, array $keepTargets = []): void {
  foreach ($entities as $e) {
    if ($keepTargets) {
      $ph = implode(',', array_fill(0, count($keepTargets), '?'));
      $pdo->prepare("DELETE FROM migr_source_map WHERE company_id=? AND source_system=? AND entity=? AND target_id NOT IN ($ph)")
        ->execute(array_merge([$cid, L5_SOURCE, $e], array_values($keepTargets)));
    } else {
      $pdo->prepare('DELETE FROM migr_source_map WHERE company_id=? AND source_system=? AND entity=?')->execute([$cid, L5_SOURCE, $e]);
    }
  }
}

function l5_skip_report(array $skip, string $what): void {
  if (!$skip) return;
  $by = [];
  foreach ($skip as $id => $t) $by[$t][] = $id;
  foreach ($by as $t => $list) {
    l5_out('     mantidos ' . l5_n(count($list)) . " $what (usados no Nexa: $t) — ids " . implode(', ', array_slice($list, 0, 15)) . (count($list) > 15 ? ', ...' : ''));
  }
}

// ------------------------------------------------------------------ empresa

if (!l5_table_exists($pdo, 'migr_source_map')) {
  l5_out("Banco $dbName: a migração do CPlus5 nunca foi preparada aqui (tabela migr_source_map não existe). Nada a fazer.");
  exit(0);
}

$empresa = trim((string)($opt['empresa'] ?? ''));
if ($empresa === '') {
  l5_out("Banco: $dbName");
  l5_out('Empresas com dados da migração do CPlus5:');
  $rows = $pdo->query("SELECT m.company_id, c.slug, c.name, COUNT(*) n FROM migr_source_map m LEFT JOIN companies c ON c.id=m.company_id
    WHERE m.source_system='CPLUS5' GROUP BY m.company_id, c.slug, c.name ORDER BY c.name")->fetchAll(PDO::FETCH_ASSOC);
  if (!$rows) l5_out('  (nenhuma)');
  foreach ($rows as $r) l5_out(sprintf('  --empresa=%-25s  %s (id %d, %s registros ligados)', (string)$r['slug'], (string)$r['name'], (int)$r['company_id'], l5_n((int)$r['n'])));
  l5_out();
  l5_out('Para ver o que seria apagado: php tools/mc5_limpar_migracao.php --empresa=SLUG');
  exit(0);
}

$st = ctype_digit($empresa)
  ? $pdo->prepare('SELECT id, slug, name FROM companies WHERE id=?')
  : $pdo->prepare('SELECT id, slug, name FROM companies WHERE slug=?');
$st->execute([$empresa]);
$company = $st->fetch(PDO::FETCH_ASSOC);
if (!$company) {
  $st = $pdo->prepare('SELECT id, slug, name FROM companies WHERE name LIKE ? ORDER BY name LIMIT 20');
  $st->execute(['%' . $empresa . '%']);
  $found = $st->fetchAll(PDO::FETCH_ASSOC);
  if (count($found) !== 1) {
    l5_out("Empresa \"$empresa\" não encontrada" . ($found ? '; achei estas, use o slug:' : '.'));
    foreach ($found as $f) l5_out('  --empresa=' . $f['slug'] . '  ' . $f['name'] . ' (id ' . $f['id'] . ')');
    exit(1);
  }
  $company = $found[0];
}
$cid = (int)$company['id'];

$steps = L5_STEPS;
if (!empty($opt['etapas'])) {
  $want = array_filter(array_map('trim', explode(',', strtolower((string)$opt['etapas']))));
  $bad = array_diff($want, L5_STEPS);
  if ($bad) { l5_out('Etapa desconhecida: ' . implode(', ', $bad) . '. Use: ' . implode(', ', L5_STEPS)); exit(1); }
  $steps = array_values(array_intersect(L5_STEPS, $want));
}

l5_out("Banco: $dbName");
l5_out('Empresa: ' . $company['name'] . ' (slug ' . $company['slug'] . ', id ' . $cid . ')');
l5_out('Etapas: ' . implode(', ', $steps));
l5_out($confirm ? '>>> APAGANDO <<<' : 'Simulação: nada será apagado. Para apagar, repita o comando com --confirmar');
l5_out();

$jobSt = $pdo->prepare("SELECT * FROM migr_cplus5_jobs WHERE company_id=? AND status='ATIVO' ORDER BY id DESC LIMIT 1");
$jobSt->execute([$cid]);
$job = $jobSt->fetch(PDO::FETCH_ASSOC) ?: null;
$st = $pdo->prepare('SELECT MIN(created_at) FROM migr_cplus5_jobs WHERE company_id=?');
$st->execute([$cid]);
$firstJobAt = (string)($st->fetchColumn() ?: '');

$cleaned = [];
$failed = false;

foreach ($steps as $step) {
  try {
    if ($confirm) $pdo->beginTransaction();
    switch ($step) {

      case 'estoque':
        // Lançamentos gravados pela migração: abertura e kardex (observação "CPlus5: ..." / "Saldo de abertura ...").
        $where = "company_id=? AND origem_tipo IN ('MIGRACAO_CPLUS5','PDV','XML_NFE') AND (observacao LIKE 'CPlus5: %' OR observacao LIKE 'Saldo de abertura da migração do CPlus5%')";
        if (!l5_table_exists($pdo, 'estoque_movimentos')) { l5_out('estoque: nada a fazer'); break; }
        $st = $pdo->prepare("SELECT produto_id, COUNT(*) n, SUM(saldo_posterior - saldo_anterior) delta FROM estoque_movimentos WHERE $where GROUP BY produto_id");
        $st->execute([$cid]);
        $prods = $st->fetchAll(PDO::FETCH_ASSOC);
        $moves = array_sum(array_map(fn($r) => (int)$r['n'], $prods));
        l5_out('estoque: ' . l5_n($moves) . ' lançamentos em ' . l5_n(count($prods)) . ' produtos (o estoque de cada produto volta ao que era antes da migração)');
        if ($confirm && $moves > 0) {
          $up = $pdo->prepare('UPDATE produtos SET estoque_atual = estoque_atual - ? WHERE company_id=? AND id=?');
          foreach ($prods as $p) $up->execute([round((float)$p['delta'], 4), $cid, (int)$p['produto_id']]);
          $pdo->prepare("DELETE FROM estoque_movimentos WHERE $where")->execute([$cid]);
        }
        if ($confirm) l5_unmap($pdo, $cid, ['estoque_abertura', 'kardex']);
        break;

      case 'entradas':
        $map = l5_map($pdo, $cid, 'entrada');
        $nexa = l5_map($pdo, $cid, 'entrada_nexa'); // notas que já existiam no Nexa: não apagar
        $ids = [];
        foreach ($map as $src => $id) if (!isset($nexa[$src])) $ids[] = $id;
        $skip = l5_refs($pdo, $cid, $ids, ['xml_import_id', 'fiscal_xml_import_id'], ['fiscal_xml_items']);
        $del = array_values(array_diff($ids, array_keys($skip)));
        l5_out('entradas: ' . l5_n(count($del)) . ' entradas de notas (XML) a apagar; ' . l5_n(count($map) - count($ids)) . ' já existiam no Nexa e ficam');
        l5_skip_report($skip, 'entradas');
        if ($confirm) {
          l5_delete($pdo, $cid, 'fiscal_xml_items', 'xml_import_id', $del);
          l5_delete($pdo, $cid, 'fiscal_xml_imports', 'id', $del);
          if (l5_table_exists($pdo, 'estoque_movimentos')) foreach (array_chunk($del, 500) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            $pdo->prepare("UPDATE estoque_movimentos SET origem_tipo='MIGRACAO_CPLUS5', origem_id=NULL WHERE company_id=? AND origem_tipo='XML_NFE' AND observacao LIKE 'CPlus5: %' AND origem_id IN ($ph)")->execute(array_merge([$cid], $chunk));
          }
          l5_unmap($pdo, $cid, ['entrada'], array_keys($skip));
          l5_unmap($pdo, $cid, ['entrada_nexa']);
        }
        break;

      case 'os':
        $ids = array_values(l5_map($pdo, $cid, 'os'));
        // Nas tabelas os_* a O.S. aparece como order_id; nas outras como os_order_id.
        $skip = l5_refs($pdo, $cid, $ids, ['os_order_id', 'order_id'], ['os_order_items', 'os_order_field_values', 'os_status_history'],
          static function (string $t, string $c): bool { return $c === 'os_order_id' || strpos($t, 'os_') === 0; });
        $del = array_values(array_diff($ids, array_keys($skip)));
        l5_out('os: ' . l5_n(count($del)) . ' ordens de serviço a apagar');
        l5_skip_report($skip, 'O.S.');
        if ($confirm) {
          foreach (['os_order_items', 'os_order_field_values', 'os_status_history'] as $t) {
            if (l5_table_exists($pdo, $t) && l5_has_col($pdo, $t, 'order_id')) l5_delete($pdo, $cid, $t, 'order_id', $del);
          }
          l5_delete($pdo, $cid, 'os_orders', 'id', $del);
          l5_unmap($pdo, $cid, ['os'], array_keys($skip));
        }
        break;

      case 'pedidos':
        $ids = array_values(l5_map($pdo, $cid, 'pedido'));
        // order_id/pedido_id das tabelas os_* e compras_* são de O.S. e de pedidos de compra: não contam.
        $skip = l5_refs($pdo, $cid, $ids, ['pedido_id', 'order_id'], ['pedido_itens', 'finance_receivables', 'os_orders', 'estoque_movimentos'],
          static function (string $t, string $c): bool { return strpos($t, 'os_') !== 0 && strpos($t, 'compras_') !== 0; });
        $del = array_values(array_diff($ids, array_keys($skip)));
        l5_out('pedidos: ' . l5_n(count($del)) . ' pedidos (vendas) a apagar, com os itens');
        l5_skip_report($skip, 'pedidos');
        if ($confirm && $del) {
          foreach (array_chunk($del, 500) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            $args = array_merge([$cid], $chunk);
            if (l5_has_col($pdo, 'finance_receivables', 'order_id')) $pdo->prepare("UPDATE finance_receivables SET order_id=NULL WHERE company_id=? AND order_id IN ($ph)")->execute($args);
            if (l5_table_exists($pdo, 'os_orders') && l5_has_col($pdo, 'os_orders', 'pedido_id')) $pdo->prepare("UPDATE os_orders SET pedido_id=NULL WHERE company_id=? AND pedido_id IN ($ph)")->execute($args);
            if (l5_table_exists($pdo, 'estoque_movimentos')) $pdo->prepare("UPDATE estoque_movimentos SET origem_tipo='MIGRACAO_CPLUS5', origem_id=NULL WHERE company_id=? AND origem_tipo='PDV' AND observacao LIKE 'CPlus5: %' AND origem_id IN ($ph)")->execute($args);
            if (l5_table_exists($pdo, 'brain_event_outbox')) $pdo->prepare("DELETE FROM brain_event_outbox WHERE company_id=? AND entity_type='order' AND entity_id IN ($ph)")->execute($args);
          }
          l5_delete($pdo, $cid, 'pedido_itens', 'pedido_id', $del);
          l5_delete($pdo, $cid, 'pedidos', 'id', $del);
        }
        if ($confirm) l5_unmap($pdo, $cid, ['pedido'], array_keys($skip));
        break;

      case 'pagar':
      case 'receber':
        $table = $step === 'receber' ? 'finance_receivables' : 'finance_payables';
        $origin = $step === 'receber' ? 'RECEBER' : 'PAGAR';
        $ids = array_values(l5_map($pdo, $cid, $step));
        // Usado no Nexa: baixa que não é a histórica da migração, ou qualquer outra tabela ligada ao título.
        $skip = [];
        foreach (l5_used($pdo, $cid, 'finance_settlements', 'origin_id', $ids, " AND origin_type='$origin' AND (movement_id IS NOT NULL OR COALESCE(notes,'') NOT LIKE 'Baixa feita no CPlus5%')") as $id => $_) $skip[$id] = 'finance_settlements (baixa feita no Nexa)';
        $colNames = $step === 'receber' ? ['receivable_id', 'finance_receivable_id'] : ['payable_id', 'finance_payable_id'];
        $skip += l5_refs($pdo, $cid, $ids, $colNames, ['whatsapp_billing_sends']);
        $del = array_values(array_diff($ids, array_keys($skip)));
        $sum = 0.0;
        foreach (array_chunk($del, 500) as $chunk) {
          $ph = implode(',', array_fill(0, count($chunk), '?'));
          $q = $pdo->prepare("SELECT COALESCE(SUM(open_amount),0) FROM $table WHERE company_id=? AND id IN ($ph) AND status IN ('ABERTO','PARCIAL')");
          $q->execute(array_merge([$cid], $chunk));
          $sum += (float)$q->fetchColumn();
        }
        l5_out("$step: " . l5_n(count($del)) . ' títulos a apagar (R$ ' . number_format($sum, 2, ',', '.') . ' em aberto), com as baixas históricas');
        l5_skip_report($skip, 'títulos');
        if ($confirm) {
          l5_delete($pdo, $cid, 'finance_settlements', 'origin_id', $del, " AND origin_type='$origin' AND movement_id IS NULL");
          if ($step === 'receber' && l5_table_exists($pdo, 'whatsapp_billing_sends') && l5_has_col($pdo, 'whatsapp_billing_sends', 'receivable_id')) l5_delete($pdo, $cid, 'whatsapp_billing_sends', 'receivable_id', $del);
          l5_delete($pdo, $cid, $table, 'id', $del);
          l5_unmap($pdo, $cid, [$step], array_keys($skip));
        }
        break;

      case 'contas':
        $ids = array_values(l5_map($pdo, $cid, 'conta'));
        $created = [];
        if ($ids && $firstJobAt !== '' && l5_has_col($pdo, 'finance_bank_accounts', 'created_at')) {
          // Criada pela migração = cadastrada depois do envio do primeiro pacote.
          foreach (array_chunk($ids, 500) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            $q = $pdo->prepare("SELECT id FROM finance_bank_accounts WHERE company_id=? AND id IN ($ph) AND created_at >= ?");
            $q->execute(array_merge([$cid], $chunk, [$firstJobAt]));
            foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $id) $created[(int)$id] = true;
          }
        }
        // Referências que sobram (baixas históricas dos títulos que ficaram, extrato) não contam.
        $skip = l5_refs($pdo, $cid, array_keys($created), ['bank_account_id'], ['finance_settlements']);
        foreach (l5_used($pdo, $cid, 'finance_settlements', 'bank_account_id', array_keys($created), ' AND movement_id IS NOT NULL') as $id => $_) $skip[$id] = 'finance_settlements (baixa feita no Nexa)';
        $del = array_values(array_diff(array_keys($created), array_keys($skip)));
        // Já existia no Nexa e a migração só pôs o saldo: volta o saldo inicial para zero.
        $zero = array_values(array_diff($ids, array_keys($created)));
        $st = $pdo->prepare('SELECT COUNT(*) FROM migr_extrato WHERE company_id=? AND source_system=?');
        $st->execute([$cid, L5_SOURCE]);
        l5_out('contas: ' . l5_n(count($del)) . ' caixas/bancos criados pela migração a apagar; ' . l5_n(count($zero)) . ' que já existiam no Nexa voltam ao saldo inicial zero; ' . l5_n((int)$st->fetchColumn()) . ' linhas do extrato de consulta');
        l5_skip_report($skip, 'contas');
        if ($confirm) {
          foreach (array_chunk($del, 500) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            $pdo->prepare("UPDATE finance_settlements SET bank_account_id=NULL WHERE company_id=? AND movement_id IS NULL AND bank_account_id IN ($ph)")->execute(array_merge([$cid], $chunk));
          }
          l5_delete($pdo, $cid, 'finance_bank_accounts', 'id', $del);
          foreach (array_chunk($zero, 500) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            $pdo->prepare("UPDATE finance_bank_accounts SET initial_balance=0 WHERE company_id=? AND id IN ($ph)")->execute(array_merge([$cid], $chunk));
          }
          $pdo->prepare('DELETE FROM migr_extrato WHERE company_id=? AND source_system=?')->execute([$cid, L5_SOURCE]);
          l5_unmap($pdo, $cid, ['conta'], array_keys($skip));
        }
        break;
    }
    if ($confirm) $pdo->commit();
    $cleaned[] = $step;
  } catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    l5_out("ERRO na etapa $step (nada desta etapa foi apagado): " . $e->getMessage());
    $failed = true;
    break;
  }
}

// Volta o andamento das etapas limpas na tela e pede a escolha do que importar de novo.
$stepKey = ['estoque' => 'estoque', 'entradas' => 'entradas', 'os' => 'os', 'pedidos' => 'pedidos', 'pagar' => 'pagar', 'receber' => 'receber', 'contas' => 'contas'];
if ($confirm && $job && $cleaned) {
  $stepsJson = json_decode((string)$job['steps_json'], true) ?: [];
  $config = json_decode((string)$job['config_json'], true) ?: [];
  foreach ($cleaned as $s) unset($stepsJson[$stepKey[$s]]);
  unset($config['scope']);
  $pdo->prepare('UPDATE migr_cplus5_jobs SET steps_json=?, config_json=?, updated_at=NOW() WHERE company_id=? AND id=?')
    ->execute([json_encode((object)$stepsJson, JSON_UNESCAPED_UNICODE), json_encode((object)$config, JSON_UNESCAPED_UNICODE), $cid, (int)$job['id']]);
}

l5_out();
l5_out('Clientes, fornecedores e produtos não foram mexidos.');
if (!$confirm) l5_out('Nada foi apagado. Confira os números acima e repita com --confirmar.');
elseif (!$failed) l5_out('Pronto. Na tela da migração, escolha de novo "O que importar", clique em "Salvar o que importar" e importe.');
exit($failed ? 1 : 0);
