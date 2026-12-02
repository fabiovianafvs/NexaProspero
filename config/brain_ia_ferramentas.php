<?php
declare(strict_types=1);

/**
 * Nexa Brain com IA — ferramentas de consulta que a IA pode usar (funções bia_tool_*).
 *
 * Regras de segurança (valem para todas):
 *  - só LEITURA; nenhuma ferramenta grava nada;
 *  - a empresa vem sempre do servidor ($companyId), nunca da IA;
 *  - cada parâmetro é validado (datas AAAA-MM-DD, listas fixas de opções, números com limite);
 *  - o SQL é fixo, com parâmetros; nomes de colunas só de listas fixas;
 *  - cada ferramenta exige a mesma permissão da tela correspondente (bia_tools_for filtra).
 * Carregado pelo config/brain_ia.php.
 */

if (!function_exists('bia_has_col')) {
  function bia_has_col(PDO $pdo, string $table, string $column): bool {
    static $cache = [];
    $key = spl_object_id($pdo) . ':' . $table . '.' . $column;
    if (array_key_exists($key, $cache)) return $cache[$key];
    if (!preg_match('/^[a-z0-9_]+$/', $table . $column)) return $cache[$key] = false;
    try { $pdo->query('SELECT `' . $column . '` FROM `' . $table . '` WHERE 1=0'); return $cache[$key] = true; }
    catch (Throwable $e) { return $cache[$key] = false; }
  }
}

if (!function_exists('bia_rows')) {
  function bia_rows(PDO $pdo, string $sql, array $params = []): array {
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
  }
}

if (!function_exists('bia_date_param')) {
  /** Data AAAA-MM-DD válida ou o padrão. */
  function bia_date_param($v, string $default): string {
    $v = trim((string)$v);
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
      $d = DateTimeImmutable::createFromFormat('!Y-m-d', $v);
      if ($d && $d->format('Y-m-d') === $v) return $v;
    }
    return $default;
  }
}

if (!function_exists('bia_period_param')) {
  /** [início, fim] (fim inclusive) validados; no máximo 400 dias; padrão = mês atual até hoje. */
  function bia_period_param(array $in, string $defIni = '', string $defFim = ''): array {
    $ini = bia_date_param($in['data_inicial'] ?? '', $defIni !== '' ? $defIni : date('Y-m-01'));
    $fim = bia_date_param($in['data_final'] ?? '', $defFim !== '' ? $defFim : date('Y-m-d'));
    if ($ini > $fim) [$ini, $fim] = [$fim, $ini];
    $max = (new DateTimeImmutable($fim))->modify('-399 days')->format('Y-m-d');
    if ($ini < $max) $ini = $max;
    return [$ini, $fim];
  }
}

if (!function_exists('bia_enum_param')) {
  function bia_enum_param($v, array $options, string $default): string {
    $v = strtolower(trim((string)$v));
    return in_array($v, $options, true) ? $v : $default;
  }
}

if (!function_exists('bia_int_param')) {
  function bia_int_param($v, int $default, int $min, int $max): int {
    $n = is_numeric($v) ? (int)$v : $default;
    return max($min, min($max, $n));
  }
}

if (!function_exists('bia_money_round')) {
  function bia_money_round($v): float { return round((float)$v, 2); }
}

if (!function_exists('bia_tools_catalog')) {
  /**
   * Ferramentas oferecidas à IA: nome => [descrição, propriedades do input_schema, permissões (qualquer uma serve),
   * módulo do SaaS exigido ou ''].
   */
  function bia_tools_catalog(): array {
    $periodo = [
      'data_inicial' => ['type' => 'string', 'description' => 'Data inicial no formato AAAA-MM-DD.'],
      'data_final' => ['type' => 'string', 'description' => 'Data final no formato AAAA-MM-DD (inclusive).'],
    ];
    $limite = ['limite' => ['type' => 'integer', 'description' => 'Quantas linhas trazer (1 a 50).']];
    return [
      'resumo_geral' => [
        'Indicadores atuais da empresa: vendas de hoje, de ontem e do mês, pedidos, ticket médio, lucro bruto, CMV e margem de hoje, pedidos em andamento, valor do estoque e itens críticos, contas vencidas a receber e contas dos próximos 7 dias (estas duas só para quem tem acesso ao financeiro). Use primeiro para perguntas gerais.',
        [], ['brain'], '',
      ],
      'vendas' => [
        'Vendas finalizadas (pedidos com venda reconhecida) num período, com total, quantidade de pedidos, lucro bruto e margem, agrupadas como pedido. Serve para comparar períodos (chame duas vezes), ver por dia, mês, dia da semana, hora, vendedor, canal, categoria, produto, cliente ou forma de pagamento.',
        $periodo + [
          'agrupar_por' => ['type' => 'string', 'enum' => ['total', 'dia', 'mes', 'dia_semana', 'hora', 'vendedor', 'canal', 'categoria', 'produto', 'cliente', 'forma_pagamento']],
          'ordenar_por' => ['type' => 'string', 'enum' => ['valor', 'quantidade', 'lucro'], 'description' => 'Ordem das linhas (para vendedor, canal, categoria, produto, cliente e forma de pagamento).'],
        ] + $limite,
        ['brain'], '',
      ],
      'produtos' => [
        'Produtos do cadastro com estoque, preço e custo. Filtros: busca por nome/código/código de barras; estoque_baixo (no mínimo ou abaixo); sem_estoque (disponível zero ou menos); estoque_negativo; sem_giro (com estoque e sem venda há N dias); excesso (acima do máximo); sem_custo; maior_valor_estoque.',
        [
          'filtro' => ['type' => 'string', 'enum' => ['busca', 'estoque_baixo', 'sem_estoque', 'estoque_negativo', 'sem_giro', 'excesso', 'sem_custo', 'maior_valor_estoque']],
          'busca' => ['type' => 'string', 'description' => 'Texto para o filtro busca.'],
          'dias' => ['type' => 'integer', 'description' => 'Dias sem venda para o filtro sem_giro (padrão 60).'],
        ] + $limite,
        ['brain', 'produtos', 'relatorio_estoque'], '',
      ],
      'clientes' => [
        'Clientes pelas compras finalizadas: melhores (quem mais comprou no período), sem_comprar (compravam e não compram há N dias) e novos (primeira compra no período).',
        $periodo + [
          'tipo' => ['type' => 'string', 'enum' => ['melhores', 'sem_comprar', 'novos']],
          'dias' => ['type' => 'integer', 'description' => 'Para sem_comprar: dias sem compra (padrão 60).'],
        ] + $limite,
        ['brain'], '',
      ],
      'contas_receber' => [
        'Contas a receber: vencidas (em aberto com vencimento passado), a_vencer (em aberto no período de vencimento), recebidas (baixas no período). Agrupa por total, cliente, dia ou mês.',
        $periodo + [
          'situacao' => ['type' => 'string', 'enum' => ['vencidas', 'a_vencer', 'recebidas']],
          'agrupar_por' => ['type' => 'string', 'enum' => ['total', 'cliente', 'dia', 'mes']],
        ] + $limite,
        ['financeiro_receber'], '',
      ],
      'contas_pagar' => [
        'Contas a pagar: vencidas (em aberto com vencimento passado), a_vencer (em aberto no período de vencimento), pagas (baixas no período). Agrupa por total, fornecedor, dia ou mês.',
        $periodo + [
          'situacao' => ['type' => 'string', 'enum' => ['vencidas', 'a_vencer', 'pagas']],
          'agrupar_por' => ['type' => 'string', 'enum' => ['total', 'fornecedor', 'dia', 'mes']],
        ] + $limite,
        ['financeiro_pagar'], '',
      ],
      'financeiro_saldos' => [
        'Saldo atual de cada caixa/conta bancária e o movimento financeiro do período (entradas e saídas), agrupado por conta, plano de contas ou dia.',
        $periodo + ['agrupar_por' => ['type' => 'string', 'enum' => ['conta', 'plano_contas', 'dia']]] + $limite,
        ['financeiro_movimentos'], '',
      ],
      'caixa_do_dia' => [
        'Caixas (PDV) de um dia: aberturas e fechamentos por operador com diferenças, recebimentos por forma de pagamento, sangrias e suprimentos. Use para fechamento de caixa.',
        ['data' => ['type' => 'string', 'description' => 'Dia no formato AAAA-MM-DD (padrão hoje).']],
        ['gestao_caixa', 'relatorio_movimentos_caixa', 'financeiro_movimentos'], '',
      ],
      'alertas' => [
        'Alertas abertos da Central de Ações do Nexa Brain (o que precisa de atenção), com prioridade, descrição, ação recomendada e valores envolvidos.',
        $limite, ['brain'], '',
      ],
      'equipe_ponto' => [
        'Equipe hoje pelo Ponto Eletrônico (escalados, trabalhando, em intervalo, não chegaram) e o mês (horas extras, faltas, banco de horas).',
        [], ['ponto_painel'], 'ponto_eletronico',
      ],
      'tarefas_equipe' => [
        'Rotinas e Tarefas da equipe: atrasadas, sem responsável, rotinas de hoje feitas e o % no prazo do mês por pessoa.',
        [], ['tarefas_equipe'], 'rotinas_tarefas',
      ],
    ];
  }
}

if (!function_exists('bia_tools_for')) {
  /** Ferramentas liberadas para o usuário (permissão + módulo). Devolve [nome => definição para a API]. */
  function bia_tools_for(PDO $pdo, int $companyId, array $ctx): array {
    $out = [];
    foreach (bia_tools_catalog() as $name => [$desc, $props, $perms, $module]) {
      if ($module !== '' && !bia_company_module($pdo, $companyId, $module)) continue;
      $ok = false;
      foreach ($perms as $p) if (bia_can($pdo, $companyId, $ctx, $p)) { $ok = true; break; }
      if (!$ok) continue;
      $schema = ['type' => 'object', 'properties' => $props ?: new stdClass()];
      $out[$name] = ['name' => $name, 'description' => $desc, 'input_schema' => $schema];
    }
    return $out;
  }
}

if (!function_exists('bia_company_module')) {
  function bia_company_module(PDO $pdo, int $companyId, string $module): bool {
    try {
      if (!function_exists('saas_company_has_module') && is_file(__DIR__ . '/saas_modules.php')) require_once __DIR__ . '/saas_modules.php';
      return function_exists('saas_company_has_module') ? saas_company_has_module($pdo, $companyId, $module) : false;
    } catch (Throwable $e) {
      return false;
    }
  }
}

if (!function_exists('bia_tool_run')) {
  /** Executa uma ferramenta liberada. Erros viram {"erro": "..."} para a IA explicar ao usuário. */
  function bia_tool_run(PDO $pdo, int $companyId, array $ctx, string $name, array $input): array {
    $allowed = bia_tools_for($pdo, $companyId, $ctx);
    if (!isset($allowed[$name])) return ['erro' => 'Consulta não liberada para este usuário.'];
    try {
      switch ($name) {
        case 'resumo_geral': return bia_tool_resumo($pdo, $companyId, $ctx);
        case 'vendas': return bia_tool_vendas($pdo, $companyId, $input);
        case 'produtos': return bia_tool_produtos($pdo, $companyId, $input);
        case 'clientes': return bia_tool_clientes($pdo, $companyId, $input);
        case 'contas_receber': return bia_tool_contas($pdo, $companyId, $input, 'RECEBER');
        case 'contas_pagar': return bia_tool_contas($pdo, $companyId, $input, 'PAGAR');
        case 'financeiro_saldos': return bia_tool_saldos($pdo, $companyId, $ctx, $input);
        case 'caixa_do_dia': return bia_tool_caixa($pdo, $companyId, $input);
        case 'alertas': return bia_tool_alertas($pdo, $companyId, $input);
        case 'equipe_ponto': return bia_tool_ponto($pdo, $companyId);
        case 'tarefas_equipe': return bia_tool_tarefas($pdo, $companyId);
      }
      return ['erro' => 'Consulta desconhecida.'];
    } catch (Throwable $e) {
      error_log('[brain_ia] ferramenta ' . $name . ': ' . $e->getMessage());
      return ['erro' => 'Não foi possível consultar estes dados agora.'];
    }
  }
}

if (!function_exists('bia_tool_resumo')) {
  function bia_tool_resumo(PDO $pdo, int $companyId, array $ctx): array {
    $d = brain_dashboard_get($pdo, $companyId);
    $s = (array)($d['snapshot'] ?? []);
    $out = [
      'data_hora' => date('Y-m-d H:i'),
      'vendas_hoje' => bia_money_round($s['salesToday'] ?? 0),
      'vendas_ontem' => bia_money_round($s['salesYesterday'] ?? 0),
      'variacao_vs_ontem_pct' => round((float)($s['variation'] ?? 0), 1),
      'vendas_mes' => bia_money_round($s['salesMonth'] ?? 0),
      'pedidos_hoje' => (int)($s['ordersToday'] ?? 0),
      'ticket_medio_hoje' => bia_money_round($s['ticket'] ?? 0),
      'lucro_bruto_hoje' => bia_money_round($s['grossProfitToday'] ?? 0),
      'cmv_hoje' => bia_money_round($s['cmvToday'] ?? 0),
      'margem_sobre_venda_hoje_pct' => round((float)($s['marginSaleToday'] ?? 0), 1),
      'descontos_hoje' => bia_money_round($s['discountsToday'] ?? 0),
      'pedidos_em_andamento' => (int)($s['openOrders'] ?? 0),
      'estoque_valor_custo' => bia_money_round($s['inventoryCost'] ?? 0),
      'estoque_valor_venda' => bia_money_round($s['inventorySale'] ?? 0),
      'produtos_estoque_minimo' => (int)($s['lowStock'] ?? 0),
      'produtos_sem_custo' => (int)($s['productsWithoutCost'] ?? 0),
      'pedidos_margem_negativa_mes' => (int)($s['negativeMarginOrders'] ?? 0),
      'nota_saude_0_100' => (int)($s['score'] ?? 0),
      'observacao' => 'Vendas = pedidos finalizados (venda reconhecida). Lucro bruto = receita dos produtos menos o custo (CMV).',
    ];
    if (bia_can($pdo, $companyId, $ctx, 'financeiro_receber')) {
      $out['receber_vencido'] = bia_money_round($s['overdueReceivables'] ?? 0);
      $out['receber_proximos_7_dias'] = bia_money_round($s['dueReceivables7'] ?? 0);
    }
    if (bia_can($pdo, $companyId, $ctx, 'financeiro_pagar')) $out['pagar_proximos_7_dias'] = bia_money_round($s['duePayables7'] ?? 0);
    return $out;
  }
}

if (!function_exists('bia_person_expr')) {
  /** Expressão da pessoa (cliente) do pedido, conforme as colunas existentes. */
  function bia_person_expr(PDO $pdo, string $a = 'pe'): string {
    $fp = bia_has_col($pdo, 'pedidos', 'finance_person_id');
    $cu = bia_has_col($pdo, 'pedidos', 'customer_id');
    if ($fp && $cu) return "COALESCE(NULLIF({$a}.finance_person_id,0), {$a}.customer_id)";
    if ($fp) return "{$a}.finance_person_id";
    if ($cu) return "{$a}.customer_id";
    return 'NULL';
  }
}

if (!function_exists('bia_tool_vendas')) {
  function bia_tool_vendas(PDO $pdo, int $companyId, array $in): array {
    [$ini, $fim] = bia_period_param($in);
    $by = bia_enum_param($in['agrupar_por'] ?? 'total', ['total', 'dia', 'mes', 'dia_semana', 'hora', 'vendedor', 'canal', 'categoria', 'produto', 'cliente', 'forma_pagamento'], 'total');
    $order = bia_enum_param($in['ordenar_por'] ?? 'valor', ['valor', 'quantidade', 'lucro'], 'valor');
    $limit = bia_int_param($in['limite'] ?? 15, 15, 1, 50);
    $from = $ini . ' 00:00:00';
    $to = (new DateTimeImmutable($fim))->modify('+1 day')->format('Y-m-d 00:00:00');
    $filter = "pe.company_id = ? AND pe.status = 'finalizado' AND pe.recognized_at IS NOT NULL AND pe.recognized_at >= ? AND pe.recognized_at < ?";
    $p = [$companyId, $from, $to];
    $lucro = bia_has_col($pdo, 'pedidos', 'lucro_bruto') ? 'pe.lucro_bruto' : '0';
    $receita = bia_has_col($pdo, 'pedidos', 'receita_liquida_produtos') ? 'pe.receita_liquida_produtos' : 'pe.total';
    $tot = bia_rows($pdo, "SELECT COUNT(*) pedidos, COALESCE(SUM(pe.total),0) total, COALESCE(SUM({$lucro}),0) lucro, COALESCE(SUM({$receita}),0) receita FROM pedidos pe WHERE {$filter}", $p)[0] ?? [];
    $totais = [
      'pedidos' => (int)($tot['pedidos'] ?? 0),
      'total_vendido' => bia_money_round($tot['total'] ?? 0),
      'lucro_bruto' => bia_money_round($tot['lucro'] ?? 0),
      'margem_sobre_venda_pct' => (float)($tot['receita'] ?? 0) > 0 ? round((float)$tot['lucro'] / (float)$tot['receita'] * 100, 1) : 0,
      'ticket_medio' => (int)($tot['pedidos'] ?? 0) > 0 ? bia_money_round((float)$tot['total'] / (int)$tot['pedidos']) : 0,
    ];
    $base = ['periodo' => ['de' => $ini, 'ate' => $fim], 'agrupado_por' => $by, 'totais' => $totais];
    if ($by === 'total') return $base;

    $orderSql = ['valor' => 'total DESC', 'quantidade' => 'qtd DESC', 'lucro' => 'lucro DESC'][$order];
    $rows = [];
    if (in_array($by, ['dia', 'mes', 'dia_semana', 'hora'], true)) {
      $k = ['dia' => 'DATE(pe.recognized_at)', 'mes' => "DATE_FORMAT(pe.recognized_at,'%Y-%m')", 'dia_semana' => 'DAYOFWEEK(pe.recognized_at)', 'hora' => 'HOUR(pe.recognized_at)'][$by];
      $rows = bia_rows($pdo, "SELECT {$k} chave, COUNT(*) pedidos, ROUND(SUM(pe.total),2) total, ROUND(SUM({$lucro}),2) lucro FROM pedidos pe WHERE {$filter} GROUP BY {$k} ORDER BY {$k} LIMIT 400", $p);
      if ($by === 'dia_semana') {
        $names = [1 => 'domingo', 2 => 'segunda', 3 => 'terça', 4 => 'quarta', 5 => 'quinta', 6 => 'sexta', 7 => 'sábado'];
        foreach ($rows as &$r) $r['chave'] = $names[(int)$r['chave']] ?? (string)$r['chave'];
        unset($r);
      } elseif ($by === 'hora') {
        foreach ($rows as &$r) $r['chave'] = sprintf('%02dh', (int)$r['chave']);
        unset($r);
      }
    } elseif ($by === 'vendedor') {
      $sel = bia_has_col($pdo, 'pedidos', 'seller_id') ? 'pe.seller_id' : 'NULL';
      $rows = bia_rows($pdo, "SELECT COALESCE(NULLIF(fp.name,''), CASE WHEN {$sel} IS NULL OR {$sel}=0 THEN 'Sem vendedor' ELSE CONCAT('Vendedor #',{$sel}) END) chave, COUNT(*) pedidos, COUNT(*) qtd, ROUND(SUM(pe.total),2) total, ROUND(SUM({$lucro}),2) lucro FROM pedidos pe LEFT JOIN finance_people fp ON fp.company_id=pe.company_id AND fp.id={$sel} WHERE {$filter} GROUP BY {$sel}, fp.name ORDER BY {$orderSql} LIMIT {$limit}", $p);
    } elseif ($by === 'canal') {
      $ch = bia_has_col($pdo, 'pedidos', 'sales_channel') ? "COALESCE(NULLIF(pe.sales_channel,''),'nao_informado')" : "'nao_informado'";
      $rows = bia_rows($pdo, "SELECT {$ch} chave, COUNT(*) pedidos, COUNT(*) qtd, ROUND(SUM(pe.total),2) total, ROUND(SUM({$lucro}),2) lucro FROM pedidos pe WHERE {$filter} GROUP BY {$ch} ORDER BY {$orderSql} LIMIT {$limit}", $p);
      if (function_exists('brain_channel_label')) foreach ($rows as &$r) { $r['chave'] = brain_channel_label((string)$r['chave']); } unset($r);
    } elseif ($by === 'categoria' || $by === 'produto') {
      $hasItemCols = bia_has_col($pdo, 'pedido_itens', 'receita_liquida');
      $val = $hasItemCols ? 'pi.receita_liquida' : 'pi.qtd*pi.preco_unit';
      $il = bia_has_col($pdo, 'pedido_itens', 'lucro_bruto') ? 'pi.lucro_bruto' : '0';
      if ($by === 'categoria') {
        $k = bia_has_col($pdo, 'pedido_itens', 'categoria_snapshot') ? "COALESCE(NULLIF(pi.categoria_snapshot,''),'Sem categoria')" : "COALESCE(NULLIF(p.categoria,''),'Sem categoria')";
        $grp = $k;
      } else {
        $snap = bia_has_col($pdo, 'pedido_itens', 'produto_nome_snapshot') ? "NULLIF(pi.produto_nome_snapshot,''), " : '';
        $k = "COALESCE({$snap}p.nome, CONCAT('Produto #', pi.produto_id))";
        $grp = 'pi.produto_id, ' . $k;
      }
      $rows = bia_rows($pdo, "SELECT {$k} chave, COUNT(DISTINCT pe.id) pedidos, ROUND(SUM(pi.qtd),3) qtd, ROUND(SUM({$val}),2) total, ROUND(SUM({$il}),2) lucro FROM pedido_itens pi JOIN pedidos pe ON pe.company_id=pi.company_id AND pe.id=pi.pedido_id LEFT JOIN produtos p ON p.company_id=pi.company_id AND p.id=pi.produto_id WHERE pi.company_id=? AND pe.status='finalizado' AND pe.recognized_at IS NOT NULL AND pe.recognized_at>=? AND pe.recognized_at<? GROUP BY {$grp} ORDER BY {$orderSql} LIMIT {$limit}", $p);
    } elseif ($by === 'cliente') {
      $person = bia_person_expr($pdo);
      $nome = bia_has_col($pdo, 'pedidos', 'nome_cliente') ? "NULLIF(MAX(pe.nome_cliente),'')" : 'NULL';
      $rows = bia_rows($pdo, "SELECT COALESCE(MAX(NULLIF(fp.name,'')), {$nome}, 'Sem cliente identificado') chave, COUNT(*) pedidos, COUNT(*) qtd, ROUND(SUM(pe.total),2) total, ROUND(SUM({$lucro}),2) lucro FROM pedidos pe LEFT JOIN finance_people fp ON fp.company_id=pe.company_id AND fp.id={$person} WHERE {$filter} GROUP BY {$person} ORDER BY {$orderSql} LIMIT {$limit}", $p);
    } elseif ($by === 'forma_pagamento') {
      $rows = [];
      try {
        $rows = bia_rows($pdo, "SELECT COALESCE(NULLIF(op.payment_label,''),'Não informada') chave, COUNT(DISTINCT pe.id) pedidos, COUNT(*) qtd, ROUND(SUM(op.amount),2) total, 0 lucro FROM gestao_order_payments op JOIN pedidos pe ON pe.company_id=op.company_id AND pe.id=op.order_id WHERE {$filter} GROUP BY COALESCE(NULLIF(op.payment_label,''),'Não informada') ORDER BY total DESC LIMIT {$limit}", $p);
      } catch (Throwable $e) { $rows = []; }
      if (bia_has_col($pdo, 'pedidos', 'forma_pagamento')) {
        $extra = bia_rows($pdo, "SELECT COALESCE(NULLIF(pe.forma_pagamento,''),'Não informada') chave, COUNT(*) pedidos, COUNT(*) qtd, ROUND(SUM(pe.total),2) total, 0 lucro FROM pedidos pe WHERE {$filter} AND NOT EXISTS (SELECT 1 FROM gestao_order_payments op WHERE op.company_id=pe.company_id AND op.order_id=pe.id) GROUP BY COALESCE(NULLIF(pe.forma_pagamento,''),'Não informada') ORDER BY total DESC LIMIT {$limit}", $p);
        $map = [];
        foreach (array_merge($rows, $extra) as $r) {
          $kk = (string)$r['chave'];
          if (!isset($map[$kk])) $map[$kk] = ['chave' => $kk, 'pedidos' => 0, 'qtd' => 0, 'total' => 0.0, 'lucro' => 0];
          $map[$kk]['pedidos'] += (int)$r['pedidos']; $map[$kk]['qtd'] += (int)$r['qtd']; $map[$kk]['total'] += (float)$r['total'];
        }
        $rows = array_values($map);
        usort($rows, static fn($a, $b) => $b['total'] <=> $a['total']);
        $rows = array_slice($rows, 0, $limit);
      }
    }
    $linhas = [];
    foreach ($rows as $r) {
      $l = ['nome' => (string)$r['chave'], 'pedidos' => (int)$r['pedidos'], 'total' => bia_money_round($r['total'])];
      if (isset($r['qtd']) && in_array($by, ['categoria', 'produto'], true)) $l['quantidade'] = (float)$r['qtd'];
      if ($by !== 'forma_pagamento') $l['lucro_bruto'] = bia_money_round($r['lucro'] ?? 0);
      if ($totais['total_vendido'] > 0 && !in_array($by, ['categoria', 'produto'], true)) $l['participacao_pct'] = round((float)$r['total'] / $totais['total_vendido'] * 100, 1);
      $linhas[] = $l;
    }
    return $base + ['linhas' => $linhas];
  }
}

if (!function_exists('bia_tool_produtos')) {
  function bia_tool_produtos(PDO $pdo, int $companyId, array $in): array {
    $filtro = bia_enum_param($in['filtro'] ?? 'busca', ['busca', 'estoque_baixo', 'sem_estoque', 'estoque_negativo', 'sem_giro', 'excesso', 'sem_custo', 'maior_valor_estoque'], 'busca');
    $limit = bia_int_param($in['limite'] ?? 20, 20, 1, 50);
    $has = static fn(string $c): bool => bia_has_col($pdo, 'produtos', $c);
    $estoque = $has('estoque_atual') ? 'COALESCE(p.estoque_atual,0)' : '0';
    $reserv = $has('estoque_reservado') ? 'COALESCE(p.estoque_reservado,0)' : '0';
    $min = $has('estoque_minimo') ? 'COALESCE(p.estoque_minimo,0)' : '0';
    $max = $has('estoque_maximo') ? 'COALESCE(p.estoque_maximo,0)' : '0';
    $custo = $has('custo_medio') ? 'COALESCE(NULLIF(p.custo_medio,0),' . ($has('custo') ? 'NULLIF(p.custo,0)' : 'NULL') . ',0)' : ($has('custo') ? 'COALESCE(p.custo,0)' : '0');
    $codigo = $has('numero_cadastro') ? 'COALESCE(p.numero_cadastro,p.id)' : 'p.id';
    $disp = "({$estoque}-{$reserv})";
    $where = ['p.company_id = ?'];
    $params = [$companyId];
    if ($has('ativo')) $where[] = 'COALESCE(p.ativo,1)=1';
    if ($has('is_service')) $where[] = 'COALESCE(p.is_service,0)=0';
    $order = 'p.nome';
    $dias = bia_int_param($in['dias'] ?? 60, 60, 7, 730);
    switch ($filtro) {
      case 'busca':
        $q = trim(mb_substr((string)($in['busca'] ?? ''), 0, 80));
        if ($q === '') return ['erro' => 'Informe o texto da busca.'];
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
        $or = ['p.nome LIKE ?'];
        $params[] = $like;
        foreach (['codigo_barras', 'ean', 'gtin'] as $c) if ($has($c)) { $or[] = "p.{$c} LIKE ?"; $params[] = $like; }
        if (ctype_digit($q)) { $or[] = "{$codigo} = ?"; $params[] = (int)$q; }
        $where[] = '(' . implode(' OR ', $or) . ')';
        break;
      case 'estoque_baixo': $where[] = "{$min}>0 AND {$disp}<={$min}"; $order = "({$disp}-{$min})"; break;
      case 'sem_estoque': $where[] = "{$disp}<=0"; $order = $disp; break;
      case 'estoque_negativo': $where[] = "{$estoque}<0"; $order = $estoque; break;
      case 'excesso': $where[] = "{$max}>0 AND {$disp}>{$max}"; $order = "({$disp}-{$max}) DESC"; break;
      case 'sem_custo': $where[] = "{$disp}>0 AND {$custo}<=0"; break;
      case 'maior_valor_estoque': $where[] = "{$disp}>0"; $order = "GREATEST({$disp},0)*{$custo} DESC"; break;
      case 'sem_giro':
        $where[] = "{$disp}>0";
        $where[] = "NOT EXISTS (SELECT 1 FROM pedido_itens pi JOIN pedidos pe ON pe.company_id=pi.company_id AND pe.id=pi.pedido_id WHERE pi.company_id=p.company_id AND pi.produto_id=p.id AND pe.status='finalizado' AND pe.recognized_at>=?)";
        $params[] = (new DateTimeImmutable('today'))->modify('-' . $dias . ' days')->format('Y-m-d 00:00:00');
        $order = "GREATEST({$disp},0)*{$custo} DESC";
        break;
    }
    $sql = "SELECT {$codigo} codigo, p.nome, COALESCE(p.categoria,'') categoria, {$estoque} estoque, {$reserv} reservado, {$min} minimo, {$max} maximo, COALESCE(p.preco,0) preco, {$custo} custo FROM produtos p WHERE " . implode(' AND ', $where) . " ORDER BY {$order} LIMIT {$limit}";
    $cnt = bia_rows($pdo, 'SELECT COUNT(*) n FROM produtos p WHERE ' . implode(' AND ', $where), $params)[0]['n'] ?? 0;
    $linhas = [];
    foreach (bia_rows($pdo, $sql, $params) as $r) {
      $disp = (float)$r['estoque'] - (float)$r['reservado'];
      $linhas[] = ['codigo' => (int)$r['codigo'], 'nome' => (string)$r['nome'], 'categoria' => (string)$r['categoria'], 'estoque' => (float)$r['estoque'], 'disponivel' => $disp, 'minimo' => (float)$r['minimo'], 'maximo' => (float)$r['maximo'], 'preco' => bia_money_round($r['preco']), 'custo' => bia_money_round($r['custo']), 'valor_estoque_custo' => bia_money_round(max(0, $disp) * (float)$r['custo'])];
    }
    return ['filtro' => $filtro] + ($filtro === 'sem_giro' ? ['dias_sem_venda' => $dias] : []) + ['quantidade_encontrada' => (int)$cnt, 'produtos' => $linhas];
  }
}

if (!function_exists('bia_tool_clientes')) {
  function bia_tool_clientes(PDO $pdo, int $companyId, array $in): array {
    $tipo = bia_enum_param($in['tipo'] ?? 'melhores', ['melhores', 'sem_comprar', 'novos'], 'melhores');
    $limit = bia_int_param($in['limite'] ?? 15, 15, 1, 50);
    $person = bia_person_expr($pdo);
    if ($person === 'NULL') return ['erro' => 'Os pedidos desta instalação não guardam o cliente.'];
    $base = "pe.company_id=? AND pe.status='finalizado' AND pe.recognized_at IS NOT NULL AND {$person} IS NOT NULL AND {$person}>0";
    if ($tipo === 'sem_comprar') {
      $dias = bia_int_param($in['dias'] ?? 60, 60, 15, 730);
      $corte = (new DateTimeImmutable('today'))->modify('-' . $dias . ' days')->format('Y-m-d 00:00:00');
      $desde = (new DateTimeImmutable('today'))->modify('-' . ($dias + 365) . ' days')->format('Y-m-d 00:00:00');
      $rows = bia_rows($pdo, "SELECT {$person} pid, MAX(fp.name) nome, COUNT(*) compras, ROUND(SUM(pe.total),2) total, MAX(pe.recognized_at) ultima FROM pedidos pe LEFT JOIN finance_people fp ON fp.company_id=pe.company_id AND fp.id={$person} WHERE {$base} AND pe.recognized_at>=? GROUP BY {$person} HAVING MAX(pe.recognized_at) < ? AND COUNT(*)>=2 ORDER BY total DESC LIMIT {$limit}", [$companyId, $desde, $corte]);
      $out = [];
      foreach ($rows as $r) $out[] = ['cliente' => (string)($r['nome'] ?: 'Cliente #' . $r['pid']), 'ultima_compra' => substr((string)$r['ultima'], 0, 10), 'compras_no_ano' => (int)$r['compras'], 'total_comprado' => bia_money_round($r['total'])];
      return ['tipo' => 'sem_comprar', 'dias_sem_comprar' => $dias, 'clientes' => $out, 'observacao' => 'Clientes com 2 ou mais compras no último ano antes do corte e nenhuma depois.'];
    }
    [$ini, $fim] = bia_period_param($in);
    $from = $ini . ' 00:00:00';
    $to = (new DateTimeImmutable($fim))->modify('+1 day')->format('Y-m-d 00:00:00');
    if ($tipo === 'novos') {
      $rows = bia_rows($pdo, "SELECT {$person} pid, MAX(fp.name) nome, COUNT(*) compras, ROUND(SUM(pe.total),2) total, MIN(pe.recognized_at) primeira FROM pedidos pe LEFT JOIN finance_people fp ON fp.company_id=pe.company_id AND fp.id={$person} WHERE {$base} GROUP BY {$person} HAVING MIN(pe.recognized_at)>=? AND MIN(pe.recognized_at)<? ORDER BY total DESC LIMIT {$limit}", [$companyId, $from, $to]);
      $out = [];
      foreach ($rows as $r) $out[] = ['cliente' => (string)($r['nome'] ?: 'Cliente #' . $r['pid']), 'primeira_compra' => substr((string)$r['primeira'], 0, 10), 'compras' => (int)$r['compras'], 'total' => bia_money_round($r['total'])];
      return ['tipo' => 'novos', 'periodo' => ['de' => $ini, 'ate' => $fim], 'quantidade' => count($out), 'clientes' => $out];
    }
    $rows = bia_rows($pdo, "SELECT {$person} pid, MAX(fp.name) nome, COUNT(*) compras, ROUND(SUM(pe.total),2) total FROM pedidos pe LEFT JOIN finance_people fp ON fp.company_id=pe.company_id AND fp.id={$person} WHERE {$base} AND pe.recognized_at>=? AND pe.recognized_at<? GROUP BY {$person} ORDER BY total DESC LIMIT {$limit}", [$companyId, $from, $to]);
    $out = [];
    foreach ($rows as $r) $out[] = ['cliente' => (string)($r['nome'] ?: 'Cliente #' . $r['pid']), 'compras' => (int)$r['compras'], 'total' => bia_money_round($r['total']), 'ticket_medio' => (int)$r['compras'] > 0 ? bia_money_round((float)$r['total'] / (int)$r['compras']) : 0];
    return ['tipo' => 'melhores', 'periodo' => ['de' => $ini, 'ate' => $fim], 'clientes' => $out];
  }
}

if (!function_exists('bia_tool_contas')) {
  /** Contas a receber (RECEBER) ou a pagar (PAGAR). */
  function bia_tool_contas(PDO $pdo, int $companyId, array $in, string $tipo): array {
    $table = $tipo === 'PAGAR' ? 'finance_payables' : 'finance_receivables';
    $paid = $tipo === 'PAGAR' ? 'pagas' : 'recebidas';
    $situacao = bia_enum_param($in['situacao'] ?? 'vencidas', ['vencidas', 'a_vencer', $paid], 'vencidas');
    $pessoaKey = $tipo === 'PAGAR' ? 'fornecedor' : 'cliente';
    $by = bia_enum_param($in['agrupar_por'] ?? 'total', ['total', $pessoaKey, 'dia', 'mes'], 'total');
    $limit = bia_int_param($in['limite'] ?? 15, 15, 1, 50);
    $today = date('Y-m-d');
    if ($situacao === $paid) {
      [$ini, $fim] = bia_period_param($in, date('Y-m-01'), $today);
      $active = bia_has_col($pdo, 'finance_settlements', 'status') ? " AND COALESCE(s.status,'ATIVO')='ATIVO'" : '';
      $from = "FROM finance_settlements s JOIN {$table} t ON t.company_id=s.company_id AND t.id=s.origin_id LEFT JOIN finance_people fp ON fp.company_id=t.company_id AND fp.id=t.person_id WHERE s.company_id=? AND s.origin_type=? AND s.settlement_date BETWEEN ? AND ?{$active}";
      $params = [$companyId, $tipo, $ini, $fim];
      $valor = 's.amount';
      $data = 's.settlement_date';
    } else {
      if ($situacao === 'vencidas') {
        [$ini, $fim] = ['', ''];
        $dateWhere = 't.due_date < ?';
        $params = [$companyId, $today];
      } else {
        [$ini, $fim] = bia_period_param($in, $today, (new DateTimeImmutable('today'))->modify('+30 days')->format('Y-m-d'));
        if ($ini < $today) $ini = $today;
        $dateWhere = 't.due_date BETWEEN ? AND ?';
        $params = [$companyId, $ini, $fim];
      }
      $from = "FROM {$table} t LEFT JOIN finance_people fp ON fp.company_id=t.company_id AND fp.id=t.person_id WHERE t.company_id=? AND t.open_amount>0 AND UPPER(t.status) IN ('ABERTO','PARCIAL') AND {$dateWhere}";
      $valor = 't.open_amount';
      $data = 't.due_date';
    }
    $tot = bia_rows($pdo, "SELECT COUNT(*) n, COALESCE(SUM({$valor}),0) v {$from}", $params)[0] ?? [];
    $out = ['tipo' => $tipo === 'PAGAR' ? 'contas a pagar' : 'contas a receber', 'situacao' => $situacao] + ($ini !== '' ? ['periodo' => ['de' => $ini, 'ate' => $fim]] : ['referencia' => 'vencidas até ontem']) + ['titulos' => (int)($tot['n'] ?? 0), 'valor_total' => bia_money_round($tot['v'] ?? 0)];
    if ($by === 'total') {
      if ($situacao !== $paid) {
        $maiores = bia_rows($pdo, "SELECT COALESCE(NULLIF(fp.name,''),'Sem nome') nome, t.due_date venc, {$valor} valor, COALESCE(t.description,'') descr {$from} ORDER BY {$valor} DESC LIMIT " . min($limit, 10), $params);
        $out['maiores_titulos'] = array_map(static fn($r) => ['nome' => (string)$r['nome'], 'vencimento' => (string)$r['venc'], 'valor' => bia_money_round($r['valor']), 'descricao' => mb_substr((string)$r['descr'], 0, 80)], $maiores);
      }
      return $out;
    }
    $k = $by === $pessoaKey ? "COALESCE(NULLIF(fp.name,''),'Sem nome')" : ($by === 'dia' ? $data : "DATE_FORMAT({$data},'%Y-%m')");
    $ord = $by === $pessoaKey ? 'valor DESC' : 'chave';
    $rows = bia_rows($pdo, "SELECT {$k} chave, COUNT(*) n, ROUND(SUM({$valor}),2) valor {$from} GROUP BY {$k} ORDER BY {$ord} LIMIT " . ($by === $pessoaKey ? $limit : 400), $params);
    $out['linhas'] = array_map(static fn($r) => ['nome' => (string)$r['chave'], 'titulos' => (int)$r['n'], 'valor' => bia_money_round($r['valor'])], $rows);
    return $out;
  }
}

if (!function_exists('bia_tool_saldos')) {
  function bia_tool_saldos(PDO $pdo, int $companyId, array $ctx, array $in): array {
    [$ini, $fim] = bia_period_param($in);
    $by = bia_enum_param($in['agrupar_por'] ?? 'conta', ['conta', 'plano_contas', 'dia'], 'conta');
    $limit = bia_int_param($in['limite'] ?? 20, 20, 1, 50);
    $allowed = null;
    if (empty($ctx['admin']) && function_exists('access_user_cash_account_ids')) {
      try { $allowed = array_map('intval', access_user_cash_account_ids($pdo, $companyId, (int)$ctx['id'])); } catch (Throwable $e) { $allowed = []; }
      if (!$allowed) return ['erro' => 'Nenhum caixa/conta liberado para este usuário.'];
    }
    $bankIn = $allowed !== null ? ' AND b.id IN (' . implode(',', array_map('intval', $allowed)) . ')' : '';
    $signed = "CASE WHEN m.type='CREDITO' THEN m.amount WHEN m.type='DEBITO' THEN -m.amount ELSE 0 END";
    $active = "(m.status IS NULL OR m.status='' OR m.status='ATIVO')";
    $today = date('Y-m-d');
    $saldos = bia_rows($pdo, "SELECT b.id, b.name, b.type, b.initial_balance + COALESCE(SUM(CASE WHEN m.id IS NOT NULL THEN {$signed} ELSE 0 END),0) saldo FROM finance_bank_accounts b LEFT JOIN finance_movements m ON m.company_id=b.company_id AND m.bank_account_id=b.id AND m.movement_date<=? AND {$active} WHERE b.company_id=? AND b.active=1{$bankIn} GROUP BY b.id, b.name, b.type, b.initial_balance ORDER BY b.name", [$today, $companyId]);
    $out = ['saldos_hoje' => array_map(static fn($r) => ['conta' => (string)$r['name'], 'tipo' => (string)$r['type'], 'saldo' => bia_money_round($r['saldo'])], $saldos)];
    $out['saldo_total'] = bia_money_round(array_sum(array_map(static fn($r) => (float)$r['saldo'], $saldos)));
    $movIn = $allowed !== null ? ' AND m.bank_account_id IN (' . implode(',', array_map('intval', $allowed)) . ')' : '';
    $mf = "FROM finance_movements m LEFT JOIN finance_bank_accounts b ON b.company_id=m.company_id AND b.id=m.bank_account_id LEFT JOIN finance_chart_accounts ca ON ca.company_id=m.company_id AND ca.id=m.chart_account_id WHERE m.company_id=? AND m.movement_date BETWEEN ? AND ? AND {$active}{$movIn}";
    $p = [$companyId, $ini, $fim];
    $tot = bia_rows($pdo, "SELECT COALESCE(SUM(CASE WHEN m.type='CREDITO' THEN m.amount ELSE 0 END),0) ent, COALESCE(SUM(CASE WHEN m.type='DEBITO' THEN m.amount ELSE 0 END),0) sai {$mf}", $p)[0] ?? [];
    $out['movimento'] = ['periodo' => ['de' => $ini, 'ate' => $fim], 'entradas' => bia_money_round($tot['ent'] ?? 0), 'saidas' => bia_money_round($tot['sai'] ?? 0), 'resultado' => bia_money_round((float)($tot['ent'] ?? 0) - (float)($tot['sai'] ?? 0))];
    $k = ['conta' => "COALESCE(b.name,'Sem conta')", 'plano_contas' => "COALESCE(ca.name,'Sem plano de contas')", 'dia' => 'm.movement_date'][$by];
    $ord = $by === 'dia' ? 'chave' : '(ent+sai) DESC';
    $rows = bia_rows($pdo, "SELECT {$k} chave, COALESCE(SUM(CASE WHEN m.type='CREDITO' THEN m.amount ELSE 0 END),0) ent, COALESCE(SUM(CASE WHEN m.type='DEBITO' THEN m.amount ELSE 0 END),0) sai {$mf} GROUP BY {$k} ORDER BY {$ord} LIMIT " . ($by === 'dia' ? 400 : $limit), $p);
    $out['movimento']['por_' . $by] = array_map(static fn($r) => ['nome' => (string)$r['chave'], 'entradas' => bia_money_round($r['ent']), 'saidas' => bia_money_round($r['sai'])], $rows);
    return $out;
  }
}

if (!function_exists('bia_tool_caixa')) {
  function bia_tool_caixa(PDO $pdo, int $companyId, array $in): array {
    $dia = bia_date_param($in['data'] ?? '', date('Y-m-d'));
    $ini = $dia . ' 00:00:00';
    $fim = (new DateTimeImmutable($dia))->modify('+1 day')->format('Y-m-d 00:00:00');
    $out = ['data' => $dia];
    try {
      $sess = bia_rows($pdo, "SELECT s.id, COALESCE(u.name, CONCAT('Usuário #', s.user_id)) operador, COALESCE(b.name,'') conta, s.opened_at, s.closed_at, s.opening_amount, s.closing_amount, s.expected_amount, s.difference_amount, s.status FROM gestao_cash_sessions s LEFT JOIN users u ON u.id=s.user_id LEFT JOIN finance_bank_accounts b ON b.company_id=s.company_id AND b.id=s.bank_account_id WHERE s.company_id=? AND ((s.opened_at>=? AND s.opened_at<?) OR (s.closed_at>=? AND s.closed_at<?) OR (s.status='ABERTO' AND s.opened_at<?)) ORDER BY s.opened_at LIMIT 50", [$companyId, $ini, $fim, $ini, $fim, $fim]);
      $out['caixas'] = array_map(static fn($r) => ['operador' => (string)$r['operador'], 'conta' => (string)$r['conta'], 'situacao' => (string)$r['status'], 'aberto_em' => substr((string)$r['opened_at'], 0, 16), 'fechado_em' => $r['closed_at'] ? substr((string)$r['closed_at'], 0, 16) : null, 'valor_abertura' => bia_money_round($r['opening_amount']), 'valor_informado_fechamento' => $r['closing_amount'] !== null ? bia_money_round($r['closing_amount']) : null, 'valor_esperado' => $r['expected_amount'] !== null ? bia_money_round($r['expected_amount']) : null, 'diferenca' => $r['difference_amount'] !== null ? bia_money_round($r['difference_amount']) : null], $sess);
    } catch (Throwable $e) { $out['caixas'] = []; }
    try {
      $pay = bia_rows($pdo, "SELECT COALESCE(NULLIF(op.payment_label,''),'Não informada') forma, COUNT(*) n, ROUND(SUM(op.amount),2) total FROM gestao_order_payments op WHERE op.company_id=? AND op.created_at>=? AND op.created_at<? GROUP BY COALESCE(NULLIF(op.payment_label,''),'Não informada') ORDER BY total DESC", [$companyId, $ini, $fim]);
      $out['recebimentos_por_forma'] = array_map(static fn($r) => ['forma' => (string)$r['forma'], 'lancamentos' => (int)$r['n'], 'total' => bia_money_round($r['total'])], $pay);
      $out['recebimentos_total'] = bia_money_round(array_sum(array_map(static fn($r) => (float)$r['total'], $pay)));
    } catch (Throwable $e) { $out['recebimentos_por_forma'] = []; }
    try {
      $ops = bia_rows($pdo, "SELECT UPPER(type) tipo, COUNT(*) n, ROUND(SUM(amount),2) total FROM gestao_cash_operations WHERE company_id=? AND operation_date>=? AND operation_date<? GROUP BY UPPER(type) ORDER BY tipo", [$companyId, $ini, $fim]);
      $out['operacoes_de_caixa'] = array_map(static fn($r) => ['tipo' => (string)$r['tipo'], 'quantidade' => (int)$r['n'], 'total' => bia_money_round($r['total'])], $ops);
    } catch (Throwable $e) { $out['operacoes_de_caixa'] = []; }
    $v = bia_rows($pdo, "SELECT COUNT(*) n, COALESCE(SUM(total),0) t FROM pedidos WHERE company_id=? AND status='finalizado' AND recognized_at>=? AND recognized_at<?", [$companyId, $ini, $fim])[0] ?? [];
    $out['vendas_finalizadas'] = ['pedidos' => (int)($v['n'] ?? 0), 'total' => bia_money_round($v['t'] ?? 0)];
    return $out;
  }
}

if (!function_exists('bia_tool_alertas')) {
  function bia_tool_alertas(PDO $pdo, int $companyId, array $in): array {
    $limit = bia_int_param($in['limite'] ?? 15, 15, 1, 30);
    if (!function_exists('brain_actions_list') || !brain_actions_schema_ready($pdo)) return ['alertas' => [], 'observacao' => 'Central de Ações não instalada.'];
    $sev = ['critical' => 'crítico', 'high' => 'alta prioridade', 'warning' => 'atenção', 'opportunity' => 'oportunidade', 'info' => 'informativo'];
    $out = [];
    foreach (brain_actions_list($pdo, $companyId, $limit, 'open') as $a) {
      $out[] = ['id' => (int)$a['id'], 'prioridade' => $sev[(string)$a['severity']] ?? (string)$a['severity'], 'area' => (string)$a['module_code'], 'titulo' => (string)$a['title'], 'descricao' => mb_substr((string)$a['description'], 0, 300), 'acao_recomendada' => mb_substr((string)($a['recommendation'] ?? ''), 0, 300), 'valores_envolvidos' => $a['financial_impact'] !== null ? bia_money_round($a['financial_impact']) : null, 'detectado_em' => substr((string)($a['last_detected_at'] ?? ''), 0, 16)];
    }
    $c = function_exists('brain_actions_counts') ? brain_actions_counts($pdo, $companyId) : [];
    return ['total_abertos' => (int)($c['total'] ?? count($out)), 'alertas' => $out];
  }
}

if (!function_exists('bia_tool_ponto')) {
  function bia_tool_ponto(PDO $pdo, int $companyId): array {
    if (!is_file(__DIR__ . '/ponto_brain.php')) return ['erro' => 'Ponto Eletrônico indisponível.'];
    require_once __DIR__ . '/ponto_brain.php';
    if (!ponto_brain_ativo($pdo, $companyId)) return ['erro' => 'Ponto Eletrônico não está em uso nesta empresa.'];
    $r = ponto_brain_resumo($pdo, $companyId);
    $h = static fn($v) => round((int)$v / 60, 1);
    $nomes = static fn($l) => array_map(static fn($x) => ['nome' => (string)($x['nome'] ?? ''), 'minutos' => (int)($x['atraso'] ?? $x['minutos'] ?? 0)], array_slice((array)$l, 0, 15));
    return [
      'data' => (string)($r['data'] ?? date('Y-m-d')),
      'hoje' => ['escalados' => (int)$r['escalados'], 'trabalhando' => (int)$r['trabalhando'], 'em_intervalo' => (int)$r['intervalo'], 'ja_sairam' => (int)$r['saiu'], 'nao_chegaram' => (int)$r['nao_chegou']],
      'nao_chegaram_minutos_de_atraso' => $nomes($r['ausentes'] ?? []),
      'chegaram_atrasados_minutos' => $nomes($r['atrasados'] ?? []),
      'pedidos_aguardando_gestor' => (int)$r['pendentes'],
      'dias_a_tratar_ultimos_7_dias' => (int)$r['inconsistencias_7d'],
      'mes_ate_ontem' => ['horas_extras' => $h($r['extras_mes']), 'horas_de_falta_e_atraso' => $h($r['faltas_mes']), 'dias_de_falta' => (int)$r['faltas_dias_mes'], 'banco_horas_positivo_horas' => $h($r['banco_positivo']), 'banco_horas_negativo_horas' => $h($r['banco_negativo'])],
      'mais_horas_extras_mes' => array_map(static fn($x) => ['nome' => (string)$x['nome'], 'horas' => $h($x['minutos'])], array_slice((array)($r['top_extras'] ?? []), 0, 10)),
      'rosto_a_conferir_7_dias' => (int)$r['rosto_conferir_7d'],
      'uso_fora_da_jornada_7_dias' => (int)$r['fora_jornada_7d'],
    ];
  }
}

if (!function_exists('bia_tool_tarefas')) {
  function bia_tool_tarefas(PDO $pdo, int $companyId): array {
    if (!is_file(__DIR__ . '/tarefas_module.php')) return ['erro' => 'Rotinas e Tarefas indisponível.'];
    require_once __DIR__ . '/tarefas_module.php';
    if (!function_exists('tf_ready') || !tf_ready($pdo)) return ['erro' => 'Rotinas e Tarefas não instalado.'];
    $out = [];
    if (function_exists('tf_equipe_hoje')) {
      $e = tf_equipe_hoje($pdo, $companyId);
      $out['hoje'] = ['atrasadas' => (int)($e['atrasadas'] ?? 0), 'sem_responsavel' => (int)($e['sem_responsavel'] ?? 0), 'rotinas_hoje_feitas' => (int)($e['rotinas_feitas'] ?? 0), 'rotinas_hoje_total' => (int)($e['rotinas_total'] ?? 0)];
    }
    if (function_exists('tf_ind_periodo')) {
      $p = tf_ind_periodo($pdo, $companyId, date('Y-m-01'), date('Y-m-d'));
      $out['mes'] = ['tarefas_com_prazo_vencido' => (int)($p['total']['vencidas'] ?? 0), 'no_prazo_pct' => $p['total']['pct'] ?? null, 'nao_feitas' => (int)($p['total']['nao_feitas'] ?? 0), 'abertas_em_atraso' => (int)($p['total']['abertas_atraso'] ?? 0), 'concluidas_no_mes' => (int)($p['concluidas'] ?? 0)];
      $pessoas = [];
      foreach (array_slice((array)($p['pessoas'] ?? []), 0, 20, true) as $uid => $pp) $pessoas[] = ['pessoa' => function_exists('tf_user_name') ? tf_user_name($pdo, $companyId, (int)$uid) : ('Usuário #' . $uid), 'no_prazo_pct' => $pp['pct'] ?? null, 'tarefas_com_prazo_vencido' => (int)($pp['vencidas'] ?? 0), 'abertas_em_atraso' => (int)($pp['abertas_atraso'] ?? 0)];
      $out['mes']['por_pessoa'] = $pessoas;
    }
    return $out;
  }
}
