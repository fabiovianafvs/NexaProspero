<?php
declare(strict_types=1);

/**
 * Migração CPlus5 -> Nexa Próspero (Central de Importações > Migração do CPlus5).
 *
 * As planilhas são geradas no servidor da loja pelo kit tools/migracao_cplus5 (somente leitura
 * do banco do CPlus5) e enviadas num pacote .zip (ou uma a uma). A importação roda em etapas,
 * em lotes pequenos chamados pelo navegador (mesmo padrão das outras importações), com
 * retomada e sem duplicar: cada registro do CPlus5 fica ligado ao do Nexa em migr_source_map
 * (pessoas em nexa_person_source_map e produtos em product_import_product_map).
 *
 * Regras combinadas com o Fabio (30/11/2026):
 * - Contas a receber/pagar: abertos e quitados; a baixa dos quitados é gravada SEM movimento
 *   no caixa/banco (o saldo da conta vem como saldo inicial).
 * - Contas financeiras: saldo atual do CPlus5 = saldo inicial no Nexa; extrato só para consulta.
 * - Pedidos (vendas), O.S. e entradas viram registros do Nexa; o ESTOQUE é refeito pelos
 *   lançamentos do CPlus5 (kardex) na ordem das datas, com saldo de abertura calculado para o
 *   estoque final ficar igual ao do CPlus5. Pedidos/entradas NÃO geram financeiro.
 */

require_once __DIR__ . '/finance_module.php';
require_once __DIR__ . '/customer_import_module.php';
require_once __DIR__ . '/product_import_module.php';
require_once __DIR__ . '/stock_module.php';
require_once __DIR__ . '/company_sequences.php';

const MC5_SOURCE = 'CPLUS5';

if (!function_exists('mc5_files')) {
  /** Planilhas conhecidas: chave => [arquivo, rótulo, colunas obrigatórias]. */
  function mc5_files(): array {
    return [
      'clientes' => ['01_clientes.csv', 'Clientes', ['CODIGO', 'NOME']],
      'fornecedores' => ['02_fornecedores.csv', 'Fornecedores', ['CODIGO', 'NOME']],
      'produtos' => ['03_produtos.csv', 'Produtos', ['CODIGO', 'DESCRICAO']],
      'receber' => ['04_contas_receber.csv', 'Contas a receber', ['ID_TITULO_ORIGEM', 'VALOR', 'SITUACAO']],
      'pagar' => ['05_contas_pagar.csv', 'Contas a pagar', ['ID_TITULO_ORIGEM', 'VALOR', 'SITUACAO']],
      'contas' => ['06_contas_financeiras.csv', 'Contas financeiras (caixas e bancos)', ['CONTA_CODIGO', 'CONTA_NOME']],
      'extrato' => ['07_movimento_financeiro.csv', 'Movimento financeiro (extrato)', ['ID_MOVIMENTO_ORIGEM', 'CONTA_CODIGO', 'VALOR']],
      'pedidos' => ['08_pedidos.csv', 'Pedidos (vendas)', ['ID_VENDA_ORIGEM', 'PRODUTO_CODIGO']],
      'os' => ['09_ordens_servico.csv', 'Ordens de serviço', ['ID_OS_ORIGEM', 'NUMERO_OS']],
      'entradas' => ['10_entradas.csv', 'Entradas de notas', ['ID_ENTRADA_ORIGEM', 'PRODUTO_CODIGO']],
      'entradas_xml' => ['10b_entradas_xml.csv', 'XML das entradas', ['ID_ENTRADA_ORIGEM', 'XML']],
      'kardex' => ['11_estoque_lancamentos.csv', 'Lançamentos de estoque (kardex)', ['ID_LANCAMENTO_ORIGEM', 'PRODUTO_CODIGO', 'QUANTIDADE']],
    ];
  }
}

if (!function_exists('mc5_steps')) {
  /** Etapas na ordem obrigatória: chave => [rótulo, planilhas usadas, explicação]. */
  function mc5_steps(): array {
    return [
      'pessoas' => ['Clientes e fornecedores', ['clientes', 'fornecedores'], 'Cadastro de Pessoas. Quem é cliente e fornecedor vira uma pessoa só.'],
      'produtos' => ['Produtos', ['produtos'], 'Produtos com grupo, NCM, CEST, tributação, custo e preço. O estoque entra na última etapa.'],
      'contas' => ['Caixas, bancos e extrato', ['contas', 'extrato'], 'Cada conta com o saldo atual do CPlus5 como saldo inicial. O extrato fica só para consulta.'],
      'receber' => ['Contas a receber', ['receber'], 'Títulos abertos e quitados. Quitados entram como baixados, sem lançar de novo no caixa/banco.'],
      'pagar' => ['Contas a pagar', ['pagar'], 'Títulos abertos e quitados. Quitados entram como baixados, sem lançar de novo no caixa/banco.'],
      'pedidos' => ['Pedidos (vendas)', ['pedidos'], 'Vendas com os itens, sem gerar financeiro. O estoque é refeito na última etapa.'],
      'os' => ['Ordens de serviço', ['os'], 'O.S. com produtos e serviços, ligadas ao pedido gerado por elas.'],
      'entradas' => ['Entradas de notas', ['entradas', 'entradas_xml'], 'Notas de entrada com o XML, como entradas já geradas (sem contas a pagar novas).'],
      'estoque' => ['Estoque (kardex)', ['produtos', 'kardex'], 'Saldo de abertura e todos os lançamentos de estoque na ordem das datas. No fim, o estoque fica igual ao do CPlus5.'],
    ];
  }
}

/* ---------------------------------------------------------------- utilidades */

if (!function_exists('mc5_h')) {
  function mc5_h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
}

if (!function_exists('mc5_cut')) {
  function mc5_cut($v, int $max): string {
    $v = trim((string)$v);
    return function_exists('mb_substr') ? mb_substr($v, 0, $max, 'UTF-8') : substr($v, 0, $max);
  }
}

if (!function_exists('mc5_num')) {
  /** Número do CSV: "1234,56", "1.234,56" ou "1234.56". */
  function mc5_num($v): float {
    $s = trim((string)$v);
    if ($s === '') return 0.0;
    $s = str_replace(['R$', ' '], '', $s);
    if (strpos($s, ',') !== false) $s = str_replace(',', '.', str_replace('.', '', $s));
    return is_numeric($s) ? (float)$s : 0.0;
  }
}

if (!function_exists('mc5_date')) {
  /** dd/mm/aaaa [hh:mm:ss] -> Y-m-d [H:i:s]; vazio = null. */
  function mc5_date($v, bool $withTime = false): ?string {
    $s = trim((string)$v);
    if ($s === '') return null;
    if (preg_match('/^(\d{2})\/(\d{2})\/(\d{4})(?:[ T](\d{2}):(\d{2})(?::(\d{2}))?)?$/', $s, $m)) {
      if (!checkdate((int)$m[2], (int)$m[1], (int)$m[3])) return null;
      $d = $m[3] . '-' . $m[2] . '-' . $m[1];
      if (!$withTime) return $d;
      return $d . ' ' . ($m[4] ?? '00') . ':' . ($m[5] ?? '00') . ':' . ($m[6] ?? '00');
    }
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2})(?::(\d{2}))?)?/', $s, $m)) {
      if (!checkdate((int)$m[2], (int)$m[3], (int)$m[1])) return null;
      $d = $m[1] . '-' . $m[2] . '-' . $m[3];
      return $withTime ? $d . ' ' . ($m[4] ?? '00') . ':' . ($m[5] ?? '00') . ':' . ($m[6] ?? '00') : $d;
    }
    return null;
  }
}

if (!function_exists('mc5_digits')) {
  function mc5_digits($v, int $max = 40): string { return substr(preg_replace('/\D+/', '', (string)$v) ?? '', 0, $max); }
}

if (!function_exists('mc5_table_exists')) {
  function mc5_table_exists(PDO $pdo, string $table): bool {
    static $cache = [];
    if (array_key_exists($table, $cache)) return $cache[$table];
    try {
      $st = $pdo->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=? LIMIT 1');
      $st->execute([$table]);
      return $cache[$table] = (bool)$st->fetchColumn();
    } catch (Throwable $e) {
      return $cache[$table] = false;
    }
  }
}

if (!function_exists('mc5_columns')) {
  /** Colunas da tabela (minúsculas => nome real); cache por requisição. */
  function mc5_columns(PDO $pdo, string $table): array {
    static $cache = [];
    if (isset($cache[$table])) return $cache[$table];
    $out = [];
    try {
      $st = $pdo->prepare('SELECT column_name FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=?');
      $st->execute([$table]);
      foreach (($st->fetchAll(PDO::FETCH_COLUMN) ?: []) as $c) $out[strtolower((string)$c)] = (string)$c;
    } catch (Throwable $e) {}
    return $cache[$table] = $out;
  }
}

if (!function_exists('mc5_insert')) {
  /** INSERT só com as colunas que existem na tabela (nomes vêm do código, nunca do usuário). */
  function mc5_insert(PDO $pdo, string $table, array $data): int {
    $cols = mc5_columns($pdo, $table);
    $names = [];
    $vals = [];
    foreach ($data as $k => $v) {
      $key = strtolower((string)$k);
      if (!isset($cols[$key])) continue;
      $names[] = '`' . $cols[$key] . '`';
      $vals[] = $v;
    }
    if (!$names) throw new RuntimeException('Tabela ' . $table . ' sem colunas compatíveis.');
    $pdo->prepare('INSERT INTO `' . $table . '` (' . implode(',', $names) . ') VALUES (' . implode(',', array_fill(0, count($names), '?')) . ')')->execute($vals);
    return (int)$pdo->lastInsertId();
  }
}

if (!function_exists('mc5_schema_ready')) {
  function mc5_schema_ready(PDO $pdo): array {
    $missing = [];
    foreach (['migr_cplus5_jobs', 'migr_source_map', 'migr_extrato'] as $t) if (!mc5_table_exists($pdo, $t)) $missing[] = $t;
    $person = function_exists('customer_import_source_map_ready') && customer_import_source_map_ready($pdo);
    return ['ok' => !$missing && $person, 'missing' => $missing, 'person_map' => $person];
  }
}

/* --------------------------------------------------------------- de/para */

if (!function_exists('mc5_map_get')) {
  function mc5_map_get(PDO $pdo, int $cid, string $entity, string $sourceId): ?int {
    if ($sourceId === '') return null;
    $st = $pdo->prepare('SELECT target_id FROM migr_source_map WHERE company_id=? AND source_system=? AND entity=? AND source_id=? LIMIT 1');
    $st->execute([$cid, MC5_SOURCE, $entity, mc5_cut($sourceId, 64)]);
    $v = $st->fetchColumn();
    return $v === false ? null : (int)$v;
  }
}

if (!function_exists('mc5_map_set')) {
  function mc5_map_set(PDO $pdo, int $cid, string $entity, string $sourceId, int $targetId): void {
    if ($sourceId === '') return;
    $pdo->prepare('INSERT INTO migr_source_map (company_id, source_system, entity, source_id, target_id) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE target_id=VALUES(target_id)')
      ->execute([$cid, MC5_SOURCE, $entity, mc5_cut($sourceId, 64), $targetId]);
  }
}

if (!function_exists('mc5_map_all')) {
  /** Todo o de/para de uma entidade (para consultas em lote dentro da etapa). */
  function mc5_map_all(PDO $pdo, int $cid, string $entity): array {
    $st = $pdo->prepare('SELECT source_id, target_id FROM migr_source_map WHERE company_id=? AND source_system=? AND entity=?');
    $st->execute([$cid, MC5_SOURCE, $entity]);
    $out = [];
    foreach (($st->fetchAll(PDO::FETCH_ASSOC) ?: []) as $r) $out[(string)$r['source_id']] = (int)$r['target_id'];
    return $out;
  }
}

if (!function_exists('mc5_person_id')) {
  function mc5_person_id(PDO $pdo, int $cid, string $code): int {
    static $cache = [];
    $code = trim($code);
    if ($code === '') return 0;
    $k = $cid . '|' . $code;
    if (isset($cache[$k])) return $cache[$k];
    $row = customer_import_source_map_person($pdo, $cid, MC5_SOURCE, $code);
    return $cache[$k] = $row ? (int)$row['id'] : 0;
  }
}

if (!function_exists('mc5_product_id')) {
  function mc5_product_id(PDO $pdo, int $cid, string $code): int {
    static $cache = [];
    $code = trim($code);
    if ($code === '') return 0;
    $k = $cid . '|' . $code;
    if (isset($cache[$k])) return $cache[$k];
    $st = $pdo->prepare('SELECT product_id FROM product_import_product_map WHERE company_id=? AND source_type=? AND source_code=? LIMIT 1');
    $st->execute([$cid, MC5_SOURCE, $code]);
    return $cache[$k] = (int)($st->fetchColumn() ?: 0);
  }
}

if (!function_exists('mc5_default_person')) {
  /** Pessoa usada quando o título/venda do CPlus5 não tem pessoa (ex.: consumidor). */
  function mc5_default_person(PDO $pdo, int $cid, string $kind): int {
    $entity = $kind === 'fornecedor' ? 'pessoa_padrao_fornecedor' : 'pessoa_padrao_cliente';
    $id = mc5_map_get($pdo, $cid, $entity, 'padrao');
    if ($id) {
      $st = $pdo->prepare('SELECT id FROM finance_people WHERE company_id=? AND id=? LIMIT 1');
      $st->execute([$cid, $id]);
      if ($st->fetchColumn()) return $id;
    }
    $name = $kind === 'fornecedor' ? 'FORNECEDOR NÃO IDENTIFICADO (CPlus5)' : 'CLIENTE NÃO IDENTIFICADO (CPlus5)';
    $id = mc5_insert($pdo, 'finance_people', [
      'company_id' => $cid, 'name' => $name, 'person_type' => 'JURIDICA',
      'is_customer' => $kind === 'fornecedor' ? 0 : 1, 'is_supplier' => $kind === 'fornecedor' ? 1 : 0,
      'active' => 1, 'notes' => 'Criado pela migração do CPlus5 para títulos sem pessoa.',
    ]);
    mc5_map_set($pdo, $cid, $entity, 'padrao', $id);
    return $id;
  }
}

/* ------------------------------------------------------- arquivos e pacote */

if (!function_exists('mc5_storage_root')) {
  function mc5_storage_root(int $cid): string {
    $base = dirname(__DIR__) . '/storage/migracao_cplus5';
    if (!is_dir($base) && !@mkdir($base, 0775, true) && !is_dir($base)) throw new RuntimeException('Não foi possível criar a pasta da migração.');
    $deny = $base . '/.htaccess';
    if (!is_file($deny)) @file_put_contents($deny, "Require all denied\nDeny from all\n");
    $dir = $base . '/' . max(1, $cid);
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) throw new RuntimeException('Não foi possível preparar a pasta da empresa.');
    return $dir;
  }
}

if (!function_exists('mc5_job_dir')) {
  function mc5_job_dir(int $cid, array $job): string {
    $token = (string)($job['token'] ?? '');
    if (!preg_match('/^[a-f0-9]{32}$/', $token)) throw new RuntimeException('Pacote inválido.');
    $dir = mc5_storage_root($cid) . '/' . $token;
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) throw new RuntimeException('Não foi possível preparar a pasta do pacote.');
    foreach (['csv', 'xml', 'cache', 'upload'] as $sub) if (!is_dir($dir . '/' . $sub)) @mkdir($dir . '/' . $sub, 0775, true);
    return $dir;
  }
}

if (!function_exists('mc5_job_current')) {
  function mc5_job_current(PDO $pdo, int $cid, bool $create = false, int $userId = 0): ?array {
    $st = $pdo->prepare("SELECT * FROM migr_cplus5_jobs WHERE company_id=? AND status='ATIVO' ORDER BY id DESC LIMIT 1");
    $st->execute([$cid]);
    $job = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    if (!$job && $create) {
      $token = bin2hex(random_bytes(16));
      $pdo->prepare("INSERT INTO migr_cplus5_jobs (company_id, token, status, files_json, config_json, steps_json, created_by, updated_at) VALUES (?,?, 'ATIVO', '{}', '{}', '{}', ?, NOW())")
        ->execute([$cid, $token, $userId ?: null]);
      return mc5_job_current($pdo, $cid, false);
    }
    if ($job) {
      foreach (['files_json' => 'files', 'config_json' => 'config', 'steps_json' => 'steps'] as $col => $key) {
        $d = json_decode((string)($job[$col] ?? ''), true);
        $job[$key] = is_array($d) ? $d : [];
      }
    }
    return $job;
  }
}

if (!function_exists('mc5_job_save')) {
  function mc5_job_save(PDO $pdo, int $cid, array $job): void {
    $pdo->prepare('UPDATE migr_cplus5_jobs SET files_json=?, config_json=?, steps_json=?, updated_at=NOW() WHERE company_id=? AND id=?')
      ->execute([
        json_encode($job['files'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        json_encode($job['config'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        json_encode($job['steps'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        $cid, (int)$job['id'],
      ]);
  }
}

if (!function_exists('mc5_job_discard')) {
  /** Descarta o pacote (arquivos). O que já foi importado continua no Nexa e no de/para. */
  function mc5_job_discard(PDO $pdo, int $cid, array $job): void {
    $pdo->prepare("UPDATE migr_cplus5_jobs SET status='DESCARTADO', updated_at=NOW() WHERE company_id=? AND id=?")->execute([$cid, (int)$job['id']]);
    try { mc5_rmdir(mc5_job_dir($cid, $job)); } catch (Throwable $e) {}
  }
}

if (!function_exists('mc5_rmdir')) {
  function mc5_rmdir(string $dir): void {
    if (!is_dir($dir) || is_link($dir)) return;
    foreach ((array)scandir($dir) as $f) {
      if ($f === '.' || $f === '..') continue;
      $p = $dir . '/' . $f;
      if (is_dir($p) && !is_link($p)) mc5_rmdir($p); else @unlink($p);
    }
    @rmdir($dir);
  }
}

if (!function_exists('mc5_file_key_by_name')) {
  /** Reconhece a planilha pelo nome do arquivo (aceita com ou sem o número na frente). */
  function mc5_file_key_by_name(string $name): ?string {
    $base = strtolower(basename(str_replace('\\', '/', $name)));
    foreach (mc5_files() as $key => $def) {
      $known = strtolower($def[0]);
      if ($base === $known) return $key;
      if ($base === preg_replace('/^\d+b?_/', '', $known)) return $key;
    }
    return null;
  }
}

if (!function_exists('mc5_receive_chunk')) {
  /**
   * Recebe um pedaço do arquivo enviado pelo navegador (até 2 MB por vez). No último pedaço,
   * um .zip é aberto e só as planilhas conhecidas são guardadas; um .csv vai direto.
   */
  function mc5_receive_chunk(PDO $pdo, int $cid, array $job, string $fileName, int $index, int $total, int $size, array $chunk): array {
    if (($chunk['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string)($chunk['tmp_name'] ?? ''))) throw new RuntimeException('A parte do arquivo não chegou ao servidor.');
    return mc5_store_chunk($pdo, $cid, $job, $fileName, $index, $total, $size, (string)$chunk['tmp_name']);
  }
}

if (!function_exists('mc5_store_chunk')) {
  function mc5_store_chunk(PDO $pdo, int $cid, array $job, string $fileName, int $index, int $total, int $size, string $chunkPath): array {
    $fileName = basename(str_replace('\\', '/', $fileName));
    $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
    if (!in_array($ext, ['zip', 'csv'], true)) throw new RuntimeException('Envie o pacote .zip ou as planilhas .csv.');
    if ($size <= 0 || $size > 512 * 1024 * 1024) throw new RuntimeException('Tamanho do arquivo inválido (máximo 512 MB).');
    if ($index < 0 || $total < 1 || $index >= $total || $total > 400) throw new RuntimeException('Parte do arquivo inválida.');
    $dir = mc5_job_dir($cid, $job);
    $part = $dir . '/upload/' . hash('sha256', $fileName . '|' . $size) . '.part';
    $data = (string)file_get_contents($chunkPath);
    if ($index === 0) @unlink($part);
    $current = is_file($part) ? (int)filesize($part) : 0;
    $expectedStart = $index === 0 ? 0 : $current;
    if ($index > 0 && $current <= 0) throw new RuntimeException('Envio fora de ordem. Envie o arquivo de novo.');
    if (file_put_contents($part, $data, FILE_APPEND | LOCK_EX) === false) throw new RuntimeException('Não foi possível gravar o arquivo.');
    clearstatcache(true, $part);
    if ($index < $total - 1) return ['done' => false, 'received' => (int)filesize($part), 'start' => $expectedStart];
    if ((int)filesize($part) !== $size) { @unlink($part); throw new RuntimeException('O arquivo chegou incompleto. Envie de novo.'); }

    $stored = [];
    if ($ext === 'zip') {
      if (!class_exists('ZipArchive')) throw new RuntimeException('O servidor não tem suporte a .zip (php-zip).');
      $zip = new ZipArchive();
      if ($zip->open($part) !== true) { @unlink($part); throw new RuntimeException('Não foi possível abrir o .zip.'); }
      try {
        for ($i = 0; $i < $zip->numFiles; $i++) {
          $stat = $zip->statIndex($i);
          $entry = (string)($stat['name'] ?? '');
          if ($entry === '' || substr($entry, -1) === '/') continue;
          $key = mc5_file_key_by_name($entry);
          if (!$key) continue;
          if ((int)($stat['size'] ?? 0) > 512 * 1024 * 1024) throw new RuntimeException('Planilha grande demais dentro do .zip: ' . basename($entry));
          $in = $zip->getStream($entry);
          if (!$in) throw new RuntimeException('Não foi possível ler ' . basename($entry) . ' no .zip.');
          $dest = $dir . '/csv/' . mc5_files()[$key][0];
          $out = fopen($dest . '.tmp', 'wb');
          stream_copy_to_stream($in, $out);
          fclose($in); fclose($out);
          rename($dest . '.tmp', $dest);
          $stored[] = $key;
        }
      } finally {
        $zip->close();
      }
      @unlink($part);
      if (!$stored) throw new RuntimeException('Nenhuma planilha do CPlus5 foi encontrada no .zip. Use o pacote gerado pelo kit de extração.');
    } else {
      $key = mc5_file_key_by_name($fileName);
      if (!$key) { @unlink($part); throw new RuntimeException('Nome de planilha não reconhecido: ' . $fileName . '. Use os nomes gerados pelo kit (ex.: 04_contas_receber.csv).'); }
      rename($part, $dir . '/csv/' . mc5_files()[$key][0]);
      $stored[] = $key;
    }
    foreach ($stored as $key) {
      // Planilha nova: apaga o cache lido antes e confere o conteúdo.
      foreach ((array)glob($dir . '/cache/*') as $f) @unlink($f);
      $job['files'][$key] = mc5_file_analyze($cid, $job, $key);
    }
    mc5_job_save($pdo, $cid, $job);
    return ['done' => true, 'stored' => $stored];
  }
}

if (!function_exists('mc5_csv_read')) {
  /**
   * Lê a planilha CSV (separador ; ou ,; com ou sem BOM) e devolve as linhas como
   * [COLUNA => valor]. Resultado guardado comprimido em cache/ para os próximos lotes.
   */
  function mc5_csv_read(int $cid, array $job, string $key): array {
    $files = mc5_files();
    if (!isset($files[$key])) throw new RuntimeException('Planilha desconhecida.');
    $dir = mc5_job_dir($cid, $job);
    $path = $dir . '/csv/' . $files[$key][0];
    if (!is_file($path)) return [];
    $cache = $dir . '/cache/' . $key . '.' . filemtime($path) . '.' . filesize($path) . '.gz';
    if (is_file($cache)) {
      $raw = @gzdecode((string)file_get_contents($cache));
      $rows = $raw !== false ? @unserialize($raw, ['allowed_classes' => false]) : false;
      if (is_array($rows)) return $rows;
    }
    $fh = fopen($path, 'rb');
    if (!$fh) throw new RuntimeException('Não foi possível abrir ' . $files[$key][0] . '.');
    $rows = [];
    try {
      $first = (string)fgets($fh);
      $first = preg_replace('/^\xEF\xBB\xBF/', '', $first) ?? $first;
      $delim = substr_count($first, ';') >= substr_count($first, ',') ? ';' : ',';
      rewind($fh);
      $header = null;
      while (($row = fgetcsv($fh, 0, $delim, '"', '')) !== false) {
        if ($header === null) {
          if (isset($row[0])) $row[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)$row[0]) ?? (string)$row[0];
          $header = array_map(static function ($h) { return strtoupper(trim((string)$h)); }, $row);
          continue;
        }
        if ($row === [null] || (count($row) === 1 && trim((string)$row[0]) === '')) continue;
        $assoc = [];
        foreach ($header as $i => $h) {
          if ($h === '') continue;
          $v = (string)($row[$i] ?? '');
          if ($key !== 'entradas_xml' && preg_match('//u', $v) !== 1) $v = function_exists('mb_convert_encoding') ? (string)mb_convert_encoding($v, 'UTF-8', 'ISO-8859-1') : $v;
          $assoc[$h] = $key === 'entradas_xml' ? $v : trim($v);
        }
        $rows[] = $assoc;
      }
    } finally {
      fclose($fh);
    }
    if ($key !== 'entradas_xml') {
      foreach ((array)glob($dir . '/cache/' . $key . '.*') as $old) @unlink($old);
      @file_put_contents($cache, gzencode(serialize($rows), 4));
    }
    return $rows;
  }
}

if (!function_exists('mc5_file_analyze')) {
  /** Confere colunas e conta as linhas da planilha recebida. */
  function mc5_file_analyze(int $cid, array $job, string $key): array {
    $def = mc5_files()[$key];
    if ($key === 'entradas_xml') {
      // Separa um XML por arquivo (xml/<id>.xml) para as etapas lerem só o que precisam.
      $rows = mc5_csv_read($cid, $job, $key);
      $dir = mc5_job_dir($cid, $job) . '/xml';
      $n = 0;
      foreach ($rows as $r) {
        $id = (string)($r['ID_ENTRADA_ORIGEM'] ?? '');
        $xml = (string)($r['XML'] ?? '');
        if (!preg_match('/^[A-Za-z0-9-]{1,64}$/', $id) || strlen($xml) < 100) continue;
        file_put_contents($dir . '/' . $id . '.xml', $xml);
        $n++;
      }
      $missing = array_values(array_diff($def[2], array_keys($rows[0] ?? [])));
      return ['rows' => $n, 'missing' => $rows ? $missing : $def[2], 'received_at' => date('Y-m-d H:i:s')];
    }
    $rows = mc5_csv_read($cid, $job, $key);
    $missing = array_values(array_diff($def[2], array_keys($rows[0] ?? [])));
    return ['rows' => count($rows), 'missing' => $rows ? $missing : $def[2], 'received_at' => date('Y-m-d H:i:s')];
  }
}

/* ------------------------------------------------------------ vínculos */

if (!function_exists('mc5_distinct')) {
  /** Valores distintos (código => [nome, quantidade]) de uma coluna da planilha. */
  function mc5_distinct(int $cid, array $job, string $key, string $codeCol, string $nameCol, ?array $cfg = null): array {
    $out = [];
    foreach (mc5_csv_read($cid, $job, $key) as $r) {
      if ($cfg !== null && !mc5_row_in_scope($cfg, $key, $r)) continue;
      $code = trim((string)($r[$codeCol] ?? ''));
      if (!isset($out[$code])) $out[$code] = ['name' => trim((string)($r[$nameCol] ?? '')), 'count' => 0];
      $out[$code]['count']++;
    }
    ksort($out, SORT_NATURAL);
    return $out;
  }
}

if (!function_exists('mc5_chart_accounts')) {
  function mc5_chart_accounts(PDO $pdo, int $cid): array {
    try {
      $st = $pdo->prepare('SELECT id, code, name, movement_type FROM finance_chart_accounts WHERE company_id=? AND active=1 AND is_analytic=1 ORDER BY code, name');
      $st->execute([$cid]);
      return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
      return [];
    }
  }
}

if (!function_exists('mc5_config_from_post')) {
  function mc5_config_from_post(PDO $pdo, int $cid, array $job, array $post): array {
    $cfg = (array)($job['config'] ?? []);
    $validCharts = [];
    foreach (mc5_chart_accounts($pdo, $cid) as $c) $validCharts[(int)$c['id']] = true;
    foreach (['receber', 'pagar'] as $kind) {
      $map = [];
      foreach ((array)($post['chart_' . $kind] ?? []) as $code => $id) {
        $id = (int)$id;
        if ($id > 0 && isset($validCharts[$id])) $map[mc5_cut((string)$code, 60)] = $id;
      }
      $cfg['chart_' . $kind] = $map;
      $def = (int)($post['chart_' . $kind . '_default'] ?? 0);
      $cfg['chart_' . $kind . '_default'] = isset($validCharts[$def]) ? $def : 0;
    }
    $op = (int)($post['entry_operation_id'] ?? 0);
    $cfg['entry_operation_id'] = $op > 0 ? $op : 0;
    $cfg['keep_numbers'] = !empty($post['keep_numbers']) ? 1 : 0;
    $open = (string)($post['open_sales'] ?? 'cancelar');
    $cfg['open_sales'] = in_array($open, ['cancelar', 'manter', 'pular'], true) ? $open : 'cancelar';
    if (isset($post['tax_map']) && is_array($post['tax_map'])) {
      product_import_save_tax_mapping_for_source($pdo, $cid, MC5_SOURCE, (array)$post['tax_map']);
    }
    return $cfg;
  }
}

if (!function_exists('mc5_chart_for')) {
  function mc5_chart_for(array $cfg, string $kind, string $natureCode): int {
    $map = (array)($cfg['chart_' . $kind] ?? []);
    $id = (int)($map[$natureCode] ?? 0);
    return $id > 0 ? $id : (int)($cfg['chart_' . $kind . '_default'] ?? 0);
  }
}

/* ------------------------------------------------- o que importar (escopo) */

if (!function_exists('mc5_scope')) {
  /**
   * O que o cliente quer levar do CPlus5. Sem escolha salva = tudo (migração completa).
   * Dependências entram sozinhas: título a receber precisa do cliente, entrada precisa do
   * fornecedor e do produto, estoque precisa do produto etc.
   */
  function mc5_scope(array $cfg): array {
    $s = (array)($cfg['scope'] ?? []);
    $bool = static function (string $k) use ($s): bool { return array_key_exists($k, $s) ? !empty($s[$k]) : true; };
    $pick = static function (string $k, array $valid, string $def) use ($s): string {
      $v = (string)($s[$k] ?? $def);
      return in_array($v, $valid, true) ? $v : $def;
    };
    $out = [
      'clientes' => $bool('clientes'),
      'fornecedores' => $bool('fornecedores'),
      'produtos' => $bool('produtos'),
      'contas' => $bool('contas'),
      'receber' => $pick('receber', ['todos', 'abertos', 'nao'], 'todos'),
      'pagar' => $pick('pagar', ['todos', 'abertos', 'nao'], 'todos'),
      'pedidos' => $bool('pedidos'),
      'os' => $pick('os', ['todas', 'abertas', 'nao'], 'todas'),
      'entradas' => $bool('entradas'),
      'estoque' => $pick('estoque', ['kardex', 'saldo', 'nao'], 'kardex'),
    ];
    if ($out['receber'] !== 'nao' || $out['pedidos'] || $out['os'] !== 'nao') $out['clientes'] = true;
    if ($out['pagar'] !== 'nao' || $out['entradas']) $out['fornecedores'] = true;
    if ($out['pedidos'] || $out['os'] !== 'nao' || $out['entradas'] || $out['estoque'] !== 'nao') $out['produtos'] = true;
    return $out;
  }
}

if (!function_exists('mc5_scope_from_post')) {
  function mc5_scope_from_post(array $post): array {
    $in = (array)($post['scope'] ?? []);
    return mc5_scope(['scope' => [
      'clientes' => !empty($in['clientes']), 'fornecedores' => !empty($in['fornecedores']),
      'produtos' => !empty($in['produtos']), 'contas' => !empty($in['contas']),
      'receber' => (string)($in['receber'] ?? 'nao'), 'pagar' => (string)($in['pagar'] ?? 'nao'),
      'pedidos' => !empty($in['pedidos']), 'os' => (string)($in['os'] ?? 'nao'),
      'entradas' => !empty($in['entradas']), 'estoque' => (string)($in['estoque'] ?? 'nao'),
    ]]);
  }
}

if (!function_exists('mc5_step_enabled')) {
  function mc5_step_enabled(array $cfg, string $step): bool {
    $s = mc5_scope($cfg);
    switch ($step) {
      case 'pessoas': return $s['clientes'] || $s['fornecedores'];
      case 'produtos': return $s['produtos'];
      case 'contas': return $s['contas'];
      case 'receber': return $s['receber'] !== 'nao';
      case 'pagar': return $s['pagar'] !== 'nao';
      case 'pedidos': return $s['pedidos'];
      case 'os': return $s['os'] !== 'nao';
      case 'entradas': return $s['entradas'];
      case 'estoque': return $s['estoque'] !== 'nao';
    }
    return false;
  }
}

if (!function_exists('mc5_step_scope_sig')) {
  /** Assinatura do escopo da etapa: mudou = a lista de trabalho muda. */
  function mc5_step_scope_sig(array $cfg, string $step): string {
    $s = mc5_scope($cfg);
    switch ($step) {
      case 'pessoas': return ($s['clientes'] ? 'C' : '') . ($s['fornecedores'] ? 'F' : '');
      case 'receber': case 'pagar': case 'os': case 'estoque': return (string)$s[$step];
    }
    return mc5_step_enabled($cfg, $step) ? '1' : '0';
  }
}

if (!function_exists('mc5_step_scope_label')) {
  function mc5_step_scope_label(array $cfg, string $step): string {
    $s = mc5_scope($cfg);
    if (!mc5_step_enabled($cfg, $step)) return '';
    switch ($step) {
      case 'pessoas': return $s['clientes'] && $s['fornecedores'] ? '' : ($s['clientes'] ? 'Só clientes.' : 'Só fornecedores.');
      case 'receber': case 'pagar': return $s[$step] === 'abertos' ? 'Só os títulos em aberto (e com baixa parcial).' : '';
      case 'os': return $s['os'] === 'abertas' ? 'Só as O.S. em aberto.' : '';
      case 'estoque': return $s['estoque'] === 'saldo' ? 'Só o saldo atual de cada produto (sem o histórico de movimentações).' : '';
    }
    return '';
  }
}

if (!function_exists('mc5_row_in_scope')) {
  /** A linha da planilha entra no escopo escolhido? (títulos em aberto, O.S. em aberto) */
  function mc5_row_in_scope(array $cfg, string $key, array $r): bool {
    $s = mc5_scope($cfg);
    $sit = strtoupper(trim((string)($r['SITUACAO'] ?? '')));
    if (($key === 'receber' || $key === 'pagar') && $s[$key] === 'abertos') return $sit === 'ABERTO' || $sit === 'PARCIAL';
    if ($key === 'os' && $s['os'] === 'abertas') return $sit === 'ABERTA';
    return true;
  }
}

if (!function_exists('mc5_scope_apply')) {
  /**
   * Grava o novo escopo no pacote. Etapa cujo escopo mudou volta ao início (o de/para impede
   * duplicar o que já entrou). O modo do estoque não muda depois que a etapa começou.
   */
  function mc5_scope_apply(array &$job, array $post): array {
    $notes = [];
    $raw = (array)($post['scope'] ?? []);
    $newScope = mc5_scope_from_post($post);
    $old = (array)($job['config'] ?? []);
    $oldScope = mc5_scope($old);
    $stock = (array)($job['steps']['estoque'] ?? []);
    if ($stock && $newScope['estoque'] !== $oldScope['estoque']) {
      $newScope['estoque'] = $oldScope['estoque'];
      $newScope = mc5_scope(['scope' => $newScope]);
      $notes[] = 'O estoque já começou a ser importado; o modo do estoque não foi alterado.';
    }
    $new = $old;
    $new['scope'] = $newScope;
    foreach (array_keys(mc5_steps()) as $step) {
      if ($step === 'estoque' && $stock) continue;
      if (!empty($job['steps'][$step]) && mc5_step_scope_sig($old, $step) !== mc5_step_scope_sig($new, $step)) unset($job['steps'][$step]);
    }
    foreach (['clientes' => 'Clientes', 'fornecedores' => 'Fornecedores', 'produtos' => 'Produtos'] as $k => $label) {
      if ($newScope[$k] && empty($raw[$k])) $notes[] = $label . ' entram também, porque outra escolha precisa deles.';
    }
    $job['config'] = $new;
    return $notes;
  }
}

if (!function_exists('mc5_step_blockers')) {
  /** O que falta para a etapa poder rodar (planilhas, vínculos, etapa anterior). */
  function mc5_step_blockers(PDO $pdo, int $cid, array $job, string $step): array {
    $steps = mc5_steps();
    $files = (array)($job['files'] ?? []);
    $out = [];
    // A escolha do que importar precisa ser salva antes (sem ela, nada roda).
    if (!isset(((array)($job['config'] ?? []))['scope'])) return ['Escolha em "2. O que importar" o que vai para o Nexa e clique em "Salvar o que importar".'];
    if (!mc5_step_enabled((array)($job['config'] ?? []), $step)) return [];
    // Planilha não enviada não bloqueia: a etapa termina sem nada para importar
    // (ex.: loja que não usa O.S.). Planilha com coluna faltando bloqueia.
    $needs = $steps[$step][1];
    foreach ($needs as $k) if (!empty($files[$k]) && !empty($files[$k]['missing'])) $out[] = mc5_files()[$k][0] . ' sem as colunas: ' . implode(', ', (array)$files[$k]['missing']) . '.';
    $cfg = (array)($job['config'] ?? []);
    if ($step === 'produtos' && !empty($files['produtos']['rows'])) {
      $map = product_import_tax_mapping_for_source($pdo, $cid, MC5_SOURCE);
      $pending = [];
      foreach (mc5_distinct($cid, $job, 'produtos', 'COD_TRIBUTACAO', 'DESCRICAO_TRIBUTACAO') as $code => $_) {
        if ($code !== '' && (int)($map[$code] ?? 0) <= 0) $pending[] = $code;
      }
      if ($pending) $out[] = 'Vincule a tributação dos códigos: ' . implode(', ', array_slice($pending, 0, 10)) . '.';
    }
    foreach (['receber', 'pagar'] as $kind) {
      if ($step === $kind && !empty($files[$kind]['rows'])) {
        foreach (mc5_distinct($cid, $job, $kind, 'NATUREZA_CODIGO', 'NATUREZA_NOME', $cfg) as $code => $_) {
          if (mc5_chart_for($cfg, $kind, (string)$code) <= 0) { $out[] = 'Escolha o plano de contas do ' . ($kind === 'receber' ? 'Contas a Receber' : 'Contas a Pagar') . ' (padrão ou por natureza).'; break; }
        }
      }
    }
    if ($step === 'entradas' && (int)($cfg['entry_operation_id'] ?? 0) <= 0) $out[] = 'Escolha a operação fiscal das entradas.';
    // Ordem: todas as etapas anteriores concluídas (as que não serão importadas não contam).
    foreach (array_keys($steps) as $prev) {
      if ($prev === $step) break;
      if (!mc5_step_enabled($cfg, $prev)) continue;
      $st = (array)($job['steps'][$prev] ?? []);
      if (($st['status'] ?? '') !== 'CONCLUIDA') { $out[] = 'Conclua antes a etapa "' . $steps[$prev][0] . '".'; break; }
    }
    return $out;
  }
}

/* --------------------------------------------------------- lista de trabalho */

if (!function_exists('mc5_group')) {
  function mc5_group(array $rows, string $col): array {
    $out = [];
    foreach ($rows as $r) {
      $k = (string)($r[$col] ?? '');
      if ($k === '') continue;
      $out[$k][] = $r;
    }
    return $out;
  }
}

if (!function_exists('mc5_work')) {
  /** Unidades de trabalho da etapa, sempre na mesma ordem (o avanço é guardado por posição). */
  function mc5_work(int $cid, array $job, string $step): array {
    $dir = mc5_job_dir($cid, $job);
    $sig = [];
    foreach (mc5_steps()[$step][1] as $k) {
      $p = $dir . '/csv/' . mc5_files()[$k][0];
      $sig[] = is_file($p) ? filemtime($p) . '.' . filesize($p) : '0';
    }
    $cfg = (array)($job['config'] ?? []);
    $sig[] = mc5_step_scope_sig($cfg, $step);
    $scope = mc5_scope($cfg);
    $cache = $dir . '/cache/work_' . $step . '_' . md5(implode('|', $sig)) . '.gz';
    if (is_file($cache)) {
      $w = @unserialize((string)@gzdecode((string)file_get_contents($cache)), ['allowed_classes' => false]);
      if (is_array($w)) return $w;
    }
    $work = [];
    switch ($step) {
      case 'pessoas':
        $people = [];
        foreach (['clientes' => 'is_customer', 'fornecedores' => 'is_supplier'] as $k => $flag) {
          if (empty($scope[$k])) continue;
          foreach (mc5_csv_read($cid, $job, $k) as $r) {
            $code = trim((string)($r['CODIGO'] ?? ''));
            if ($code === '' || trim((string)($r['NOME'] ?? '')) === '') continue;
            if (!isset($people[$code])) $people[$code] = $r + ['_customer' => 0, '_supplier' => 0];
            $people[$code][$flag === 'is_customer' ? '_customer' : '_supplier'] = 1;
          }
        }
        ksort($people, SORT_NATURAL);
        $work = array_values($people);
        break;
      case 'produtos':
        $work = []; // usa a própria rotina de importação de produtos (ver mc5_run_produtos)
        break;
      case 'contas':
        foreach (mc5_csv_read($cid, $job, 'contas') as $r) $work[] = ['_kind' => 'conta'] + $r;
        foreach (mc5_csv_read($cid, $job, 'extrato') as $r) $work[] = ['_kind' => 'extrato'] + $r;
        break;
      case 'receber':
      case 'pagar':
        foreach (mc5_csv_read($cid, $job, $step) as $r) if (mc5_row_in_scope($cfg, $step, $r)) $work[] = $r;
        break;
      case 'pedidos':
        foreach (mc5_group(mc5_csv_read($cid, $job, 'pedidos'), 'ID_VENDA_ORIGEM') as $id => $items) $work[] = ['id' => $id, 'items' => $items];
        break;
      case 'os':
        foreach (mc5_group(mc5_csv_read($cid, $job, 'os'), 'ID_OS_ORIGEM') as $id => $items) {
          if (mc5_row_in_scope($cfg, 'os', $items[0])) $work[] = ['id' => $id, 'items' => $items];
        }
        break;
      case 'entradas':
        foreach (mc5_group(mc5_csv_read($cid, $job, 'entradas'), 'ID_ENTRADA_ORIGEM') as $id => $items) $work[] = ['id' => $id, 'items' => $items];
        break;
      case 'estoque':
        // "Só o saldo": abertura = estoque atual do CPlus5, sem o histórico (kardex).
        $kardex = $scope['estoque'] === 'kardex' ? mc5_csv_read($cid, $job, 'kardex') : [];
        $sum = [];
        $first = null;
        foreach ($kardex as $r) {
          $code = (string)($r['PRODUTO_CODIGO'] ?? '');
          $sum[$code] = ($sum[$code] ?? 0.0) + mc5_num($r['QUANTIDADE'] ?? 0);
          $d = mc5_date($r['DATA'] ?? '', true);
          if ($d && ($first === null || $d < $first)) $first = $d;
        }
        $openingAt = $first ? date('Y-m-d H:i:s', strtotime($first) - 1) : date('Y-m-d H:i:s');
        foreach (mc5_csv_read($cid, $job, 'produtos') as $r) {
          $code = (string)($r['CODIGO'] ?? '');
          if ($code === '') continue;
          $final = round(mc5_num($r['ESTOQUE_ATUAL'] ?? 0), 4);
          $work[] = ['_kind' => 'abertura', 'code' => $code, 'opening' => round($final - ($sum[$code] ?? 0.0), 4), 'final' => $final, 'at' => $openingAt];
        }
        foreach ($kardex as $r) $work[] = ['_kind' => 'kardex'] + $r;
        break;
    }
    @file_put_contents($cache, gzencode(serialize($work), 4));
    return $work;
  }
}

/* ------------------------------------------------------- execução em lotes */

if (!function_exists('mc5_lock')) {
  function mc5_lock(PDO $pdo, int $cid): bool {
    try { return (int)$pdo->query("SELECT GET_LOCK(" . $pdo->quote('nexa_mc5_' . $cid) . ", 0)")->fetchColumn() === 1; } catch (Throwable $e) { return true; }
  }
}

if (!function_exists('mc5_unlock')) {
  function mc5_unlock(PDO $pdo, int $cid): void {
    try { $pdo->query("SELECT RELEASE_LOCK(" . $pdo->quote('nexa_mc5_' . $cid) . ")"); } catch (Throwable $e) {}
  }
}

if (!function_exists('mc5_run_step')) {
  /**
   * Processa a etapa a partir de onde parou, por no máximo $budget segundos, em transações
   * pequenas (cada registro com SAVEPOINT: um erro não perde o lote). Devolve o andamento.
   */
  function mc5_run_step(PDO $pdo, int $cid, array $job, string $step, float $budget = 4.0, int $userId = 0): array {
    $steps = mc5_steps();
    if (!isset($steps[$step])) throw new RuntimeException('Etapa desconhecida.');
    if (!mc5_step_enabled((array)($job['config'] ?? []), $step)) {
      return ['status' => 'PULADA', 'offset' => 0, 'total' => 0, 'created' => 0, 'existing' => 0, 'skipped' => 0, 'errors' => 0, 'messages' => [], 'done' => true];
    }
    $blockers = mc5_step_blockers($pdo, $cid, $job, $step);
    if ($blockers) throw new RuntimeException(implode(' ', $blockers));
    if (!mc5_lock($pdo, $cid)) throw new RuntimeException('Outra tela está importando esta empresa agora. Aguarde ou feche a outra aba.');
    $started = microtime(true);
    $budget = max(1.0, min(20.0, $budget));
    try {
      $state = (array)($job['steps'][$step] ?? []);
      if (($state['status'] ?? '') === 'CONCLUIDA') return $state + ['done' => true];
      $state += ['status' => 'ANDAMENTO', 'offset' => 0, 'total' => 0, 'created' => 0, 'existing' => 0, 'skipped' => 0, 'errors' => 0, 'messages' => [], 'started_at' => date('Y-m-d H:i:s')];
      $state['status'] = 'ANDAMENTO';

      if ($step === 'produtos') {
        $state = mc5_run_produtos($pdo, $cid, $job, $state, $budget);
      } else {
        mc5_prepare_step($pdo, $cid, $step);
        $work = mc5_work($cid, $job, $step);
        $state['total'] = count($work);
        $ctx = ['cfg' => (array)($job['config'] ?? []), 'job' => $job, 'user' => $userId];
        $chunk = 20;
        while ($state['offset'] < $state['total'] && (microtime(true) - $started) < $budget) {
          $slice = array_slice($work, (int)$state['offset'], $chunk);
          $pdo->beginTransaction();
          try {
            foreach ($slice as $i => $unit) {
              $pdo->exec('SAVEPOINT mc5_unit');
              try {
                $r = mc5_process_unit($pdo, $cid, $step, $unit, $ctx);
                $state[$r] = (int)($state[$r] ?? 0) + 1;
              } catch (Throwable $e) {
                $pdo->exec('ROLLBACK TO SAVEPOINT mc5_unit');
                $state['errors']++;
                if (count($state['messages']) < 300) $state['messages'][] = mc5_unit_label($step, $unit) . ': ' . mc5_cut($e->getMessage(), 300);
              }
            }
            $state['offset'] += count($slice);
            $job['steps'][$step] = $state;
            mc5_job_save($pdo, $cid, $job);
            $pdo->commit();
          } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
          }
        }
        if ($state['offset'] >= $state['total']) mc5_finish_step($pdo, $cid, $job, $step, $state);
      }
      $done = (int)$state['offset'] >= (int)$state['total'] && ($step !== 'produtos' || !empty($state['source_done']));
      if ($done) {
        $state['status'] = 'CONCLUIDA';
        $state['finished_at'] = date('Y-m-d H:i:s');
      }
      $job['steps'][$step] = $state;
      mc5_job_save($pdo, $cid, $job);
      return $state + ['done' => $done, 'elapsed' => round(microtime(true) - $started, 2)];
    } finally {
      mc5_unlock($pdo, $cid);
    }
  }
}

if (!function_exists('mc5_unit_label')) {
  function mc5_unit_label(string $step, array $u): string {
    switch ($step) {
      case 'pessoas': return 'Pessoa ' . ($u['CODIGO'] ?? '') . ' ' . mc5_cut($u['NOME'] ?? '', 40);
      case 'contas': return (($u['_kind'] ?? '') === 'conta' ? 'Conta ' . ($u['CONTA_CODIGO'] ?? '') : 'Extrato ' . ($u['CODIGO'] ?? ''));
      case 'receber': case 'pagar': return 'Título ' . ($u['CODIGO_TITULO'] ?? '') . ' ' . mc5_cut($u['PESSOA_NOME'] ?? '', 30);
      case 'pedidos': return 'Venda ' . ($u['items'][0]['NUMERO_VENDA'] ?? '');
      case 'os': return 'O.S. ' . ($u['items'][0]['NUMERO_OS'] ?? '');
      case 'entradas': return 'Entrada ' . ($u['items'][0]['NUMERO_ENTRADA'] ?? '') . ' NF ' . ($u['items'][0]['NUMERO_NOTA'] ?? '');
      case 'estoque': return (($u['_kind'] ?? '') === 'abertura' ? 'Abertura do produto ' . ($u['code'] ?? '') : 'Lançamento ' . ($u['TIPO_DOCUMENTO'] ?? '') . ' ' . ($u['NUMERO_DOCUMENTO'] ?? '') . ' produto ' . ($u['PRODUTO_CODIGO'] ?? ''));
    }
    return $step;
  }
}

if (!function_exists('mc5_prepare_step')) {
  /** Tudo que pode criar tabela/coluna roda ANTES das transações (DDL encerra a transação). */
  function mc5_prepare_step(PDO $pdo, int $cid, string $step): void {
    if (in_array($step, ['pessoas', 'receber', 'pagar', 'contas'], true) && function_exists('finance_ensure_schema')) finance_ensure_schema($pdo);
    if ($step === 'pessoas' && function_exists('company_sequence_ensure_schema')) company_sequence_ensure_schema($pdo, false);
    if ($step === 'pedidos') {
      require_once __DIR__ . '/gestao_module.php';
      if (function_exists('company_sequence_ensure_schema')) company_sequence_ensure_schema($pdo, false);
    }
    if ($step === 'os') {
      require_once __DIR__ . '/os_module.php';
      if (function_exists('os_ensure_defaults')) os_ensure_defaults($pdo, $cid);
    }
    if ($step === 'entradas') {
      require_once __DIR__ . '/fiscal_module.php';
      if (function_exists('fiscal_xml_ensure_schema')) fiscal_xml_ensure_schema($pdo);
    }
    if ($step === 'estoque' && function_exists('stock_ensure_schema')) stock_ensure_schema($pdo, true);
  }
}

if (!function_exists('mc5_process_unit')) {
  /** Grava um registro. Devolve 'created', 'existing' ou 'skipped'. */
  function mc5_process_unit(PDO $pdo, int $cid, string $step, array $u, array $ctx): string {
    switch ($step) {
      case 'pessoas': return mc5_unit_pessoa($pdo, $cid, $u, $ctx);
      case 'contas': return ($u['_kind'] ?? '') === 'conta' ? mc5_unit_conta($pdo, $cid, $u) : mc5_unit_extrato($pdo, $cid, $u);
      case 'receber': return mc5_unit_titulo($pdo, $cid, 'receber', $u, $ctx);
      case 'pagar': return mc5_unit_titulo($pdo, $cid, 'pagar', $u, $ctx);
      case 'pedidos': return mc5_unit_pedido($pdo, $cid, $u, $ctx);
      case 'os': return mc5_unit_os($pdo, $cid, $u, $ctx);
      case 'entradas': return mc5_unit_entrada($pdo, $cid, $u, $ctx);
      case 'estoque': return ($u['_kind'] ?? '') === 'abertura' ? mc5_unit_abertura($pdo, $cid, $u) : mc5_unit_kardex($pdo, $cid, $u);
    }
    throw new RuntimeException('Etapa sem rotina.');
  }
}

/* --------------------------------------------------------------- pessoas */

if (!function_exists('mc5_unit_pessoa')) {
  function mc5_unit_pessoa(PDO $pdo, int $cid, array $r, array $ctx): string {
    $code = trim((string)$r['CODIGO']);
    $existing = customer_import_source_map_person($pdo, $cid, MC5_SOURCE, $code);
    $doc = mc5_digits($r['CNPJ_CPF'] ?? '', 14);
    $cols = mc5_columns($pdo, 'finance_people');
    if (!$existing && isset($cols['integration_code'])) {
      $st = $pdo->prepare('SELECT * FROM finance_people WHERE company_id=? AND integration_code=? LIMIT 1');
      $st->execute([$cid, $code]);
      $existing = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    if (!$existing && strlen($doc) >= 11) {
      $st = $pdo->prepare('SELECT * FROM finance_people WHERE company_id=? AND document=? ORDER BY active DESC, id ASC LIMIT 1');
      $st->execute([$cid, $doc]);
      $existing = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    $isJ = strtoupper((string)($r['TIPO_PESSOA'] ?? '')) === 'J' || strlen($doc) === 14;
    $uf = strtoupper(substr((string)($r['UF'] ?? ''), 0, 2));
    $city = (string)($r['MUNICIPIO'] ?? '');
    $ibge = mc5_digits($r['CODIGO_IBGE'] ?? '', 7);
    $phone = mc5_digits($r['TELEFONE'] ?? '', 30);
    $cell = mc5_digits($r['CELULAR'] ?? '', 30);
    $notes = trim((string)($r['OBSERVACAO'] ?? ''));
    $data = [
      'name' => mc5_cut($r['NOME'] ?? '', 160),
      'fantasy_name' => mc5_cut($r['NOME_FANTASIA'] ?? '', 160) ?: null,
      'document' => $doc !== '' ? $doc : null,
      'state_registration' => mc5_cut($r['INSCRICAO_ESTADUAL'] ?? '', 30) ?: null,
      'municipal_registration' => mc5_cut($r['INSCRICAO_MUNICIPAL'] ?? '', 30) ?: null,
      'identity_document' => mc5_cut($r['RG'] ?? '', 40) ?: null,
      'person_type' => $isJ ? 'JURIDICA' : 'FISICA',
      'birth_opening_date' => mc5_date($r['DATA_NASCIMENTO'] ?? ''),
      'email' => mc5_cut($r['EMAIL'] ?? '', 160) ?: null,
      'phone' => $phone !== '' ? $phone : null,
      'whatsapp' => $cell !== '' ? $cell : ($phone !== '' && strlen($phone) >= 10 && substr($phone, 2, 1) === '9' ? $phone : null),
      'zip_code' => mc5_digits($r['CEP'] ?? '', 8) ?: null,
      'address' => mc5_cut($r['ENDERECO'] ?? '', 160) ?: null,
      'number' => mc5_cut($r['NUMERO'] ?? '', 30) ?: null,
      'complement' => mc5_cut($r['COMPLEMENTO'] ?? '', 120) ?: null,
      'district' => mc5_cut($r['BAIRRO'] ?? '', 100) ?: null,
      'city' => mc5_cut($city, 100) ?: null,
      'city_ibge' => $ibge !== '' ? $ibge : (function_exists('customer_import_city_ibge') ? (customer_import_city_ibge($pdo, $city, $uf) ?: null) : null),
      'state' => $uf !== '' ? $uf : null,
      'integration_code' => mc5_cut($code, 60),
    ];
    if ($existing) {
      // Pessoa já existe: completa só o que está vazio e marca cliente/fornecedor.
      $sets = [];
      $vals = [];
      foreach ($data as $k => $v) {
        if (!isset($cols[$k]) || $v === null || $v === '') continue;
        if (trim((string)($existing[$k] ?? '')) !== '') continue;
        $sets[] = '`' . $cols[$k] . '`=?';
        $vals[] = $v;
      }
      if (!empty($r['_customer']) && isset($cols['is_customer'])) $sets[] = '`is_customer`=1';
      if (!empty($r['_supplier']) && isset($cols['is_supplier'])) $sets[] = '`is_supplier`=1';
      if ($sets) {
        if (isset($cols['updated_at'])) $sets[] = '`updated_at`=NOW()';
        $vals[] = $cid; $vals[] = (int)$existing['id'];
        $pdo->prepare('UPDATE finance_people SET ' . implode(',', $sets) . ' WHERE company_id=? AND id=?')->execute($vals);
      }
      customer_import_source_map_upsert($pdo, $cid, MC5_SOURCE, $code, (int)$existing['id'], $doc, (string)$data['name']);
      return 'existing';
    }
    $insert = $data + [
      'company_id' => $cid,
      'is_customer' => !empty($r['_customer']) ? 1 : 0,
      'is_supplier' => !empty($r['_supplier']) ? 1 : 0,
      'active' => (string)($r['ATIVO'] ?? '1') === '0' ? 0 : 1,
      'notes' => trim('Migrado do CPlus5 (código ' . $code . ').' . ($notes !== '' ? "\n" . $notes : '')),
    ];
    $created = mc5_date($r['DATA_CADASTRO'] ?? '');
    if ($created) $insert['created_at'] = $created . ' 00:00:00';
    if (isset($cols['credit_limit']) && mc5_num($r['LIMITE_CREDITO'] ?? 0) > 0) $insert['credit_limit'] = mc5_num($r['LIMITE_CREDITO']);
    if (isset($cols['numero_cadastro'])) {
      $num = ctype_digit($code) ? (int)ltrim($code, '0') : 0;
      $free = false;
      if (!empty($ctx['cfg']['keep_numbers']) && $num > 0 && $num < 2147483647) {
        $st = $pdo->prepare('SELECT 1 FROM finance_people WHERE company_id=? AND numero_cadastro=? LIMIT 1');
        $st->execute([$cid, $num]);
        $free = !$st->fetchColumn();
      }
      $insert['numero_cadastro'] = $free ? $num : company_sequence_next($pdo, $cid, 'pessoas');
    }
    $id = mc5_insert($pdo, 'finance_people', $insert);
    customer_import_source_map_upsert($pdo, $cid, MC5_SOURCE, $code, $id, $doc, (string)$data['name']);
    return 'created';
  }
}

/* -------------------------------------------------------------- produtos */

if (!function_exists('mc5_run_produtos')) {
  /** Reaproveita a importação de produtos do Nexa (mesmas regras de tributação e código). */
  function mc5_run_produtos(PDO $pdo, int $cid, array $job, array $state, float $budget): array {
    $rows = mc5_csv_read($cid, $job, 'produtos');
    if (!$rows) {
      $state['total'] = 0;
      $state['source_done'] = true;
      $state['messages'][] = 'Planilha 03_produtos.csv não enviada: nenhum produto importado.';
      return $state;
    }
    $matrixRows = [];
    if ($rows) {
      $header = array_keys($rows[0]);
      $matrixRows[] = $header;
      foreach ($rows as $r) { $line = []; foreach ($header as $h) $line[] = $r[$h] ?? ''; $matrixRows[] = $line; }
    }
    $normalized = product_import_excel_normalize_rows(['rows' => $matrixRows, 'sheet' => 'CSV']);
    $list = (array)$normalized['rows'];
    $state['total'] = count($list);
    $result = product_import_execute_rows($pdo, $cid, MC5_SOURCE, $list, [
      'create_new' => 1, 'update_existing' => 1, 'offset' => (int)$state['offset'],
      'max_seconds' => $budget, 'batch_mode' => 1, 'chunk_size' => 25,
      'run_id' => (int)($state['run_id'] ?? 0), 'total_source' => count($list),
    ], ['source_file_name' => '03_produtos.csv (CPlus5)']);
    $state['run_id'] = (int)$result['run_id'];
    $from = (int)$state['offset'];
    $to = (int)$result['next_offset'];
    // Serviço, estoque mínimo e marca (campos que a importação padrão não grava).
    $byCode = [];
    foreach ($rows as $r) $byCode[(string)($r['CODIGO'] ?? '')] = $r;
    $cols = mc5_columns($pdo, 'produtos');
    for ($i = $from; $i < $to; $i++) {
      $code = (string)($list[$i]['SOURCE_CODE'] ?? '');
      $src = $byCode[$code] ?? null;
      $pid = mc5_product_id($pdo, $cid, $code);
      if (!$src || $pid <= 0) continue;
      $sets = []; $vals = [];
      if (isset($cols['is_service'])) { $sets[] = '`is_service`=?'; $vals[] = strtoupper((string)($src['TIPO'] ?? '')) === 'SERVICO' ? 1 : 0; }
      if (isset($cols['estoque_minimo'])) { $sets[] = '`estoque_minimo`=?'; $vals[] = round(mc5_num($src['ESTOQUE_MINIMO'] ?? 0), 4); }
      if (isset($cols['marca']) && trim((string)($src['MARCA'] ?? '')) !== '') { $sets[] = '`marca`=?'; $vals[] = mc5_cut($src['MARCA'], 120); }
      if (isset($cols['custo_medio'])) { $sets[] = '`custo_medio`=?'; $vals[] = round(mc5_num($src['PRC_CUSTO'] ?? 0), 4); }
      if (!$sets) continue;
      $vals[] = $cid; $vals[] = $pid;
      try { $pdo->prepare('UPDATE produtos SET ' . implode(',', $sets) . ' WHERE company_id=? AND id=?')->execute($vals); } catch (Throwable $e) {}
    }
    $state['offset'] = $to;
    $state['created'] = (int)($result['cumulative']['inserted'] ?? 0);
    $state['existing'] = (int)($result['cumulative']['updated'] ?? 0);
    $state['skipped'] = (int)($result['cumulative']['skipped'] ?? 0);
    $state['errors'] = (int)($result['cumulative']['errors'] ?? 0);
    foreach ((array)($result['messages'] ?? []) as $m) if (count($state['messages']) < 300) $state['messages'][] = (string)$m;
    $state['source_done'] = !empty($result['done']);
    return $state;
  }
}

/* ------------------------------------------------- contas e extrato */

if (!function_exists('mc5_unit_conta')) {
  function mc5_unit_conta(PDO $pdo, int $cid, array $r): string {
    $code = trim((string)($r['CONTA_CODIGO'] ?? ''));
    if ($code === '') return 'skipped';
    $mapped = mc5_map_get($pdo, $cid, 'conta', $code);
    if ($mapped) return 'existing';
    $name = mc5_cut($r['CONTA_NOME'] ?? ('Conta ' . $code), 120);
    $balance = round(mc5_num($r['SALDO_ATUAL'] ?? 0), 2);
    // Conta do Nexa com o mesmo nome e ainda sem uso: aproveita; senão cria uma nova.
    $st = $pdo->prepare('SELECT b.id FROM finance_bank_accounts b WHERE b.company_id=? AND UPPER(b.name)=UPPER(?) AND COALESCE(b.initial_balance,0)=0
      AND NOT EXISTS (SELECT 1 FROM finance_movements m WHERE m.company_id=b.company_id AND m.bank_account_id=b.id) LIMIT 1');
    $st->execute([$cid, $name]);
    $id = (int)($st->fetchColumn() ?: 0);
    if ($id > 0) {
      $pdo->prepare('UPDATE finance_bank_accounts SET initial_balance=?, updated_at=NOW() WHERE company_id=? AND id=?')->execute([$balance, $cid, $id]);
      mc5_map_set($pdo, $cid, 'conta', $code, $id);
      return 'existing';
    }
    $id = mc5_insert($pdo, 'finance_bank_accounts', [
      'company_id' => $cid, 'name' => $name,
      'type' => strtoupper((string)($r['TIPO'] ?? '')) === 'BANCO' ? 'BANCO' : 'CAIXA',
      'bank_name' => mc5_cut($r['BANCO'] ?? '', 120) ?: null,
      'agency' => mc5_cut($r['AGENCIA'] ?? '', 30) ?: null,
      'account_number' => mc5_cut($r['NUMERO_CONTA'] ?? '', 50) ?: null,
      'initial_balance' => $balance,
      'active' => (string)($r['ATIVO'] ?? '1') === '0' ? 0 : 1,
    ]);
    mc5_map_set($pdo, $cid, 'conta', $code, $id);
    return 'created';
  }
}

if (!function_exists('mc5_unit_extrato')) {
  function mc5_unit_extrato(PDO $pdo, int $cid, array $r): string {
    $src = trim((string)($r['ID_MOVIMENTO_ORIGEM'] ?? ''));
    if ($src === '') return 'skipped';
    $bank = mc5_map_get($pdo, $cid, 'conta', trim((string)($r['CONTA_CODIGO'] ?? '')));
    $st = $pdo->prepare('INSERT IGNORE INTO migr_extrato (company_id, source_system, source_id, bank_account_id, conta_codigo, conta_nome, data, tipo, valor, historico, documento, pessoa, natureza, situacao, observacao)
      VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    $st->execute([
      $cid, MC5_SOURCE, mc5_cut($src, 64), $bank ?: null, mc5_cut($r['CONTA_CODIGO'] ?? '', 30), mc5_cut($r['CONTA_NOME'] ?? '', 120),
      mc5_date($r['DATA'] ?? ''), mc5_cut($r['TIPO'] ?? '', 10), round(mc5_num($r['VALOR'] ?? 0), 2), mc5_cut($r['HISTORICO'] ?? '', 255),
      mc5_cut($r['NUMERO_DO_DOCUMENTO'] ?? '', 60), mc5_cut($r['PESSOA_NOME'] ?? '', 160),
      mc5_cut(trim(($r['NATUREZA_CODIGO'] ?? '') . ' ' . ($r['NATUREZA_NOME'] ?? '')), 160), mc5_cut($r['SITUACAO'] ?? '', 15), (string)($r['OBSERVACAO'] ?? '') ?: null,
    ]);
    return $st->rowCount() > 0 ? 'created' : 'existing';
  }
}

/* -------------------------------------------------------------- títulos */

if (!function_exists('mc5_unit_titulo')) {
  function mc5_unit_titulo(PDO $pdo, int $cid, string $kind, array $r, array $ctx): string {
    $src = trim((string)($r['ID_TITULO_ORIGEM'] ?? ''));
    if ($src === '') return 'skipped';
    if (mc5_map_get($pdo, $cid, $kind, $src)) return 'existing';
    $table = $kind === 'receber' ? 'finance_receivables' : 'finance_payables';
    $origin = $kind === 'receber' ? 'RECEBER' : 'PAGAR';
    $personId = mc5_person_id($pdo, $cid, (string)($r['PESSOA_CODIGO'] ?? ''));
    if ($personId <= 0) $personId = mc5_default_person($pdo, $cid, $kind === 'receber' ? 'cliente' : 'fornecedor');
    $chart = mc5_chart_for((array)$ctx['cfg'], $kind, trim((string)($r['NATUREZA_CODIGO'] ?? '')));
    if ($chart <= 0) throw new RuntimeException('Sem plano de contas para a natureza ' . ($r['NATUREZA_CODIGO'] ?? '') . '.');
    $situacao = strtoupper(trim((string)($r['SITUACAO'] ?? 'ABERTO')));
    $amount = round(mc5_num($r['VALOR'] ?? 0), 2);
    $paid = round(mc5_num($r['VALOR_BAIXADO'] ?? 0), 2);
    $open = round(mc5_num($r['VALOR_EM_ABERTO'] ?? 0), 2);
    $fine = round(mc5_num($r['MULTA_BAIXADA'] ?? 0), 2);
    $interest = round(mc5_num($r['JUROS_BAIXADO'] ?? 0), 2);
    $discount = round(mc5_num($r['DESCONTO_BAIXADO'] ?? 0), 2);
    if ($situacao === 'PAGO') { $status = 'BAIXADO'; $open = 0.0; if ($paid <= 0) $paid = round(max(0, $amount - $discount), 2); }
    elseif ($situacao === 'CANCELADO') { $status = 'CANCELADO'; $open = 0.0; }
    elseif ($paid > 0 && $open > 0) { $status = 'PARCIAL'; }
    else { $status = 'ABERTO'; if ($open <= 0) $open = $amount; }
    $issue = mc5_date($r['DATA_EMISSAO'] ?? '');
    $due = mc5_date($r['DATA_VENCIMENTO'] ?? '') ?: $issue;
    $code = trim((string)($r['CODIGO_TITULO'] ?? ''));
    $notes = 'Migrado do CPlus5 — título nº ' . $code . '.';
    $vencOrig = mc5_date($r['VENCIMENTO_ORIGINAL'] ?? '');
    if ($vencOrig && $vencOrig !== $due) $notes .= ' Vencimento original: ' . date('d/m/Y', strtotime($vencOrig)) . '.';
    if (trim((string)($r['CENTRO_CUSTO'] ?? '')) !== '') $notes .= ' Centro de custo no CPlus5: ' . $r['CENTRO_CUSTO'] . '.';
    if (trim((string)($r['OBSERVACAO'] ?? '')) !== '') $notes .= "\n" . $r['OBSERVACAO'];
    if ($status === 'CANCELADO' && trim((string)($r['MOTIVO_CANCELAMENTO'] ?? '')) !== '') $notes .= "\nCancelado no CPlus5: " . $r['MOTIVO_CANCELAMENTO'];
    $history = trim((string)($r['HISTORICO'] ?? ''));
    $id = mc5_insert($pdo, $table, [
      'company_id' => $cid, 'person_id' => $personId, 'chart_account_id' => $chart, 'cost_center_id' => null,
      'description' => mc5_cut($history !== '' ? $history . ' (CPlus5 nº ' . $code . ')' : 'Título CPlus5 nº ' . $code, 220),
      'document_number' => mc5_cut($r['NUMERO_DO_DOCUMENTO'] ?? '', 60) ?: null,
      'installment' => mc5_cut($r['PARCELA'] ?? '', 20) ?: null,
      'issue_date' => $issue, 'due_date' => $due,
      'expected_payment_method' => mc5_cut($r['MEIO_PAGAMENTO'] ?? '', 80) ?: null,
      'amount' => $amount, 'fine_amount' => $fine, 'interest_amount' => $interest, 'discount_amount' => $discount,
      'paid_amount' => $status === 'CANCELADO' ? 0 : $paid, 'open_amount' => $open, 'status' => $status,
      'notes' => $notes,
      'created_at' => ($issue ?: date('Y-m-d')) . ' 00:00:00', 'updated_at' => date('Y-m-d H:i:s'),
    ]);
    if ($paid > 0 && $status !== 'CANCELADO') {
      // Baixa histórica: SEM movimento no caixa/banco (o saldo da conta já veio do CPlus5).
      $bank = mc5_map_get($pdo, $cid, 'conta', trim((string)($r['CONTA_BAIXA_CODIGO'] ?? '')));
      mc5_insert($pdo, 'finance_settlements', [
        'company_id' => $cid, 'origin_type' => $origin, 'origin_id' => $id,
        'settlement_date' => mc5_date($r['DATA_BAIXA'] ?? '') ?: ($due ?: date('Y-m-d')),
        'payment_method' => mc5_cut($r['MEIO_PAGAMENTO'] ?? '', 80) ?: 'Migrado do CPlus5',
        'bank_account_id' => $bank ?: null,
        'amount' => $paid, 'fine_amount' => $fine, 'interest_amount' => $interest, 'discount_amount' => $discount,
        'notes' => 'Baixa feita no CPlus5' . (trim((string)($r['CONTA_BAIXA_NOME'] ?? '')) !== '' ? ' (' . $r['CONTA_BAIXA_NOME'] . ')' : '') . '; migrada sem lançamento no caixa/banco.',
        'movement_id' => null,
      ]);
    }
    mc5_map_set($pdo, $cid, $kind, $src, $id);
    return 'created';
  }
}

/* -------------------------------------------------------------- pedidos */

if (!function_exists('mc5_number_free')) {
  function mc5_number_free(PDO $pdo, string $table, string $col, int $cid, int $number): bool {
    if ($number <= 0) return false;
    $st = $pdo->prepare('SELECT 1 FROM `' . $table . '` WHERE company_id=? AND `' . $col . '`=? LIMIT 1');
    $st->execute([$cid, $number]);
    return !$st->fetchColumn();
  }
}

if (!function_exists('mc5_titles_by_origin')) {
  /** Títulos do CPlus5 ligados a uma venda/entrada (ID_VENDA_ORIGEM / ID_ENTRADA_ORIGEM). */
  function mc5_titles_by_origin(PDO $pdo, int $cid, array $job, string $kind, string $col): array {
    static $cache = [];
    $k = $cid . '|' . $kind;
    if (isset($cache[$k])) return $cache[$k];
    $out = [];
    if (!empty($job['files'][$kind]['rows'])) {
      $map = mc5_map_all($pdo, $cid, $kind);
      foreach (mc5_csv_read($cid, $job, $kind) as $r) {
        $origin = trim((string)($r[$col] ?? ''));
        $tid = $map[(string)($r['ID_TITULO_ORIGEM'] ?? '')] ?? 0;
        if ($origin !== '' && $tid > 0) $out[$origin][] = $tid;
      }
    }
    return $cache[$k] = $out;
  }
}

if (!function_exists('mc5_unit_pedido')) {
  function mc5_unit_pedido(PDO $pdo, int $cid, array $u, array $ctx): string {
    $src = (string)$u['id'];
    if (mc5_map_get($pdo, $cid, 'pedido', $src)) return 'existing';
    $h = $u['items'][0];
    $personId = mc5_person_id($pdo, $cid, (string)($h['CLIENTE_CODIGO'] ?? ''));
    $situacao = strtoupper((string)($h['SITUACAO'] ?? ''));
    $status = $situacao === 'FINALIZADO' ? 'finalizado' : ($situacao === 'CANCELADO' ? 'cancelado' : 'aberto');
    // Venda em aberto no CPlus5 (pré-venda nunca finalizada): por padrão entra cancelada,
    // para não reservar estoque nem aparecer como pedido pendente no Nexa.
    $openRule = (string)($ctx['cfg']['open_sales'] ?? 'cancelar');
    if ($status === 'aberto' && $openRule === 'pular') { mc5_map_set($pdo, $cid, 'pedido', $src, 0); return 'skipped'; }
    $openCanceled = $status === 'aberto' && $openRule !== 'manter';
    if ($openCanceled) $status = 'cancelado';
    $at = mc5_date($h['DATA'] ?? '', true) ?: date('Y-m-d H:i:s');
    $number = (int)($h['NUMERO_VENDA'] ?? 0);
    $obs = 'Venda nº ' . $number . ' migrada do CPlus5.';
    if ($openCanceled) $obs .= ' Estava EM ABERTO no CPlus5 (não finalizada); entrou como cancelada para não reservar estoque.';
    if (trim((string)($h['NUMERO_NOTA'] ?? '')) !== '') $obs .= ' Nota nº ' . $h['NUMERO_NOTA'] . (trim((string)($h['CHAVE_NOTA'] ?? '')) !== '' ? ' (chave ' . $h['CHAVE_NOTA'] . ')' : '') . '.';
    if (trim((string)($h['VENDEDOR'] ?? '')) !== '') $obs .= ' Vendedor: ' . $h['VENDEDOR'] . '.';
    if (trim((string)($h['OPERACAO'] ?? '')) !== '') $obs .= ' Operação: ' . $h['OPERACAO'] . '.';
    if (trim((string)($h['OBSERVACAO'] ?? '')) !== '') $obs .= "\n" . $h['OBSERVACAO'];
    $items = [];
    $sum = 0.0;
    foreach ($u['items'] as $it) {
      $pid = mc5_product_id($pdo, $cid, (string)($it['PRODUTO_CODIGO'] ?? ''));
      if ($pid <= 0) throw new RuntimeException('Produto ' . ($it['PRODUTO_CODIGO'] ?? '?') . ' não importado.');
      $qty = round(mc5_num($it['QUANTIDADE'] ?? 0), 4);
      $total = round(mc5_num($it['TOTAL_ITEM'] ?? 0), 2);
      $unit = $qty > 0 ? round($total / $qty, 6) : round(mc5_num($it['VALOR_UNITARIO'] ?? 0), 6);
      $items[] = ['pid' => $pid, 'qty' => $qty, 'unit' => $unit, 'orig' => round(mc5_num($it['VALOR_UNITARIO'] ?? 0), 6), 'total' => $total, 'obs' => (string)($it['OBS_ITEM'] ?? '')];
      $sum += $total;
    }
    $cols = mc5_columns($pdo, 'pedidos');
    $data = [
      'company_id' => $cid,
      'nome_cliente' => mc5_cut($h['CLIENTE_NOME'] ?? 'CONSUMIDOR', 160),
      'customer_document' => mc5_digits($h['CLIENTE_DOCUMENTO'] ?? '', 14) ?: null,
      'tipo_entrega' => 'retirada',
      'taxa_entrega' => round(mc5_num($h['FRETE'] ?? 0), 2),
      'forma_pagamento' => mc5_cut($h['FORMA_PAGAMENTO'] ?? '', 120) ?: null,
      'observacoes' => $obs,
      'total_produtos' => round($sum, 2),
      'total' => round(mc5_num($h['TOTAL'] ?? 0), 2),
      'status' => $status,
      'finance_person_id' => $personId ?: null,
      'customer_id' => $personId ?: null,
      'source' => 'pdv',
      'discount_amount' => round(mc5_num($h['DESCONTO'] ?? 0), 2),
      'addition_amount' => round(mc5_num($h['ACRESCIMO'] ?? 0), 2),
      'created_at' => $at,
      'updated_at' => $at,
    ];
    if (isset($cols['numero_pedido'])) {
      $data['numero_pedido'] = (!empty($ctx['cfg']['keep_numbers']) && mc5_number_free($pdo, 'pedidos', 'numero_pedido', $cid, $number))
        ? $number : company_sequence_next($pdo, $cid, 'pedidos');
    }
    $orderId = gestao_insert_pedido_dynamic($pdo, $data);
    $obsCol = function_exists('gestao_pedido_item_obs_column') ? gestao_pedido_item_obs_column($pdo) : null;
    $hasOrig = isset(mc5_columns($pdo, 'pedido_itens')['preco_original']);
    foreach ($items as $it) {
      $row = ['company_id' => $cid, 'pedido_id' => $orderId, 'produto_id' => $it['pid'], 'qtd' => $it['qty'], 'preco_unit' => $it['unit'], 'total' => $it['total']];
      if ($obsCol && $it['obs'] !== '') $row[$obsCol] = mc5_cut($it['obs'], 500);
      if ($hasOrig) $row['preco_original'] = $it['orig'];
      mc5_insert($pdo, 'pedido_itens', $row);
    }
    // Títulos a receber da venda: liga ao pedido (coluna "Pedido" do Contas a Receber).
    if (isset(mc5_columns($pdo, 'finance_receivables')['order_id'])) {
      $titles = mc5_titles_by_origin($pdo, $cid, (array)$ctx['job'], 'receber', 'ID_VENDA_ORIGEM')[$src] ?? [];
      if ($titles) {
        $ph = implode(',', array_fill(0, count($titles), '?'));
        $pdo->prepare("UPDATE finance_receivables SET order_id=? WHERE company_id=? AND id IN ($ph) AND COALESCE(order_id,0)=0")->execute(array_merge([$orderId, $cid], $titles));
      }
    }
    if ($status === 'finalizado' && function_exists('brain_profitability_recalculate_order')) {
      try {
        brain_profitability_recalculate_order($pdo, $cid, $orderId, true, 'order.finalized');
        if (isset($cols['recognized_at'])) $pdo->prepare('UPDATE pedidos SET recognized_at=? WHERE company_id=? AND id=?')->execute([$at, $cid, $orderId]);
      } catch (Throwable $e) {}
    }
    mc5_map_set($pdo, $cid, 'pedido', $src, $orderId);
    return 'created';
  }
}

/* -------------------------------------------------------- ordens de serviço */

if (!function_exists('mc5_os_status_id')) {
  function mc5_os_status_id(PDO $pdo, int $cid, string $situacao): int {
    static $cache = [];
    $k = $cid . '|' . $situacao;
    if (isset($cache[$k])) return $cache[$k];
    if ($situacao === 'ABERTA') return $cache[$k] = (int)os_initial_status_id($pdo, $cid);
    $code = $situacao === 'CANCELADA' ? 'CANCELADA' : 'FINALIZADA';
    $st = $pdo->prepare('SELECT id FROM os_statuses WHERE company_id=? AND code=? LIMIT 1');
    $st->execute([$cid, $code]);
    $id = (int)($st->fetchColumn() ?: 0);
    if ($id <= 0) {
      $st = $pdo->prepare("SELECT id FROM os_statuses WHERE company_id=? AND is_final=1 AND code " . ($code === 'CANCELADA' ? "LIKE 'CANCEL%'" : "NOT LIKE 'CANCEL%'") . " ORDER BY sort_order, id LIMIT 1");
      $st->execute([$cid]);
      $id = (int)($st->fetchColumn() ?: 0);
    }
    return $cache[$k] = $id > 0 ? $id : (int)os_initial_status_id($pdo, $cid);
  }
}

if (!function_exists('mc5_unit_os')) {
  function mc5_unit_os(PDO $pdo, int $cid, array $u, array $ctx): string {
    $src = (string)$u['id'];
    if (mc5_map_get($pdo, $cid, 'os', $src)) return 'existing';
    $h = $u['items'][0];
    $personId = mc5_person_id($pdo, $cid, (string)($h['CLIENTE_CODIGO'] ?? ''));
    $situacao = strtoupper((string)($h['SITUACAO'] ?? 'ABERTA'));
    $number = (int)($h['NUMERO_OS'] ?? 0);
    $osNumber = (!empty($ctx['cfg']['keep_numbers']) && mc5_number_free($pdo, 'os_orders', 'os_number', $cid, $number)) ? $number : (int)os_next_number($pdo, $cid);
    $opened = mc5_date($h['DATA_ENTRADA'] ?? '', true) ?: date('Y-m-d H:i:s');
    $closed = mc5_date($h['DATA_ENCERRAMENTO'] ?? '', true);
    $orderId = mc5_map_get($pdo, $cid, 'pedido', trim((string)($h['ID_VENDA_ORIGEM'] ?? '')));
    $tech = 'O.S. nº ' . $number . ' migrada do CPlus5.';
    if (trim((string)($h['STATUS_CPLUS5'] ?? '')) !== '') $tech .= ' Status no CPlus5: ' . $h['STATUS_CPLUS5'] . '.';
    if (trim((string)($h['TECNICO'] ?? '')) !== '') $tech .= ' Técnico: ' . $h['TECNICO'] . '.';
    if (trim((string)($h['EQUIPAMENTO'] ?? '')) !== '') $tech .= ' Equipamento: ' . $h['EQUIPAMENTO'] . (trim((string)($h['IDENTIFICACAO_EQUIPAMENTO'] ?? '')) !== '' ? ' (' . $h['IDENTIFICACAO_EQUIPAMENTO'] . ')' : '') . '.';
    if (trim((string)($h['CONTATO'] ?? '')) !== '') $tech .= ' Contato: ' . $h['CONTATO'] . '.';
    $items = [];
    $tp = 0.0; $ts = 0.0;
    foreach ($u['items'] as $it) {
      $code = trim((string)($it['PRODUTO_CODIGO'] ?? ''));
      if ($code === '') continue;
      $pid = mc5_product_id($pdo, $cid, $code);
      if ($pid <= 0) throw new RuntimeException('Produto ' . $code . ' não importado.');
      $type = strtoupper((string)($it['TIPO_ITEM'] ?? '')) === 'SERVICO' ? 'SERVICO' : 'PRODUTO';
      $total = round(mc5_num($it['TOTAL_ITEM'] ?? 0), 2);
      if ($type === 'SERVICO') $ts += $total; else $tp += $total;
      $items[] = ['pid' => $pid, 'type' => $type, 'desc' => mc5_cut($it['PRODUTO_DESCRICAO'] ?? '', 180) ?: 'Item', 'un' => mc5_cut($it['UNIDADE'] ?? '', 20) ?: null,
        'qty' => round(mc5_num($it['QUANTIDADE'] ?? 0), 4), 'unit' => round(mc5_num($it['VALOR_UNITARIO'] ?? 0), 4), 'total' => $total, 'notes' => mc5_cut($it['OBS_ITEM'] ?? '', 255) ?: null];
    }
    $problem = trim((string)($h['PROBLEMA'] ?? ''));
    $id = mc5_insert($pdo, 'os_orders', [
      'company_id' => $cid, 'os_number' => $osNumber, 'person_id' => $personId ?: null,
      'person_name_snapshot' => mc5_cut($h['CLIENTE_NOME'] ?? '', 180) ?: null,
      'person_document_snapshot' => mc5_digits($h['CLIENTE_DOCUMENTO'] ?? '', 14) ?: null,
      'person_phone_snapshot' => mc5_cut(mc5_digits($h['TELEFONE'] ?? '', 40), 40) ?: null,
      'status_id' => mc5_os_status_id($pdo, $cid, $situacao) ?: null,
      'opened_at' => $opened, 'expected_at' => mc5_date($h['DATA_PREVISTA'] ?? '', true),
      'closed_at' => $situacao === 'ABERTA' ? null : $closed,
      'title' => mc5_cut(trim((string)($h['EQUIPAMENTO'] ?? '')) !== '' ? $h['EQUIPAMENTO'] : $problem, 180) ?: null,
      'reported_problem' => $problem !== '' ? $problem : null,
      'diagnosis' => trim((string)($h['SERVICO_EXECUTADO'] ?? '')) ?: null,
      'technical_notes' => $tech,
      'customer_notes' => trim((string)($h['OBSERVACAO'] ?? '')) ?: null,
      'total_products' => round($tp, 2), 'total_services' => round($ts, 2),
      'discount_amount' => round(mc5_num($h['DESCONTO'] ?? 0), 2), 'addition_amount' => round(mc5_num($h['ACRESCIMO'] ?? 0), 2),
      'total_general' => round(mc5_num($h['TOTAL'] ?? 0), 2),
      'billing_status' => $situacao === 'FATURADA' ? 'FATURADA' : ($situacao === 'CANCELADA' ? 'CANCELADA' : 'PENDENTE'),
      'pedido_id' => $orderId ?: null,
      'billed_at' => $situacao === 'FATURADA' ? $closed : null,
      'created_by' => (int)($ctx['user'] ?? 0) ?: null,
      'created_at' => $opened, 'updated_at' => date('Y-m-d H:i:s'),
    ]);
    foreach ($items as $it) {
      mc5_insert($pdo, 'os_order_items', [
        'company_id' => $cid, 'order_id' => $id, 'produto_id' => $it['pid'], 'item_type' => $it['type'],
        'description_snapshot' => $it['desc'], 'unidade_snapshot' => $it['un'], 'quantity' => $it['qty'],
        'unit_price' => $it['unit'], 'total' => $it['total'], 'reserve_stock' => 0, 'reserved_quantity' => 0,
        'reservation_status' => 'NAO_RESERVADO', 'notes' => $it['notes'], 'created_at' => $opened,
      ]);
    }
    mc5_map_set($pdo, $cid, 'os', $src, $id);
    return 'created';
  }
}

/* ------------------------------------------------------------- entradas */

if (!function_exists('mc5_unit_entrada')) {
  function mc5_unit_entrada(PDO $pdo, int $cid, array $u, array $ctx): string {
    $src = (string)$u['id'];
    if (mc5_map_get($pdo, $cid, 'entrada', $src) !== null) return 'existing';
    $h = $u['items'][0];
    if (strtoupper((string)($h['SITUACAO'] ?? '')) !== 'REALIZADA') { mc5_map_set($pdo, $cid, 'entrada', $src, 0); return 'skipped'; }
    $xmlPath = mc5_job_dir($cid, (array)$ctx['job']) . '/xml/' . (preg_match('/^[A-Za-z0-9-]{1,64}$/', $src) ? $src : 'x') . '.xml';
    if (!is_file($xmlPath)) {
      // Sem XML: a entrada não vira registro fiscal; o estoque vem do kardex.
      mc5_map_set($pdo, $cid, 'entrada', $src, 0);
      return 'skipped';
    }
    $data = fiscal_xml_parse_file($xmlPath, ($h['CHAVE_NOTA'] ?? $src) . '.xml');
    $key = (string)($data['access_key'] ?? '');
    $st = $pdo->prepare('SELECT id, status FROM fiscal_xml_imports WHERE company_id=? AND access_key=? LIMIT 1');
    $st->execute([$cid, $key]);
    $already = $st->fetch(PDO::FETCH_ASSOC);
    if ($already && (string)$already['status'] === 'ENTRADA_GERADA') {
      // A nota já foi lançada no Nexa: só liga (o estoque dela já está no Nexa).
      mc5_map_set($pdo, $cid, 'entrada', $src, (int)$already['id']);
      mc5_map_set($pdo, $cid, 'entrada_nexa', $src, 1);
      return 'existing';
    }
    $xmlId = fiscal_xml_import_data($pdo, $cid, $data);
    $byItem = [];
    foreach ($u['items'] as $it) $byItem[(int)($it['ITEM'] ?? 0)] = $it;
    $items = fiscal_xml_items($pdo, $cid, $xmlId);
    $supplierDoc = (string)($data['supplier_doc'] ?? '');
    $upd = $pdo->prepare('UPDATE fiscal_xml_items SET product_id=?, conversion_factor=?, stock_quantity=?, stock_unit_cost=?, linked_at=? WHERE company_id=? AND xml_import_id=? AND id=?');
    foreach ($items as $xi) {
      $line = $byItem[(int)($xi['item_number'] ?? 0)] ?? null;
      if (!$line) continue;
      $pid = mc5_product_id($pdo, $cid, (string)($line['PRODUTO_CODIGO'] ?? ''));
      if ($pid <= 0) continue;
      $stockQty = round(mc5_num($line['QUANTIDADE'] ?? 0), 4);
      $xmlQty = (float)($xi['quantity'] ?? 0);
      $factor = ($xmlQty > 0 && $stockQty > 0) ? round($stockQty / $xmlQty, 6) : 1.0;
      $unitCost = $stockQty > 0 ? round(mc5_num($line['TOTAL_ITEM'] ?? 0) / $stockQty, 4) : 0.0;
      $upd->execute([$pid, $factor, $stockQty, $unitCost, date('Y-m-d H:i:s'), $cid, $xmlId, (int)$xi['id']]);
      try { fiscal_xml_save_product_link($pdo, $cid, $supplierDoc, (string)($xi['product_code'] ?? ''), (string)($xi['ean'] ?? ''), $pid, $factor, $xmlId, (int)$xi['id']); } catch (Throwable $e) {}
    }
    $entryAt = mc5_date($h['DATA_ENTRADA'] ?? '', true) ?: date('Y-m-d H:i:s');
    $payables = mc5_titles_by_origin($pdo, $cid, (array)$ctx['job'], 'pagar', 'ID_ENTRADA_ORIGEM')[(string)$u['id']] ?? [];
    $pdo->prepare("UPDATE fiscal_xml_imports SET status='ENTRADA_GERADA', operation_id=?, finance_payable_ids=?, entry_date=?, generated_at=?, updated_at=NOW() WHERE company_id=? AND id=?")
      ->execute([(int)($ctx['cfg']['entry_operation_id'] ?? 0) ?: null, json_encode(array_values($payables)), substr($entryAt, 0, 10), $entryAt, $cid, $xmlId]);
    mc5_map_set($pdo, $cid, 'entrada', (string)$u['id'], $xmlId);
    return 'created';
  }
}

/* -------------------------------------------------------------- estoque */

if (!function_exists('mc5_stock_move')) {
  function mc5_stock_move(PDO $pdo, int $cid, int $pid, float $delta, string $tipo, string $origin, ?int $originId, string $obs, string $at, float $unitCost = 0.0): void {
    $sel = $pdo->prepare('SELECT estoque_atual, ' . (isset(mc5_columns($pdo, 'produtos')['custo_medio']) ? 'COALESCE(custo_medio,0)' : '0') . ' AS cm FROM produtos WHERE company_id=? AND id=? FOR UPDATE');
    $sel->execute([$cid, $pid]);
    $cur = $sel->fetch(PDO::FETCH_ASSOC);
    if (!$cur) throw new RuntimeException('Produto #' . $pid . ' não encontrado.');
    $before = round((float)$cur['estoque_atual'], 4);
    $after = round($before + $delta, 4);
    $pdo->prepare('UPDATE produtos SET estoque_atual=? WHERE company_id=? AND id=?')->execute([$after, $cid, $pid]);
    $qty = $tipo === 'ajuste' ? round($delta, 4) : round(abs($delta), 4);
    $row = ['company_id' => $cid, 'produto_id' => $pid, 'tipo' => $tipo, 'origem_tipo' => $origin, 'origem_id' => $originId,
      'qtd' => $qty, 'saldo_anterior' => $before, 'saldo_posterior' => $after, 'observacao' => $obs, 'created_at' => $at];
    $cols = mc5_columns($pdo, 'estoque_movimentos');
    if (isset($cols['custo_unitario'])) {
      $cm = (float)$cur['cm'];
      $row += ['custo_unitario' => $unitCost > 0 ? $unitCost : $cm, 'valor_movimento' => round(abs($delta) * ($unitCost > 0 ? $unitCost : $cm), 2), 'custo_medio_anterior' => $cm, 'custo_medio_posterior' => $cm];
    }
    mc5_insert($pdo, 'estoque_movimentos', $row);
  }
}

if (!function_exists('mc5_unit_abertura')) {
  function mc5_unit_abertura(PDO $pdo, int $cid, array $u): string {
    $code = (string)$u['code'];
    if (mc5_map_get($pdo, $cid, 'estoque_abertura', $code) !== null) return 'existing';
    $pid = mc5_product_id($pdo, $cid, $code);
    if ($pid <= 0) throw new RuntimeException('Produto ' . $code . ' não importado.');
    $st = $pdo->prepare('SELECT estoque_atual FROM produtos WHERE company_id=? AND id=? LIMIT 1');
    $st->execute([$cid, $pid]);
    $current = round((float)$st->fetchColumn(), 4);
    $delta = round((float)$u['opening'] - $current, 4);
    if (abs($delta) > 0.00005) {
      mc5_stock_move($pdo, $cid, $pid, $delta, 'ajuste', 'MIGRACAO_CPLUS5', null, 'Saldo de abertura da migração do CPlus5 (estoque final no CPlus5: ' . rtrim(rtrim(number_format((float)$u['final'], 4, ',', ''), '0'), ',') . ').', (string)$u['at']);
    }
    mc5_map_set($pdo, $cid, 'estoque_abertura', $code, $pid);
    return abs($delta) > 0.00005 ? 'created' : 'skipped';
  }
}

if (!function_exists('mc5_unit_kardex')) {
  function mc5_unit_kardex(PDO $pdo, int $cid, array $r): string {
    $src = trim((string)($r['ID_LANCAMENTO_ORIGEM'] ?? ''));
    if ($src === '') return 'skipped';
    if (mc5_map_get($pdo, $cid, 'kardex', $src) !== null) return 'existing';
    $pid = mc5_product_id($pdo, $cid, (string)($r['PRODUTO_CODIGO'] ?? ''));
    if ($pid <= 0) throw new RuntimeException('Produto ' . ($r['PRODUTO_CODIGO'] ?? '?') . ' não importado.');
    $qty = round(mc5_num($r['QUANTIDADE'] ?? 0), 4);
    if (abs($qty) < 0.00005) { mc5_map_set($pdo, $cid, 'kardex', $src, 0); return 'skipped'; }
    $type = strtoupper((string)($r['TIPO_DOCUMENTO'] ?? ''));
    $doc = trim((string)($r['ID_DOCUMENTO_ORIGEM'] ?? ''));
    $origin = 'MIGRACAO_CPLUS5';
    $originId = null;
    if ($type === 'VENDA') {
      $oid = mc5_map_get($pdo, $cid, 'pedido', $doc);
      if ($oid) { $origin = 'PDV'; $originId = $oid; }
    } elseif ($type === 'ENTRADA') {
      if (mc5_map_get($pdo, $cid, 'entrada_nexa', $doc)) {
        // Nota que já estava lançada no Nexa: o estoque dela já entrou lá.
        mc5_map_set($pdo, $cid, 'kardex', $src, 0);
        return 'skipped';
      }
      $xid = mc5_map_get($pdo, $cid, 'entrada', $doc);
      if ($xid) { $origin = 'XML_NFE'; $originId = $xid; }
    }
    $labels = ['VENDA' => 'Venda', 'ENTRADA' => 'Entrada', 'SAIDA' => 'Saída', 'ACERTO' => 'Acerto de estoque'];
    $obs = 'CPlus5: ' . ($labels[$type] ?? ucfirst(strtolower($type))) . ' nº ' . ($r['NUMERO_DOCUMENTO'] ?? '')
      . (trim((string)($r['OPERACAO'] ?? '')) !== '' ? ' • ' . $r['OPERACAO'] : '')
      . (trim((string)($r['PESSOA_NOME'] ?? '')) !== '' ? ' • ' . $r['PESSOA_NOME'] : '');
    $at = mc5_date($r['DATA'] ?? '', true) ?: date('Y-m-d H:i:s');
    mc5_stock_move($pdo, $cid, $pid, $qty, $qty > 0 ? 'entrada' : 'saida', $origin, $originId, mc5_cut($obs, 500), $at, round(mc5_num($r['CUSTO_UNITARIO'] ?? 0), 4));
    mc5_map_set($pdo, $cid, 'kardex', $src, $pid);
    return 'created';
  }
}

/* -------------------------------------------------------- fim da etapa */

if (!function_exists('mc5_finish_step')) {
  function mc5_finish_step(PDO $pdo, int $cid, array $job, string $step, array &$state): void {
    if ($step === 'os') {
      // A numeração da O.S. continua depois do maior número importado.
      try {
        $st = $pdo->prepare('SELECT COALESCE(MAX(os_number),0) FROM os_orders WHERE company_id=?');
        $st->execute([$cid]);
        $max = (int)$st->fetchColumn();
        $pdo->prepare('INSERT IGNORE INTO os_sequences (company_id,last_number) VALUES (?,0)')->execute([$cid]);
        $pdo->prepare('UPDATE os_sequences SET last_number=GREATEST(last_number,?) WHERE company_id=?')->execute([$max, $cid]);
      } catch (Throwable $e) {}
    }
    if ($step === 'estoque') $state['check'] = mc5_stock_check($pdo, $cid, $job);
  }
}

if (!function_exists('mc5_stock_check')) {
  /** Compara o estoque do Nexa com o ESTOQUE_ATUAL do CPlus5 (produto a produto). */
  function mc5_stock_check(PDO $pdo, int $cid, array $job): array {
    $diff = [];
    $total = 0;
    $st = $pdo->prepare('SELECT estoque_atual FROM produtos WHERE company_id=? AND id=? LIMIT 1');
    foreach (mc5_csv_read($cid, $job, 'produtos') as $r) {
      $code = (string)($r['CODIGO'] ?? '');
      $pid = mc5_product_id($pdo, $cid, $code);
      if ($pid <= 0) continue;
      $total++;
      $st->execute([$cid, $pid]);
      $nexa = round((float)$st->fetchColumn(), 4);
      $cplus = round(mc5_num($r['ESTOQUE_ATUAL'] ?? 0), 4);
      if (abs($nexa - $cplus) > 0.0005 && count($diff) < 50) $diff[] = ['code' => $code, 'nexa' => $nexa, 'cplus5' => $cplus];
    }
    return ['products' => $total, 'differences' => count($diff), 'sample' => $diff];
  }
}

if (!function_exists('mc5_summary')) {
  /** Conferência: o que tem nas planilhas x o que foi ligado no Nexa. */
  function mc5_summary(PDO $pdo, int $cid, array $job): array {
    $out = [];
    $counts = [];
    $st = $pdo->prepare('SELECT entity, COUNT(*) n, SUM(target_id>0) ok FROM migr_source_map WHERE company_id=? AND source_system=? GROUP BY entity');
    $st->execute([$cid, MC5_SOURCE]);
    foreach (($st->fetchAll(PDO::FETCH_ASSOC) ?: []) as $r) $counts[(string)$r['entity']] = ['n' => (int)$r['n'], 'ok' => (int)$r['ok']];
    foreach (['receber' => 'finance_receivables', 'pagar' => 'finance_payables'] as $kind => $table) {
      if (empty($job['files'][$kind]['rows'])) continue;
      $sheetOpen = 0.0;
      foreach (mc5_csv_read($cid, $job, $kind) as $r) {
        $s = strtoupper((string)($r['SITUACAO'] ?? ''));
        if ($s === 'ABERTO' || $s === 'PARCIAL') $sheetOpen += mc5_num($r['VALOR_EM_ABERTO'] ?? 0);
      }
      $ids = array_values(array_filter(mc5_map_all($pdo, $cid, $kind)));
      $nexaOpen = 0.0;
      foreach (array_chunk($ids, 500) as $chunk) {
        $ph = implode(',', array_fill(0, count($chunk), '?'));
        $q = $pdo->prepare("SELECT COALESCE(SUM(open_amount),0) FROM {$table} WHERE company_id=? AND status IN ('ABERTO','PARCIAL') AND id IN ($ph)");
        $q->execute(array_merge([$cid], $chunk));
        $nexaOpen += (float)$q->fetchColumn();
      }
      $out[$kind] = ['sheet_open' => round($sheetOpen, 2), 'nexa_open' => round($nexaOpen, 2)];
    }
    try {
      $st = $pdo->prepare('SELECT COUNT(*) FROM nexa_person_source_map WHERE company_id=? AND source_system=?');
      $st->execute([$cid, MC5_SOURCE]);
      $n = (int)$st->fetchColumn();
      if ($n > 0) $counts['pessoa'] = ['n' => $n, 'ok' => $n];
      $st = $pdo->prepare('SELECT COUNT(*) FROM product_import_product_map WHERE company_id=? AND source_type=?');
      $st->execute([$cid, MC5_SOURCE]);
      $n = (int)$st->fetchColumn();
      if ($n > 0) $counts['produto'] = ['n' => $n, 'ok' => $n];
    } catch (Throwable $e) {}
    $out['counts'] = $counts;
    return $out;
  }
}
