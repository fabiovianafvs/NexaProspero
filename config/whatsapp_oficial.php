<?php
declare(strict_types=1);

/**
 * WhatsApp — API Oficial da Meta (WhatsApp Cloud API).
 *
 * Cada empresa escolhe em WhatsApp > API Oficial (admin/whatsapp_oficial.php) entre:
 *   QR Code     — o motor próprio (como sempre foi);
 *   API Oficial — número cadastrado no WhatsApp Business Platform da Meta, sem QR Code.
 * Os dados da Meta ficam na tabela whatsapp_oficial (db/20261201_whatsapp_api_oficial_v1.sql);
 * token e "app secret" criptografados (mesma chave das integrações bancárias).
 *
 * Como funciona sem mexer no resto do sistema: whatsapp_load_config() marca provider=OFICIAL e
 * whatsapp_api_request() manda as mesmas rotas do motor (/send, /send-document, /send-contact,
 * /status...) para wa_of_dispatch(), que conversa com a Graph API e responde no mesmo formato do
 * motor ({ok, message_id}). O webhook webhooks/whatsapp_oficial.php transforma os avisos da Meta
 * nos mesmos eventos do motor (message/status) e chama o mesmo robô.
 *
 * Regras da Meta que mudam o uso:
 *  - Janela de 24 h: depois de 24 h sem mensagem do cliente, só é possível enviar um MODELO aprovado.
 *    A última mensagem recebida de cada número fica em whatsapp_oficial_janela.
 *  - Mensagens automáticas fora da janela (avisos de pedido, boletos, programadas) usam o
 *    "modelo para mensagens fora da janela" escolhido na tela (variável {{mensagem}} = o texto).
 *  - Campanhas e régua de cobrança: cada uma escolhe um modelo aprovado e o que vai em cada variável.
 *  - Não existe: apagar/editar mensagem enviada, grupos, QR Code.
 *  - Variável de modelo não aceita quebra de linha nem tabulação (a Meta recusa): wa_of_param_clean.
 *
 * Testes: $GLOBALS['NEXA_WA_OF_FAKE'] recebe ('GRAPH ' . método, caminho, dados) no lugar da Meta.
 */

require_once __DIR__ . '/whatsapp_service.php';

const WA_OF_GRAPH_URL = 'https://graph.facebook.com';
const WA_OF_DEFAULT_VERSION = 'v25.0';
// Janela de atendimento da Meta (24 h) com 5 minutos de folga.
const WA_OF_WINDOW_SECONDS = 86100;

/* ------------------------------------------------------------------ banco e cadastro */

if (!function_exists('wa_of_pdo')) {
  function wa_of_pdo(): PDO {
    if (isset($GLOBALS['pdo']) && $GLOBALS['pdo'] instanceof PDO) return $GLOBALS['pdo'];
    $pdo = require __DIR__ . '/pdo.php';
    if (!$pdo instanceof PDO) throw new RuntimeException('Sem conexão com o banco.');
    return $GLOBALS['pdo'] = $pdo;
  }
}

if (!function_exists('wa_of_has_column')) {
  function wa_of_has_column(PDO $pdo, string $table, string $column): bool {
    static $memo = [];
    $k = $table . '.' . $column;
    if (isset($memo[$k])) return $memo[$k];
    try {
      $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?');
      $st->execute([$table, $column]);
      return $memo[$k] = ((int)$st->fetchColumn() > 0);
    } catch (Throwable $e) {
      return $memo[$k] = false;
    }
  }
}

if (!function_exists('wa_of_row')) {
  /** Cadastro da Meta da empresa (sem abrir os segredos). null = não cadastrado. */
  function wa_of_row(PDO $pdo, int $companyId): ?array {
    if (!whatsapp_oficial_table_ready($pdo) || $companyId <= 0) return null;
    $st = $pdo->prepare('SELECT * FROM whatsapp_oficial WHERE company_id = ? LIMIT 1');
    $st->execute([$companyId]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
  }
}

if (!function_exists('wa_of_secret_encrypt')) {
  function wa_of_secret_encrypt(string $plain): string {
    if (!function_exists('bank_integration_secret_encrypt')) require_once __DIR__ . '/bank_integrations.php';
    return bank_integration_secret_encrypt($plain);
  }
}

if (!function_exists('wa_of_secret_decrypt')) {
  function wa_of_secret_decrypt(?string $secret): string {
    if ($secret === null || $secret === '') return '';
    if (!function_exists('bank_integration_secret_decrypt')) require_once __DIR__ . '/bank_integrations.php';
    return bank_integration_secret_decrypt($secret);
  }
}

if (!function_exists('wa_of_cfg')) {
  /** Cadastro com token e app secret abertos. Erro claro quando falta algo. */
  function wa_of_cfg(PDO $pdo, int $companyId): array {
    $r = wa_of_row($pdo, $companyId);
    if (!$r || trim((string)$r['phone_number_id']) === '' || trim((string)($r['token_enc'] ?? '')) === '') {
      throw new RuntimeException('A API Oficial do WhatsApp não está configurada nesta empresa (WhatsApp > API Oficial).');
    }
    $r['token'] = wa_of_secret_decrypt((string)$r['token_enc']);
    $r['app_secret'] = wa_of_secret_decrypt((string)($r['app_secret_enc'] ?? ''));
    if ($r['token'] === '') throw new RuntimeException('Não foi possível abrir o token da Meta guardado. Cole o token de novo em WhatsApp > API Oficial.');
    return $r;
  }
}

if (!function_exists('wa_of_save')) {
  /**
   * Salva o cadastro da Meta. Token e app secret em branco = mantém os guardados.
   * $in: active, phone_number_id, waba_id, token, app_secret, api_version.
   */
  function wa_of_save(PDO $pdo, int $companyId, int $userId, array $in): array {
    if (!whatsapp_oficial_table_ready($pdo)) throw new RuntimeException('Aplique "WhatsApp - API Oficial v1" no Atualizador do Banco.');
    $cur = wa_of_row($pdo, $companyId) ?: [];
    $active = !empty($in['active']) ? 1 : 0;
    $pnid = preg_replace('/\D+/', '', (string)($in['phone_number_id'] ?? '')) ?? '';
    $waba = preg_replace('/\D+/', '', (string)($in['waba_id'] ?? '')) ?? '';
    $version = trim((string)($in['api_version'] ?? ''));
    if ($version === '') $version = (string)($cur['api_version'] ?? WA_OF_DEFAULT_VERSION);
    if (!preg_match('/^v\d{2}\.\d$/', $version)) throw new RuntimeException('Versão da Graph API inválida (ex.: ' . WA_OF_DEFAULT_VERSION . ').');
    $token = trim((string)($in['token'] ?? ''));
    $secret = trim((string)($in['app_secret'] ?? ''));
    if ($token !== '' && (strlen($token) < 30 || preg_match('/\s/', $token))) throw new RuntimeException('O token parece incompleto. Copie o token permanente inteiro na Meta.');
    if ($secret !== '' && !preg_match('/^[A-Za-z0-9]{16,64}$/', $secret)) throw new RuntimeException('A "Chave secreta do app" (app secret) tem só letras e números. Confira o que foi colado.');
    $tokenEnc = $token !== '' ? wa_of_secret_encrypt($token) : (string)($cur['token_enc'] ?? '');
    $secretEnc = $secret !== '' ? wa_of_secret_encrypt($secret) : (string)($cur['app_secret_enc'] ?? '');
    if ($pnid !== '') {
      $dup = $pdo->prepare('SELECT company_id FROM whatsapp_oficial WHERE phone_number_id = ? AND company_id <> ? AND active = 1 LIMIT 1');
      $dup->execute([$pnid, $companyId]);
      if ($dup->fetchColumn()) throw new RuntimeException('Este Phone Number ID já está ligado a outra empresa do sistema.');
    }
    if ($active) {
      if ($pnid === '') throw new RuntimeException('Informe o Phone Number ID (Identificação do número de telefone) da Meta.');
      if ($waba === '') throw new RuntimeException('Informe o WABA ID (Identificação da conta do WhatsApp Business) da Meta.');
      if ($tokenEnc === '') throw new RuntimeException('Cole o token de acesso permanente da Meta.');
      if ($secretEnc === '') throw new RuntimeException('Cole a chave secreta do app (app secret) da Meta: sem ela as mensagens recebidas não são aceitas.');
    }
    $verify = (string)($cur['verify_token'] ?? '');
    if ($verify === '' || !empty($in['new_verify_token'])) $verify = 'nexa' . bin2hex(random_bytes(16));
    $now = date('Y-m-d H:i:s');
    $pdo->prepare('INSERT INTO whatsapp_oficial (company_id, active, phone_number_id, waba_id, token_enc, app_secret_enc, verify_token, api_version, updated_by, created_at, updated_at)
        VALUES (?,?,?,?,?,?,?,?,?,?,?)
        ON DUPLICATE KEY UPDATE active=VALUES(active), phone_number_id=VALUES(phone_number_id), waba_id=VALUES(waba_id), token_enc=VALUES(token_enc),
          app_secret_enc=VALUES(app_secret_enc), verify_token=VALUES(verify_token), api_version=VALUES(api_version), updated_by=VALUES(updated_by), updated_at=VALUES(updated_at)')
      ->execute([$companyId, $active, $pnid, $waba, $tokenEnc ?: null, $secretEnc ?: null, $verify, $version, $userId ?: null, $now, $now]);
    // O webhook acha a empresa pela sessão gravada na configuração do WhatsApp: garante que ela exista.
    if (!config_store_get($pdo, $companyId, 'whatsapp')) whatsapp_save_config($pdo, $companyId, whatsapp_load_config($pdo, $companyId, false, true));
    whatsapp_provider_forget($companyId);
    return wa_of_row($pdo, $companyId) ?? [];
  }
}

if (!function_exists('wa_of_webhook_url')) {
  /** Endereço para colocar no app da Meta (Webhooks > URL de callback). */
  function wa_of_webhook_url(): string {
    $host = strtolower(preg_replace('/[^A-Za-z0-9.\-:]/', '', (string)($_SERVER['HTTP_HOST'] ?? '')) ?? '');
    if ($host === '') $host = 'app.nexaprospero.com.br';
    return 'https://' . $host . '/webhooks/whatsapp_oficial.php';
  }
}

/* ------------------------------------------------------------------ Graph API */

if (!function_exists('wa_of_error')) {
  /** Erros da Meta em português (os mais comuns). */
  function wa_of_error(array $e): string {
    $code = (int)($e['code'] ?? 0);
    $map = [
      131047 => 'Passaram mais de 24 horas desde a última mensagem do cliente: na API Oficial só é possível enviar um modelo aprovado.',
      131026 => 'O número não pode receber mensagens (não tem WhatsApp ou não aceitou os novos termos do WhatsApp).',
      131051 => 'Tipo de mensagem não suportado pela API Oficial.',
      131052 => 'Não foi possível baixar o arquivo enviado pelo cliente.',
      131053 => 'A Meta não aceitou o arquivo (tipo ou tamanho não suportado).',
      131049 => 'A Meta não entregou para manter a qualidade do número (o cliente recebeu muitas mensagens de empresas). Tente mais tarde.',
      131050 => 'O cliente bloqueou mensagens de marketing desta empresa.',
      131056 => 'Muitas mensagens para o mesmo número em pouco tempo. Aguarde um pouco.',
      131042 => 'Problema de pagamento na conta do WhatsApp Business (confira a forma de pagamento na Meta).',
      131031 => 'A conta do WhatsApp Business está bloqueada pela Meta.',
      130429 => 'Limite de envios por segundo da Meta atingido. Tente de novo em instantes.',
      131000 => 'Erro temporário na Meta. Tente de novo em instantes.',
      132000 => 'As variáveis enviadas não conferem com o modelo aprovado (quantidade diferente).',
      132001 => 'Modelo não encontrado na Meta ou ainda não aprovado (confira o nome e o idioma).',
      132005 => 'O texto do modelo com as variáveis ficou longo demais.',
      132007 => 'O conteúdo do modelo foi recusado pela política da Meta.',
      132012 => 'Formato das variáveis do modelo diferente do aprovado.',
      132015 => 'O modelo está pausado pela Meta (baixa qualidade).',
      132016 => 'O modelo foi desativado pela Meta.',
      132018 => 'Variável do modelo com quebra de linha ou espaços demais.',
      133010 => 'O número ainda não está registrado na API Oficial (finalize o cadastro do número na Meta).',
      190    => 'Token da Meta inválido ou expirado. Gere um token permanente e salve de novo em WhatsApp > API Oficial.',
      200    => 'O token da Meta não tem permissão (whatsapp_business_messaging / whatsapp_business_management).',
      10     => 'O token da Meta não tem permissão para esta ação.',
      100    => 'Dados inválidos para a Meta (confira o Phone Number ID / WABA ID).',
      368    => 'A conta está temporariamente bloqueada pela Meta por violação de política.',
      80007  => 'Limite de uso da API da Meta atingido. Tente mais tarde.',
    ];
    $txt = $map[$code] ?? trim((string)($e['error_user_msg'] ?? $e['error_data']['details'] ?? $e['message'] ?? $e['title'] ?? 'Erro da Meta.'));
    return $txt . ($code ? ' (código ' . $code . ')' : '');
  }
}

if (!function_exists('wa_of_graph')) {
  /** Chamada à Graph API. $multipart = campos de formulário (envio de arquivo). */
  function wa_of_graph(array $of, string $method, string $path, array $payload = [], ?array $multipart = null, int $timeout = 30): array {
    $method = strtoupper($method);
    // Homologação nunca envia mensagens reais (consultas, como status e modelos, continuam).
    if ($method !== 'GET' && function_exists('nexa_is_homologacao') && nexa_is_homologacao() && empty($GLOBALS['NEXA_WA_OF_FAKE'])) {
      throw new RuntimeException('Homologação: a API Oficial do WhatsApp não envia mensagens.');
    }
    if (isset($GLOBALS['NEXA_WA_OF_FAKE']) && is_callable($GLOBALS['NEXA_WA_OF_FAKE'])) {
      return ($GLOBALS['NEXA_WA_OF_FAKE'])('GRAPH ' . $method, $path, $multipart ?? $payload);
    }
    if (!function_exists('curl_init')) throw new RuntimeException('cURL indisponível no servidor.');
    $version = preg_match('/^v\d{2}\.\d$/', (string)($of['api_version'] ?? '')) ? (string)$of['api_version'] : WA_OF_DEFAULT_VERSION;
    $url = WA_OF_GRAPH_URL . '/' . $version . $path;
    if ($method === 'GET' && $payload) $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($payload);
    $headers = ['Authorization: Bearer ' . (string)($of['token'] ?? '')];
    $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_CONNECTTIMEOUT => 6, CURLOPT_TIMEOUT => max(5, $timeout), CURLOPT_PROTOCOLS => CURLPROTO_HTTPS];
    if ($multipart !== null) {
      $opts[CURLOPT_POSTFIELDS] = $multipart;
    } elseif ($method !== 'GET' && !$payload) {
      $opts[CURLOPT_POSTFIELDS] = ''; // ex.: POST /{waba}/subscribed_apps não tem corpo
    } elseif ($method !== 'GET') {
      $headers[] = 'Content-Type: application/json';
      $opts[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    $opts[CURLOPT_HTTPHEADER] = $headers;
    $ch = curl_init($url);
    curl_setopt_array($ch, $opts);
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($raw === false) throw new RuntimeException('Sem resposta da Meta: ' . $err);
    $d = json_decode((string)$raw, true);
    if (!is_array($d)) throw new RuntimeException('Resposta inválida da Meta (HTTP ' . $code . ').');
    if ($code >= 400 || isset($d['error'])) throw new RuntimeException(wa_of_error(is_array($d['error'] ?? null) ? $d['error'] : []));
    return $d;
  }
}

if (!function_exists('wa_of_to')) {
  /** Número do destino (só números, com 55). Endereços internos (@lid, grupos) não servem na API Oficial. */
  function wa_of_to(array $payload): string {
    $to = (string)($payload['to'] ?? '');
    if ($to === '' && !empty($payload['jid'])) {
      $jid = (string)$payload['jid'];
      if (!str_ends_with($jid, '@s.whatsapp.net') && !str_ends_with($jid, '@c.us')) {
        throw new RuntimeException(str_ends_with($jid, '@g.us') ? 'A API Oficial do WhatsApp não envia para grupos.' : 'Contato sem número de telefone: a API Oficial só envia para números.');
      }
      $to = strstr($jid, '@', true) ?: '';
    }
    $d = preg_replace('/\D+/', '', $to) ?? '';
    if (strlen($d) === 10 || strlen($d) === 11) $d = '55' . $d;
    if (strlen($d) < 10 || strlen($d) > 15) throw new RuntimeException('Número de WhatsApp inválido.');
    return $d;
  }
}

if (!function_exists('wa_of_phone_variants')) {
  /** O mesmo celular com e sem o 9º dígito (o WhatsApp de contas antigas informa sem o 9). */
  function wa_of_phone_variants(string $phone): array {
    $d = preg_replace('/\D+/', '', $phone) ?? '';
    if ($d === '') return [];
    if (strlen($d) === 10 || strlen($d) === 11) $d = '55' . $d;
    $out = [$d];
    if (strlen($d) === 13 && strncmp($d, '55', 2) === 0 && $d[4] === '9') $out[] = substr($d, 0, 4) . substr($d, 5);
    if (strlen($d) === 12 && strncmp($d, '55', 2) === 0 && in_array($d[4], ['6', '7', '8', '9'], true)) $out[] = substr($d, 0, 4) . '9' . substr($d, 4);
    return $out;
  }
}

/* ------------------------------------------------------------------ janela de 24 h */

if (!function_exists('wa_of_window_touch')) {
  /** Cliente escreveu: abre (ou renova) a janela de 24 h deste número. */
  function wa_of_window_touch(PDO $pdo, int $companyId, string $phone, ?string $at = null): void {
    $d = preg_replace('/\D+/', '', $phone) ?? '';
    if ($companyId <= 0 || $d === '') return;
    try {
      $pdo->prepare('INSERT INTO whatsapp_oficial_janela (company_id, phone, last_in_at) VALUES (?,?,?) ON DUPLICATE KEY UPDATE last_in_at = GREATEST(last_in_at, VALUES(last_in_at))')
        ->execute([$companyId, substr($d, 0, 20), $at ?? date('Y-m-d H:i:s')]);
    } catch (Throwable $e) {
      error_log('[whatsapp_oficial] janela: ' . $e->getMessage());
    }
  }
}

if (!function_exists('wa_of_window')) {
  /** ['open' => bool, 'last_in' => 'Y-m-d H:i:s'|null, 'closes_at' => 'Y-m-d H:i:s'|null] */
  function wa_of_window(PDO $pdo, int $companyId, string $phone): array {
    $vars = wa_of_phone_variants($phone);
    if (!$vars) return ['open' => false, 'last_in' => null, 'closes_at' => null];
    try {
      $st = $pdo->prepare('SELECT MAX(last_in_at) FROM whatsapp_oficial_janela WHERE company_id = ? AND phone IN (' . implode(',', array_fill(0, count($vars), '?')) . ')');
      $st->execute(array_merge([$companyId], $vars));
      $last = (string)($st->fetchColumn() ?: '');
    } catch (Throwable $e) {
      $last = '';
    }
    if ($last === '') return ['open' => false, 'last_in' => null, 'closes_at' => null];
    $ts = strtotime($last) ?: 0;
    return ['open' => $ts > time() - WA_OF_WINDOW_SECONDS, 'last_in' => $last, 'closes_at' => date('Y-m-d H:i:s', $ts + 86400)];
  }
}

/* ------------------------------------------------------------------ modelos aprovados */

if (!function_exists('wa_of_template_vars')) {
  /** Variáveis de um texto do modelo, na ordem em que aparecem: ['1','2'] ou ['nome','valor']. */
  function wa_of_template_vars(string $text): array {
    preg_match_all('/\{\{\s*([A-Za-z0-9_]+)\s*\}\}/', $text, $m);
    $out = [];
    foreach ($m[1] as $v) if (!in_array($v, $out, true)) $out[] = $v;
    // Posicionais: {{1}}, {{2}}... em ordem numérica.
    if ($out && count(array_filter($out, 'ctype_digit')) === count($out)) {
      $max = max(array_map('intval', $out));
      $out = array_map('strval', range(1, $max));
    }
    return $out;
  }
}

if (!function_exists('wa_of_template_parse')) {
  /** Resumo de um modelo da Meta (o que a tela e o envio precisam). */
  function wa_of_template_parse(array $t): array {
    $o = [
      'name' => (string)($t['name'] ?? ''), 'lang' => (string)($t['language'] ?? 'pt_BR'), 'status' => strtoupper((string)($t['status'] ?? '')),
      'category' => strtoupper((string)($t['category'] ?? '')), 'named' => strtoupper((string)($t['parameter_format'] ?? '')) === 'NAMED',
      'header_format' => 'NONE', 'header_text' => '', 'header_vars' => [], 'body' => '', 'body_vars' => [], 'footer' => '',
      'buttons' => [], 'dynamic_buttons' => false,
    ];
    foreach ((array)($t['components'] ?? []) as $c) {
      $type = strtoupper((string)($c['type'] ?? ''));
      if ($type === 'HEADER') {
        $o['header_format'] = strtoupper((string)($c['format'] ?? 'TEXT'));
        if ($o['header_format'] === 'TEXT') {
          $o['header_text'] = (string)($c['text'] ?? '');
          $o['header_vars'] = wa_of_template_vars($o['header_text']);
        }
      } elseif ($type === 'BODY') {
        $o['body'] = (string)($c['text'] ?? '');
        $o['body_vars'] = wa_of_template_vars($o['body']);
      } elseif ($type === 'FOOTER') {
        $o['footer'] = (string)($c['text'] ?? '');
      } elseif ($type === 'BUTTONS') {
        foreach ((array)($c['buttons'] ?? []) as $b) {
          $o['buttons'][] = (string)($b['text'] ?? '');
          // Botão de link com parte variável ou de código (cupom/OTP) exige dados extras no envio.
          if ((strtoupper((string)($b['type'] ?? '')) === 'URL' && str_contains((string)($b['url'] ?? ''), '{{'))
            || in_array(strtoupper((string)($b['type'] ?? '')), ['COPY_CODE', 'OTP', 'FLOW', 'CATALOG', 'MPM'], true)) $o['dynamic_buttons'] = true;
        }
      }
    }
    return $o;
  }
}

if (!function_exists('wa_of_templates_sync')) {
  /** Busca os modelos da conta (WABA) na Meta e guarda uma cópia. Devolve a lista. */
  function wa_of_templates_sync(PDO $pdo, int $companyId): array {
    $of = wa_of_cfg($pdo, $companyId);
    if (trim((string)$of['waba_id']) === '') throw new RuntimeException('Informe o WABA ID para buscar os modelos.');
    $list = [];
    $after = '';
    for ($page = 0; $page < 10; $page++) {
      $q = ['fields' => 'name,language,status,category,components,parameter_format', 'limit' => 100];
      if ($after !== '') $q['after'] = $after;
      $r = wa_of_graph($of, 'GET', '/' . rawurlencode((string)$of['waba_id']) . '/message_templates', $q);
      foreach ((array)($r['data'] ?? []) as $t) if (is_array($t)) $list[] = wa_of_template_parse($t);
      $after = (string)($r['paging']['cursors']['after'] ?? '');
      if ($after === '' || empty($r['paging']['next'])) break;
    }
    usort($list, static fn($a, $b) => strcmp($a['name'] . $a['lang'], $b['name'] . $b['lang']));
    $pdo->prepare('UPDATE whatsapp_oficial SET templates_json = ?, templates_at = ? WHERE company_id = ?')
      ->execute([json_encode($list, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), date('Y-m-d H:i:s'), $companyId]);
    return $list;
  }
}

if (!function_exists('wa_of_templates')) {
  /**
   * Modelos guardados (sem chamar a Meta). $usable = só aprovados e que o sistema sabe preencher
   * (sem botão variável; cabeçalho só texto, ou documento quando $allowDocHeader).
   */
  function wa_of_templates(PDO $pdo, int $companyId, bool $usable = true, bool $allowDocHeader = false): array {
    $r = wa_of_row($pdo, $companyId);
    $list = json_decode((string)($r['templates_json'] ?? ''), true);
    if (!is_array($list)) return [];
    if (!$usable) return $list;
    return array_values(array_filter($list, static function ($t) use ($allowDocHeader) {
      if (($t['status'] ?? '') !== 'APPROVED' || !empty($t['dynamic_buttons'])) return false;
      $h = (string)($t['header_format'] ?? 'NONE');
      return $h === 'NONE' || $h === 'TEXT' || ($allowDocHeader && $h === 'DOCUMENT');
    }));
  }
}

if (!function_exists('wa_of_template_find')) {
  function wa_of_template_find(PDO $pdo, int $companyId, string $name, string $lang = ''): ?array {
    foreach (wa_of_templates($pdo, $companyId, false) as $t) {
      if (($t['name'] ?? '') === $name && ($lang === '' || ($t['lang'] ?? '') === $lang)) return $t;
    }
    return null;
  }
}

if (!function_exists('wa_of_param_clean')) {
  /** A Meta recusa variável com quebra de linha, tabulação, mais de 4 espaços seguidos ou vazia. */
  function wa_of_param_clean(string $v, int $max = 1000): string {
    $v = str_replace(["\r\n", "\r"], "\n", $v);
    $v = preg_replace('/\s*\n\s*/u', ' ', $v) ?? $v;
    $v = str_replace("\t", ' ', $v);
    $v = trim(preg_replace('/ {2,}/', ' ', $v) ?? $v);
    if ($v === '') $v = '-';
    return mb_substr($v, 0, $max);
  }
}

if (!function_exists('wa_of_fill_vars')) {
  /** Troca {{variavel}} do Nexa no texto escolhido para uma variável do modelo. */
  function wa_of_fill_vars(string $text, array $vars): string {
    $rep = [];
    foreach ($vars as $k => $v) $rep['{{' . trim((string)$k, '{} ') . '}}'] = (string)$v;
    $out = strtr($text, $rep);
    return trim((string)preg_replace('/\{\{[a-z_]+\}\}/', '', $out));
  }
}

if (!function_exists('wa_of_selection_normalize')) {
  /**
   * Modelo escolhido numa tela (campanha, etapa da régua, mensagens fora da janela):
   * ['name', 'lang', 'body' => [texto de cada variável], 'header' => [...]] ou null (nenhum).
   */
  function wa_of_selection_normalize($sel): ?array {
    if (!is_array($sel)) return null;
    $name = preg_replace('/[^a-z0-9_]/', '', strtolower((string)($sel['name'] ?? ''))) ?? '';
    if ($name === '') return null;
    $lang = preg_replace('/[^A-Za-z_]/', '', (string)($sel['lang'] ?? 'pt_BR')) ?: 'pt_BR';
    $clean = static fn($a) => array_values(array_map(static fn($v) => mb_substr(str_replace(["\r\n", "\r"], "\n", (string)$v), 0, 1000), is_array($a) ? $a : []));
    return ['name' => $name, 'lang' => $lang, 'body' => array_slice($clean($sel['body'] ?? []), 0, 30), 'header' => array_slice($clean($sel['header'] ?? []), 0, 5)];
  }
}

if (!function_exists('wa_of_selection_render')) {
  /** Preenche as variáveis do Nexa de um modelo escolhido: o que vai para a fila/envio. */
  function wa_of_selection_render(array $sel, array $vars): array {
    return [
      'name' => (string)$sel['name'], 'lang' => (string)$sel['lang'],
      'body' => array_map(static fn($t) => wa_of_param_clean(wa_of_fill_vars((string)$t, $vars)), (array)($sel['body'] ?? [])),
      'header' => array_map(static fn($t) => wa_of_param_clean(wa_of_fill_vars((string)$t, $vars), 60), (array)($sel['header'] ?? [])),
    ];
  }
}

if (!function_exists('wa_of_template_text')) {
  /** Texto do modelo com as variáveis preenchidas (histórico, prévia e conversa). */
  function wa_of_template_text(?array $meta, array $rendered): string {
    if (!$meta) return trim(implode(' | ', (array)($rendered['body'] ?? [])));
    $fill = static function (string $text, array $keys, array $values): string {
      return preg_replace_callback('/\{\{\s*([A-Za-z0-9_]+)\s*\}\}/', static function ($m) use ($keys, $values) {
        $i = array_search($m[1], $keys, true);
        return $i === false ? $m[0] : (string)($values[$i] ?? '');
      }, $text) ?? $text;
    };
    $out = '';
    if (($meta['header_format'] ?? '') === 'TEXT' && trim((string)$meta['header_text']) !== '') {
      $out .= '*' . $fill((string)$meta['header_text'], (array)$meta['header_vars'], (array)($rendered['header'] ?? [])) . "*\n";
    }
    $out .= $fill((string)$meta['body'], (array)$meta['body_vars'], (array)($rendered['body'] ?? []));
    if (trim((string)($meta['footer'] ?? '')) !== '') $out .= "\n_" . $meta['footer'] . '_';
    return trim($out);
  }
}

if (!function_exists('wa_of_template_payload')) {
  /** Monta o "template" da Graph API. $media = ['id' => id da mídia, 'filename' => nome] (cabeçalho documento). */
  function wa_of_template_payload(?array $meta, array $rendered, ?array $media = null): array {
    $named = !empty($meta['named']);
    $bodyKeys = $meta ? (array)$meta['body_vars'] : array_map('strval', range(1, max(1, count((array)$rendered['body']))));
    $headerKeys = $meta ? (array)$meta['header_vars'] : [];
    $body = array_values((array)($rendered['body'] ?? []));
    $header = array_values((array)($rendered['header'] ?? []));
    // Corpo com as variáveis passa de 1.024 caracteres: encurta a variável mais longa.
    if ($meta) {
      $over = mb_strlen(wa_of_template_text(array_merge($meta, ['header_format' => 'NONE', 'footer' => '']), ['body' => $body])) - 1024;
      if ($over > 0 && $body) {
        $lens = array_map('mb_strlen', $body);
        $i = (int)array_search(max($lens), $lens, true);
        $body[$i] = mb_substr($body[$i], 0, max(1, $lens[$i] - $over - 1)) . '…';
      }
    }
    $param = static function (string $key, string $text) use ($named): array {
      $p = ['type' => 'text', 'text' => wa_of_param_clean($text)];
      if ($named) $p['parameter_name'] = $key;
      return $p;
    };
    $components = [];
    $hFormat = (string)($meta['header_format'] ?? ($header ? 'TEXT' : 'NONE'));
    if ($hFormat === 'TEXT' && $headerKeys) {
      $ps = [];
      foreach ($headerKeys as $i => $k) $ps[] = $param((string)$k, (string)($header[$i] ?? '-'));
      $components[] = ['type' => 'header', 'parameters' => $ps];
    } elseif ($hFormat === 'DOCUMENT') {
      if (!$media || empty($media['id'])) throw new RuntimeException('O modelo "' . ($meta['name'] ?? '') . '" tem um documento no cabeçalho: ele só serve para envio de arquivos.');
      $components[] = ['type' => 'header', 'parameters' => [['type' => 'document', 'document' => array_filter(['id' => (string)$media['id'], 'filename' => (string)($media['filename'] ?? '')])]]];
    } elseif (in_array($hFormat, ['IMAGE', 'VIDEO', 'LOCATION'], true)) {
      throw new RuntimeException('O modelo "' . ($meta['name'] ?? '') . '" tem imagem, vídeo ou localização no cabeçalho: o sistema ainda não envia esse tipo de modelo.');
    }
    if ($bodyKeys && ($meta || $body)) {
      $ps = [];
      foreach ($bodyKeys as $i => $k) $ps[] = $param((string)$k, (string)($body[$i] ?? '-'));
      $components[] = ['type' => 'body', 'parameters' => $ps];
    }
    $tpl = ['name' => (string)$rendered['name'], 'language' => ['code' => (string)($rendered['lang'] ?: 'pt_BR')]];
    if ($components) $tpl['components'] = $components;
    return $tpl;
  }
}

/* ------------------------------------------------------------------ envio */

if (!function_exists('wa_of_messages')) {
  /** POST /{phone-number-id}/messages. Devolve o id da mensagem (wamid). */
  function wa_of_messages(array $of, string $to, string $type, array $content, array $extra = [], int $timeout = 40): string {
    $body = ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => $to, 'type' => $type, $type => $content] + $extra;
    $r = wa_of_graph($of, 'POST', '/' . rawurlencode((string)$of['phone_number_id']) . '/messages', $body, null, $timeout);
    $id = (string)($r['messages'][0]['id'] ?? '');
    if ($id === '') throw new RuntimeException('A Meta não confirmou o envio.');
    return $id;
  }
}

if (!function_exists('wa_of_upload')) {
  /** Sobe um arquivo para a Meta (vale 30 dias) e devolve o id da mídia. */
  function wa_of_upload(array $of, string $bytes, string $mime, string $name): string {
    $tmp = tempnam(sys_get_temp_dir(), 'nexawa');
    if ($tmp === false) throw new RuntimeException('Sem espaço temporário para o arquivo.');
    file_put_contents($tmp, $bytes);
    try {
      $up = wa_of_graph($of, 'POST', '/' . rawurlencode((string)$of['phone_number_id']) . '/media', [], [
        'messaging_product' => 'whatsapp', 'type' => $mime, 'file' => new CURLFile($tmp, $mime, $name),
      ], 120);
    } finally {
      @unlink($tmp);
    }
    $id = (string)($up['id'] ?? '');
    if ($id === '') throw new RuntimeException('A Meta não confirmou o recebimento do arquivo.');
    return $id;
  }
}

if (!function_exists('wa_of_fallback')) {
  /** Modelos usados fora da janela de 24 h: ['text' => seleção|null, 'doc' => seleção|null]. */
  function wa_of_fallback(?array $row): array {
    $f = json_decode((string)($row['fallback_json'] ?? ''), true);
    if (!is_array($f)) $f = [];
    return ['text' => wa_of_selection_normalize($f['text'] ?? null), 'doc' => wa_of_selection_normalize($f['doc'] ?? null)];
  }
}

if (!function_exists('wa_of_fallback_save')) {
  function wa_of_fallback_save(PDO $pdo, int $companyId, ?array $text, ?array $doc): void {
    $pdo->prepare('UPDATE whatsapp_oficial SET fallback_json = ?, updated_at = ? WHERE company_id = ?')
      ->execute([json_encode(['text' => $text, 'doc' => $doc], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), date('Y-m-d H:i:s'), $companyId]);
  }
}

if (!function_exists('wa_of_fallback_vars')) {
  /** Variáveis aceitas nos modelos usados fora da janela de 24 h. */
  function wa_of_fallback_vars(): array {
    return ['{{mensagem}}' => 'Texto da mensagem (ou legenda do arquivo)', '{{empresa}}' => 'Nome da empresa', '{{arquivo}}' => 'Nome do arquivo', '{{data}}' => 'Data de hoje'];
  }
}

if (!function_exists('wa_of_company_name')) {
  function wa_of_company_name(PDO $pdo, int $companyId): string {
    if (function_exists('whatsapp_bot_company_name')) return whatsapp_bot_company_name($pdo, $companyId);
    try {
      $st = $pdo->prepare('SELECT name FROM companies WHERE id = ? LIMIT 1');
      $st->execute([$companyId]);
      return (string)($st->fetchColumn() ?: '');
    } catch (Throwable $e) {
      return '';
    }
  }
}

if (!function_exists('wa_of_send_template')) {
  /** Envia um modelo já preenchido. $media = cabeçalho documento. Devolve o wamid. */
  function wa_of_send_template(PDO $pdo, array $of, string $to, array $rendered, ?array $media = null): string {
    $meta = wa_of_template_find($pdo, (int)$of['company_id'], (string)$rendered['name'], (string)$rendered['lang']);
    return wa_of_messages($of, $to, 'template', wa_of_template_payload($meta, $rendered, $media));
  }
}

if (!function_exists('wa_of_file_kind')) {
  /** Tipo da mensagem na Meta para o arquivo (imagem só JPG/PNG até 5 MB; vídeo MP4 até 16 MB). */
  function wa_of_file_kind(string $mime, int $size): string {
    $base = strtolower(trim(explode(';', $mime)[0]));
    if (in_array($base, ['image/jpeg', 'image/png'], true) && $size <= 5 * 1048576) return 'image';
    if (in_array($base, ['video/mp4', 'video/3gpp'], true) && $size <= 16 * 1048576) return 'video';
    if (in_array($base, ['audio/ogg', 'audio/mpeg', 'audio/mp4', 'audio/aac', 'audio/amr'], true) && $size <= 16 * 1048576) return 'audio';
    return 'document';
  }
}

if (!function_exists('wa_of_dispatch')) {
  /**
   * Recebe as mesmas rotas do motor (whatsapp_api_request) e faz pela Graph API.
   * Responde no formato do motor: ['ok' => true, 'message_id' => wamid, ...].
   */
  function wa_of_dispatch(array $cfg, string $method, string $path, array $payload = []): array {
    $pdo = wa_of_pdo();
    $companyId = (int)($cfg['oficial_company_id'] ?? 0);
    $route = '/' . ltrim((string)(parse_url('/' . ltrim($path, '/'), PHP_URL_PATH) ?? ''), '/');
    $method = strtoupper($method);
    $sid = whatsapp_service_company_id($cfg, $companyId);

    // Rotas de conexão do motor (QR Code, sessões, tokens): na API Oficial não há sessão para abrir.
    if ($route === '/admin/sessions') {
      return ['ok' => true, 'items' => [['company_id' => $sid, 'status' => 'connected', 'provider' => 'OFICIAL']]];
    }
    if ($route === '/status' || $route === '/qr') {
      try {
        $info = wa_of_status($pdo, $companyId);
        return ['ok' => true, 'status' => 'connected', 'ready' => true, 'connected' => true, 'provider' => 'OFICIAL', 'inbound_enabled' => true,
          'phone' => (string)($info['display_phone_number'] ?? ''), 'name' => (string)($info['verified_name'] ?? ''), 'quality' => (string)($info['quality_rating'] ?? '')];
      } catch (Throwable $e) {
        return ['ok' => true, 'status' => 'error', 'ready' => false, 'connected' => false, 'provider' => 'OFICIAL', 'lastError' => $e->getMessage()];
      }
    }
    if ($route === '/inbound/config') return ['ok' => true, 'provider' => 'OFICIAL', 'webhook_configured' => true, 'inbound_enabled' => true];
    if ($route === '/logout' || str_starts_with($route, '/tokens/') || str_starts_with($route, '/admin/')) {
      return ['ok' => true, 'provider' => 'OFICIAL', 'message' => 'API Oficial: a conexão é feita pelos dados da Meta (WhatsApp > API Oficial).'];
    }
    if ($route === '/groups') throw new RuntimeException('A API Oficial do WhatsApp não tem grupos.');
    if ($route === '/delete') throw new RuntimeException('A API Oficial do WhatsApp não permite apagar mensagens já enviadas.');
    if ($route === '/edit') throw new RuntimeException('A API Oficial do WhatsApp não permite editar mensagens já enviadas.');

    $of = wa_of_cfg($pdo, $companyId);

    if ($route === '/send') {
      $to = wa_of_to($payload);
      $text = trim((string)($payload['message'] ?? ''));
      $tpl = is_array($payload['template'] ?? null) ? $payload['template'] : null;
      if ($tpl && !empty($tpl['name'])) {
        return ['ok' => true, 'message_id' => wa_of_send_template($pdo, $of, $to, $tpl), 'via' => 'template'];
      }
      if ($text === '') throw new RuntimeException('Mensagem vazia.');
      $win = wa_of_window($pdo, $companyId, $to);
      if ($win['open']) {
        $extra = [];
        if (is_array($payload['quoted'] ?? null) && !empty($payload['quoted']['id'])) $extra['context'] = ['message_id' => (string)$payload['quoted']['id']];
        $id = wa_of_messages($of, $to, 'text', ['preview_url' => (bool)preg_match('#https?://#', $text), 'body' => mb_substr($text, 0, 4096)], $extra);
        return ['ok' => true, 'message_id' => $id, 'via' => 'text'];
      }
      $fb = wa_of_fallback($of)['text'];
      if (!$fb || !empty($payload['strict'])) {
        throw new RuntimeException('Passaram mais de 24 horas desde a última mensagem do cliente: na API Oficial só é possível enviar um modelo aprovado.' . ($fb ? '' : ' Escolha o "modelo para mensagens fora da janela" em WhatsApp > API Oficial.'));
      }
      $rendered = wa_of_selection_render($fb, ['mensagem' => $text, 'empresa' => wa_of_company_name($pdo, $companyId), 'data' => date('d/m/Y'), 'arquivo' => '']);
      return ['ok' => true, 'message_id' => wa_of_send_template($pdo, $of, $to, $rendered), 'via' => 'template'];
    }

    if ($route === '/send-document') {
      $to = wa_of_to($payload);
      $bytes = base64_decode((string)($payload['file_base64'] ?? ''), true);
      if (!is_string($bytes) || $bytes === '') throw new RuntimeException('Arquivo vazio.');
      $mime = strtolower(trim((string)($payload['mimetype'] ?? ''))) ?: 'application/octet-stream';
      $base = trim(explode(';', $mime)[0]);
      $name = mb_substr(basename((string)($payload['filename'] ?? '')) ?: 'arquivo', 0, 150);
      $caption = trim((string)($payload['caption'] ?? ''));
      $kind = wa_of_file_kind($base, strlen($bytes));
      $win = wa_of_window($pdo, $companyId, $to);
      if (!$win['open']) {
        // Documento no título do modelo: a Meta aceita PDF, texto e arquivos do Office.
        $docOk = $kind === 'document' && (in_array($base, ['application/pdf', 'text/plain', 'application/msword', 'application/vnd.ms-excel', 'application/vnd.ms-powerpoint'], true)
          || str_starts_with($base, 'application/vnd.openxmlformats-officedocument.'));
        if (!$docOk) throw new RuntimeException('Passaram mais de 24 horas desde a última mensagem do cliente: na API Oficial fotos, áudios e vídeos só podem ser enviados dentro da conversa (depois que o cliente responder).');
        $fb = wa_of_fallback($of)['doc'];
        if (!$fb) throw new RuntimeException('Passaram mais de 24 horas desde a última mensagem do cliente: na API Oficial arquivos só saem por um modelo aprovado com documento no cabeçalho. Escolha o "modelo para arquivos fora da janela" em WhatsApp > API Oficial.');
        $mediaId = wa_of_upload($of, $bytes, $base, $name);
        $rendered = wa_of_selection_render($fb, ['mensagem' => $caption !== '' ? $caption : $name, 'empresa' => wa_of_company_name($pdo, $companyId), 'data' => date('d/m/Y'), 'arquivo' => $name]);
        return ['ok' => true, 'message_id' => wa_of_send_template($pdo, $of, $to, $rendered, ['id' => $mediaId, 'filename' => $name]), 'via' => 'template'];
      }
      $mediaId = wa_of_upload($of, $bytes, $kind === 'audio' && str_starts_with($base, 'audio/ogg') ? 'audio/ogg' : $base, $name);
      $obj = ['id' => $mediaId];
      if ($kind === 'document') $obj['filename'] = $name;
      if ($caption !== '' && $kind !== 'audio') $obj['caption'] = mb_substr($caption, 0, 1024);
      $extra = [];
      if (is_array($payload['quoted'] ?? null) && !empty($payload['quoted']['id'])) $extra['context'] = ['message_id' => (string)$payload['quoted']['id']];
      $id = wa_of_messages($of, $to, $kind, $obj, $extra, 60);
      // Áudio não tem legenda na Meta: a legenda vai logo depois, como texto.
      if ($caption !== '' && $kind === 'audio') {
        try { wa_of_messages($of, $to, 'text', ['preview_url' => false, 'body' => mb_substr($caption, 0, 4096)]); } catch (Throwable $e) {}
      }
      return ['ok' => true, 'message_id' => $id, 'via' => $kind];
    }

    if ($route === '/send-contact') {
      $to = wa_of_to($payload);
      if (!wa_of_window($pdo, $companyId, $to)['open']) throw new RuntimeException('Passaram mais de 24 horas desde a última mensagem do cliente: na API Oficial só é possível enviar um modelo aprovado.');
      $d = preg_replace('/\D+/', '', (string)($payload['phone'] ?? '')) ?? '';
      $name = trim((string)($payload['name'] ?? '')) ?: $d;
      $c = ['name' => ['formatted_name' => $name, 'first_name' => $name], 'phones' => [['phone' => '+' . $d, 'type' => 'CELL', 'wa_id' => $d]]];
      if (trim((string)($payload['company'] ?? '')) !== '') $c['org'] = ['company' => trim((string)$payload['company'])];
      $r = wa_of_graph($of, 'POST', '/' . rawurlencode((string)$of['phone_number_id']) . '/messages',
        ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => $to, 'type' => 'contacts', 'contacts' => [$c]]);
      return ['ok' => true, 'message_id' => (string)($r['messages'][0]['id'] ?? '')];
    }

    throw new RuntimeException('Recurso não disponível na API Oficial do WhatsApp (' . $route . ').');
  }
}

/* ------------------------------------------------------------------ situação, mídia e webhook */

if (!function_exists('wa_of_status')) {
  /** Dados do número na Meta (nome verificado, qualidade). Atualiza a cópia na tabela. */
  function wa_of_status(PDO $pdo, int $companyId): array {
    $of = wa_of_cfg($pdo, $companyId);
    $info = wa_of_graph($of, 'GET', '/' . rawurlencode((string)$of['phone_number_id']), ['fields' => 'display_phone_number,verified_name,quality_rating,code_verification_status,platform_type,name_status'], null, 15);
    try {
      $pdo->prepare('UPDATE whatsapp_oficial SET display_phone = ?, verified_name = ?, quality = ? WHERE company_id = ?')
        ->execute([mb_substr((string)($info['display_phone_number'] ?? ''), 0, 40), mb_substr((string)($info['verified_name'] ?? ''), 0, 150), mb_substr((string)($info['quality_rating'] ?? ''), 0, 20), $companyId]);
    } catch (Throwable $e) {}
    return $info;
  }
}

if (!function_exists('wa_of_media_download')) {
  /** Baixa um arquivo recebido (id da mídia na Meta). Devolve [bytes, mime]. */
  function wa_of_media_download(PDO $pdo, int $companyId, string $mediaId, int $maxBytes = 16777216): array {
    $of = wa_of_cfg($pdo, $companyId);
    $info = wa_of_graph($of, 'GET', '/' . rawurlencode($mediaId), [], null, 20);
    if (isset($GLOBALS['NEXA_WA_OF_FAKE']) && is_callable($GLOBALS['NEXA_WA_OF_FAKE'])) {
      return [(string)($info['bytes'] ?? ''), (string)($info['mime_type'] ?? 'application/octet-stream')];
    }
    if ((int)($info['file_size'] ?? 0) > $maxBytes) throw new RuntimeException('grande');
    $url = (string)($info['url'] ?? '');
    if (!str_starts_with($url, 'https://')) throw new RuntimeException('Endereço do arquivo não informado pela Meta.');
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $of['token']],
      CURLOPT_CONNECTTIMEOUT => 6, CURLOPT_TIMEOUT => 90, CURLOPT_FOLLOWLOCATION => true, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
      CURLOPT_NOPROGRESS => false, CURLOPT_PROGRESSFUNCTION => static function ($c, $t, $dl) use ($maxBytes) { return $dl > $maxBytes + 1024 ? 1 : 0; }]);
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($raw === false || $code !== 200) throw new RuntimeException('Não foi possível baixar o arquivo da Meta (HTTP ' . $code . ').');
    return [(string)$raw, strtolower(trim(explode(';', (string)($info['mime_type'] ?? 'application/octet-stream'))[0]))];
  }
}

if (!function_exists('wa_of_signature_ok')) {
  /** Confere a assinatura X-Hub-Signature-256 (HMAC-SHA256 do corpo com o app secret). */
  function wa_of_signature_ok(string $body, string $signature, string $appSecret): bool {
    $signature = strtolower(trim($signature));
    return $appSecret !== '' && str_starts_with($signature, 'sha256=')
      && hash_equals(hash_hmac('sha256', $body, $appSecret), substr($signature, 7));
  }
}

if (!function_exists('wa_of_events')) {
  /**
   * Converte um aviso da Meta (entry.changes.value) nos mesmos eventos do motor:
   * message (cliente escreveu) e status (✓✓). $sid = sessão da empresa (company_id do evento).
   */
  function wa_of_events(string $sid, array $value): array {
    $events = [];
    $names = [];
    foreach ((array)($value['contacts'] ?? []) as $c) $names[(string)($c['wa_id'] ?? '')] = (string)($c['profile']['name'] ?? '');
    foreach ((array)($value['messages'] ?? []) as $m) {
      if (!is_array($m)) continue;
      $from = preg_replace('/\D+/', '', (string)($m['from'] ?? '')) ?? '';
      $type = (string)($m['type'] ?? 'text');
      $text = '';
      $media = null;
      switch ($type) {
        case 'text':
          $text = (string)($m['text']['body'] ?? '');
          break;
        case 'button':
          $text = (string)($m['button']['text'] ?? '');
          $type = 'text';
          break;
        case 'interactive':
          $text = (string)($m['interactive']['button_reply']['title'] ?? $m['interactive']['list_reply']['title'] ?? '');
          $type = 'text';
          break;
        case 'image': case 'document': case 'audio': case 'video': case 'sticker':
          $n = (array)($m[$type] ?? []);
          $text = (string)($n['caption'] ?? '');
          $media = ['id' => (string)($n['id'] ?? ''), 'mimetype' => strtolower(trim(explode(';', (string)($n['mime_type'] ?? ''))[0])), 'filename' => (string)($n['filename'] ?? ''), 'size' => 0];
          break;
        case 'location':
          $loc = (array)($m['location'] ?? []);
          $text = trim('📍 ' . trim(($loc['name'] ?? '') . ' ' . ($loc['address'] ?? '')) . ' https://maps.google.com/?q=' . ($loc['latitude'] ?? '') . ',' . ($loc['longitude'] ?? ''));
          $type = 'text';
          break;
        case 'contacts':
          $lines = ['BEGIN:VCARD', 'VERSION:3.0'];
          $c0 = (array)($m['contacts'][0] ?? []);
          $nm = (string)($c0['name']['formatted_name'] ?? 'Contato');
          $lines[] = 'FN:' . $nm;
          foreach ((array)($c0['phones'] ?? []) as $ph) {
            $wa = preg_replace('/\D+/', '', (string)($ph['wa_id'] ?? $ph['phone'] ?? '')) ?? '';
            if ($wa !== '') $lines[] = 'TEL;type=CELL;waid=' . $wa . ':+' . $wa;
          }
          $lines[] = 'END:VCARD';
          $text = $nm . "\n" . implode("\n", $lines);
          $type = 'contact';
          break;
        case 'reaction': case 'system': case 'ephemeral': case 'request_welcome':
          continue 2; // reações e avisos do sistema não entram na conversa
        default:
          $text = '[Tipo de mensagem não suportado pela API Oficial]';
          $type = 'text';
      }
      $ev = ['event' => 'message', 'company_id' => $sid, 'message_id' => (string)($m['id'] ?? ''), 'from' => $from,
        'reply_jid' => $from . '@s.whatsapp.net', 'push_name' => $names[$from] ?? '', 'type' => $type, 'text' => $text, 'group' => false,
        'timestamp' => (int)($m['timestamp'] ?? 0), 'quoted_id' => (string)($m['context']['id'] ?? '')];
      if ($media) $ev['media'] = $media;
      $events[] = $ev;
    }
    foreach ((array)($value['statuses'] ?? []) as $s) {
      if (!is_array($s)) continue;
      $st = ['sent' => 2, 'delivered' => 3, 'read' => 4, 'failed' => -1][(string)($s['status'] ?? '')] ?? 0;
      if ($st === 0) continue;
      $events[] = ['event' => 'status', 'company_id' => $sid, 'message_id' => (string)($s['id'] ?? ''), 'status' => $st,
        'to' => preg_replace('/\D+/', '', (string)($s['recipient_id'] ?? '')) ?? '',
        'error' => $st === -1 ? wa_of_error(is_array($s['errors'][0] ?? null) ? $s['errors'][0] : []) : ''];
    }
    return $events;
  }
}

if (!function_exists('wa_of_mark_failed')) {
  /** A Meta avisou que não entregou: a mensagem da conversa fica como "não enviada" com o motivo. */
  function wa_of_mark_failed(PDO $pdo, int $companyId, string $messageId, string $error): void {
    if ($messageId === '') return;
    try {
      $st = $pdo->prepare('SELECT id, session_id, body FROM whatsapp_bot_messages WHERE company_id = ? AND message_id = ? AND direction = \'OUT\' LIMIT 1');
      $st->execute([$companyId, $messageId]);
      $m = $st->fetch(PDO::FETCH_ASSOC);
      if ($m && !str_contains((string)$m['body'], '[não entregue:')) {
        $pdo->prepare('UPDATE whatsapp_bot_messages SET send_ok = 0, body = ? WHERE company_id = ? AND id = ?')
          ->execute([mb_substr(trim((string)$m['body'] . "\n[não entregue: " . $error . ']'), 0, 4000), $companyId, (int)$m['id']]);
        if (function_exists('whatsapp_chat_notify')) whatsapp_chat_notify($companyId, (int)$m['session_id'], ['ticks' => 1]);
      }
    } catch (Throwable $e) {}
    // Envios automáticos (campanhas, cobranças, avisos): registra no log do WhatsApp.
    try {
      $pdo->prepare('UPDATE whatsapp_logs SET status = \'error\', erro = ? WHERE company_id = ? AND created_at >= (NOW() - INTERVAL 3 DAY) AND response_json LIKE ? ORDER BY id DESC LIMIT 1')
        ->execute([mb_substr('Não entregue: ' . $error, 0, 255), $companyId, '%' . $messageId . '%']);
    } catch (Throwable $e) {}
  }
}
