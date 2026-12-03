<?php
declare(strict_types=1);

/**
 * Nexa Próspero - Pix Recebimentos do Sicoob (cobrança imediata "cob", padrão da API Pix do Banco Central).
 *
 * - Endereços oficiais: OAuth https://auth.sicoob.com.br/.../openid-connect/token (client_credentials só com o
 *   client_id + certificado mTLS) e API https://api.sicoob.com.br/pix/api/v2.
 * - Certificado: o mesmo do boleto Sicoob (sicoob_boleto_*): sem caminhos na credencial = A1 fiscal ATIVO da empresa;
 *   .pfx/.p12 com senha; ou par PEM (certificado + chave).
 * - Escopos pedidos: cob.write cob.read pix.read (o aplicativo no portal do Sicoob precisa ter a API Pix liberada).
 * - Nunca envia token/certificado para outro endereço (host e caminho conferidos).
 * - Usado por pix_checkout (forma de pagamento "Pix automático") e pelo link de consulta de parcelas.
 */

require_once __DIR__ . '/sicoob_boleto.php';

if (!function_exists('pix_sicoob_default_api_url')) {
  function pix_sicoob_default_api_url(): string {
    return 'https://api.sicoob.com.br/pix/api/v2';
  }
}

if (!function_exists('pix_sicoob_runtime')) {
  /** Monta a configuração de conexão (certificado + endereços) a partir da conta bancária da forma Pix. */
  function pix_sicoob_runtime(PDO $pdo, int $companyId, array $bankCfg): array {
    $provider = strtoupper(trim((string)($bankCfg['provider'] ?? '')));
    if ($provider !== 'SICOOB') throw new RuntimeException('O perfil bancário da forma Pix não é Sicoob. Provedor configurado: ' . ($provider ?: 'não informado') . '.');
    $env = strtoupper(trim((string)($bankCfg['environment'] ?? 'PRODUCAO')));
    if ($env !== 'PRODUCAO') throw new RuntimeException('O Pix do Sicoob funciona só com a credencial em PRODUÇÃO (o Sicoob não tem homologação com certificado).');
    $clientId = trim((string)($bankCfg['api_client_id'] ?? ''));
    if ($clientId === '') throw new RuntimeException('Informe o Client ID do aplicativo Sicoob na credencial da conta bancária.');

    $oauth = trim((string)($bankCfg['oauth_url'] ?? ''));
    if ($oauth === '') $oauth = sicoob_boleto_default_auth_url();
    sicoob_boleto_validate_url($oauth, 'auth.sicoob.com.br', '/auth/realms/cooperado/protocol/openid-connect/token');

    // A conta pode ter o endereço do boleto (cobranca-bancaria): para o Pix só vale /pix/api/.
    $api = rtrim(trim((string)($bankCfg['pix_api_base_url'] ?? $bankCfg['api_base_url'] ?? '')), '/');
    $parts = $api !== '' ? parse_url($api) : [];
    if ($api === '' || strtolower((string)($parts['host'] ?? '')) !== 'api.sicoob.com.br' || !str_starts_with((string)($parts['path'] ?? ''), '/pix/api/')) {
      $api = pix_sicoob_default_api_url();
    }
    sicoob_boleto_validate_url($api, 'api.sicoob.com.br', '/pix/api/');

    $c = [
      'company_id' => $companyId,
      'client_id' => $clientId,
      'oauth_url' => $oauth,
      'api_url' => $api,
      'cert_path' => trim((string)($bankCfg['cert_path'] ?? '')),
      'key_path' => trim((string)($bankCfg['key_path'] ?? '')),
      'ca_path' => trim((string)($bankCfg['ca_path'] ?? '')),
      'cert_password' => (string)($bankCfg['cert_password'] ?? ''),
    ];
    if ($c['cert_path'] === '' && $c['key_path'] === '') {
      $a1 = sicoob_boleto_fiscal_a1($pdo, $companyId);
      $c['cert_path'] = $a1['path'];
      $c['cert_password'] = $a1['password'];
      $c['cert_type'] = 'P12';
    } elseif (in_array(strtolower(pathinfo($c['cert_path'], PATHINFO_EXTENSION)), ['pfx', 'p12'], true)) {
      if (!is_file($c['cert_path']) || !is_readable($c['cert_path'])) throw new RuntimeException('Certificado PFX do Sicoob indisponível no servidor.');
      $c['cert_type'] = 'P12';
    } else {
      foreach (['cert_path' => 'certificado PEM/CRT', 'key_path' => 'chave privada PEM/KEY'] as $k => $label) {
        if ($c[$k] === '' || !is_file($c[$k]) || !is_readable($c[$k])) throw new RuntimeException('Arquivo de ' . $label . ' do Sicoob indisponível no servidor.');
      }
      $c['cert_type'] = 'PEM';
    }
    if ($c['ca_path'] !== '' && (!is_file($c['ca_path']) || !is_readable($c['ca_path']))) $c['ca_path'] = '';
    return $c;
  }
}

if (!function_exists('pix_sicoob_token')) {
  function pix_sicoob_token(array $c): string {
    $scope = 'cob.write cob.read pix.read';
    $cacheKey = 'nexa_pix_sicoob_' . hash('sha256', $c['client_id'] . '|' . $c['cert_path'] . '|' . $scope);
    if (function_exists('apcu_fetch')) {
      $cached = apcu_fetch($cacheKey, $ok);
      if ($ok && is_array($cached) && (int)($cached['expires_at'] ?? 0) > time() + 20 && !empty($cached['access_token'])) return (string)$cached['access_token'];
    }
    $params = http_build_query(['grant_type' => 'client_credentials', 'client_id' => $c['client_id'], 'scope' => $scope], '', '&', PHP_QUERY_RFC3986);
    $r = sicoob_boleto_http($c, $c['oauth_url'], 'POST', ['Accept: application/json', 'Content-Type: application/x-www-form-urlencoded'], $params);
    $j = is_array($r['json']) ? $r['json'] : [];
    if ($r['status'] !== 200 || empty($j['access_token'])) {
      throw new RuntimeException('O Sicoob não autorizou o acesso à API Pix (HTTP ' . (int)$r['status'] . '). Confira se o aplicativo no portal do Sicoob tem a API Pix com os escopos cob.write, cob.read e pix.read.');
    }
    $granted = isset($j['scope']) && is_string($j['scope']) ? (preg_split('/\s+/', trim($j['scope'])) ?: []) : [];
    if ($granted && (!in_array('cob.write', $granted, true) || !in_array('cob.read', $granted, true))) {
      throw new RuntimeException('O Sicoob não liberou os escopos cob.write/cob.read para este aplicativo.');
    }
    $token = (string)$j['access_token'];
    if (function_exists('apcu_store')) @apcu_store($cacheKey, ['access_token' => $token, 'expires_at' => time() + max(30, (int)($j['expires_in'] ?? 300))], max(30, (int)($j['expires_in'] ?? 300) - 20));
    return $token;
  }
}

if (!function_exists('pix_sicoob_message')) {
  function pix_sicoob_message(array $r): string {
    $j = is_array($r['json'] ?? null) ? $r['json'] : [];
    $parts = [];
    foreach (['title', 'detail', 'mensagem', 'message', 'error_description'] as $k) {
      if (!empty($j[$k]) && is_scalar($j[$k])) $parts[] = (string)$j[$k];
    }
    if (!empty($j['violacoes']) && is_array($j['violacoes'])) {
      foreach (array_slice($j['violacoes'], 0, 3) as $v) {
        if (is_array($v)) $parts[] = trim((string)($v['razao'] ?? '') . ' ' . (string)($v['propriedade'] ?? ''));
      }
    }
    $msg = trim(implode(' · ', array_filter($parts)));
    return $msg !== '' ? mb_substr($msg, 0, 400, 'UTF-8') : 'resposta sem detalhes';
  }
}

if (!function_exists('pix_sicoob_parse')) {
  /** Lê a cobrança no formato do Banco Central (o Sicoob devolve o copia e cola em "brcode"). */
  function pix_sicoob_parse(array $j): array {
    $copy = '';
    foreach (['pixCopiaECola', 'brcode', 'brCode', 'qrcode', 'emv'] as $k) {
      if (!empty($j[$k]) && is_string($j[$k])) { $copy = trim($j[$k]); break; }
    }
    $status = strtoupper(trim((string)($j['status'] ?? '')));
    $pix = is_array($j['pix'] ?? null) ? $j['pix'] : [];
    $e2e = '';
    $paidAt = '';
    if ($pix && is_array($pix[0] ?? null)) {
      $e2e = (string)($pix[0]['endToEndId'] ?? '');
      $paidAt = (string)($pix[0]['horario'] ?? '');
    }
    return [
      'provider_status' => $status,
      'paid' => $status === 'CONCLUIDA' || !empty($pix),
      'copy_paste' => $copy,
      'qr_image' => $copy !== '' && function_exists('pix_checkout_qr_data_uri') ? pix_checkout_qr_data_uri($copy) : '',
      'e2eid' => $e2e,
      'paid_at' => $paidAt,
      'paid_amount' => $pix && is_array($pix[0] ?? null) ? (float)($pix[0]['valor'] ?? 0) : 0.0,
    ];
  }
}

if (!function_exists('pix_sicoob_create')) {
  function pix_sicoob_create(PDO $pdo, int $companyId, array $bankCfg, string $txid, float $amount, string $pixKey, int $expiration, string $message = ''): array {
    if ($pixKey === '') throw new RuntimeException('Informe a Chave Pix na configuração da forma de pagamento.');
    $c = pix_sicoob_runtime($pdo, $companyId, $bankCfg);
    $token = pix_sicoob_token($c);
    $payload = [
      'calendario' => ['expiracao' => max(60, min(86400, $expiration))],
      'valor' => ['original' => number_format($amount, 2, '.', '')],
      'chave' => $pixKey,
      'solicitacaoPagador' => mb_substr($message !== '' ? $message : 'Pagamento Nexa Prospero', 0, 140, 'UTF-8'),
    ];
    $headers = ['Authorization: Bearer ' . $token, 'client_id: ' . $c['client_id'], 'Accept: application/json', 'Content-Type: application/json'];
    $r = sicoob_boleto_http($c, $c['api_url'] . '/cob/' . rawurlencode($txid), 'PUT', $headers, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    if ($r['status'] < 200 || $r['status'] >= 300 || !is_array($r['json'])) {
      throw new RuntimeException('O Sicoob recusou a criação do Pix. HTTP ' . (int)$r['status'] . ': ' . pix_sicoob_message($r));
    }
    $parsed = pix_sicoob_parse($r['json']);
    if ($parsed['copy_paste'] === '') {
      // Algumas respostas não trazem o copia e cola: consulta a cobrança logo em seguida.
      try {
        $g = sicoob_boleto_http($c, $c['api_url'] . '/cob/' . rawurlencode($txid), 'GET', $headers);
        if ($g['status'] >= 200 && $g['status'] < 300 && is_array($g['json'])) $parsed = pix_sicoob_parse($g['json']);
      } catch (Throwable $ignored) {}
    }
    if ($parsed['copy_paste'] === '') throw new RuntimeException('O Sicoob criou o Pix, mas não devolveu o código copia e cola.');
    return $parsed + ['request_payload' => $payload, 'response_payload' => $r['json']];
  }
}

if (!function_exists('pix_sicoob_status')) {
  function pix_sicoob_status(PDO $pdo, int $companyId, array $bankCfg, string $txid): array {
    $c = pix_sicoob_runtime($pdo, $companyId, $bankCfg);
    $token = pix_sicoob_token($c);
    $headers = ['Authorization: Bearer ' . $token, 'client_id: ' . $c['client_id'], 'Accept: application/json'];
    $r = sicoob_boleto_http($c, $c['api_url'] . '/cob/' . rawurlencode($txid), 'GET', $headers);
    if ($r['status'] < 200 || $r['status'] >= 300 || !is_array($r['json'])) {
      throw new RuntimeException('Não foi possível consultar o Pix no Sicoob. HTTP ' . (int)$r['status'] . ': ' . pix_sicoob_message($r));
    }
    return pix_sicoob_parse($r['json']) + ['response_payload' => $r['json']];
  }
}
