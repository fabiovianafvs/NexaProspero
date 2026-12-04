<?php
declare(strict_types=1);

/**
 * Seleção de impressos (Configurações gerais > Seleção de impressos; sem migração).
 *
 * Os pedidos que vão sozinhos para a impressora da cozinha têm três origens:
 *  - DELIVERY  = Catálogo de Pedidos (trabalho com pedido_id);
 *  - QRCODE    = pedido do cliente pelo QR Code da mesa (trabalho com public_order_id);
 *  - COMANDA   = itens lançados na comanda pela equipe (Menu Comanda / Comanda Mobile).
 * Para cada origem a empresa escolhe o modelo do impresso: Comanda (o do Agente),
 * Ordem de preparo ou Produção, e se o impresso mostra de onde veio o pedido.
 * Config em business config chave `print_layouts` = {delivery, comanda, qrcode, show_origin};
 * modelo '' = padrão de antes (Agente: Comanda; Monitor no navegador: Ordem de preparo).
 *
 * O servidor monta as linhas do impresso (`print_layout_lines`) e manda ao Agente de
 * Impressão junto com o trabalho (`lines` no payload de comanda_print_job_agent_payload);
 * o Agente 1.11+ imprime essas linhas (quebrando no tamanho da bobina). Agente antigo ignora
 * e imprime o modelo Comanda dele. O Monitor no navegador usa as mesmas linhas
 * (`print_layout_html`), menos o modelo Ordem de preparo, que tem tela própria.
 *
 * Linha = ['t' => texto, 'a' => 'c' centralizado | 'l', 'b' => 1 negrito,
 *          's' => 1 normal | 2 dobro (largura e altura) | 3 dobro só na altura,
 *          'f' => caractere que enche a linha toda (separador), 'p' => recuo das linhas quebradas].
 */

require_once __DIR__ . '/load_config.php';

if (!function_exists('print_layout_models')) {
  function print_layout_models(): array {
    return [
      'comanda' => 'Comanda',
      'preparo' => 'Ordem de preparo',
      'producao' => 'Produção',
    ];
  }
}

if (!function_exists('print_layout_origins')) {
  /** Origem => [texto da tela, texto do impresso]. */
  function print_layout_origins(): array {
    return [
      'delivery' => ['Delivery (Catálogo de Pedidos)', 'DELIVERY'],
      'comanda' => ['Comanda (lançada pela equipe)', 'COMANDA'],
      'qrcode' => ['QR Code da mesa (pedido do cliente)', 'QR CODE MESA'],
    ];
  }
}

if (!function_exists('print_layout_config')) {
  function print_layout_config(int $companyId, ?array $biz = null): array {
    $biz = $biz ?? (function_exists('load_business_config') ? load_business_config($companyId) : []);
    $raw = is_array($biz['print_layouts'] ?? null) ? $biz['print_layouts'] : [];
    $models = print_layout_models();
    $out = ['show_origin' => array_key_exists('show_origin', $raw) ? !empty($raw['show_origin']) : true];
    foreach (array_keys(print_layout_origins()) as $o) {
      $m = (string)($raw[$o] ?? '');
      $out[$o] = isset($models[$m]) ? $m : '';
    }
    return $out;
  }
}

if (!function_exists('print_layout_config_from_post')) {
  function print_layout_config_from_post(array $post): array {
    $models = print_layout_models();
    $out = ['show_origin' => !empty($post['print_layout_show_origin'])];
    foreach (array_keys(print_layout_origins()) as $o) {
      $m = (string)($post['print_layout_' . $o] ?? '');
      $out[$o] = isset($models[$m]) ? $m : '';
    }
    return $out;
  }
}

if (!function_exists('print_layout_job_origin')) {
  function print_layout_job_origin(array $job): string {
    if ((int)($job['pedido_id'] ?? 0) > 0) return 'delivery';
    if ((int)($job['public_order_id'] ?? 0) > 0) return 'qrcode';
    return 'comanda';
  }
}

if (!function_exists('print_layout_job_model')) {
  /** [modelo efetivo para as linhas, modelo configurado ('' = padrão), mostrar origem]. */
  function print_layout_job_model(int $companyId, array $job, ?array $cfg = null): array {
    $cfg = $cfg ?? print_layout_config($companyId);
    $origin = print_layout_job_origin($job);
    $chosen = (string)($cfg[$origin] ?? '');
    return [$chosen !== '' ? $chosen : 'comanda', $chosen, !empty($cfg['show_origin'])];
  }
}

if (!function_exists('print_layout_qty')) {
  function print_layout_qty($v): string {
    $n = (float)$v;
    return abs($n - round($n)) < 0.0001 ? (string)(int)round($n) : rtrim(rtrim(number_format($n, 3, ',', ''), '0'), ',');
  }
}

if (!function_exists('print_layout_upper')) {
  function print_layout_upper(string $s): string { return mb_strtoupper(trim($s), 'UTF-8'); }
}

if (!function_exists('print_layout_job_data')) {
  /**
   * Tudo o que os modelos usam, a partir do trabalho da fila (comanda_print_job) e dos itens
   * (comanda_print_job_items). Só leitura; sempre da empresa do trabalho.
   */
  function print_layout_job_data(PDO $pdo, int $companyId, array $job, array $items): array {
    $origin = print_layout_job_origin($job);
    $codigo = trim((string)($job['comanda_codigo'] ?? ''));
    $d = [
      'origin' => $origin,
      'origin_label' => print_layout_origins()[$origin][1],
      'title' => $origin === 'delivery' ? $codigo : 'COMANDA ' . $codigo,
      'comanda_name' => trim((string)($job['comanda_nome'] ?? '')),
      'customer' => trim((string)($job['customer_name'] ?? '')),
      'phone' => trim((string)($job['customer_phone'] ?? '')),
      'group' => trim((string)($job['group_name'] ?? '')) ?: 'Cozinha',
      'job_id' => (int)($job['id'] ?? 0),
      'created' => '',
      'company' => '',
      'items' => [],
      'order_ref' => $origin === 'delivery' ? $codigo : 'Comanda ' . $codigo,
      'total' => '', 'payment' => '', 'address' => '', 'notes' => '', 'scheduled' => '', 'delivery_type' => '',
      'other_groups' => [],
    ];
    $ts = strtotime((string)($job['created_at'] ?? '')) ?: time();
    $d['created'] = date('d/m/Y H:i', $ts);
    try {
      $st = $pdo->prepare('SELECT name FROM companies WHERE id=? LIMIT 1');
      $st->execute([$companyId]);
      $d['company'] = trim((string)($st->fetchColumn() ?: ''));
    } catch (Throwable $e) {}
    foreach ($items as $it) {
      $d['items'][] = ['qty' => (float)($it['qtd'] ?? 0), 'name' => trim((string)($it['nome'] ?? 'Item')) ?: 'Item', 'obs' => trim((string)($it['observacao'] ?? ''))];
    }
    // Outros setores do mesmo pedido/comanda nesta leva (para "Este pedido tem ...").
    try {
      $key = (int)($job['pedido_id'] ?? 0) > 0 ? ['pedido_id', (int)$job['pedido_id']] : ((int)($job['public_order_id'] ?? 0) > 0 ? ['public_order_id', (int)$job['public_order_id']] : null);
      if ($key) {
        $st = $pdo->prepare('SELECT DISTINCT group_name FROM comanda_print_jobs WHERE company_id=? AND ' . $key[0] . '=? AND group_name<>?');
        $st->execute([$companyId, $key[1], (string)($job['group_name'] ?? '')]);
        $d['other_groups'] = array_values(array_filter(array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN) ?: [])));
      }
    } catch (Throwable $e) {}
    if ($origin === 'delivery') {
      try {
        $st = $pdo->prepare('SELECT * FROM pedidos WHERE company_id=? AND id=? LIMIT 1');
        $st->execute([$companyId, (int)$job['pedido_id']]);
        $p = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        if ($p) {
          $d['order_ref'] = 'Pedido #' . preg_replace('/^DELIVERY\s+/i', '', $codigo);
          $d['total'] = 'R$ ' . number_format((float)($p['total'] ?? 0), 2, ',', '.');
          $d['payment'] = trim((string)($p['forma_pagamento'] ?? ''));
          $d['delivery_type'] = strtolower(trim((string)($p['tipo_entrega'] ?? '')));
          $addr = trim((string)($p['endereco'] ?? ''));
          foreach (['numero' => ', ', 'complemento' => ' ', 'bairro' => ' - '] as $k => $sep) {
            $v = trim((string)($p[$k] ?? ''));
            if ($v !== '' && stripos($addr, $v) === false) $addr = $addr === '' ? $v : $addr . $sep . $v;
          }
          if (trim((string)($p['referencia'] ?? '')) !== '') $addr .= ' (Ref.: ' . trim((string)$p['referencia']) . ')';
          $d['address'] = $d['delivery_type'] === 'retirada' ? '' : $addr;
          foreach (['observacoes', 'observacao', 'obs'] as $c) {
            if (array_key_exists($c, $p)) { $d['notes'] = trim((string)$p[$c]); break; }
          }
          $sd = trim((string)($p['scheduled_delivery_date'] ?? ''));
          if ($sd !== '' && ($t = strtotime($sd))) {
            $d['scheduled'] = date('d/m/Y', $t) . (trim((string)($p['scheduled_delivery_time'] ?? '')) !== '' ? ' ' . substr(trim((string)$p['scheduled_delivery_time']), 0, 5) : '');
          }
        }
      } catch (Throwable $e) {}
    }
    return $d;
  }
}

if (!function_exists('print_layout_build')) {
  /** Linhas do impresso para um modelo, a partir de print_layout_job_data. */
  function print_layout_build(array $d, string $model, bool $showOrigin): array {
    $L = [];
    $add = static function (string $t, array $o = []) use (&$L): void { $L[] = ['t' => $t] + $o; };
    $sep = static function (string $c) use (&$L): void { $L[] = ['t' => '', 'f' => $c]; };
    $who = array_values(array_unique(array_filter([$d['comanda_name'], $d['customer']])));
    if ($model === 'preparo') {
      $add('ORDEM DE PREPARO', ['a' => 'c', 'b' => 1]);
      $add(print_layout_upper($d['title']), ['a' => 'c', 'b' => 1, 's' => 2]);
      $sub = implode(' - ', array_filter(array_merge($who, [$d['phone']])));
      if ($sub !== '') $add(print_layout_upper($sub), ['a' => 'c', 'b' => 1]);
      $add($d['created'], ['a' => 'c']);
      if ($showOrigin) { $sep('='); $add('*** ' . $d['origin_label'] . ' ***', ['a' => 'c', 'b' => 1, 's' => 3]); }
      $sep('=');
      $add(print_layout_upper($d['group']), ['a' => 'c', 'b' => 1, 's' => 2]);
      $sep('-');
      foreach ($d['items'] as $it) {
        $add(print_layout_qty($it['qty']) . 'x ' . print_layout_upper($it['name']), ['b' => 1, 's' => 3, 'p' => '   ']);
        if ($it['obs'] !== '') $add('> ' . $it['obs'], ['b' => 1, 'p' => '  ']);
        $sep('-');
      }
      $add('Impresso pelo modulo Comandas / Cozinha - Solicitacao #' . $d['job_id'], ['a' => 'c']);
      return $L;
    }
    if ($model === 'producao') {
      $total = 0.0;
      foreach ($d['items'] as $it) $total += max(0.0, (float)$it['qty']);
      $add(print_layout_upper($d['group']), ['a' => 'c', 'b' => 1, 's' => 2]);
      $add('GRUPO DE PRODUCAO', ['a' => 'c']);
      $add('Total do grupo: ' . print_layout_qty($total) . ' un', ['a' => 'c', 'b' => 1]);
      $sep('-');
      if ($showOrigin) $add('ORIGEM: ' . $d['origin_label'], ['b' => 1]);
      $add($d['order_ref'], ['b' => 1, 's' => 3]);
      foreach ($who as $w) $add($w);
      if ($d['phone'] !== '') $add('WhatsApp: ' . $d['phone']);
      if ($d['total'] !== '') $add('Total: ' . $d['total'], ['b' => 1]);
      if ($d['payment'] !== '') $add('Pagamento: ' . $d['payment'], ['b' => 1]);
      $add('Feito em: ' . $d['created']);
      if ($d['scheduled'] !== '') $add('Entrega prevista: ' . $d['scheduled'], ['b' => 1]);
      if ($d['delivery_type'] === 'retirada') $add('RETIRADA NO LOCAL', ['b' => 1]);
      if ($d['notes'] !== '') $add('Obs. pedido: ' . $d['notes'], ['b' => 1, 'p' => '  ']);
      if ($d['address'] !== '') $add('Entrega: ' . $d['address'], ['p' => '  ']);
      if ($d['other_groups']) $add('Este pedido tem ' . implode(' e ', array_map('print_layout_upper', $d['other_groups'])) . '.', ['b' => 1, 'p' => '  ']);
      $sep('=');
      $add('QTD  ITEM', ['b' => 1]);
      $sep('-');
      foreach ($d['items'] as $it) {
        $q = str_pad(print_layout_qty($it['qty']), 4, ' ', STR_PAD_RIGHT);
        $add($q . ' ' . print_layout_upper($it['name']), ['b' => 1, 'p' => '     ']);
        if ($it['obs'] !== '') $add('     > ' . $it['obs'], ['p' => '       ']);
        $sep('-');
      }
      return $L;
    }
    // Comanda: o mesmo impresso que o Agente sempre fez, com a origem.
    $add(print_layout_upper($d['group']), ['a' => 'c', 'b' => 1]);
    $add(print_layout_upper($d['title']), ['a' => 'c', 'b' => 1, 's' => 2]);
    if ($d['company'] !== '') $add($d['company'], ['a' => 'c']);
    $sep('-');
    if ($showOrigin) $add('ORIGEM: ' . $d['origin_label'], ['b' => 1]);
    if ($who) $add('CLIENTE: ' . implode(' - ', $who), ['p' => '  ']);
    if ($d['phone'] !== '') $add('CELULAR: ' . $d['phone']);
    $add('PEDIDO: ' . $d['created']);
    $add('SOLICITACAO: #' . $d['job_id']);
    $sep('-');
    foreach ($d['items'] as $it) {
      $add(print_layout_qty($it['qty']) . 'x ' . print_layout_upper($it['name']), ['b' => 1]);
      if ($it['obs'] !== '') $add('  > ' . $it['obs'], ['p' => '  > ']);
      $sep('.');
    }
    $add('FIM DO PEDIDO', ['a' => 'c']);
    return $L;
  }
}

if (!function_exists('print_layout_lines')) {
  /** [modelo efetivo, origem, texto da origem, linhas] de um trabalho da fila. Nunca lança erro. */
  function print_layout_lines(PDO $pdo, int $companyId, array $job, array $items, ?array $cfg = null): array {
    try {
      [$model, , $showOrigin] = print_layout_job_model($companyId, $job, $cfg);
      $d = print_layout_job_data($pdo, $companyId, $job, $items);
      return [$model, $d['origin'], $d['origin_label'], print_layout_build($d, $model, $showOrigin)];
    } catch (Throwable $e) {
      return ['comanda', print_layout_job_origin($job), '', []];
    }
  }
}

if (!function_exists('print_layout_wrap')) {
  /** Quebra o texto em linhas de até $width caracteres (mesma regra do Agente). */
  function print_layout_wrap(string $text, int $width, string $prefix = ''): array {
    $width = max(8, $width);
    $out = [];
    foreach (preg_split('/\r?\n/', $text) as $i => $para) {
      $rest = rtrim($para);
      $pre = $i === 0 ? '' : $prefix;
      if ($rest === '') { $out[] = $pre; continue; }
      while (mb_strlen($pre . $rest, 'UTF-8') > $width) {
        $avail = max(4, $width - mb_strlen($pre, 'UTF-8'));
        $chunk = mb_substr($rest, 0, $avail, 'UTF-8');
        $cut = mb_strrpos($chunk, ' ', 0, 'UTF-8');
        if ($cut === false || $cut < 1) $cut = $avail;
        $out[] = $pre . rtrim(mb_substr($rest, 0, $cut, 'UTF-8'));
        $rest = ltrim(mb_substr($rest, $cut, null, 'UTF-8'));
        $pre = $prefix;
      }
      $out[] = $pre . $rest;
    }
    return $out;
  }
}

if (!function_exists('print_layout_html')) {
  /** Impresso em HTML com a aparência da bobina (Monitor no navegador e exemplos da tela). */
  function print_layout_html(array $lines, int $columns = 42): string {
    $h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $html = '<div class="pl-ticket" style="--pl-cols:' . $columns . '">';
    foreach ($lines as $ln) {
      $s = (int)($ln['s'] ?? 1);
      $cls = 'pl-l' . (($ln['a'] ?? '') === 'c' ? ' pl-c' : '') . (!empty($ln['b']) ? ' pl-b' : '') . ($s === 2 ? ' pl-2' : ($s === 3 ? ' pl-3' : ''));
      if (($ln['f'] ?? '') !== '') { $html .= '<div class="pl-l pl-sep">' . $h(str_repeat((string)$ln['f'], $columns)) . '</div>'; continue; }
      $width = $s === 2 ? intdiv($columns, 2) : $columns;
      foreach (print_layout_wrap((string)($ln['t'] ?? ''), $width, (string)($ln['p'] ?? '')) as $part) {
        $html .= '<div class="' . $cls . '">' . ($part === '' ? '&nbsp;' : $h($part)) . '</div>';
      }
    }
    return $html . '</div>';
  }
}

if (!function_exists('print_layout_css')) {
  function print_layout_css(): string {
    return '.pl-ticket{font-family:"Courier New",Courier,monospace;font-size:13px;line-height:1.25;color:#000;background:#fff;width:calc(var(--pl-cols,42) * 1ch + 16px);max-width:100%;padding:8px;border:1px solid #cbd5e1;border-radius:6px;box-sizing:border-box;overflow:hidden}'
      . '.pl-l{white-space:pre;overflow:hidden}.pl-c{text-align:center}.pl-b{font-weight:900}.pl-2{font-size:2em;line-height:1.1}.pl-3{transform:scaleY(1.6);transform-origin:top left;margin-bottom:.78em}.pl-c.pl-3{transform-origin:top center}.pl-sep{color:#333}'
      . '@media print{.pl-ticket{border:0;border-radius:0;padding:0;width:auto}}';
  }
}

if (!function_exists('print_layout_sample')) {
  /** Exemplo para a tela de configuração (dados fictícios). */
  function print_layout_sample(string $origin, string $model, bool $showOrigin, string $company = ''): array {
    $origins = print_layout_origins();
    $d = [
      'origin' => $origin, 'origin_label' => $origins[$origin][1] ?? 'COMANDA',
      'title' => $origin === 'delivery' ? 'DELIVERY 125' : 'COMANDA 12',
      'comanda_name' => $origin === 'delivery' ? '' : 'Mesa 5',
      'customer' => 'Maria Silva', 'phone' => '(31) 99999-0000', 'group' => 'Cozinha', 'job_id' => 4821,
      'created' => date('d/m/Y H:i'), 'company' => $company,
      'items' => [['qty' => 2, 'name' => 'X-Burguer', 'obs' => 'Sem cebola'], ['qty' => 1, 'name' => 'Batata frita grande', 'obs' => '']],
      'order_ref' => $origin === 'delivery' ? 'Pedido #125' : 'Comanda 12',
      'total' => $origin === 'delivery' ? 'R$ 68,90' : '', 'payment' => $origin === 'delivery' ? 'Pix' : '',
      'address' => $origin === 'delivery' ? 'Rua das Flores, 120 - Centro' : '', 'notes' => '', 'scheduled' => '',
      'delivery_type' => $origin === 'delivery' ? 'entrega' : '', 'other_groups' => $origin === 'delivery' ? ['Bebidas'] : [],
    ];
    return print_layout_build($d, $model, $showOrigin);
  }
}
