<?php
declare(strict_types=1);

/**
 * Central do Contador — Produtos (cadastro de produtos da empresa com a tributação de cada um).
 *
 * - Lista todos os produtos com NCM, CEST, CFOP, CST de PIS/COFINS/ICMS, CSOSN, IBS/CBS e Imposto Seletivo
 *   (valores de fiscal_product_tax; produto sem tributação gravada mostra o padrão que o Nexa usa na emissão,
 *   o mesmo de fiscal_blank_product_tax).
 * - Exporta em CSV (;) ou Excel (.xlsx) com os mesmos filtros da tela.
 * - Importa de volta a tributação ajustada pelo contador: conferência do arquivo (o que muda, erros) e depois
 *   gravação em lotes de 150 linhas, com histórico de cada campo alterado (accounting_tax_import_changes).
 *
 * Funções acc_pc_*. Toda consulta filtra pela empresa (company_id) já conferida pela Central do Contador.
 * A importação só grava as colunas da tributação listadas em acc_pc_fields() (lista branca).
 */

if (!function_exists('acc_pc_has_column')) {
  function acc_pc_has_column(PDO $pdo, string $table, string $column): bool {
    static $cache = [];
    $key = spl_object_id($pdo) . ':' . $table . '.' . $column;
    if (array_key_exists($key, $cache)) return $cache[$key];
    if (!preg_match('/^[a-z0-9_]+$/', $table) || !preg_match('/^[a-z0-9_]+$/', $column)) return $cache[$key] = false;
    try {
      $pdo->query('SELECT `' . $column . '` FROM `' . $table . '` WHERE 1=0');
      return $cache[$key] = true;
    } catch (Throwable $e) {
      return $cache[$key] = false;
    }
  }
}

if (!function_exists('acc_pc_is_ready')) {
  /** Colunas do Imposto Seletivo (migração da Reforma Tributária) existem? */
  function acc_pc_is_ready(PDO $pdo): bool {
    if (function_exists('fiscal_is_columns_ready')) return fiscal_is_columns_ready($pdo, 'fiscal_product_tax');
    return acc_pc_has_column($pdo, 'fiscal_product_tax', 'seletivo_class_code');
  }
}

if (!function_exists('acc_pc_import_ready')) {
  /** Tabelas da importação (db/20261202_contador_produtos_tributacao_v1.sql). */
  function acc_pc_import_ready(PDO $pdo): bool {
    return acc_pc_has_column($pdo, 'accounting_tax_import_jobs', 'token') && acc_pc_has_column($pdo, 'accounting_tax_import_changes', 'field_name');
  }
}

if (!function_exists('acc_pc_fields')) {
  /**
   * Campos da tributação que a importação pode gravar: chave => [coluna em fiscal_product_tax, tipo, rótulo].
   * Tipos: code (dígitos), rate (percentual), mode (AUTO/MANUAL/DESATIVADO), unit (letras/números).
   */
  function acc_pc_fields(PDO $pdo): array {
    $fields = [
      'ncm' => ['ncm', 'code', 'NCM'],
      'cest' => ['cest', 'code', 'CEST'],
      'cfop' => ['cfop_sale_state', 'code', 'CFOP'],
      'cfop_fora' => ['cfop_sale_interstate', 'code', 'CFOP fora do estado'],
      'pis_cst' => ['pis_cst', 'code', 'CST PIS'],
      'cofins_cst' => ['cofins_cst', 'code', 'CST COFINS'],
      'icms_cst' => ['icms_cst', 'code', 'CST ICMS'],
      'icms_csosn' => ['icms_csosn', 'code', 'CSOSN'],
      'ibs_cbs_cst' => ['ibs_cbs_cst', 'code', 'CST IBS/CBS'],
      'ibs_cbs_class' => ['ibs_cbs_classification_code', 'code', 'cClassTrib'],
      'cbs_rate' => ['cbs_rate', 'rate', '% CBS'],
      'ibs_uf_rate' => ['ibs_uf_rate', 'rate', '% IBS'],
      'ibs_mun_rate' => ['ibs_mun_rate', 'rate', '% Município'],
      'ibs_cbs_mode' => ['ibs_cbs_rate_mode', 'mode', 'Alíquotas IBS/CBS'],
    ];
    if (acc_pc_is_ready($pdo)) {
      $fields += [
        'is_class' => ['seletivo_class_code', 'code', 'cClassTrib do IS'],
        'is_cst' => ['seletivo_cst', 'code', 'CST do IS'],
        'is_rate' => ['seletivo_rate', 'rate', '% ad valorem'],
        'is_rate_specific' => ['seletivo_rate_specific', 'rate', 'Ad rem (R$ por unidade)'],
        'is_unit' => ['seletivo_unit', 'unit', 'Unidade do IS'],
      ];
    }
    return $fields;
  }
}

if (!function_exists('acc_pc_defaults')) {
  /** Valores que o Nexa usa quando o produto não tem tributação gravada (fiscal_blank_product_tax). */
  function acc_pc_defaults(): array {
    $blank = function_exists('fiscal_blank_product_tax') ? fiscal_blank_product_tax() : [];
    return [
      'ncm' => (string)($blank['ncm'] ?? ''), 'cest' => (string)($blank['cest'] ?? ''),
      'cfop' => (string)($blank['cfop_sale_state'] ?? '5102'), 'cfop_fora' => (string)($blank['cfop_sale_interstate'] ?? '6102'),
      'pis_cst' => (string)($blank['pis_cst'] ?? '01'), 'cofins_cst' => (string)($blank['cofins_cst'] ?? '01'),
      'icms_cst' => (string)($blank['icms_cst'] ?? '00'), 'icms_csosn' => (string)($blank['icms_csosn'] ?? '102'),
      'ibs_cbs_cst' => (string)($blank['ibs_cbs_cst'] ?? ''), 'ibs_cbs_class' => (string)($blank['ibs_cbs_classification_code'] ?? ''),
      'cbs_rate' => '0', 'ibs_uf_rate' => '0', 'ibs_mun_rate' => '0', 'ibs_cbs_mode' => 'AUTO',
      'is_class' => '', 'is_cst' => '', 'is_rate' => '0', 'is_rate_specific' => '0', 'is_unit' => '',
    ];
  }
}

if (!function_exists('acc_pc_product_cols')) {
  /** Colunas opcionais da tabela produtos (variam por instalação). */
  function acc_pc_product_cols(PDO $pdo): array {
    $barcode = [];
    foreach (['codigo_barras', 'ean', 'gtin', 'barcode'] as $c) if (acc_pc_has_column($pdo, 'produtos', $c)) $barcode[] = $c;
    return [
      'numero' => acc_pc_has_column($pdo, 'produtos', 'numero_cadastro'),
      'barcode' => $barcode,
      'stock' => acc_pc_has_column($pdo, 'produtos', 'estoque_atual'),
      'unit' => acc_pc_has_column($pdo, 'produtos', 'unidade_estoque'),
      'active' => acc_pc_has_column($pdo, 'produtos', 'ativo'),
      'service' => acc_pc_has_column($pdo, 'produtos', 'is_service'),
    ];
  }
}

if (!function_exists('acc_pc_columns')) {
  /**
   * Colunas da lista/exportação: chave => [rótulo, expressão SQL, tipo, campo importável ou '', escondida no grid].
   * Tipos de exibição/filtro: text, code, num, rate. Expressões fixas (nunca vêm do usuário).
   */
  function acc_pc_columns(PDO $pdo): array {
    $pc = acc_pc_product_cols($pdo);
    $def = acc_pc_defaults();
    $q = static fn(string $v): string => "'" . str_replace("'", "''", $v) . "'";
    // Sem tributação gravada (ft.id NULL) = padrão do Nexa.
    $tax = static function (string $col, string $default, bool $rate = false) use ($q): string {
      if ($rate) return "CASE WHEN ft.id IS NULL THEN " . (float)$default . " ELSE COALESCE(ft.`{$col}`,0) END";
      return "CASE WHEN ft.id IS NULL THEN " . $q($default) . " ELSE COALESCE(ft.`{$col}`,'') END";
    };
    $barcodeExpr = "''";
    if ($pc['barcode']) {
      $parts = array_map(static fn($c) => "NULLIF(TRIM(p.`{$c}`),'')", $pc['barcode']);
      $barcodeExpr = 'COALESCE(' . implode(',', $parts) . ",'')";
    }
    $cols = [
      'id' => ['ID', 'p.id', 'num', '', true],
      'codigo' => ['Código', $pc['numero'] ? 'COALESCE(p.numero_cadastro,p.id)' : 'p.id', 'num', '', false],
      'ean' => ['Código de barras', $barcodeExpr, 'code', '', true],
      'ncm' => ['NCM', $tax('ncm', $def['ncm']), 'code', 'ncm', false],
      'cest' => ['CEST', $tax('cest', $def['cest']), 'code', 'cest', false],
      'produto' => ['Produto', "COALESCE(p.nome,'')", 'text', '', false],
    ];
    if ($pc['unit']) $cols['unidade'] = ['Unidade', "COALESCE(p.unidade_estoque,'')", 'code', '', true];
    if ($pc['stock']) $cols['estoque'] = ['Estoque', 'COALESCE(p.estoque_atual,0)', 'num', '', false];
    $cols += [
      'cfop' => ['CFOP', $tax('cfop_sale_state', $def['cfop']), 'code', 'cfop', false],
      'cfop_fora' => ['CFOP fora do estado', $tax('cfop_sale_interstate', $def['cfop_fora']), 'code', 'cfop_fora', true],
      'pis_cst' => ['CST PIS', $tax('pis_cst', $def['pis_cst']), 'code', 'pis_cst', false],
      'cofins_cst' => ['CST COFINS', $tax('cofins_cst', $def['cofins_cst']), 'code', 'cofins_cst', false],
      'icms_cst' => ['CST ICMS', $tax('icms_cst', $def['icms_cst']), 'code', 'icms_cst', false],
      'icms_csosn' => ['CSOSN', $tax('icms_csosn', $def['icms_csosn']), 'code', 'icms_csosn', false],
      'ibs_cbs_cst' => ['CST IBS/CBS', $tax('ibs_cbs_cst', $def['ibs_cbs_cst']), 'code', 'ibs_cbs_cst', false],
      'ibs_cbs_class' => ['cClassTrib', $tax('ibs_cbs_classification_code', $def['ibs_cbs_class']), 'code', 'ibs_cbs_class', false],
      'cbs_rate' => ['% CBS', $tax('cbs_rate', '0', true), 'rate', 'cbs_rate', false],
      'ibs_uf_rate' => ['% IBS', $tax('ibs_uf_rate', '0', true), 'rate', 'ibs_uf_rate', false],
      'ibs_mun_rate' => ['% Município', $tax('ibs_mun_rate', '0', true), 'rate', 'ibs_mun_rate', false],
      'ibs_cbs_mode' => ['Alíquotas IBS/CBS', "CASE WHEN ft.id IS NULL THEN 'AUTO' ELSE UPPER(COALESCE(NULLIF(ft.ibs_cbs_rate_mode,''),'AUTO')) END", 'code', 'ibs_cbs_mode', true],
    ];
    if (acc_pc_is_ready($pdo)) {
      $cols += [
        'is_class' => ['cClassTrib do IS', $tax('seletivo_class_code', ''), 'code', 'is_class', false],
        'is_cst' => ['CST do IS', $tax('seletivo_cst', ''), 'code', 'is_cst', false],
        'is_rate' => ['% ad valorem', $tax('seletivo_rate', '0', true), 'rate', 'is_rate', false],
        'is_rate_specific' => ['Ad rem (R$ por unidade)', $tax('seletivo_rate_specific', '0', true), 'rate', 'is_rate_specific', false],
        'is_unit' => ['Unidade do IS', $tax('seletivo_unit', ''), 'code', 'is_unit', false],
      ];
    }
    if ($pc['active']) $cols['situacao'] = ['Situação', "CASE WHEN COALESCE(p.ativo,1)=1 THEN 'Ativo' ELSE 'Inativo' END", 'text', '', true];
    if ($pc['service']) $cols['tipo'] = ['Tipo', "CASE WHEN COALESCE(p.is_service,0)=1 THEN 'Serviço' ELSE 'Produto' END", 'text', '', true];
    $cols['tributacao'] = ['Tributação no cadastro', "CASE WHEN ft.id IS NULL THEN 'Não (padrão do sistema)' ELSE 'Sim' END", 'text', '', true];
    return $cols;
  }
}

if (!function_exists('acc_pc_filters')) {
  /** Filtros da tela a partir do GET (valores validados; colunas só da lista branca). */
  function acc_pc_filters(PDO $pdo, array $get): array {
    $cols = acc_pc_columns($pdo);
    $stock = (string)($get['estoque'] ?? 'todos');
    if (!in_array($stock, ['todos', 'positivos', 'negativos', 'zerados_positivos'], true)) $stock = 'todos';
    $sit = (string)($get['situacao'] ?? 'todos');
    if (!in_array($sit, ['todos', 'ativos', 'inativos'], true)) $sit = 'todos';
    $tipo = (string)($get['tipo'] ?? 'todos');
    if (!in_array($tipo, ['todos', 'produtos', 'servicos'], true)) $tipo = 'todos';
    $f = [];
    foreach ((array)($get['f'] ?? []) as $k => $v) {
      if (is_string($k) && isset($cols[$k]) && is_scalar($v)) {
        $v = trim(mb_substr((string)$v, 0, 80));
        if ($v !== '') $f[$k] = $v;
      }
    }
    $sort = (string)($get['sort'] ?? 'produto');
    if (!isset($cols[$sort])) $sort = 'produto';
    $dir = strtolower((string)($get['dir'] ?? 'asc')) === 'desc' ? 'desc' : 'asc';
    $per = (int)($get['por_pagina'] ?? 100);
    if (!in_array($per, [50, 100, 200, 500], true)) $per = 100;
    return [
      'q' => trim(mb_substr((string)($get['q'] ?? ''), 0, 120)),
      'estoque' => $stock, 'situacao' => $sit, 'tipo' => $tipo, 'f' => $f,
      'sort' => $sort, 'dir' => $dir, 'per' => $per, 'page' => max(1, (int)($get['pagina'] ?? 1)),
    ];
  }
}

if (!function_exists('acc_pc_like')) {
  function acc_pc_like(string $v): string {
    return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $v);
  }
}

if (!function_exists('acc_pc_decimal')) {
  /** "0,9" / "0.9" / "1.234,56" / "12%" → float; null se não for número. */
  function acc_pc_decimal($value): ?float {
    $s = str_replace([' ', '%', 'R$', "\xC2\xA0"], '', trim((string)$value));
    if ($s === '') return null;
    if (str_contains($s, ',') && str_contains($s, '.')) {
      $s = strrpos($s, ',') > strrpos($s, '.') ? str_replace(['.', ','], ['', '.'], $s) : str_replace(',', '', $s);
    } else {
      $s = str_replace(',', '.', $s);
    }
    return is_numeric($s) ? (float)$s : null;
  }
}

if (!function_exists('acc_pc_where')) {
  /** WHERE da lista (empresa + filtros). Expressões só da lista branca de colunas. */
  function acc_pc_where(PDO $pdo, int $companyId, array $filters): array {
    $cols = acc_pc_columns($pdo);
    $pc = acc_pc_product_cols($pdo);
    $where = ['p.company_id = ?'];
    $params = [$companyId];
    if ($filters['q'] !== '') {
      $like = '%' . acc_pc_like($filters['q']) . '%';
      $or = ["p.nome LIKE ?"];
      $params[] = $like;
      $or[] = $cols['ean'][1] . ' LIKE ?';
      $params[] = $like;
      if (ctype_digit($filters['q'])) {
        $or[] = $cols['codigo'][1] . ' = ?';
        $params[] = (int)$filters['q'];
        $or[] = $cols['ncm'][1] . ' LIKE ?';
        $params[] = acc_pc_like($filters['q']) . '%';
      }
      $where[] = '(' . implode(' OR ', $or) . ')';
    }
    if ($pc['stock']) {
      if ($filters['estoque'] === 'positivos') $where[] = 'COALESCE(p.estoque_atual,0) > 0';
      elseif ($filters['estoque'] === 'negativos') $where[] = 'COALESCE(p.estoque_atual,0) < 0';
      elseif ($filters['estoque'] === 'zerados_positivos') $where[] = 'COALESCE(p.estoque_atual,0) >= 0';
    }
    if ($pc['active']) {
      if ($filters['situacao'] === 'ativos') $where[] = 'COALESCE(p.ativo,1) = 1';
      elseif ($filters['situacao'] === 'inativos') $where[] = 'COALESCE(p.ativo,1) = 0';
    }
    if ($pc['service']) {
      if ($filters['tipo'] === 'produtos') $where[] = 'COALESCE(p.is_service,0) = 0';
      elseif ($filters['tipo'] === 'servicos') $where[] = 'COALESCE(p.is_service,0) = 1';
    }
    foreach ($filters['f'] as $key => $value) {
      if (!isset($cols[$key])) continue;
      [, $expr, $type] = $cols[$key];
      $plain = mb_strtolower($value);
      if (in_array($plain, ['vazio', '(vazio)', '-'], true)) {
        $where[] = $type === 'num' || $type === 'rate' ? "COALESCE({$expr},0) = 0" : "COALESCE({$expr},'') = ''";
        continue;
      }
      if ($type === 'num' || $type === 'rate') {
        if (preg_match('/^(>=|<=|<>|>|<|=)?\s*(-?[\d.,]+)$/', $value, $m)) {
          $n = acc_pc_decimal($m[2]);
          if ($n === null) continue;
          $op = $m[1] !== '' ? $m[1] : '=';
          $where[] = $type === 'rate' ? "ROUND({$expr},4) {$op} ?" : "{$expr} {$op} ?";
          $params[] = $n;
        }
        continue;
      }
      if ($type === 'code') {
        // Códigos: começa com; vários valores separados por vírgula.
        $parts = array_slice(array_values(array_filter(array_map('trim', explode(',', $value)), 'strlen')), 0, 20);
        if (!$parts) continue;
        $or = [];
        foreach ($parts as $part) { $or[] = "{$expr} LIKE ?"; $params[] = acc_pc_like($part) . '%'; }
        $where[] = '(' . implode(' OR ', $or) . ')';
        continue;
      }
      $where[] = "{$expr} LIKE ?";
      $params[] = '%' . acc_pc_like($value) . '%';
    }
    return [implode(' AND ', $where), $params];
  }
}

if (!function_exists('acc_pc_select_sql')) {
  function acc_pc_select_sql(PDO $pdo): string {
    $parts = [];
    foreach (acc_pc_columns($pdo) as $key => $col) $parts[] = $col[1] . ' AS `' . $key . '`';
    return 'SELECT ' . implode(', ', $parts) . ' FROM produtos p LEFT JOIN fiscal_product_tax ft ON ft.company_id = p.company_id AND ft.product_id = p.id';
  }
}

if (!function_exists('acc_pc_order_sql')) {
  function acc_pc_order_sql(PDO $pdo, string $sort, string $dir): string {
    $cols = acc_pc_columns($pdo);
    $expr = $cols[$sort][1] ?? 'p.nome';
    return ' ORDER BY ' . $expr . ' ' . ($dir === 'desc' ? 'DESC' : 'ASC') . ', p.id ASC';
  }
}

if (!function_exists('acc_pc_search')) {
  /** Uma página da lista + total. */
  function acc_pc_search(PDO $pdo, int $companyId, array $filters): array {
    [$where, $params] = acc_pc_where($pdo, $companyId, $filters);
    $st = $pdo->prepare('SELECT COUNT(*) FROM produtos p LEFT JOIN fiscal_product_tax ft ON ft.company_id = p.company_id AND ft.product_id = p.id WHERE ' . $where);
    $st->execute($params);
    $total = (int)$st->fetchColumn();
    $per = (int)$filters['per'];
    $pages = max(1, (int)ceil($total / max(1, $per)));
    $page = min(max(1, (int)$filters['page']), $pages);
    $sql = acc_pc_select_sql($pdo) . ' WHERE ' . $where . acc_pc_order_sql($pdo, $filters['sort'], $filters['dir']) . ' LIMIT ' . $per . ' OFFSET ' . (($page - 1) * $per);
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return ['rows' => $st->fetchAll(PDO::FETCH_ASSOC) ?: [], 'total' => $total, 'page' => $page, 'pages' => $pages, 'per' => $per];
  }
}

if (!function_exists('acc_pc_fmt')) {
  /** Valor para tela/CSV: percentuais com vírgula (2 a 4 casas), estoque sem zeros sobrando. */
  function acc_pc_fmt($value, string $type): string {
    if ($type === 'rate') {
      $s = number_format((float)$value, 4, ',', '');
      $s = rtrim($s, '0');
      [$int, $dec] = array_pad(explode(',', $s, 2), 2, '');
      return $int . ',' . str_pad($dec, 2, '0');
    }
    if ($type === 'num') {
      $f = (float)$value;
      if (abs($f - round($f)) < 0.00001) return (string)(int)round($f);
      return rtrim(rtrim(number_format($f, 4, ',', ''), '0'), ',');
    }
    return (string)$value;
  }
}

if (!function_exists('acc_pc_export_each')) {
  /** Percorre todas as linhas filtradas (em blocos de 2.000) chamando $fn(array $row). Até 100.000 linhas. */
  function acc_pc_export_each(PDO $pdo, int $companyId, array $filters, callable $fn, int $max = 100000): int {
    [$where, $params] = acc_pc_where($pdo, $companyId, $filters);
    $sqlBase = acc_pc_select_sql($pdo) . ' WHERE ' . $where . acc_pc_order_sql($pdo, $filters['sort'], $filters['dir']);
    $n = 0;
    for ($offset = 0; $offset < $max; $offset += 2000) {
      $st = $pdo->prepare($sqlBase . ' LIMIT 2000 OFFSET ' . $offset);
      $st->execute($params);
      $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
      foreach ($rows as $row) { $fn($row); $n++; if ($n >= $max) break 2; }
      if (count($rows) < 2000) break;
    }
    return $n;
  }
}

if (!function_exists('acc_pc_export_csv')) {
  /** Envia o CSV (UTF-8 com BOM, separador ;, decimais com vírgula) — todas as colunas, com os filtros da tela. */
  function acc_pc_export_csv(PDO $pdo, int $companyId, array $filters, string $fileName): void {
    $cols = acc_pc_columns($pdo);
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $fileName . '"');
    $out = fopen('php://output', 'wb');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, array_map(static fn($c) => $c[0], $cols), ';');
    acc_pc_export_each($pdo, $companyId, $filters, static function (array $row) use ($out, $cols): void {
      $line = [];
      foreach ($cols as $key => $c) $line[] = acc_pc_fmt($row[$key] ?? '', $c[2]);
      fputcsv($out, $line, ';');
    });
    fclose($out);
  }
}

if (!function_exists('acc_pc_xlsx_col')) {
  function acc_pc_xlsx_col(int $i): string {
    $s = '';
    for ($n = $i + 1; $n > 0; $n = intdiv($n - 1, 26)) $s = chr(65 + (($n - 1) % 26)) . $s;
    return $s;
  }
}

if (!function_exists('acc_pc_export_xlsx')) {
  /**
   * Envia a planilha Excel (.xlsx montado à mão: aba "Produtos", cabeçalho em negrito, congelado e com filtro).
   * Códigos (NCM, CST, cClassTrib…) vão como texto para manter os zeros à esquerda; percentuais e estoque como número.
   */
  function acc_pc_export_xlsx(PDO $pdo, int $companyId, array $filters, string $fileName): void {
    if (!class_exists('ZipArchive')) throw new RuntimeException('O servidor não tem a extensão ZipArchive (php-zip). Exporte em CSV.');
    $cols = acc_pc_columns($pdo);
    $keys = array_keys($cols);
    $x = static fn(string $v): string => htmlspecialchars(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $v) ?? '', ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $tmpDir = sys_get_temp_dir();
    $sheetPath = tempnam($tmpDir, 'accpc');
    $zipPath = tempnam($tmpDir, 'accpz');
    if ($sheetPath === false || $zipPath === false) throw new RuntimeException('Não foi possível preparar a planilha.');
    try {
      $fh = fopen($sheetPath, 'wb');
      $lastCol = acc_pc_xlsx_col(count($keys) - 1);
      $widths = ['produto' => 46, 'ean' => 16, 'tributacao' => 24, 'is_rate_specific' => 22, 'cfop_fora' => 18, 'ibs_cbs_mode' => 17];
      fwrite($fh, '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews><cols>');
      foreach ($keys as $i => $k) fwrite($fh, '<col min="' . ($i + 1) . '" max="' . ($i + 1) . '" width="' . ($widths[$k] ?? 13) . '" customWidth="1"/>');
      fwrite($fh, '</cols><sheetData><row r="1">');
      foreach ($keys as $i => $k) fwrite($fh, '<c r="' . acc_pc_xlsx_col($i) . '1" t="inlineStr" s="1"><is><t>' . $x($cols[$k][0]) . '</t></is></c>');
      fwrite($fh, '</row>');
      $r = 1;
      acc_pc_export_each($pdo, $companyId, $filters, static function (array $row) use ($fh, $cols, $keys, $x, &$r): void {
        $r++;
        $buf = '<row r="' . $r . '">';
        foreach ($keys as $i => $k) {
          $ref = acc_pc_xlsx_col($i) . $r;
          $v = $row[$k] ?? '';
          $type = $cols[$k][2];
          if ($type === 'num' || $type === 'rate') {
            $buf .= '<c r="' . $ref . '"' . ($type === 'rate' ? ' s="2"' : '') . '><v>' . (0 + round((float)$v, 4)) . '</v></c>';
          } elseif ((string)$v !== '') {
            $buf .= '<c r="' . $ref . '" t="inlineStr"><is><t>' . $x((string)$v) . '</t></is></c>';
          }
        }
        fwrite($fh, $buf . '</row>');
      });
      fwrite($fh, '</sheetData><autoFilter ref="A1:' . $lastCol . max(1, $r) . '"/></worksheet>');
      fclose($fh);

      $zip = new ZipArchive();
      if ($zip->open($zipPath, ZipArchive::OVERWRITE) !== true) throw new RuntimeException('Não foi possível montar a planilha.');
      $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
        . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
        . '</Types>');
      $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
        . '</Relationships>');
      $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<sheets><sheet name="Produtos" sheetId="1" r:id="rId1"/></sheets>'
        . '<definedNames><definedName name="_xlnm._FilterDatabase" localSheetId="0" hidden="1">Produtos!$A$1:$' . $lastCol . '$' . max(1, $r) . '</definedName></definedNames>'
        . '</workbook>');
      $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
        . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
        . '</Relationships>');
      $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<numFmts count="1"><numFmt numFmtId="164" formatCode="0.00##"/></numFmts>'
        . '<fonts count="2"><font><sz val="10"/><name val="Arial"/></font><font><b/><sz val="10"/><name val="Arial"/></font></fonts>'
        . '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FFDCE6F5"/><bgColor indexed="64"/></patternFill></fill></fills>'
        . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellXfs count="3"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/><xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/></cellXfs>'
        . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
        . '</styleSheet>');
      $zip->addFile($sheetPath, 'xl/worksheets/sheet1.xml');
      $zip->close();
      header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
      header('Content-Disposition: attachment; filename="' . $fileName . '"');
      header('Content-Length: ' . (string)filesize($zipPath));
      readfile($zipPath);
    } finally {
      @unlink($sheetPath);
      @unlink($zipPath);
    }
  }
}

if (!function_exists('acc_pc_export_eauditor')) {
  /**
   * Planilha no modelo do e-Auditor (template_itens_eauditoria): aba "Template_Itens" com Código Prod,
   * Descrição, NCM (8 dígitos, só números) e EX (o Nexa não guarda o EX TIPI: sai em branco) + aba
   * "INSTRUÇÕES". Só produtos (serviço não tem NCM), com os filtros da tela. Código, NCM e EX como texto.
   */
  function acc_pc_export_eauditor(PDO $pdo, int $companyId, array $filters, string $fileName): void {
    if (!class_exists('ZipArchive')) throw new RuntimeException('O servidor não tem a extensão ZipArchive (php-zip).');
    if (acc_pc_product_cols($pdo)['service']) $filters['tipo'] = 'produtos';
    $x = static fn(string $v): string => htmlspecialchars(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $v) ?? '', ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $cell = static fn(string $ref, string $v, int $style): string => $v === '' ? '' : '<c r="' . $ref . '" t="inlineStr" s="' . $style . '"><is><t>' . $x($v) . '</t></is></c>';
    $sheetPath = tempnam(sys_get_temp_dir(), 'accea');
    $zipPath = tempnam(sys_get_temp_dir(), 'accez');
    if ($sheetPath === false || $zipPath === false) throw new RuntimeException('Não foi possível preparar a planilha.');
    try {
      $fh = fopen($sheetPath, 'wb');
      // Estilos: 0 normal · 1 cabeçalho · 2 texto (@).
      fwrite($fh, '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<sheetViews><sheetView workbookViewId="0" tabSelected="1"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
        . '<cols><col min="1" max="1" width="16" style="2" customWidth="1"/><col min="2" max="2" width="60" customWidth="1"/><col min="3" max="3" width="12" style="2" customWidth="1"/><col min="4" max="4" width="8" style="2" customWidth="1"/></cols>'
        . '<sheetData><row r="1">' . $cell('A1', 'Código Prod', 1) . $cell('B1', 'Descrição', 1) . $cell('C1', 'NCM', 1) . $cell('D1', 'EX', 1) . '</row>');
      $r = 1;
      acc_pc_export_each($pdo, $companyId, $filters, static function (array $row) use ($fh, $cell, &$r): void {
        $r++;
        $ncm = preg_replace('/\D+/', '', (string)($row['ncm'] ?? '')) ?? '';
        $nome = trim(preg_replace('/\s+/u', ' ', (string)($row['produto'] ?? '')) ?? '');
        fwrite($fh, '<row r="' . $r . '">' . $cell('A' . $r, (string)($row['codigo'] ?? ''), 2) . $cell('B' . $r, $nome, 0) . $cell('C' . $r, $ncm, 2) . '</row>');
      });
      fwrite($fh, '</sheetData></worksheet>');
      fclose($fh);
      $instr = ['Como usar este template:', '1) Um item por linha (Código Prod e Descrição).', '2) NCM com exatamente 8 dígitos (ex.: 30049099).', '3) EX (se houver) até 3 dígitos; senão, deixe em branco.', '4) Sem pontos/traços/espaços em NCM e EX.', '5) Mantenha a linha de cabeçalho.'];
      $sheet2 = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><cols><col min="1" max="1" width="70" customWidth="1"/></cols><sheetData>';
      foreach ($instr as $i => $t) $sheet2 .= '<row r="' . ($i + 1) . '">' . $cell('A' . ($i + 1), $t, $i === 0 ? 1 : 0) . '</row>';
      $sheet2 .= '</sheetData></worksheet>';

      $zip = new ZipArchive();
      if ($zip->open($zipPath, ZipArchive::OVERWRITE) !== true) throw new RuntimeException('Não foi possível montar a planilha.');
      $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
        . '<Override PartName="/xl/worksheets/sheet2.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
        . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
        . '</Types>');
      $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
        . '</Relationships>');
      $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<sheets><sheet name="Template_Itens" sheetId="1" r:id="rId1"/><sheet name="INSTRUÇÕES" sheetId="2" r:id="rId2"/></sheets></workbook>');
      $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
        . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet2.xml"/>'
        . '<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
        . '</Relationships>');
      $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
        . '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
        . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellXfs count="3"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/><xf numFmtId="49" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/></cellXfs>'
        . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
        . '</styleSheet>');
      $zip->addFile($sheetPath, 'xl/worksheets/sheet1.xml');
      $zip->addFromString('xl/worksheets/sheet2.xml', $sheet2);
      $zip->close();
      header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
      header('Content-Disposition: attachment; filename="' . $fileName . '"');
      header('Content-Length: ' . (string)filesize($zipPath));
      readfile($zipPath);
    } finally {
      @unlink($sheetPath);
      @unlink($zipPath);
    }
  }
}

/* ------------------------------------------------------------------ */
/* Importação da tributação ajustada                                    */
/* ------------------------------------------------------------------ */

if (!function_exists('acc_pc_header_key')) {
  function acc_pc_header_key(string $h): string {
    $h = preg_replace('/^\xEF\xBB\xBF/', '', trim($h)) ?? $h;
    $t = function_exists('iconv') ? @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $h) : false;
    if (!is_string($t) || $t === '') {
      $t = strtr($h, ['á'=>'a','à'=>'a','ã'=>'a','â'=>'a','é'=>'e','ê'=>'e','í'=>'i','ó'=>'o','ô'=>'o','õ'=>'o','ú'=>'u','ç'=>'c','Á'=>'A','À'=>'A','Ã'=>'A','Â'=>'A','É'=>'E','Ê'=>'E','Í'=>'I','Ó'=>'O','Ô'=>'O','Õ'=>'O','Ú'=>'U','Ç'=>'C']);
    }
    return trim(preg_replace('/[^A-Z0-9]+/', '_', strtoupper($t)) ?? '', '_');
  }
}

if (!function_exists('acc_pc_header_map')) {
  /** Cabeçalho normalizado => chave da coluna (rótulos da exportação + nomes comuns de outros sistemas). */
  function acc_pc_header_map(PDO $pdo): array {
    $map = [];
    foreach (acc_pc_columns($pdo) as $key => $c) $map[acc_pc_header_key($c[0])] = $key;
    $extra = [
      'id' => ['ID_PRODUTO', 'ID_INTERNO', 'ID_NEXA'],
      'codigo' => ['COD', 'COD_PRODUTO', 'CODIGO_PRODUTO', 'CODIGO_INTERNO', 'COD_INTERNO', 'CODIGO_PROD', 'COD_PROD', 'CODIGO_DO_PRODUTO', 'COD_ITEM', 'CODIGO_ITEM'],
      'ean' => ['EAN', 'GTIN', 'COD_BARRAS', 'CODIGO_BARRAS', 'CODIGO_EAN', 'EAN_GTIN'],
      'produto' => ['DESCRICAO', 'DESCRICAO_PRODUTO', 'NOME', 'NOME_PRODUTO', 'DESCRICAO_DO_PRODUTO', 'DESCRICAO_ITEM'],
      'cfop' => ['CFOP_DENTRO_DO_ESTADO', 'CFOP_ESTADUAL', 'CFOP_SAIDA', 'CFOP_VENDA'],
      'cfop_fora' => ['CFOP_INTERESTADUAL', 'CFOP_FORA_ESTADO', 'CFOP_SAIDA_INTERESTADUAL'],
      'pis_cst' => ['PIS_CST', 'CST_DO_PIS', 'CST_PIS_SAIDA'],
      'cofins_cst' => ['COFINS_CST', 'CST_DA_COFINS', 'CST_DO_COFINS', 'CST_COFINS_SAIDA'],
      'icms_cst' => ['ICMS_CST', 'CST_DO_ICMS', 'CST_ICMS_SAIDA'],
      'icms_csosn' => ['CSOSN_ICMS', 'ICMS_CSOSN'],
      'ibs_cbs_cst' => ['CST_IBSCBS', 'CST_IBS_E_CBS', 'IBS_CBS_CST'],
      'ibs_cbs_class' => ['CCLASSTRIB_IBS_CBS', 'CCLASSTRIB_IBSCBS', 'CLASSTRIB', 'C_CLASS_TRIB', 'CLASSIFICACAO_TRIBUTARIA'],
      'cbs_rate' => ['ALIQUOTA_CBS', 'PERC_CBS', 'P_CBS', 'PCBS'],
      'ibs_uf_rate' => ['IBS_UF', 'IBS_ESTADUAL', 'ALIQUOTA_IBS', 'ALIQUOTA_IBS_UF', 'PERC_IBS', 'P_IBS_UF', 'PIBSUF'],
      'ibs_mun_rate' => ['IBS_MUNICIPIO', 'IBS_MUN', 'IBS_MUNICIPAL', 'MUNICIPIO', 'ALIQUOTA_IBS_MUN', 'P_IBS_MUN', 'PIBSMUN'],
      'ibs_cbs_mode' => ['MODO_IBS_CBS', 'MODO_ALIQUOTAS_IBS_CBS'],
      'is_class' => ['CCLASSTRIB_IS', 'CCLASSTRIBIS'],
      'is_cst' => ['CST_IS', 'CSTIS'],
      'is_rate' => ['AD_VALOREM', 'ALIQUOTA_AD_VALOREM', 'PIS_AD_VALOREM', 'P_IS'],
      'is_rate_specific' => ['AD_REM', 'AD_REM_R_POR_UNIDADE', 'ALIQUOTA_AD_REM', 'P_IS_ESPEC'],
      'is_unit' => ['UNIDADE_IS', 'U_TRIB_IS'],
    ];
    $cols = acc_pc_columns($pdo);
    foreach ($extra as $key => $aliases) {
      if (!isset($cols[$key])) continue;
      foreach ($aliases as $a) if (!isset($map[$a])) $map[$a] = $key;
    }
    return $map;
  }
}

if (!function_exists('acc_pc_normalize_value')) {
  /**
   * Valor do arquivo → valor gravável. Devolve [valor, erro]. Excel costuma tirar os zeros à esquerda
   * (NCM 01012100 vira 1012100): códigos são completados com zeros até o tamanho certo.
   */
  function acc_pc_normalize_value(string $field, string $type, string $raw): array {
    $raw = trim($raw);
    if ($type === 'rate') {
      if ($raw === '') return ['0', ''];
      $n = acc_pc_decimal($raw);
      $max = in_array($field, ['is_rate', 'is_rate_specific'], true) ? 999.9999 : 100.0;
      if ($n === null || $n < 0 || $n > $max) return ['', 'valor inválido em ' . $field . ' (' . $raw . ')'];
      return [rtrim(rtrim(number_format(round($n, 4), 4, '.', ''), '0'), '.') ?: '0', ''];
    }
    if ($type === 'mode') {
      $m = acc_pc_header_key($raw);
      $map = ['AUTO' => 'AUTO', 'AUTOMATICA' => 'AUTO', 'AUTOMATICO' => 'AUTO', 'MANUAL' => 'MANUAL', 'DESATIVADO' => 'DESATIVADO', 'DESATIVADA' => 'DESATIVADO', 'DESLIGADO' => 'DESATIVADO'];
      return isset($map[$m]) ? [$map[$m], ''] : ['', 'alíquotas IBS/CBS deve ser AUTO, MANUAL ou DESATIVADO (' . $raw . ')'];
    }
    if ($type === 'unit') {
      $u = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $raw) ?? '');
      return strlen($u) <= 6 ? [$u, ''] : ['', 'unidade do IS com mais de 6 letras (' . $raw . ')'];
    }
    // Códigos: só dígitos (aceita "0101.21.00", "1.102", "060").
    if ($raw === '') return ['', ''];
    if (preg_match('/^\d+(?:[.,]0+)?$/', $raw) && preg_match('/[.,]0+$/', $raw) && !in_array($field, ['ncm', 'cest', 'cfop', 'cfop_fora'], true)) {
      $raw = preg_replace('/[.,]0+$/', '', $raw) ?? $raw; // número do Excel "1.0"
    }
    $d = preg_replace('/\D+/', '', $raw) ?? '';
    if ($d === '') return ['', 'código inválido em ' . $field . ' (' . $raw . ')'];
    $len = ['ncm' => 8, 'cest' => 7, 'cfop' => 4, 'cfop_fora' => 4, 'pis_cst' => 2, 'cofins_cst' => 2, 'icms_cst' => 2, 'icms_csosn' => 3, 'ibs_cbs_cst' => 3, 'ibs_cbs_class' => 6, 'is_class' => 6, 'is_cst' => 3][$field] ?? 0;
    if ($len <= 0) return [$d, ''];
    if ($field === 'icms_cst' && strlen($d) === 3) $d = substr($d, 1); // origem + CST (ex.: 060) → só o CST
    if (in_array($field, ['ncm', 'cest'], true)) {
      if (strlen($d) === $len - 1) $d = '0' . $d;
    } elseif (!in_array($field, ['cfop', 'cfop_fora'], true) && strlen($d) < $len) {
      $d = str_pad($d, $len, '0', STR_PAD_LEFT);
    }
    if (strlen($d) !== $len) return ['', 'código com tamanho errado em ' . $field . ' (' . $raw . ')'];
    if ($field === 'icms_csosn' && !in_array($d, ['101', '102', '103', '201', '202', '203', '300', '400', '500', '900'], true)) return ['', 'CSOSN inválido (' . $raw . ')'];
    if (in_array($field, ['cfop', 'cfop_fora'], true) && !preg_match('/^[1-7]/', $d)) return ['', 'CFOP inválido (' . $raw . ')'];
    return [$d, ''];
  }
}

if (!function_exists('acc_pc_current')) {
  /** Tributação atual (chaves de acc_pc_fields) dos produtos informados; sem registro = padrão do Nexa. */
  function acc_pc_current(PDO $pdo, int $companyId, array $productIds): array {
    $productIds = array_values(array_unique(array_filter(array_map('intval', $productIds), static fn($v) => $v > 0)));
    if (!$productIds) return [];
    $fields = acc_pc_fields($pdo);
    $def = acc_pc_defaults();
    $out = [];
    foreach (array_chunk($productIds, 800) as $chunk) {
      $ph = implode(',', array_fill(0, count($chunk), '?'));
      $sel = ['ft.id AS ft_id'];
      foreach ($fields as $key => $f) $sel[] = 'ft.`' . $f[0] . '` AS `' . $key . '`';
      $st = $pdo->prepare('SELECT p.id AS pid, ' . implode(', ', $sel) . ' FROM produtos p LEFT JOIN fiscal_product_tax ft ON ft.company_id = p.company_id AND ft.product_id = p.id WHERE p.company_id = ? AND p.id IN (' . $ph . ')');
      $st->execute(array_merge([$companyId], $chunk));
      foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
        $vals = ['_exists' => $r['ft_id'] !== null];
        foreach ($fields as $key => $f) {
          $v = $r['ft_id'] === null ? (string)($def[$key] ?? '') : (string)($r[$key] ?? '');
          if ($f[1] === 'rate') $v = rtrim(rtrim(number_format(round((float)$v, 4), 4, '.', ''), '0'), '.') ?: '0';
          if ($f[1] === 'mode') $v = in_array(strtoupper($v), ['AUTO', 'MANUAL', 'DESATIVADO'], true) ? strtoupper($v) : 'AUTO';
          $vals[$key] = $v;
        }
        $out[(int)$r['pid']] = $vals;
      }
    }
    return $out;
  }
}

if (!function_exists('acc_pc_diff')) {
  /**
   * Campos que mudam: [chave => [antes, depois]]. Aplica a mesma regra do cadastro do produto para o IS
   * (sem cClassTrib do IS = sem CST, alíquotas e unidade do IS).
   */
  function acc_pc_diff(PDO $pdo, array $current, array $values): array {
    $fields = acc_pc_fields($pdo);
    $new = $current;
    foreach ($values as $k => $v) if (isset($fields[$k])) $new[$k] = (string)$v;
    if (isset($fields['is_class']) && array_intersect(array_keys($values), ['is_class', 'is_cst', 'is_rate', 'is_rate_specific', 'is_unit'])) {
      if ($new['is_class'] === '') { $new['is_cst'] = ''; $new['is_rate'] = '0'; $new['is_rate_specific'] = '0'; $new['is_unit'] = ''; }
      elseif ($new['is_cst'] === '') $new['is_cst'] = substr($new['is_class'], 0, 3);
    }
    $diff = [];
    foreach ($fields as $k => $f) {
      $a = (string)($current[$k] ?? '');
      $b = (string)($new[$k] ?? '');
      $same = $f[1] === 'rate' ? abs((float)$a - (float)$b) < 0.00005 : $a === $b;
      if (!$same) $diff[$k] = [$a, $b];
    }
    return $diff;
  }
}

if (!function_exists('acc_pc_storage_dir')) {
  function acc_pc_storage_dir(int $companyId): string {
    $root = dirname(__DIR__) . '/storage/contador_tributacao';
    if (!is_dir($root) && !@mkdir($root, 0775, true) && !is_dir($root)) throw new RuntimeException('Não foi possível criar a pasta segura das importações.');
    if (!is_file($root . '/.htaccess')) @file_put_contents($root . '/.htaccess', "Require all denied\nDeny from all\n");
    $dir = $root . '/empresa_' . $companyId;
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) throw new RuntimeException('Não foi possível criar a pasta da empresa para a importação.');
    return $dir;
  }
}

if (!function_exists('acc_pc_cleanup')) {
  /** Apaga os arquivos de importações com mais de 3 dias (o histórico no banco fica). */
  function acc_pc_cleanup(int $companyId): void {
    try {
      $dir = acc_pc_storage_dir($companyId);
      foreach ((array)glob($dir . '/*', GLOB_ONLYDIR) as $d) {
        if (!is_string($d) || @filemtime($d) > time() - 3 * 86400) continue;
        foreach ((array)glob($d . '/*') as $f) if (is_string($f) && is_file($f)) @unlink($f);
        @rmdir($d);
      }
    } catch (Throwable $e) {}
  }
}

if (!function_exists('acc_pc_matrix')) {
  /** Lê CSV/XLSX como matriz de linhas (leitores da importação de produtos). */
  function acc_pc_matrix(string $path, string $ext): array {
    require_once __DIR__ . '/product_import_module.php';
    if (!function_exists('product_import_excel_matrix')) throw new RuntimeException('Leitor de planilhas indisponível.');
    $m = product_import_excel_matrix($path, $ext);
    return (array)($m['rows'] ?? []);
  }
}

if (!function_exists('acc_pc_import_upload')) {
  /**
   * Recebe o arquivo, confere tudo (produto achado, códigos válidos, o que muda) e grava o trabalho
   * como CONFERIDO, com as linhas em partes de 150 (uma parte = um lote da importação).
   */
  function acc_pc_import_upload(PDO $pdo, int $companyId, int $accountantId, array $file, bool $clearEmpty, string $mode = ''): array {
    $mode = $mode === 'eauditor' ? 'eauditor' : '';
    if (!acc_pc_import_ready($pdo)) throw new RuntimeException('A importação precisa da atualização do banco "Central do Contador - Produtos v1". Peça ao administrador do sistema para aplicá-la.');
    $error = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($error !== UPLOAD_ERR_OK) throw new RuntimeException($error === UPLOAD_ERR_NO_FILE ? 'Escolha o arquivo para importar.' : 'O envio do arquivo falhou (código ' . $error . ').');
    $size = (int)($file['size'] ?? 0);
    if ($size <= 0) throw new RuntimeException('O arquivo está vazio.');
    if ($size > 20 * 1024 * 1024) throw new RuntimeException('O arquivo passa de 20 MB.');
    $original = mb_substr(trim((string)($file['name'] ?? 'arquivo')), 0, 200);
    $ext = strtolower(pathinfo($original, PATHINFO_EXTENSION));
    if (!in_array($ext, ['csv', 'xlsx', 'xlsm', 'txt'], true)) throw new RuntimeException('Envie o arquivo em CSV ou Excel (.xlsx). Arquivo .xls antigo: salve como .xlsx.');
    if ($ext === 'txt') $ext = 'csv';
    acc_pc_cleanup($companyId);
    $token = bin2hex(random_bytes(24));
    $dir = acc_pc_storage_dir($companyId) . '/' . $token;
    if (!@mkdir($dir, 0775, true) && !is_dir($dir)) throw new RuntimeException('Não foi possível guardar o arquivo.');
    $stored = $dir . '/arquivo.' . $ext;
    $tmp = (string)($file['tmp_name'] ?? '');
    $moved = is_uploaded_file($tmp) ? @move_uploaded_file($tmp, $stored) : (PHP_SAPI === 'cli' && @copy($tmp, $stored));
    if (!$moved) throw new RuntimeException('Não foi possível guardar o arquivo enviado.');

    $rows = acc_pc_matrix($stored, $ext);
    $headerMap = acc_pc_header_map($pdo);
    $fields = acc_pc_fields($pdo);
    // Linha do cabeçalho: a primeira (até a 10ª) que tem ID ou Código.
    $headerRow = -1; $colMap = [];
    foreach (array_slice($rows, 0, 10, true) as $i => $r) {
      $map = [];
      foreach ($r as $ci => $h) {
        $k = $headerMap[acc_pc_header_key((string)$h)] ?? null;
        if ($k !== null && !in_array($k, $map, true)) $map[$ci] = $k;
      }
      // Arquivo do e-Auditor: uma coluna de NCM sugerido/correto vale mais que a NCM original.
      if ($mode === 'eauditor') {
        foreach ($r as $ci => $h) {
          if (preg_match('/^(NCM_(SUGERID[OA]|CORRET[OA]|CORRIGID[OA]|ESPERAD[OA]|NOV[OA]|E_?AUDITORIA|RECOMENDAD[OA])|NOVO_NCM|NCM_CLASSIFICAD[OA])$/', acc_pc_header_key((string)$h))) {
            $old = array_search('ncm', $map, true);
            if ($old !== false) unset($map[$old]);
            $map[$ci] = 'ncm';
            break;
          }
        }
      }
      if (in_array('id', $map, true) || in_array('codigo', $map, true) || in_array('ean', $map, true)) { $headerRow = (int)$i; $colMap = $map; break; }
    }
    if ($headerRow < 0) throw new RuntimeException($mode === 'eauditor'
      ? 'Não achei o cabeçalho da planilha do e-Auditor. A primeira linha precisa ter a coluna "Código Prod" (use a planilha exportada em "Exportar e-Auditor").'
      : 'Não achei o cabeçalho no arquivo. A primeira linha precisa ter a coluna "ID" ou "Código" (use o arquivo exportado nesta tela).');
    $importCols = array_values(array_filter($colMap, static fn($k) => isset($fields[$k])));
    if (!$importCols) throw new RuntimeException('O arquivo não tem nenhuma coluna de tributação que possa ser importada (NCM, CEST, CFOP, CST…).');
    $ignoredCols = [];
    foreach (($rows[$headerRow] ?? []) as $ci => $h) {
      if (trim((string)$h) === '') continue;
      if (isset($colMap[$ci]) && in_array($colMap[$ci], ['id', 'codigo', 'ean'], true)) continue; // usadas para achar o produto
      if (!isset($colMap[$ci]) || !isset($fields[$colMap[$ci]])) $ignoredCols[] = trim((string)$h);
    }

    // Produtos da empresa: por id, por código (número do cadastro) e por código de barras (só se único).
    $cols = acc_pc_columns($pdo);
    $st = $pdo->prepare('SELECT p.id, ' . $cols['codigo'][1] . ' AS codigo, ' . $cols['ean'][1] . ' AS ean, COALESCE(p.nome,\'\') AS nome FROM produtos p WHERE p.company_id = ?');
    $st->execute([$companyId]);
    $byId = []; $byCode = []; $byEan = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $p) {
      $id = (int)$p['id'];
      $byId[$id] = ['codigo' => (string)$p['codigo'], 'nome' => (string)$p['nome']];
      $byCode[(string)$p['codigo']] = $id;
      $ean = trim((string)$p['ean']);
      if ($ean !== '') $byEan[$ean] = isset($byEan[$ean]) ? 0 : $id;
    }
    $parsed = [];
    $seen = [];
    $summary = ['total' => 0, 'found' => 0, 'not_found' => 0, 'errors' => 0, 'changes' => 0, 'unchanged' => 0, 'by_field' => [], 'samples' => [], 'error_list' => [], 'columns' => [], 'ignored' => array_slice($ignoredCols, 0, 30), 'mode' => $mode];
    foreach ($importCols as $k) $summary['columns'][] = $fields[$k][2];
    $dataRows = array_slice($rows, $headerRow + 1, null, true);
    if (count($dataRows) > 100000) throw new RuntimeException('O arquivo passa de 100.000 linhas. Divida em partes.');
    foreach ($dataRows as $i => $r) {
      $line = (int)$i + 1;
      $get = static function (string $key) use ($colMap, $r): ?string {
        $ci = array_search($key, $colMap, true);
        return $ci === false ? null : trim((string)($r[$ci] ?? ''));
      };
      $nonEmpty = false;
      foreach ($r as $v) if (trim((string)$v) !== '') { $nonEmpty = true; break; }
      if (!$nonEmpty) continue;
      $summary['total']++;
      $err = '';
      $pid = 0;
      $idRaw = $get('id'); $codeRaw = $get('codigo'); $eanRaw = $get('ean');
      $idD = $idRaw !== null ? (preg_replace('/\D+/', '', preg_replace('/[.,]0+$/', '', $idRaw) ?? '') ?? '') : '';
      $codeD = $codeRaw !== null ? (preg_replace('/\D+/', '', preg_replace('/[.,]0+$/', '', $codeRaw) ?? '') ?? '') : '';
      if ($idD !== '') {
        $pid = isset($byId[(int)$idD]) ? (int)$idD : 0;
        if ($pid > 0 && $codeD !== '' && $byId[$pid]['codigo'] !== $codeD) { $err = 'ID ' . $idD . ' e Código ' . $codeD . ' não são do mesmo produto'; $pid = 0; }
        elseif ($pid === 0) $err = 'produto ID ' . $idD . ' não encontrado';
      } elseif ($codeD !== '') {
        $pid = $byCode[$codeD] ?? 0;
        if ($pid === 0) $err = 'produto código ' . $codeD . ' não encontrado';
      } elseif ($eanRaw !== null && trim($eanRaw) !== '') {
        $pid = (int)($byEan[trim($eanRaw)] ?? 0);
        if ($pid === 0) $err = isset($byEan[trim($eanRaw)]) ? 'código de barras ' . $eanRaw . ' está em mais de um produto' : 'código de barras ' . $eanRaw . ' não encontrado';
      } else {
        $err = 'linha sem ID, Código ou código de barras';
      }
      if ($err === '' && isset($seen[$pid])) $err = 'produto repetido no arquivo (já está na linha ' . $seen[$pid] . ')';
      $values = [];
      if ($err === '') {
        $seen[$pid] = $line;
        $bad = [];
        foreach ($importCols as $k) {
          $raw = $get($k);
          if ($raw === null) continue;
          if ($raw === '' && !$clearEmpty) continue;
          if ($raw === '' && $fields[$k][1] === 'mode') continue;
          [$v, $e] = acc_pc_normalize_value($k, $fields[$k][1], $raw);
          if ($e !== '') { $bad[] = $e; continue; }
          $values[$k] = $v;
        }
        if ($bad) $err = implode('; ', array_slice($bad, 0, 4));
      }
      if ($err !== '') {
        if (str_contains($err, 'não encontrado') || str_contains($err, 'mais de um')) $summary['not_found']++; else $summary['errors']++;
        if (count($summary['error_list']) < 40) $summary['error_list'][] = ['linha' => $line, 'msg' => $err];
        $parsed[] = ['l' => $line, 'p' => 0, 'e' => $err, 'v' => []];
        continue;
      }
      $summary['found']++;
      $parsed[] = ['l' => $line, 'p' => $pid, 'e' => '', 'v' => $values];
    }
    if ($summary['total'] === 0) throw new RuntimeException('O arquivo não tem linhas de produtos depois do cabeçalho.');

    // Conferência: o que muda em relação ao cadastro atual.
    foreach (array_chunk(array_keys(array_filter($parsed, static fn($x) => $x['p'] > 0)), 800) as $idxChunk) {
      $current = acc_pc_current($pdo, $companyId, array_map(static fn($ix) => $parsed[$ix]['p'], $idxChunk));
      foreach ($idxChunk as $ix) {
        $row = $parsed[$ix];
        $cur = $current[$row['p']] ?? null;
        if ($cur === null) continue;
        $diff = acc_pc_diff($pdo, $cur, $row['v']);
        if (!$diff) { $summary['unchanged']++; continue; }
        $summary['changes']++;
        foreach ($diff as $k => [$a, $b]) {
          $label = $fields[$k][2];
          $summary['by_field'][$label] = ($summary['by_field'][$label] ?? 0) + 1;
          if ($fields[$k][1] === 'rate') { $a = acc_pc_fmt($a, 'rate'); $b = acc_pc_fmt($b, 'rate'); }
          if (count($summary['samples']) < 40) $summary['samples'][] = ['codigo' => $byId[$row['p']]['codigo'] ?? '', 'produto' => mb_substr($byId[$row['p']]['nome'] ?? '', 0, 60), 'campo' => $label, 'de' => $a, 'para' => $b];
        }
      }
    }
    arsort($summary['by_field']);

    // Linhas em partes de 150 (uma parte = um lote).
    foreach (array_chunk($parsed, 150) as $n => $part) {
      if (@file_put_contents($dir . '/lote_' . str_pad((string)$n, 5, '0', STR_PAD_LEFT) . '.json', json_encode($part, JSON_UNESCAPED_UNICODE)) === false) throw new RuntimeException('Não foi possível preparar os lotes da importação.');
    }
    $pdo->prepare("INSERT INTO accounting_tax_import_jobs (company_id,accountant_id,token,original_name,stored_path,clear_empty,columns_json,summary_json,rows_total,status,created_at) VALUES (?,?,?,?,?,?,?,?,?,'CONFERIDO',NOW())")
      ->execute([$companyId, $accountantId, $token, mb_substr(($mode === 'eauditor' ? 'e-Auditor: ' : '') . $original, 0, 200), $dir, $clearEmpty ? 1 : 0, json_encode($importCols), json_encode($summary, JSON_UNESCAPED_UNICODE), count($parsed)]);
    return ['token' => $token, 'name' => $original, 'rows_total' => count($parsed), 'summary' => $summary];
  }
}

if (!function_exists('acc_pc_job')) {
  function acc_pc_job(PDO $pdo, int $companyId, string $token, bool $forUpdate = false): ?array {
    if (!preg_match('/^[a-f0-9]{48}$/', $token)) return null;
    $st = $pdo->prepare('SELECT * FROM accounting_tax_import_jobs WHERE company_id = ? AND token = ? LIMIT 1' . ($forUpdate ? ' FOR UPDATE' : ''));
    $st->execute([$companyId, $token]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
  }
}

if (!function_exists('acc_pc_apply')) {
  /** Grava os campos alterados de um produto (UPDATE, ou INSERT com o padrão do Nexa) e o histórico. */
  function acc_pc_apply(PDO $pdo, int $companyId, int $accountantId, int $jobId, int $productId, array $current, array $diff): void {
    $fields = acc_pc_fields($pdo);
    $set = [];
    foreach ($diff as $k => [, $b]) $set[$fields[$k][0]] = $fields[$k][1] === 'rate' ? (float)$b : $b;
    if (isset($diff['ibs_cbs_class']) && acc_pc_has_column($pdo, 'fiscal_product_tax', 'ibs_cbs_classification_name')) {
      $name = '';
      if ($diff['ibs_cbs_class'][1] !== '' && function_exists('fiscal_ibs_cbs_classification_direct')) {
        $cls = fiscal_ibs_cbs_classification_direct($pdo, $companyId, $diff['ibs_cbs_class'][1]);
        $name = mb_substr(trim((string)($cls['description'] ?? '')), 0, 180);
      }
      $set['ibs_cbs_classification_name'] = $name;
    }
    if (!empty($current['_exists'])) {
      $sql = [];
      foreach (array_keys($set) as $c) $sql[] = '`' . $c . '` = ?';
      $pdo->prepare('UPDATE fiscal_product_tax SET ' . implode(', ', $sql) . ', updated_at = NOW() WHERE company_id = ? AND product_id = ?')
        ->execute(array_merge(array_values($set), [$companyId, $productId]));
    } else {
      // Produto sem tributação gravada: nasce com o mesmo padrão que o Nexa já usava + o que mudou.
      $row = function_exists('fiscal_blank_product_tax') ? fiscal_blank_product_tax() : [];
      $row['tax_profile_id'] = null;
      $isService = false;
      if (acc_pc_has_column($pdo, 'produtos', 'is_service')) {
        $st = $pdo->prepare('SELECT COALESCE(is_service,0) FROM produtos WHERE company_id = ? AND id = ?');
        $st->execute([$companyId, $productId]);
        $isService = (int)$st->fetchColumn() === 1;
      }
      $row['item_type'] = $isService ? 'SERVICE' : 'PRODUCT';
      foreach ($set as $c => $v) $row[$c] = $v;
      $ins = ['company_id' => $companyId, 'product_id' => $productId];
      foreach ($row as $c => $v) {
        if (!is_string($c) || !preg_match('/^[a-z0-9_]+$/', $c) || !acc_pc_has_column($pdo, 'fiscal_product_tax', $c)) continue;
        $ins[$c] = $v;
      }
      $pdo->prepare('INSERT INTO fiscal_product_tax (`' . implode('`,`', array_keys($ins)) . '`, created_at, updated_at) VALUES (' . implode(',', array_fill(0, count($ins), '?')) . ', NOW(), NOW())')
        ->execute(array_values($ins));
    }
    $log = $pdo->prepare('INSERT INTO accounting_tax_import_changes (company_id,job_id,accountant_id,product_id,field_name,old_value,new_value,created_at) VALUES (?,?,?,?,?,?,?,NOW())');
    foreach ($diff as $k => [$a, $b]) $log->execute([$companyId, $jobId, $accountantId, $productId, $fields[$k][0], mb_substr($a, 0, 120), mb_substr($b, 0, 120)]);
  }
}

if (!function_exists('acc_pc_import_batch')) {
  /**
   * Grava um lote (150 linhas). Idempotente: o lote só roda se o andamento estiver exatamente no início dele
   * (repetir a mesma chamada depois de uma queda de conexão não grava de novo).
   */
  function acc_pc_import_batch(PDO $pdo, int $companyId, int $accountantId, string $token, int $offset): array {
    if (!acc_pc_import_ready($pdo)) throw new RuntimeException('A importação precisa da atualização do banco "Central do Contador - Produtos v1".');
    $pdo->beginTransaction();
    try {
      $job = acc_pc_job($pdo, $companyId, $token, true);
      if (!$job) throw new RuntimeException('Importação não encontrada. Envie o arquivo de novo.');
      if ((int)$job['accountant_id'] !== $accountantId) throw new RuntimeException('Esta importação foi iniciada por outro usuário.');
      $total = (int)$job['rows_total'];
      $done = (int)$job['rows_done'];
      $errors = [];
      if ((string)$job['status'] !== 'CONCLUIDO' && $done === $offset && $done < $total) {
        $file = (string)$job['stored_path'] . '/lote_' . str_pad((string)intdiv($done, 150), 5, '0', STR_PAD_LEFT) . '.json';
        $root = realpath(acc_pc_storage_dir($companyId));
        $real = realpath($file);
        if ($root === false || $real === false || !str_starts_with($real, $root . DIRECTORY_SEPARATOR)) throw new RuntimeException('O arquivo desta importação não está mais disponível (passou de 3 dias). Envie de novo.');
        $part = json_decode((string)file_get_contents($real), true);
        if (!is_array($part)) throw new RuntimeException('Lote da importação ilegível. Envie o arquivo de novo.');
        $current = acc_pc_current($pdo, $companyId, array_map(static fn($x) => (int)($x['p'] ?? 0), $part));
        $changed = 0; $unchanged = 0; $skipped = 0; $fieldsChanged = 0;
        foreach ($part as $row) {
          $pid = (int)($row['p'] ?? 0);
          if ($pid <= 0 || ($row['e'] ?? '') !== '' || !isset($current[$pid])) { $skipped++; continue; }
          $diff = acc_pc_diff($pdo, $current[$pid], (array)($row['v'] ?? []));
          if (!$diff) { $unchanged++; continue; }
          $pdo->exec('SAVEPOINT acc_pc_row');
          try {
            acc_pc_apply($pdo, $companyId, $accountantId, (int)$job['id'], $pid, $current[$pid], $diff);
            $pdo->exec('RELEASE SAVEPOINT acc_pc_row');
            $changed++; $fieldsChanged += count($diff);
          } catch (Throwable $e) {
            $pdo->exec('ROLLBACK TO SAVEPOINT acc_pc_row');
            $skipped++;
            if (count($errors) < 20) $errors[] = ['linha' => (int)($row['l'] ?? 0), 'msg' => 'não gravado: ' . mb_substr($e->getMessage(), 0, 160)];
          }
        }
        $done = min($total, $done + count($part));
        $finished = $done >= $total;
        $pdo->prepare('UPDATE accounting_tax_import_jobs SET rows_done = ?, rows_changed = rows_changed + ?, rows_unchanged = rows_unchanged + ?, rows_skipped = rows_skipped + ?, fields_changed = fields_changed + ?, status = ?, started_at = COALESCE(started_at, NOW()), finished_at = ' . ($finished ? 'NOW()' : 'NULL') . ' WHERE id = ?')
          ->execute([$done, $changed, $unchanged, $skipped, $fieldsChanged, $finished ? 'CONCLUIDO' : 'IMPORTANDO', (int)$job['id']]);
      }
      $pdo->commit();
    } catch (Throwable $e) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      throw $e;
    }
    $job = acc_pc_job($pdo, $companyId, $token) ?? [];
    return [
      'done' => (string)($job['status'] ?? '') === 'CONCLUIDO',
      'next_offset' => (int)($job['rows_done'] ?? 0),
      'total' => (int)($job['rows_total'] ?? 0),
      'changed' => (int)($job['rows_changed'] ?? 0),
      'unchanged' => (int)($job['rows_unchanged'] ?? 0),
      'skipped' => (int)($job['rows_skipped'] ?? 0),
      'fields' => (int)($job['fields_changed'] ?? 0),
      'errors' => $errors,
    ];
  }
}

if (!function_exists('acc_pc_jobs')) {
  /** Últimas importações da empresa (histórico). */
  function acc_pc_jobs(PDO $pdo, int $companyId, int $limit = 10): array {
    if (!acc_pc_import_ready($pdo)) return [];
    $st = $pdo->prepare('SELECT j.*, a.name AS accountant_name FROM accounting_tax_import_jobs j LEFT JOIN accountants a ON a.id = j.accountant_id WHERE j.company_id = ? ORDER BY j.id DESC LIMIT ' . max(1, min(50, $limit)));
    $st->execute([$companyId]);
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
  }
}
