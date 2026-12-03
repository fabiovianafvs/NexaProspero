<?php
declare(strict_types=1);

/*
 * Nexa Próspero - Agente de IA "Pedido de compra da obra pelo WhatsApp" (funções ico_*).
 *
 * O gestor de obra (celular autorizado em Configurações > Agentes de IA > Pedido de compra da obra) escolhe no menu
 * do robô do WhatsApp a opção com a ação "compras_obra", escolhe o Centro de Custo (a obra) e manda a lista de
 * produtos (texto, foto ou PDF). A IA:
 *  1. entende os itens (descrição, quantidade e unidade) — numa correção recebe os itens atuais e devolve a lista nova;
 *  2. acha produtos parecidos no cadastro (busca por palavras) e escolhe o mesmo produto, ou nenhum.
 * O robô mostra o que entendeu e pede confirmação (1 confirmar, 2 corrigir, 0 cancelar). Confirmado, cria a Lista de
 * Compras em rascunho com o centro de custo; o que não achou no cadastro vai para compras_lista_pendentes (o comprador
 * vincula ou descarta antes de cotar). Avisa os compradores escolhidos pelo Chat interno.
 * Requisitos: módulos Chatbot WhatsApp e Agentes de IA, IA disponível, migração "Compras - Pedido da obra pelo WhatsApp v1".
 * Sempre a empresa do WhatsApp (nunca de dados enviados); a IA só lê o cadastro de produtos e de centros de custo.
 */

require_once __DIR__ . '/ia_module.php';

const ICO_CFG_KEY = 'ia_compras_obra';
const ICO_AGENT = 'compras_obra';
const ICO_MAX_ITENS = 80;
const ICO_MAX_PEDIDOS_DIA = 20;     // pedidos (listas) por celular por dia
const ICO_MAX_LEITURAS = 8;         // leituras da IA por pedido (primeira + correções)

if (!function_exists('ico_ready')) {
  function ico_ready(PDO $pdo): bool {
    static $ok = null;
    if ($ok !== null) return $ok;
    try {
      $pdo->query('SELECT id FROM ia_obra_pedidos LIMIT 0');
      $pdo->query('SELECT id FROM compras_lista_pendentes LIMIT 0');
      $pdo->query('SELECT cost_center_id, origem, origem_info FROM compras_listas LIMIT 0');
      return $ok = true;
    } catch (Throwable $e) {
      return $ok = false;
    }
  }
}

if (!function_exists('ico_h')) {
  function ico_h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
}

if (!function_exists('ico_col')) {
  /** A coluna existe? (cache por requisição) */
  function ico_col(PDO $pdo, string $table, string $col): bool {
    static $cache = [];
    $k = $table . '.' . $col;
    if (isset($cache[$k])) return $cache[$k];
    try {
      $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
      $st->execute([$table, $col]);
      return $cache[$k] = (int)$st->fetchColumn() > 0;
    } catch (Throwable $e) {
      return $cache[$k] = false;
    }
  }
}

/* ------------------------------------------------------------------------- */
/* Configuração                                                               */
/* ------------------------------------------------------------------------- */

if (!function_exists('ico_phone_digits')) {
  /** Celular com DDD (só números, com 55). '' quando inválido. */
  function ico_phone_digits($v): string {
    $d = preg_replace('/\D+/', '', (string)$v) ?? '';
    if (strlen($d) === 10 || strlen($d) === 11) $d = '55' . $d;
    return (strlen($d) === 12 || strlen($d) === 13) && str_starts_with($d, '55') ? $d : '';
  }
  /** DDD + 8 últimos dígitos (com ou sem 55 e o 9º dígito). */
  function ico_phone_key($v): string {
    $d = preg_replace('/\D+/', '', (string)$v) ?? '';
    if (strlen($d) >= 12 && str_starts_with($d, '55')) $d = substr($d, 2);
    if (strlen($d) < 10) return '';
    return substr($d, 0, 2) . substr($d, -8);
  }
  function ico_phone_fmt(string $d): string {
    $n = strlen($d) >= 12 ? substr($d, 2) : $d;
    if (strlen($n) === 11) return '(' . substr($n, 0, 2) . ') ' . substr($n, 2, 5) . '-' . substr($n, 7);
    if (strlen($n) === 10) return '(' . substr($n, 0, 2) . ') ' . substr($n, 2, 4) . '-' . substr($n, 6);
    return $d;
  }
}

if (!function_exists('ico_defaults')) {
  function ico_defaults(): array {
    return [
      'enabled' => false,
      'gestores' => [],   // [{telefone, user_id, centros:[ids] (vazio = todos)}]
      'avisar' => [],     // usuários avisados pelo Chat interno a cada lista criada
    ];
  }
}

if (!function_exists('ico_config')) {
  function ico_config(PDO $pdo, int $companyId): array {
    $cfg = ico_defaults();
    try { $saved = config_store_get($pdo, $companyId, ICO_CFG_KEY); } catch (Throwable $e) { $saved = null; }
    if (is_array($saved)) {
      $cfg['enabled'] = !empty($saved['enabled']);
      $cfg['gestores'] = is_array($saved['gestores'] ?? null) ? $saved['gestores'] : [];
      $cfg['avisar'] = is_array($saved['avisar'] ?? null) ? $saved['avisar'] : [];
    }
    $g = [];
    foreach ($cfg['gestores'] as $row) {
      if (!is_array($row) || count($g) >= 50) continue;
      $tel = ico_phone_digits($row['telefone'] ?? '');
      $uid = (int)($row['user_id'] ?? 0);
      if ($tel === '' || $uid <= 0) continue;
      $cc = array_values(array_unique(array_filter(array_map('intval', (array)($row['centros'] ?? [])), static fn($x) => $x > 0)));
      $g[] = ['telefone' => $tel, 'user_id' => $uid, 'centros' => array_slice($cc, 0, 200)];
    }
    $cfg['gestores'] = $g;
    $cfg['avisar'] = array_slice(array_values(array_unique(array_filter(array_map('intval', $cfg['avisar']), static fn($x) => $x > 0))), 0, 20);
    return $cfg;
  }
  function ico_config_save(PDO $pdo, int $companyId, array $cfg): void {
    config_store_set($pdo, $companyId, ICO_CFG_KEY, [
      'enabled' => !empty($cfg['enabled']),
      'gestores' => array_values($cfg['gestores'] ?? []),
      'avisar' => array_values($cfg['avisar'] ?? []),
    ]);
  }
}

if (!function_exists('ico_gestor')) {
  /** Gestor autorizado pelo celular (DDD + 8 últimos dígitos), ou null. */
  function ico_gestor(array $cfg, string $phone): ?array {
    $key = ico_phone_key($phone);
    if ($key === '') return null;
    foreach ($cfg['gestores'] as $g) if (ico_phone_key($g['telefone']) === $key) return $g;
    return null;
  }
}

if (!function_exists('ico_user')) {
  /** Usuário ativo da empresa (id, name) ou null. */
  function ico_user(PDO $pdo, int $companyId, int $userId): ?array {
    if ($userId <= 0) return null;
    try {
      $st = $pdo->prepare('SELECT id, name FROM users WHERE id = ? AND company_id = ? AND is_active = 1 LIMIT 1');
      $st->execute([$userId, $companyId]);
      $r = $st->fetch(PDO::FETCH_ASSOC);
      return $r ?: null;
    } catch (Throwable $e) {
      return null;
    }
  }
}

if (!function_exists('ico_unavailable_reason')) {
  /** '' quando a empresa pode usar o agente agora; senão o motivo (para a tela e o log). */
  function ico_unavailable_reason(PDO $pdo, int $companyId, ?array $cfg = null): string {
    if (!ico_ready($pdo)) return 'Aplique a migração "Compras - Pedido da obra pelo WhatsApp v1" no Atualizador do Banco.';
    $r = ia_unavailable_reason($pdo, $companyId);
    if ($r !== '') return $r;
    try {
      if (!function_exists('saas_company_has_module')) require_once __DIR__ . '/saas_modules.php';
      if (!saas_company_has_module($pdo, $companyId, 'whatsapp_chatbot')) return 'Precisa do módulo Chatbot WhatsApp liberado para a empresa.';
    } catch (Throwable $e) {}
    $cfg = $cfg ?? ico_config($pdo, $companyId);
    if (!$cfg['enabled']) return 'O pedido de compra da obra está desligado em Configurações > Agentes de IA.';
    return '';
  }
}

/* ------------------------------------------------------------------------- */
/* Centros de custo (obras)                                                   */
/* ------------------------------------------------------------------------- */

if (!function_exists('ico_centros')) {
  /**
   * Centros de custo ativos da empresa que o gestor pode usar (lançáveis/analíticos quando a coluna existe).
   * $allowed vazio = todos. $busca filtra pelo nome/código. Ordem por nome. [{id, nome}]
   */
  function ico_centros(PDO $pdo, int $companyId, array $allowed = [], string $busca = '', int $limit = 300): array {
    $where = ['company_id = ?']; $args = [$companyId];
    if (ico_col($pdo, 'finance_cost_centers', 'active')) $where[] = 'COALESCE(active,1) = 1';
    if (ico_col($pdo, 'finance_cost_centers', 'is_analytic')) $where[] = 'COALESCE(is_analytic,1) = 1';
    $allowed = array_values(array_filter(array_map('intval', $allowed), static fn($x) => $x > 0));
    if ($allowed) { $where[] = 'id IN (' . implode(',', array_fill(0, count($allowed), '?')) . ')'; $args = array_merge($args, $allowed); }
    $hasCode = ico_col($pdo, 'finance_cost_centers', 'code');
    $busca = trim($busca);
    if ($busca !== '') {
      $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_substr($busca, 0, 60)) . '%';
      $where[] = '(name LIKE ? ESCAPE \'!\'' . ($hasCode ? ' OR code LIKE ? ESCAPE \'!\'' : '') . ')';
      $args[] = $like;
      if ($hasCode) $args[] = $like;
    }
    try {
      $st = $pdo->prepare('SELECT id, name' . ($hasCode ? ', code' : ", '' code") . ' FROM finance_cost_centers WHERE ' . implode(' AND ', $where) . ' ORDER BY name, id LIMIT ' . max(1, min(1000, $limit)));
      $st->execute($args);
      return array_map(static fn($r) => ['id' => (int)$r['id'], 'nome' => trim((string)$r['name']), 'codigo' => trim((string)($r['code'] ?? ''))], $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    } catch (Throwable $e) {
      return [];
    }
  }
}

if (!function_exists('ico_centro_nome')) {
  function ico_centro_nome(PDO $pdo, int $companyId, int $id): string {
    if ($id <= 0) return '';
    try {
      $st = $pdo->prepare('SELECT name FROM finance_cost_centers WHERE company_id = ? AND id = ? LIMIT 1');
      $st->execute([$companyId, $id]);
      return trim((string)($st->fetchColumn() ?: ''));
    } catch (Throwable $e) {
      return '';
    }
  }
}

/* ------------------------------------------------------------------------- */
/* Produtos: candidatos para a IA                                             */
/* ------------------------------------------------------------------------- */

if (!function_exists('ico_norm')) {
  function ico_norm(string $s): string {
    $s = mb_strtoupper(trim($s), 'UTF-8');
    $s = strtr($s, ['Á'=>'A','À'=>'A','Â'=>'A','Ã'=>'A','Ä'=>'A','É'=>'E','È'=>'E','Ê'=>'E','Ë'=>'E','Í'=>'I','Ì'=>'I','Î'=>'I','Ï'=>'I','Ó'=>'O','Ò'=>'O','Ô'=>'O','Õ'=>'O','Ö'=>'O','Ú'=>'U','Ù'=>'U','Û'=>'U','Ü'=>'U','Ç'=>'C','Ñ'=>'N','²'=>'2','³'=>'3']);
    return trim(preg_replace('/\s+/', ' ', preg_replace('/[^A-Z0-9,]+/', ' ', $s) ?? '') ?? '');
  }
  /** Palavras que ajudam a achar o produto (sem unidades e palavras genéricas), as maiores primeiro. */
  function ico_tokens(string $desc): array {
    static $stop = ['COM','SEM','PARA','POR','DAS','DOS','DE','DA','DO','UND','UNID','UNIDADE','UNIDADES','CXA','CAIXA','CAIXAS','PCT','PACOTE','PACOTES','SACO','SACOS',
      'LITRO','LITROS','KGS','UNI','PCS','PECA','PECAS','TIPO','REF','MOD','MODELO','METRO','METROS','BARRA','BARRAS','ROLO','ROLOS','LATA','LATAS','MILHEIRO','QUILO','QUILOS'];
    $out = [];
    foreach (explode(' ', str_replace(',', ' ', ico_norm($desc))) as $w) {
      if ($w === '' || in_array($w, $stop, true)) continue;
      if (strlen($w) < 3 && !ctype_digit($w)) continue;
      if (ctype_digit($w) && strlen($w) < 2) continue;
      $out[$w] = strlen($w) + (ctype_digit($w) ? -2 : 0);
    }
    arsort($out);
    // Chaves numéricas ("1000") viram inteiro no array: volta para texto.
    return array_map('strval', array_slice(array_keys($out), 0, 6));
  }
}

if (!function_exists('ico_product_select')) {
  function ico_product_select(PDO $pdo): string {
    $sel = 'p.id, p.nome';
    foreach (['categoria', 'unidade_estoque', 'ativo', 'numero_cadastro'] as $c) if (ico_col($pdo, 'produtos', $c)) $sel .= ', p.`' . $c . '`';
    return $sel;
  }
  function ico_product_where(PDO $pdo): string {
    $w = 'p.company_id = ?';
    if (ico_col($pdo, 'produtos', 'ativo')) $w .= ' AND COALESCE(p.ativo,1) = 1';
    if (ico_col($pdo, 'produtos', 'is_service')) $w .= ' AND COALESCE(p.is_service,0) = 0';
    return $w;
  }
}

if (!function_exists('ico_candidatos')) {
  /** Produtos ativos (não serviço) com nome parecido (até $limit), do mais parecido para o menos. */
  function ico_candidatos(PDO $pdo, int $companyId, string $desc, string $busca = '', int $limit = 8): array {
    $tokens = ico_tokens($busca !== '' ? $busca . ' ' . $desc : $desc);
    if (!$tokens) return [];
    $parts = []; $params = [$companyId];
    foreach ($tokens as $t) { $parts[] = 'p.nome LIKE ?'; $params[] = '%' . $t . '%'; }
    try {
      $st = $pdo->prepare('SELECT ' . ico_product_select($pdo) . ' FROM produtos p WHERE ' . ico_product_where($pdo) . ' AND (' . implode(' OR ', $parts) . ') LIMIT 400');
      $st->execute($params);
      $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
      return [];
    }
    $scored = [];
    foreach ($rows as $p) {
      $name = ' ' . str_replace(',', ' ', ico_norm((string)$p['nome'])) . ' ';
      $score = 0.0;
      foreach ($tokens as $i => $t) {
        if (str_contains($name, ' ' . $t . ' ')) $score += 2 - $i * 0.1;
        elseif (str_contains($name, $t)) $score += 1 - $i * 0.05;
      }
      if ($score > 0) $scored[] = [$score, $p];
    }
    usort($scored, static fn($a, $b) => $b[0] <=> $a[0] ?: strcmp((string)$a[1]['nome'], (string)$b[1]['nome']));
    return array_map(static fn($x) => $x[1], array_slice($scored, 0, $limit));
  }
}

if (!function_exists('ico_produtos_por_id')) {
  /** [id => produto] dos ids informados, só da empresa (e só ativos/não serviço). */
  function ico_produtos_por_id(PDO $pdo, int $companyId, array $ids): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn($x) => $x > 0)));
    if (!$ids) return [];
    $st = $pdo->prepare('SELECT ' . ico_product_select($pdo) . ' FROM produtos p WHERE ' . ico_product_where($pdo) . ' AND p.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
    $st->execute(array_merge([$companyId], $ids));
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $p) $out[(int)$p['id']] = $p;
    return $out;
  }
}

/* ------------------------------------------------------------------------- */
/* IA: entender a lista e achar os produtos                                   */
/* ------------------------------------------------------------------------- */

if (!function_exists('ico_ai_extrair')) {
  /**
   * Itens do pedido: [{descricao, quantidade, unidade, busca}]. $atuais = itens já entendidos (correção):
   * a IA devolve a lista COMPLETA depois da correção. $arquivo = ['path','mime'] de foto/PDF (opcional).
   */
  function ico_ai_extrair(PDO $pdo, int $companyId, string $texto, ?array $arquivo, array $atuais, string $ref): array {
    $schema = [
      'type' => 'object', 'additionalProperties' => false, 'required' => ['itens', 'aviso'],
      'properties' => [
        'itens' => ['type' => 'array', 'items' => [
          'type' => 'object', 'additionalProperties' => false, 'required' => ['descricao', 'quantidade', 'unidade', 'busca'],
          'properties' => [
            'descricao' => ['type' => 'string'],
            'quantidade' => ['type' => 'number'],
            'unidade' => ['type' => 'string'],
            'busca' => ['type' => 'string'],
          ],
        ]],
        'aviso' => ['type' => 'string'],
      ],
    ];
    $system = "Você ajuda o setor de compras de uma empresa (construção civil, obras e reformas) a entender pedidos de materiais "
      . "enviados pelo WhatsApp por gestores de obra. Leia a mensagem (e a foto ou PDF, se houver: pode ser uma lista escrita à mão) "
      . "e devolva os itens pedidos.\n"
      . "Regras:\n"
      . "- Um item por produto. Junte linhas repetidas do mesmo produto somando a quantidade.\n"
      . "- descricao: o produto como o gestor pediu, escrito por extenso e sem abreviações confusas (ex.: \"Cimento CP II 50 kg\", "
      . "\"Tijolo cerâmico 8 furos\"), sem a quantidade.\n"
      . "- quantidade: número (use ponto para decimais). Se não disser a quantidade, use 1.\n"
      . "- unidade: abreviação curta da unidade pedida (un, sc, m, m2, m3, kg, cx, pç, l, gl, br, rl, lt, mil, pct, tb, par); vazio se não houver.\n"
      . "- busca: 2 a 4 palavras-chave para achar o produto no cadastro (nome principal + medida/tipo), sem a quantidade.\n"
      . "- Ignore saudações, assinaturas, endereço, prazos e comentários que não são produto.\n"
      . "- aviso: frase curta se algo ficou ilegível ou ambíguo (ex.: \"Não entendi a linha 3\"); vazio se estiver tudo claro.\n"
      . "- Se não houver nenhum produto na mensagem, devolva itens vazio e explique em aviso.\n"
      . "- No máximo " . ICO_MAX_ITENS . " itens.";
    $user = '';
    if ($atuais) {
      $lista = [];
      foreach ($atuais as $i => $it) $lista[] = ($i + 1) . '. ' . rtrim(rtrim(number_format((float)$it['quantidade'], 3, '.', ''), '0'), '.') . ' ' . $it['unidade'] . ' - ' . $it['descricao'];
      $user .= "Itens já entendidos do pedido:\n" . implode("\n", $lista) . "\n\n"
        . "O gestor mandou uma CORREÇÃO ou um complemento (pode acrescentar, tirar ou mudar itens/quantidades; se ele mandou a lista inteira de novo, ela substitui a anterior). "
        . "Devolva a lista COMPLETA como deve ficar depois da correção.\n\n";
    }
    $user .= "Mensagem do gestor:\n" . (trim($texto) !== '' ? mb_substr(trim($texto), 0, 6000) : '(sem texto — veja o arquivo)');
    $opts = ['max_tokens' => 6000, 'timeout' => 90, 'ref' => $ref];
    if ($arquivo && !empty($arquivo['path']) && is_file((string)$arquivo['path'])) {
      $mime = strtolower((string)$arquivo['mime']);
      $bytes = (string)@file_get_contents((string)$arquivo['path']);
      if ($bytes !== '' && strlen($bytes) <= 9 * 1024 * 1024) {
        $block = $mime === 'application/pdf'
          ? ['type' => 'document', 'source' => ['type' => 'base64', 'media_type' => 'application/pdf', 'data' => base64_encode($bytes)]]
          : ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $mime, 'data' => base64_encode($bytes)]];
        $opts['content'] = [$block, ['type' => 'text', 'text' => $user]];
      }
    }
    $res = ia_claude_json($pdo, $companyId, ICO_AGENT, $system, $user, $schema, $opts);
    $out = [];
    foreach ((array)($res['itens'] ?? []) as $it) {
      if (!is_array($it) || count($out) >= ICO_MAX_ITENS) continue;
      $desc = mb_substr(trim(preg_replace('/\s+/', ' ', (string)($it['descricao'] ?? '')) ?? ''), 0, 200);
      if ($desc === '') continue;
      $q = round((float)($it['quantidade'] ?? 1), 3);
      if ($q <= 0 || $q > 999999999) $q = 1.0;
      $un = mb_substr(trim((string)($it['unidade'] ?? '')), 0, 10);
      $out[] = ['descricao' => $desc, 'quantidade' => $q, 'unidade' => $un, 'busca' => mb_substr(trim((string)($it['busca'] ?? '')), 0, 120)];
    }
    return [$out, mb_substr(trim((string)($res['aviso'] ?? '')), 0, 300)];
  }
}

if (!function_exists('ico_ai_vincular')) {
  /**
   * Para cada item sem produto, a IA escolhe entre os candidatos do cadastro o MESMO produto (ou nenhum).
   * Mantém o produto dos itens que não mudaram ($anteriores: chave descrição normalizada => product_id).
   * Devolve os itens com product_id (0 = não cadastrado) e sugestao_id (melhor candidato).
   */
  function ico_ai_vincular(PDO $pdo, int $companyId, array $itens, array $anteriores, string $ref): array {
    $ask = [];
    foreach ($itens as $i => &$it) {
      $it['product_id'] = 0; $it['sugestao_id'] = 0;
      $key = ico_norm($it['descricao']);
      if (!empty($anteriores[$key])) { $it['product_id'] = (int)$anteriores[$key]; continue; }
      $cands = ico_candidatos($pdo, $companyId, $it['descricao'], $it['busca']);
      if (!$cands) continue;
      $it['sugestao_id'] = (int)$cands[0]['id'];
      $ask[$i] = $cands;
    }
    unset($it);
    if ($ask) {
      $payload = [];
      foreach ($ask as $i => $cands) {
        $payload[] = [
          'item' => $i,
          'pedido' => $itens[$i]['descricao'] . ($itens[$i]['unidade'] !== '' ? ' (unidade pedida: ' . $itens[$i]['unidade'] . ')' : ''),
          'candidatos' => array_map(static fn($p) => ['id' => (int)$p['id'], 'nome' => (string)$p['nome'], 'grupo' => (string)($p['categoria'] ?? ''), 'unidade' => (string)($p['unidade_estoque'] ?? '')], $cands),
        ];
      }
      $schema = [
        'type' => 'object', 'additionalProperties' => false, 'required' => ['escolhas'],
        'properties' => ['escolhas' => ['type' => 'array', 'items' => [
          'type' => 'object', 'additionalProperties' => false, 'required' => ['item', 'product_id'],
          'properties' => ['item' => ['type' => 'integer'], 'product_id' => ['type' => 'integer']],
        ]]],
      ];
      $system = "Você liga os itens de um pedido de compra de materiais aos produtos do cadastro da empresa. Para cada item, escolha entre os "
        . "\"candidatos\" o produto que é o MESMO material pedido (mesmo tipo, medida, bitola, modelo e especificação). Diferença só de marca "
        . "pode ser aceita quando o pedido não cita marca. Se nenhum candidato for o mesmo material (medida, tipo ou especificação diferentes), "
        . "responda product_id = 0. Não escolha um produto só porque é parecido. Responda uma escolha para cada item recebido.";
      try {
        $res = ia_claude_json($pdo, $companyId, ICO_AGENT, $system, json_encode(['itens' => $payload], JSON_UNESCAPED_UNICODE), $schema, ['max_tokens' => 3000, 'timeout' => 90, 'ref' => $ref]);
        foreach ((array)($res['escolhas'] ?? []) as $e) {
          $i = (int)($e['item'] ?? -1); $pid = (int)($e['product_id'] ?? 0);
          if (!isset($ask[$i]) || $pid <= 0) continue;
          foreach ($ask[$i] as $c) if ((int)$c['id'] === $pid) { $itens[$i]['product_id'] = $pid; break; }
        }
      } catch (Throwable $e) {
        // Sem a escolha da IA os itens ficam "não cadastrados" (com a sugestão) para o comprador vincular.
        error_log('[ia_compras_obra] vincular: ' . $e->getMessage());
      }
    }
    // Confere que os produtos ainda existem (ativos) na empresa.
    $prods = ico_produtos_por_id($pdo, $companyId, array_merge(array_column($itens, 'product_id'), array_column($itens, 'sugestao_id')));
    foreach ($itens as &$it) {
      if ($it['product_id'] > 0 && !isset($prods[$it['product_id']])) $it['product_id'] = 0;
      if ($it['sugestao_id'] > 0 && !isset($prods[$it['sugestao_id']])) $it['sugestao_id'] = 0;
      $p = $it['product_id'] > 0 ? $prods[$it['product_id']] : null;
      $it['produto_nome'] = $p ? (string)$p['nome'] : '';
      $it['produto_unidade'] = $p ? (string)($p['unidade_estoque'] ?? '') : '';
    }
    unset($it);
    return $itens;
  }
}

/* ------------------------------------------------------------------------- */
/* Pedido (rascunho da conversa) e criação da Lista de Compras               */
/* ------------------------------------------------------------------------- */

if (!function_exists('ico_pedido')) {
  function ico_pedido(PDO $pdo, int $companyId, int $id): ?array {
    if ($id <= 0) return null;
    $st = $pdo->prepare('SELECT * FROM ia_obra_pedidos WHERE company_id = ? AND id = ? LIMIT 1');
    $st->execute([$companyId, $id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) return null;
    $r['itens'] = json_decode((string)($r['itens_json'] ?? ''), true) ?: [];
    return $r;
  }
  function ico_pedido_set(PDO $pdo, int $companyId, int $id, array $f): void {
    $allowed = ['status', 'texto', 'itens_json', 'lista_id', 'itens_total', 'itens_pendentes', 'erro', 'cost_center_id', 'cost_center_nome'];
    $sets = []; $args = [];
    foreach ($f as $k => $v) {
      if (!in_array($k, $allowed, true)) continue;
      $sets[] = '`' . $k . '` = ?'; $args[] = $v;
    }
    if (!$sets) return;
    $pdo->prepare('UPDATE ia_obra_pedidos SET ' . implode(', ', $sets) . ', updated_at = ? WHERE company_id = ? AND id = ?')
      ->execute(array_merge($args, [date('Y-m-d H:i:s'), $companyId, $id]));
  }
  function ico_pedidos_hoje(PDO $pdo, int $companyId, string $telefone): int {
    $st = $pdo->prepare("SELECT COUNT(*) FROM ia_obra_pedidos WHERE company_id = ? AND telefone = ? AND created_at >= ? AND status <> 'CANCELADO'");
    $st->execute([$companyId, $telefone, date('Y-m-d 00:00:00')]);
    return (int)$st->fetchColumn();
  }
}

if (!function_exists('ico_qtd_fmt')) {
  function ico_qtd_fmt(float $q): string {
    $s = number_format($q, 3, ',', '.');
    return rtrim(rtrim($s, '0'), ',');
  }
}

if (!function_exists('ico_resumo_texto')) {
  /** Texto do WhatsApp com o que a IA entendeu e as opções de confirmação. */
  function ico_resumo_texto(array $pedido, string $aviso = ''): string {
    $itens = (array)$pedido['itens'];
    $lin = [];
    $pend = 0;
    foreach ($itens as $i => $it) {
      $q = ico_qtd_fmt((float)$it['quantidade']) . ($it['unidade'] !== '' ? ' ' . $it['unidade'] : '');
      if ((int)$it['product_id'] > 0) {
        $lin[] = ($i + 1) . '. ' . $q . ' — ' . $it['produto_nome'] . ' ✅';
      } else {
        $pend++;
        $lin[] = ($i + 1) . '. ' . $q . ' — ' . $it['descricao'] . ' ⚠️ _não cadastrado_';
      }
    }
    $t = "*Obra:* " . ($pedido['cost_center_nome'] ?: '-') . "\n*Itens que entendi (" . count($itens) . "):*\n" . implode("\n", $lin);
    if ($pend > 0) $t .= "\n\n⚠️ " . ($pend === 1 ? '1 item não foi achado no cadastro: ele entra' : $pend . ' itens não foram achados no cadastro: eles entram') . " na lista assim mesmo e o setor de compras confere.";
    if ($aviso !== '') $t .= "\n\nℹ️ " . $aviso;
    $t .= "\n\nResponda:\n*1* - Confirmar e criar a lista\n*2* - Corrigir (mande o que mudar)\n*0* - Cancelar";
    return $t;
  }
}

if (!function_exists('ico_interpretar')) {
  /**
   * Lê a mensagem (texto e/ou arquivo), atualiza os itens do pedido e devolve [pedido atualizado, aviso].
   * Correção = manda os itens atuais junto e mantém o produto dos itens que não mudaram.
   */
  function ico_interpretar(PDO $pdo, int $companyId, array $pedido, string $texto, ?array $arquivo): array {
    $atuais = (array)$pedido['itens'];
    $ref = 'obra#' . (int)$pedido['id'];
    [$itens, $aviso] = ico_ai_extrair($pdo, $companyId, $texto, $arquivo, $atuais, $ref);
    if (!$itens) return [$pedido, $aviso !== '' ? $aviso : 'Não achei produtos na mensagem.'];
    $anteriores = [];
    foreach ($atuais as $it) if ((int)($it['product_id'] ?? 0) > 0) $anteriores[ico_norm((string)$it['descricao'])] = (int)$it['product_id'];
    $itens = ico_ai_vincular($pdo, $companyId, $itens, $anteriores, $ref);
    $txt = trim((string)($pedido['texto'] ?? ''));
    $novo = trim($texto) !== '' ? trim($texto) : '[arquivo]';
    $txt = mb_substr(($txt !== '' ? $txt . "\n---\n" : '') . $novo, 0, 60000);
    $pend = count(array_filter($itens, static fn($x) => (int)$x['product_id'] <= 0));
    ico_pedido_set($pdo, $companyId, (int)$pedido['id'], [
      'texto' => $txt, 'itens_json' => json_encode($itens, JSON_UNESCAPED_UNICODE), 'itens_total' => count($itens), 'itens_pendentes' => $pend, 'erro' => null,
    ]);
    $pedido['itens'] = $itens; $pedido['texto'] = $txt; $pedido['itens_total'] = count($itens); $pedido['itens_pendentes'] = $pend;
    return [$pedido, $aviso];
  }
}

if (!function_exists('ico_criar_lista')) {
  /**
   * Cria a Lista de Compras (rascunho) do pedido: produtos achados em compras_lista_itens (mesmo produto = soma),
   * os não cadastrados em compras_lista_pendentes. Idempotente: pedido já criado devolve a mesma lista.
   * Devolve ['lista_id','itens','pendentes'].
   */
  function ico_criar_lista(PDO $pdo, int $companyId, int $pedidoId, string $gestorNome): array {
    $pdo->beginTransaction();
    try {
      $st = $pdo->prepare('SELECT * FROM ia_obra_pedidos WHERE company_id = ? AND id = ? FOR UPDATE');
      $st->execute([$companyId, $pedidoId]);
      $p = $st->fetch(PDO::FETCH_ASSOC);
      if (!$p) throw new RuntimeException('Pedido não encontrado.');
      if ((string)$p['status'] === 'CRIADA' && (int)$p['lista_id'] > 0) {
        $pdo->commit();
        return ['lista_id' => (int)$p['lista_id'], 'itens' => (int)$p['itens_total'] - (int)$p['itens_pendentes'], 'pendentes' => (int)$p['itens_pendentes'], 'repetido' => true];
      }
      if ((string)$p['status'] !== 'RASCUNHO') throw new RuntimeException('Este pedido não está mais aberto.');
      $itens = json_decode((string)$p['itens_json'], true) ?: [];
      if (!$itens) throw new RuntimeException('O pedido está sem itens.');
      $userId = (int)$p['user_id'];
      if (!ico_user($pdo, $companyId, $userId)) throw new RuntimeException('O usuário do Nexa ligado a este celular está inativo.');
      $ccId = (int)$p['cost_center_id'];
      $ccNome = (string)($p['cost_center_nome'] ?? '');
      $prods = ico_produtos_por_id($pdo, $companyId, array_column($itens, 'product_id'));
      $somas = []; $pend = [];
      foreach ($itens as $it) {
        $pid = (int)($it['product_id'] ?? 0);
        $q = round((float)($it['quantidade'] ?? 0), 3);
        if ($q <= 0) $q = 1.0;
        if ($pid > 0 && isset($prods[$pid])) $somas[$pid] = round(($somas[$pid] ?? 0) + $q, 3);
        else $pend[] = $it + ['quantidade' => $q];
      }
      $nome = mb_substr('Obra ' . ($ccNome !== '' ? $ccNome : '#' . $ccId) . ' — ' . $gestorNome . ' — ' . date('d/m/Y'), 0, 120);
      $info = mb_substr('WhatsApp: ' . $gestorNome . ' ' . ico_phone_fmt((string)$p['telefone']) . ' · pedido #' . $pedidoId, 0, 190);
      $pdo->prepare("INSERT INTO compras_listas (company_id, nome, status, created_by, cost_center_id, origem, origem_info, created_at, updated_at) VALUES (?,?,'rascunho',?,?,'WHATSAPP',?,NOW(),NOW())")
        ->execute([$companyId, $nome, $userId, $ccId > 0 ? $ccId : null, $info]);
      $listaId = (int)$pdo->lastInsertId();
      $ins = $pdo->prepare('INSERT INTO compras_lista_itens (lista_id, company_id, produto_id, quantidade, created_at, updated_at) VALUES (?,?,?,?,NOW(),NOW())');
      foreach ($somas as $pid => $q) $ins->execute([$listaId, $companyId, $pid, number_format(min($q, 999999999), 3, '.', '')]);
      $insP = $pdo->prepare("INSERT INTO compras_lista_pendentes (company_id, lista_id, descricao, quantidade, unidade, sugestao_produto_id, status, created_at) VALUES (?,?,?,?,?,?,'PENDENTE',NOW())");
      foreach ($pend as $it) {
        $insP->execute([$companyId, $listaId, mb_substr((string)$it['descricao'], 0, 255), number_format(min((float)$it['quantidade'], 999999999), 3, '.', ''),
          mb_substr((string)($it['unidade'] ?? ''), 0, 20) ?: null, (int)($it['sugestao_id'] ?? 0) ?: null]);
      }
      ico_pedido_set($pdo, $companyId, $pedidoId, ['status' => 'CRIADA', 'lista_id' => $listaId, 'itens_pendentes' => count($pend)]);
      $pdo->commit();
      return ['lista_id' => $listaId, 'itens' => count($somas), 'pendentes' => count($pend), 'repetido' => false];
    } catch (Throwable $e) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      throw $e;
    }
  }
}

if (!function_exists('ico_avisar_compradores')) {
  /** Avisa pelo Chat interno (em nome do gestor) os usuários marcados na configuração. Nunca lança erro. */
  function ico_avisar_compradores(PDO $pdo, int $companyId, array $cfg, int $fromUid, string $texto): int {
    $n = 0;
    try {
      $f = __DIR__ . '/chat_interno.php';
      if (!function_exists('chat_send')) { if (!is_file($f)) return 0; require_once $f; }
      if (!function_exists('chat_ready') || !chat_ready($pdo)) return 0;
      $users = chat_users($pdo, $companyId);
      if (!isset($users[$fromUid])) return 0;
      foreach ($cfg['avisar'] as $to) {
        $to = (int)$to;
        if ($to <= 0 || $to === $fromUid || !isset($users[$to])) continue;
        $conv = chat_open_direct($pdo, $companyId, $fromUid, $to);
        chat_send($pdo, $companyId, $fromUid, $conv, $texto);
        $n++;
      }
    } catch (Throwable $e) {
      error_log('[ia_compras_obra] aviso pelo chat: ' . $e->getMessage());
    }
    return $n;
  }
}

/* ------------------------------------------------------------------------- */
/* Conversa no WhatsApp (chamado pelo robô: config/whatsapp_chatbot.php)      */
/* ------------------------------------------------------------------------- */

if (!function_exists('ico_bot_states')) {
  /** Estados da conversa deste agente (o robô libera foto/arquivo e não trata saudação como "menu" neles). */
  function ico_bot_states(): array { return ['OBRA_CC', 'OBRA_LISTA', 'OBRA_CONFIRMA']; }
}

if (!function_exists('ico_bot_send')) {
  function ico_bot_send(PDO $pdo, int $companyId, array $ctx, string $text): void {
    whatsapp_chat_send_text($pdo, $companyId, $ctx, $text);
  }
  function ico_bot_menu(PDO $pdo, int $companyId, array $ctx, array $botCfg, int $chatId, string $text = ''): void {
    whatsapp_chat_update($pdo, $companyId, $chatId, ['state' => 'MENU', 'data' => []]);
    if ($text !== '') ico_bot_send($pdo, $companyId, $ctx, $text);
  }
}

if (!function_exists('ico_bot_lista_centros')) {
  /** Mostra a lista numerada de obras e guarda os ids na conversa. */
  function ico_bot_lista_centros(PDO $pdo, int $companyId, array $ctx, int $chatId, array $centros, string $titulo): void {
    $lin = [];
    foreach ($centros as $i => $c) $lin[] = '*' . ($i + 1) . '* - ' . $c['nome'];
    ico_bot_send($pdo, $companyId, $ctx, $titulo . "\n\n" . implode("\n", $lin) . "\n\nResponda com o *número* da obra (ou parte do nome para procurar). *0* cancela.");
    whatsapp_chat_update($pdo, $companyId, $chatId, ['state' => 'OBRA_CC', 'data' => ['ico' => ['cc' => array_column($centros, 'id')]]]);
  }
}

if (!function_exists('ico_bot_escolheu_centro')) {
  function ico_bot_escolheu_centro(PDO $pdo, int $companyId, array $ctx, array $chat, array $gestor, array $centro): string {
    $tel = ico_phone_digits($ctx['phone'] ?: (string)($chat['phone'] ?? '')) ?: (string)$gestor['telefone'];
    $pdo->prepare("INSERT INTO ia_obra_pedidos (company_id, user_id, telefone, chat_id, cost_center_id, cost_center_nome, status, created_at, updated_at) VALUES (?,?,?,?,?,?,'RASCUNHO',?,?)")
      ->execute([$companyId, (int)$gestor['user_id'], $tel, (int)$chat['id'], (int)$centro['id'], mb_substr($centro['nome'], 0, 180), date('Y-m-d H:i:s'), date('Y-m-d H:i:s')]);
    $pid = (int)$pdo->lastInsertId();
    whatsapp_chat_update($pdo, $companyId, (int)$chat['id'], ['state' => 'OBRA_LISTA', 'data' => ['ico' => ['pedido' => $pid, 'n' => 0]]]);
    ico_bot_send($pdo, $companyId, $ctx, "🏗️ Obra: *" . $centro['nome'] . "*\n\nAgora mande a *lista dos produtos* que você precisa, com as quantidades. Pode ser digitada ou uma *foto* da lista.\n\nExemplo:\n10 sacos de cimento CP II\n3 m³ de areia média\n500 tijolos 8 furos\n\n*0* cancela.");
    return 'obra: centro ' . (int)$centro['id'];
  }
}

if (!function_exists('ico_bot_start')) {
  /** Ação "compras_obra" do menu do robô. */
  function ico_bot_start(PDO $pdo, int $companyId, array $ctx, array $botCfg, array $chat, string $msg): string {
    $chatId = (int)$chat['id'];
    $cfg = ico_config($pdo, $companyId);
    $phone = (string)($ctx['phone'] ?: ($chat['phone'] ?? ''));
    $gestor = ico_gestor($cfg, $phone);
    if (!$gestor || !ico_user($pdo, $companyId, (int)$gestor['user_id'])) {
      ico_bot_menu($pdo, $companyId, $ctx, $botCfg, $chatId, "Esta opção é só para os gestores de obra cadastrados pela empresa. 🙂\nDigite *menu* para ver as outras opções.");
      return 'obra: número não autorizado';
    }
    $reason = ico_unavailable_reason($pdo, $companyId, $cfg);
    if ($reason !== '') {
      error_log('[ia_compras_obra] empresa ' . $companyId . ': ' . $reason);
      ico_bot_menu($pdo, $companyId, $ctx, $botCfg, $chatId, "No momento não consigo receber pedidos de compra por aqui. Fale com o escritório, por favor.\nDigite *menu* para voltar.");
      return 'obra: indisponível';
    }
    if (ico_pedidos_hoje($pdo, $companyId, ico_phone_digits($phone)) >= ICO_MAX_PEDIDOS_DIA) {
      ico_bot_menu($pdo, $companyId, $ctx, $botCfg, $chatId, "Você já fez muitos pedidos hoje por aqui. Fale com o setor de compras, por favor.\nDigite *menu* para voltar.");
      return 'obra: limite do dia';
    }
    if ($msg !== '') ico_bot_send($pdo, $companyId, $ctx, $msg);
    $centros = ico_centros($pdo, $companyId, $gestor['centros'], '', 31);
    if (!$centros) {
      ico_bot_menu($pdo, $companyId, $ctx, $botCfg, $chatId, "Não há obras (centros de custo) liberadas para você. Fale com o escritório, por favor.\nDigite *menu* para voltar.");
      return 'obra: sem centros de custo';
    }
    if (count($centros) === 1) return ico_bot_escolheu_centro($pdo, $companyId, $ctx, $chat, $gestor, $centros[0]);
    if (count($centros) > 30) {
      ico_bot_send($pdo, $companyId, $ctx, "🏗️ Para qual *obra* é o pedido?\nDigite *parte do nome* da obra (centro de custo) para eu procurar. *0* cancela.");
      whatsapp_chat_update($pdo, $companyId, $chatId, ['state' => 'OBRA_CC', 'data' => ['ico' => ['cc' => []]]]);
      return 'obra: pede o nome da obra';
    }
    ico_bot_lista_centros($pdo, $companyId, $ctx, $chatId, $centros, "🏗️ Para qual *obra* é o pedido?");
    return 'obra: lista de obras';
  }
}

if (!function_exists('ico_bot_arquivo')) {
  /** Foto (JPG/PNG/WEBP/GIF) ou PDF da última mensagem recebida na conversa, se houver. ['path','mime'] ou null. */
  function ico_bot_arquivo(PDO $pdo, int $companyId, int $chatId): ?array {
    try {
      $st = $pdo->prepare("SELECT media_path, media_mime FROM whatsapp_bot_messages WHERE company_id = ? AND session_id = ? AND direction = 'IN' ORDER BY id DESC LIMIT 1");
      $st->execute([$companyId, $chatId]);
      $r = $st->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
      return null;
    }
    if (!$r || empty($r['media_path'])) return null;
    $mime = strtolower(trim(explode(';', (string)$r['media_mime'])[0]));
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'application/pdf'], true)) return ['erro' => 'tipo'];
    $path = function_exists('whatsapp_media_path') ? whatsapp_media_path($companyId, (string)$r['media_path']) : null;
    return $path ? ['path' => $path, 'mime' => $mime] : null;
  }
}

if (!function_exists('ico_bot_step')) {
  /** Um passo da conversa nos estados OBRA_* (chamado por whatsapp_bot_step). */
  function ico_bot_step(PDO $pdo, int $companyId, array $ctx, array $botCfg, array $chat, string $state, string $text, string $type): string {
    $chatId = (int)$chat['id'];
    $data = is_array($chat['data'] ?? null) ? $chat['data'] : [];
    $ico = is_array($data['ico'] ?? null) ? $data['ico'] : [];
    $norm = function_exists('whatsapp_bot_normalize') ? whatsapp_bot_normalize($text) : mb_strtolower(trim($text), 'UTF-8');
    $cfg = ico_config($pdo, $companyId);
    $phone = (string)($ctx['phone'] ?: ($chat['phone'] ?? ''));
    $gestor = ico_gestor($cfg, $phone);
    $pedido = ico_pedido($pdo, $companyId, (int)($ico['pedido'] ?? 0));
    $cancel = in_array(trim($norm), ['0', 'cancelar', 'cancela'], true);

    if (!$gestor || ico_unavailable_reason($pdo, $companyId, $cfg) !== '') {
      if ($pedido && $pedido['status'] === 'RASCUNHO') ico_pedido_set($pdo, $companyId, (int)$pedido['id'], ['status' => 'CANCELADO', 'erro' => 'agente desligado ou celular sem autorização']);
      ico_bot_menu($pdo, $companyId, $ctx, $botCfg, $chatId, "Não consigo continuar este pedido de compra por aqui. Fale com o escritório, por favor.\nDigite *menu* para voltar.");
      return 'obra: indisponível';
    }

    if ($state === 'OBRA_CC') {
      if ($cancel) { ico_bot_menu($pdo, $companyId, $ctx, $botCfg, $chatId, "Pedido cancelado. Digite *menu* para ver as opções."); return 'obra: cancelado'; }
      $ids = array_values(array_map('intval', (array)($ico['cc'] ?? [])));
      $t = trim($text);
      if ($t !== '' && ctype_digit($t)) {
        $n = (int)$t;
        if ($n >= 1 && isset($ids[$n - 1])) {
          $c = ico_centros($pdo, $companyId, [$ids[$n - 1]]);
          // O centro precisa continuar liberado para o gestor.
          if ($c && (!$gestor['centros'] || in_array($c[0]['id'], $gestor['centros'], true))) return ico_bot_escolheu_centro($pdo, $companyId, $ctx, $chat, $gestor, $c[0]);
        }
        ico_bot_send($pdo, $companyId, $ctx, "Número inválido. Responda com o número de uma obra da lista, ou parte do nome. *0* cancela.");
        return 'obra: número inválido';
      }
      if (mb_strlen($t) < 2) { ico_bot_send($pdo, $companyId, $ctx, "Digite o *número* ou parte do *nome* da obra. *0* cancela."); return 'obra: aguardando obra'; }
      $found = ico_centros($pdo, $companyId, $gestor['centros'], $t, 31);
      if (!$found) { ico_bot_send($pdo, $companyId, $ctx, "Não achei obra com \"" . mb_substr($t, 0, 40) . "\". Tente outra parte do nome. *0* cancela."); return 'obra: busca sem resultado'; }
      if (count($found) === 1) return ico_bot_escolheu_centro($pdo, $companyId, $ctx, $chat, $gestor, $found[0]);
      if (count($found) > 30) { ico_bot_send($pdo, $companyId, $ctx, "Achei muitas obras com \"" . mb_substr($t, 0, 40) . "\". Digite mais do nome. *0* cancela."); return 'obra: busca ampla'; }
      ico_bot_lista_centros($pdo, $companyId, $ctx, $chatId, $found, "Achei estas obras:");
      return 'obra: lista filtrada';
    }

    if (!$pedido || $pedido['status'] !== 'RASCUNHO') {
      ico_bot_menu($pdo, $companyId, $ctx, $botCfg, $chatId, "Este pedido não está mais aberto. Digite *menu* para começar de novo.");
      return 'obra: pedido fechado';
    }
    $pedidoId = (int)$pedido['id'];

    if ($cancel) {
      ico_pedido_set($pdo, $companyId, $pedidoId, ['status' => 'CANCELADO']);
      ico_bot_menu($pdo, $companyId, $ctx, $botCfg, $chatId, "Pedido cancelado. Nada foi enviado ao setor de compras.\nDigite *menu* para ver as opções.");
      return 'obra: cancelado';
    }

    if ($state === 'OBRA_CONFIRMA') {
      if (in_array(trim($norm), ['1', 'sim', 's', 'confirmo', 'confirmar', 'ok'], true)) {
        $gestorUser = ico_user($pdo, $companyId, (int)$gestor['user_id']);
        $gNome = trim((string)($gestorUser['name'] ?? '')) ?: 'Gestor';
        try {
          $r = ico_criar_lista($pdo, $companyId, $pedidoId, $gNome);
        } catch (Throwable $e) {
          ico_pedido_set($pdo, $companyId, $pedidoId, ['erro' => mb_substr($e->getMessage(), 0, 250)]);
          ico_bot_send($pdo, $companyId, $ctx, "Não consegui criar a lista agora (" . $e->getMessage() . "). Tente responder *1* de novo em instantes, ou *0* para cancelar.");
          return 'obra: erro ao criar ' . $e->getMessage();
        }
        whatsapp_chat_update($pdo, $companyId, $chatId, ['state' => 'MENU', 'data' => []]);
        $listaId = (int)$r['lista_id'];
        $tot = (int)$r['itens'] + (int)$r['pendentes'];
        ico_bot_send($pdo, $companyId, $ctx, "✅ Pedido recebido! Lista de Compras *nº " . $listaId . "* criada para a obra *" . $pedido['cost_center_nome'] . "* com " . $tot . ($tot === 1 ? ' item' : ' itens') . ".\nO setor de compras já foi avisado e vai fazer a cotação.\n\nDigite *menu* para ver as outras opções.");
        if (function_exists('whatsapp_chat_log')) whatsapp_chat_log($pdo, $companyId, $chat, 'OUT', 'sistema', 'Lista de Compras nº ' . $listaId . ' criada pelo agente de IA (pedido da obra ' . $pedido['cost_center_nome'] . ', ' . $tot . ' itens' . ($r['pendentes'] ? ', ' . $r['pendentes'] . ' não cadastrados' : '') . ').');
        if (empty($r['repetido'])) {
          $aviso = "🏗️ Nova Lista de Compras nº " . $listaId . " pelo WhatsApp\nObra: " . $pedido['cost_center_nome'] . "\nPedido por: " . $gNome
            . "\n" . (int)$r['itens'] . ' produto(s)' . ($r['pendentes'] ? ' e ' . (int)$r['pendentes'] . ' item(ns) não cadastrado(s) para vincular' : '')
            . "\nAbrir: compras_lista_editar.php?id=" . $listaId;
          ico_avisar_compradores($pdo, $companyId, $cfg, (int)$gestor['user_id'], $aviso);
        }
        return 'obra: lista ' . $listaId;
      }
      if (trim($norm) === '2' || in_array(trim($norm), ['corrigir', 'alterar', 'mudar'], true)) {
        ico_bot_send($pdo, $companyId, $ctx, "Mande o que quer mudar. Exemplos:\n• _tira a areia_\n• _o cimento são 20 sacos_\n• _acrescenta 2 caixas de prego 18x27_\nOu mande a lista inteira de novo (texto ou foto). *0* cancela.");
        return 'obra: pede correção';
      }
      // Qualquer outra mensagem (texto ou foto) é uma correção.
    }

    // OBRA_LISTA (primeira leitura) ou correção no OBRA_CONFIRMA.
    if (in_array($type, ['audio', 'ptt'], true)) {
      ico_bot_send($pdo, $companyId, $ctx, "Ainda não consigo ouvir áudio. 🙏 Mande a lista *digitada* ou uma *foto* dela. *0* cancela.");
      return 'obra: áudio';
    }
    $arquivo = in_array($type, ['image', 'document', 'sticker'], true) || trim($text) === '' ? ico_bot_arquivo($pdo, $companyId, $chatId) : null;
    if (is_array($arquivo) && isset($arquivo['erro'])) {
      ico_bot_send($pdo, $companyId, $ctx, "Esse tipo de arquivo eu não consigo ler. Mande a lista *digitada*, uma *foto* ou um *PDF*. *0* cancela.");
      return 'obra: arquivo não suportado';
    }
    if (trim($text) === '' && !$arquivo) {
      ico_bot_send($pdo, $companyId, $ctx, "Mande a lista dos produtos com as quantidades (texto ou foto). *0* cancela.");
      return 'obra: sem lista';
    }
    $n = (int)($ico['n'] ?? 0);
    if ($n >= ICO_MAX_LEITURAS) {
      ico_bot_send($pdo, $companyId, $ctx, "Já fiz muitas correções neste pedido. Responda *1* para criar a lista como está (o setor de compras pode ajustar) ou *0* para cancelar.");
      return 'obra: limite de leituras';
    }
    ico_bot_send($pdo, $companyId, $ctx, $n === 0 ? "Recebi! Estou montando a lista... ⏳" : "Certo, estou ajustando a lista... ⏳");
    try {
      [$pedido, $aviso] = ico_interpretar($pdo, $companyId, $pedido, $text, $arquivo);
    } catch (Throwable $e) {
      ico_pedido_set($pdo, $companyId, $pedidoId, ['erro' => mb_substr($e->getMessage(), 0, 250)]);
      error_log('[ia_compras_obra] empresa ' . $companyId . ' pedido ' . $pedidoId . ': ' . $e->getMessage());
      ico_bot_send($pdo, $companyId, $ctx, "Não consegui ler a lista agora. 😕 Tente mandar de novo em instantes (texto ou foto), ou *0* para cancelar.");
      whatsapp_chat_update($pdo, $companyId, $chatId, ['data' => ['ico' => ['pedido' => $pedidoId, 'n' => $n + 1]]]);
      return 'obra: erro da IA';
    }
    whatsapp_chat_update($pdo, $companyId, $chatId, ['data' => ['ico' => ['pedido' => $pedidoId, 'n' => $n + 1]]]);
    if (!$pedido['itens']) {
      ico_bot_send($pdo, $companyId, $ctx, "Não consegui achar produtos nessa mensagem" . ($aviso !== '' ? ' (' . $aviso . ')' : '') . ".\nMande de novo, *um produto por linha* com a quantidade, ou uma foto mais nítida. *0* cancela.");
      return 'obra: nada entendido';
    }
    whatsapp_chat_update($pdo, $companyId, $chatId, ['state' => 'OBRA_CONFIRMA']);
    ico_bot_send($pdo, $companyId, $ctx, ico_resumo_texto($pedido, $aviso));
    return 'obra: ' . count($pedido['itens']) . ' itens para confirmar';
  }
}

/* ------------------------------------------------------------------------- */
/* Lista de Compras: itens não cadastrados                                    */
/* ------------------------------------------------------------------------- */

if (!function_exists('ico_pendentes')) {
  /** Itens não cadastrados ainda pendentes da lista (com o nome da sugestão). */
  function ico_pendentes(PDO $pdo, int $companyId, int $listaId): array {
    if (!ico_ready($pdo)) return [];
    try {
      $st = $pdo->prepare("SELECT x.*, p.nome sugestao_nome FROM compras_lista_pendentes x LEFT JOIN produtos p ON p.id = x.sugestao_produto_id AND p.company_id = x.company_id
        WHERE x.company_id = ? AND x.lista_id = ? AND x.status = 'PENDENTE' ORDER BY x.id");
      $st->execute([$companyId, $listaId]);
      return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
      return [];
    }
  }
  function ico_pendentes_count(PDO $pdo, int $companyId, int $listaId): int {
    if (!ico_ready($pdo)) return 0;
    try {
      $st = $pdo->prepare("SELECT COUNT(*) FROM compras_lista_pendentes WHERE company_id = ? AND lista_id = ? AND status = 'PENDENTE'");
      $st->execute([$companyId, $listaId]);
      return (int)$st->fetchColumn();
    } catch (Throwable $e) {
      return 0;
    }
  }
}

if (!function_exists('ico_pendente_resolver')) {
  /**
   * Vincula (produto_id > 0) ou descarta (0) um item não cadastrado. Vincular inclui o produto na lista (se já estiver,
   * soma a quantidade). Só em lista em rascunho, da empresa e sem pedidos gerados.
   */
  function ico_pendente_resolver(PDO $pdo, int $companyId, int $listaId, int $pendenteId, int $produtoId, float $quantidade, int $userId): void {
    $pdo->beginTransaction();
    try {
      $st = $pdo->prepare("SELECT id FROM compras_listas WHERE id = ? AND company_id = ? AND status = 'rascunho' FOR UPDATE");
      $st->execute([$listaId, $companyId]);
      if (!$st->fetchColumn()) throw new RuntimeException('Lista indisponível para edição.');
      $st = $pdo->prepare("SELECT * FROM compras_lista_pendentes WHERE id = ? AND company_id = ? AND lista_id = ? FOR UPDATE");
      $st->execute([$pendenteId, $companyId, $listaId]);
      $p = $st->fetch(PDO::FETCH_ASSOC);
      if (!$p) throw new RuntimeException('Item não encontrado nesta lista.');
      if ((string)$p['status'] !== 'PENDENTE') throw new RuntimeException('Este item já foi resolvido.');
      if ($produtoId > 0) {
        try {
          $c = $pdo->prepare('SELECT COUNT(*) FROM compras_pedidos WHERE company_id = ? AND cotacao_id IN (SELECT id FROM compras_cotacoes WHERE company_id = ? AND lista_id = ?)');
          $c->execute([$companyId, $companyId, $listaId]);
          if ((int)$c->fetchColumn() > 0) throw new RuntimeException('A lista já gerou pedidos; não é possível incluir produtos.');
        } catch (PDOException $e) { if ((int)($e->errorInfo[1] ?? 0) !== 1146) throw $e; }
        $c = $pdo->prepare('SELECT id FROM produtos WHERE id = ? AND company_id = ?');
        $c->execute([$produtoId, $companyId]);
        if (!$c->fetchColumn()) throw new RuntimeException('Produto não encontrado na empresa.');
        $q = $quantidade > 0 ? round($quantidade, 3) : round((float)$p['quantidade'], 3);
        if ($q <= 0 || $q > 999999999) throw new RuntimeException('Quantidade inválida.');
        $sel = $pdo->prepare('SELECT id, quantidade FROM compras_lista_itens WHERE lista_id = ? AND company_id = ? AND produto_id = ? LIMIT 1');
        $sel->execute([$listaId, $companyId, $produtoId]);
        $cur = $sel->fetch(PDO::FETCH_ASSOC);
        if ($cur) {
          $sum = round((float)$cur['quantidade'] + $q, 3);
          if ($sum > 999999999) throw new RuntimeException('Quantidade total muito alta.');
          $pdo->prepare('UPDATE compras_lista_itens SET quantidade = ?, updated_at = NOW() WHERE id = ? AND company_id = ?')->execute([number_format($sum, 3, '.', ''), (int)$cur['id'], $companyId]);
        } else {
          $pdo->prepare('INSERT INTO compras_lista_itens (lista_id, company_id, produto_id, quantidade, created_at, updated_at) VALUES (?,?,?,?,NOW(),NOW())')
            ->execute([$listaId, $companyId, $produtoId, number_format($q, 3, '.', '')]);
        }
      }
      $pdo->prepare('UPDATE compras_lista_pendentes SET status = ?, produto_id = ?, resolvido_por = ?, resolvido_em = NOW() WHERE id = ? AND company_id = ?')
        ->execute([$produtoId > 0 ? 'VINCULADO' : 'DESCARTADO', $produtoId > 0 ? $produtoId : null, $userId ?: null, $pendenteId, $companyId]);
      $pdo->prepare('UPDATE compras_listas SET updated_at = NOW() WHERE id = ? AND company_id = ?')->execute([$listaId, $companyId]);
      $pdo->commit();
    } catch (Throwable $e) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      throw $e;
    }
  }
}

if (!function_exists('ico_lista_info')) {
  /** Centro de custo e origem da lista (para mostrar na tela). [] sem a migração. */
  function ico_lista_info(PDO $pdo, int $companyId, array $listaIds): array {
    $listaIds = array_values(array_filter(array_map('intval', $listaIds), static fn($x) => $x > 0));
    if (!$listaIds || !ico_ready($pdo)) return [];
    try {
      $st = $pdo->prepare('SELECT l.id, l.cost_center_id, l.origem, l.origem_info, c.name centro,
          (SELECT COUNT(*) FROM compras_lista_pendentes x WHERE x.company_id = l.company_id AND x.lista_id = l.id AND x.status = \'PENDENTE\') pendentes
        FROM compras_listas l LEFT JOIN finance_cost_centers c ON c.id = l.cost_center_id AND c.company_id = l.company_id
        WHERE l.company_id = ? AND l.id IN (' . implode(',', array_fill(0, count($listaIds), '?')) . ')');
      $st->execute(array_merge([$companyId], $listaIds));
      $out = [];
      foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) $out[(int)$r['id']] = $r;
      return $out;
    } catch (Throwable $e) {
      return [];
    }
  }
}

if (!function_exists('ico_historico')) {
  /** Últimos pedidos pelo WhatsApp (tela de configuração). */
  function ico_historico(PDO $pdo, int $companyId, int $limit = 30): array {
    if (!ico_ready($pdo)) return [];
    try {
      $st = $pdo->prepare('SELECT o.*, COALESCE(u.name, \'\') usuario FROM ia_obra_pedidos o LEFT JOIN users u ON u.id = o.user_id WHERE o.company_id = ? ORDER BY o.id DESC LIMIT ' . max(1, min(200, $limit)));
      $st->execute([$companyId]);
      return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
      return [];
    }
  }
}
