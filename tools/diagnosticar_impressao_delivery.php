<?php
declare(strict_types=1);

/**
 * Diagnóstico da impressão automática do Delivery (Catálogo de Pedidos) na cozinha.
 * Uso (VPS):
 *   php /var/www/nexa/tools/diagnosticar_impressao_delivery.php guilherme-s
 *   php /var/www/nexa/tools/diagnosticar_impressao_delivery.php guilherme-s --enfileirar=1234
 * O 1º parâmetro é o endereço (slug) ou o id da empresa. Sem --enfileirar só lê dados.
 * --enfileirar=ID coloca na fila da cozinha o pedido (id interno, coluna "ID" abaixo)
 * que ficou de fora — só se ainda não estiver na fila.
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Execute somente pelo terminal.\n"); }

$root = dirname(__DIR__);
require_once $root . '/config/pdo.php';
require_once $root . '/config/helpers.php';
require_once $root . '/config/load_config.php';
require_once $root . '/config/company_sequences.php';
require_once $root . '/config/delivery_auto_print.php';
app_apply_company_timezone($pdo, 'America/Sao_Paulo');
$GLOBALS['pdo'] = $pdo;

$line = static function (string $t = ''): void { echo $t . "\n"; };
$ok = static fn(bool $v): string => $v ? 'OK' : 'NÃO';

$arg = trim((string)($argv[1] ?? ''));
$queueId = 0;
foreach (array_slice($argv, 1) as $a) if (preg_match('/^--enfileirar=(\d+)$/', (string)$a, $m)) $queueId = (int)$m[1];
if ($arg === '' || str_starts_with($arg, '--')) exit("Informe o endereço (slug) ou o id da empresa. Ex.: php tools/diagnosticar_impressao_delivery.php guilherme-s\n");

$st = $pdo->prepare('SELECT id, name, slug FROM companies WHERE slug = ? OR id = ? LIMIT 1');
$st->execute([$arg, ctype_digit($arg) ? (int)$arg : 0]);
$company = $st->fetch(PDO::FETCH_ASSOC);
if (!$company) exit("Empresa não encontrada: {$arg}\n");
$cid = (int)$company['id'];

$line('== Impressão automática do Delivery — ' . $company['name'] . ' (#' . $cid . ', ' . $company['slug'] . ') — ' . date('d/m/Y H:i:s') . ' ==');

$colOk = delivery_auto_print_column($pdo, 'comanda_print_jobs', 'pedido_id');
$line('1. Atualização do banco "Impressão automática do Delivery v1": ' . ($colOk ? 'APLICADA' : 'NÃO APLICADA → aplique no Atualizador do Banco'));
$moduleOk = false;
try { $moduleOk = function_exists('saas_company_has_module') && saas_company_has_module($pdo, $cid, 'comandas'); } catch (Throwable $e) {}
$line('2. Módulo Comandas na empresa: ' . $ok($moduleOk) . ($moduleOk ? '' : ' → a fila da cozinha é a das Comandas'));
$biz = load_business_config($cid);
$flag = !empty($biz['delivery_alerts']['auto_print_kitchen']);
$line('3. Opção marcada em Configurações gerais: ' . ($flag ? 'SIM' : 'NÃO → marque "Impressão automática do pedido do delivery" e salve'));
$line('   Resultado: ' . (delivery_auto_print_enabled($pdo, $cid, $biz) ? 'impressão automática LIGADA' : 'impressão automática DESLIGADA'));

// Agentes de impressão
$line();
$line('Agentes de impressão (computadores da loja):');
try {
  $st = $pdo->prepare('SELECT id, name, is_active, machine_name, agent_version, last_seen_at, allowed_groups_json FROM comanda_print_agents WHERE company_id = ? ORDER BY id');
  $st->execute([$cid]);
  $agents = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
  if (!$agents) $line('  nenhum agente cadastrado (o pedido fica na fila até alguém abrir o Monitor de impressão)');
  foreach ($agents as $a) {
    $seen = $a['last_seen_at'] ? (time() - strtotime((string)$a['last_seen_at'])) : null;
    $line(sprintf('  #%d %s | %s | %s | último contato: %s | setores: %s', $a['id'], $a['name'], (int)$a['is_active'] ? 'ativo' : 'INATIVO',
      $a['machine_name'] ?: '-', $seen === null ? 'nunca' : ($seen < 120 ? 'ONLINE' : 'há ' . round($seen / 60) . ' min'), (string)$a['allowed_groups_json']));
  }
} catch (Throwable $e) { $line('  (tabela de agentes não encontrada)'); }

// Últimos pedidos do catálogo e se foram para a fila
$line();
$line('Últimos pedidos do Catálogo (Delivery) e a fila da cozinha:');
try {
  $st = $pdo->prepare("SELECT * FROM pedidos WHERE company_id = ? AND source = 'delivery' ORDER BY id DESC LIMIT 8");
  $st->execute([$cid]);
  foreach (($st->fetchAll(PDO::FETCH_ASSOC) ?: []) as $p) {
    $jobs = '';
    if ($colOk) {
      $sj = $pdo->prepare('SELECT group_name, status, error_message FROM comanda_print_jobs WHERE company_id = ? AND pedido_id = ? ORDER BY id');
      $sj->execute([$cid, (int)$p['id']]);
      $rows = $sj->fetchAll(PDO::FETCH_ASSOC) ?: [];
      $jobs = $rows ? implode('; ', array_map(static fn($j) => $j['group_name'] . '=' . $j['status'] . ($j['error_message'] ? ' (' . $j['error_message'] . ')' : ''), $rows)) : 'NÃO ESTÁ NA FILA';
    }
    $line(sprintf('  ID %d | nº %s | %s | %s | %s', $p['id'], company_sequence_display($p, 'pedidos'), $p['created_at'], mb_strimwidth((string)$p['nome_cliente'], 0, 28, '…'), $jobs ?: '(sem a atualização do banco)'));
  }
} catch (Throwable $e) { $line('  erro ao ler pedidos: ' . $e->getMessage()); }

if ($queueId > 0) {
  $line();
  if (!delivery_auto_print_ready($pdo, $cid)) exit("Não é possível enfileirar: falta a atualização do banco ou o módulo Comandas.\n");
  $n = delivery_auto_print_queue($pdo, $cid, $queueId, false);
  $line($n > 0 ? "Pedido ID {$queueId} colocado na fila da cozinha ({$n} setor(es))." : "Nada feito: o pedido ID {$queueId} não existe nesta empresa, já está na fila ou não tem itens para a cozinha.");
}

$line();
$line('Erros registrados no log (se houver): grep "impressão automática delivery" /var/log/apache2/error.log | tail -20');
