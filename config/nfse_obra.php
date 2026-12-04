<?php
declare(strict_types=1);

/**
 * NFS-e — grupo "obra" da DPS (sem migração).
 *
 * O Sistema Nacional exige o grupo <serv><obra> (rejeição E0370) quando o código de
 * tributação nacional é de construção civil: subitens 07.02.01, 07.02.02, 07.04.01,
 * 07.05.01, 07.05.02, 07.06.01, 07.06.02, 07.07.01, 07.08.01, 07.17.01, 07.19.01,
 * 14.14.03 e 14.14.04. O grupo (TCInfoObra, DPS v1.01) leva a inscrição imobiliária
 * fiscal (opcional) e UM destes: cObra (CNO/CEI, até 30), cCIB (CIB, 8) ou end
 * (endereço da obra: CEP, logradouro, número, complemento, bairro).
 *
 * Dados por pedido em app_config chave `nfse_obra_pedido_<id do pedido>`
 * (tela NFS-e > "Dados da obra", ação `save_obra` do fiscal_nfse_acao.php).
 * Sem dados gravados para um serviço que exige obra, o pedido fica com pendência
 * e a DPS não é montada (nunca é enviada uma obra que ninguém confirmou).
 */

require_once __DIR__ . '/config_store.php';

if (!function_exists('nfse_obra_codes')) {
  function nfse_obra_codes(): array {
    return ['070201','070202','070401','070501','070502','070601','070602','070701','070801','071701','071901','141403','141404'];
  }
}

if (!function_exists('nfse_obra_required')) {
  function nfse_obra_required(string $cTribNac): bool {
    $code = preg_replace('/\D+/', '', $cTribNac) ?? '';
    return in_array($code, nfse_obra_codes(), true);
  }
}

if (!function_exists('nfse_obra_key')) {
  function nfse_obra_key(int $orderId): string { return 'nfse_obra_pedido_' . $orderId; }
}

if (!function_exists('nfse_obra_modes')) {
  function nfse_obra_modes(): array {
    return [
      'ENDERECO' => 'Endereço da obra',
      'CNO' => 'Nº da obra no CNO (antigo CEI)',
      'CIB' => 'Código do imóvel (CIB)',
    ];
  }
}

if (!function_exists('nfse_obra_clean')) {
  function nfse_obra_clean($v, int $max): string {
    $v = trim(preg_replace('/\s+/u', ' ', (string)$v) ?? '');
    return function_exists('mb_substr') ? mb_substr($v, 0, $max, 'UTF-8') : substr($v, 0, $max);
  }
}

if (!function_exists('nfse_obra_normalize')) {
  /** Dados da obra validados. Devolve [dados, erros]. */
  function nfse_obra_normalize(array $in): array {
    $mode = strtoupper(trim((string)($in['mode'] ?? 'ENDERECO')));
    if (!isset(nfse_obra_modes()[$mode])) $mode = 'ENDERECO';
    $d = [
      'mode' => $mode,
      'insc_imob' => nfse_obra_clean($in['insc_imob'] ?? '', 30),
      'cno' => nfse_obra_clean($in['cno'] ?? '', 30),
      'cib' => preg_replace('/[^0-9A-Za-z]+/', '', (string)($in['cib'] ?? '')) ?? '',
      'cep' => substr(preg_replace('/\D+/', '', (string)($in['cep'] ?? '')) ?? '', 0, 8),
      'logradouro' => nfse_obra_clean($in['logradouro'] ?? '', 255),
      'numero' => nfse_obra_clean($in['numero'] ?? '', 60),
      'complemento' => nfse_obra_clean($in['complemento'] ?? '', 156),
      'bairro' => nfse_obra_clean($in['bairro'] ?? '', 60),
    ];
    $err = [];
    if ($mode === 'CNO' && $d['cno'] === '') $err[] = 'Informe o número da obra no CNO.';
    if ($mode === 'CIB' && strlen($d['cib']) !== 8) $err[] = 'O código do imóvel (CIB) tem 8 caracteres.';
    if ($mode === 'ENDERECO') {
      if (strlen($d['cep']) !== 8) $err[] = 'Informe o CEP da obra (8 números).';
      if ($d['logradouro'] === '') $err[] = 'Informe o logradouro da obra.';
      if ($d['numero'] === '') $d['numero'] = 'S/N';
      if ($d['bairro'] === '') $err[] = 'Informe o bairro da obra.';
    }
    return [$d, $err];
  }
}

if (!function_exists('nfse_obra_get')) {
  /** Dados gravados da obra do pedido, ou null. */
  function nfse_obra_get(PDO $pdo, int $companyId, int $orderId): ?array {
    if ($companyId <= 0 || $orderId <= 0) return null;
    try {
      $raw = config_store_get($pdo, $companyId, nfse_obra_key($orderId));
    } catch (Throwable $e) {
      return null;
    }
    if (!is_array($raw) || !$raw) return null;
    [$d, $err] = nfse_obra_normalize($raw);
    return $err ? null : $d;
  }
}

if (!function_exists('nfse_obra_save')) {
  function nfse_obra_save(PDO $pdo, int $companyId, int $orderId, array $in): array {
    if ($companyId <= 0 || $orderId <= 0) throw new RuntimeException('Pedido não informado.');
    $st = $pdo->prepare('SELECT id FROM pedidos WHERE company_id=? AND id=? LIMIT 1');
    $st->execute([$companyId, $orderId]);
    if (!(int)$st->fetchColumn()) throw new RuntimeException('Pedido não encontrado nesta empresa.');
    [$d, $err] = nfse_obra_normalize($in);
    if ($err) throw new RuntimeException(implode(' ', $err));
    $d['updated_at'] = date('Y-m-d H:i:s');
    config_store_set($pdo, $companyId, nfse_obra_key($orderId), $d);
    return $d;
  }
}

if (!function_exists('nfse_obra_from_tomador')) {
  /** Sugestão para o formulário: o endereço do cliente (tomador). */
  function nfse_obra_from_tomador(array $tom): array {
    return [
      'mode' => 'ENDERECO', 'insc_imob' => '', 'cno' => '', 'cib' => '',
      'cep' => (string)($tom['zip'] ?? ''),
      'logradouro' => (string)($tom['address'] ?? ''),
      'numero' => (string)($tom['number'] ?? ''),
      'complemento' => (string)($tom['complement'] ?? ''),
      'bairro' => (string)($tom['district'] ?? ''),
    ];
  }
}

if (!function_exists('nfse_obra_summary')) {
  function nfse_obra_summary(array $d): string {
    if ($d['mode'] === 'CNO') return 'CNO ' . $d['cno'];
    if ($d['mode'] === 'CIB') return 'CIB ' . $d['cib'];
    $cep = $d['cep'];
    if (strlen($cep) === 8) $cep = substr($cep, 0, 5) . '-' . substr($cep, 5);
    return trim($d['logradouro'] . ', ' . $d['numero'] . ($d['complemento'] !== '' ? ' ' . $d['complemento'] : '') . ' - ' . $d['bairro'] . ' - CEP ' . $cep);
  }
}

if (!function_exists('nfse_obra_add_xml')) {
  /** Acrescenta <obra> em <serv>, logo depois de <cServ> (ordem do leiaute: cServ, comExt, obra). */
  function nfse_obra_add_xml(DOMDocument $dom, DOMElement $serv, ?array $d): void {
    if (!$d) return;
    $ns = $serv->namespaceURI;
    $mk = static function (string $name, ?string $value = null) use ($dom, $ns): DOMElement {
      $el = $ns ? $dom->createElementNS($ns, $name) : $dom->createElement($name);
      if ($value !== null) $el->appendChild($dom->createTextNode($value));
      return $el;
    };
    $obra = $mk('obra');
    if ($d['insc_imob'] !== '') $obra->appendChild($mk('inscImobFisc', $d['insc_imob']));
    if ($d['mode'] === 'CNO') {
      $obra->appendChild($mk('cObra', $d['cno']));
    } elseif ($d['mode'] === 'CIB') {
      $obra->appendChild($mk('cCIB', $d['cib']));
    } else {
      $end = $mk('end');
      $end->appendChild($mk('CEP', $d['cep']));
      $end->appendChild($mk('xLgr', $d['logradouro']));
      $end->appendChild($mk('nro', $d['numero'] !== '' ? $d['numero'] : 'S/N'));
      if ($d['complemento'] !== '') $end->appendChild($mk('xCpl', $d['complemento']));
      $end->appendChild($mk('xBairro', $d['bairro']));
      $obra->appendChild($end);
    }
    // Depois de cServ e de comExt (se houver); antes de atvEvento/infoCompl.
    $after = null;
    foreach ($serv->childNodes as $child) {
      if ($child instanceof DOMElement && in_array($child->localName, ['locPrest', 'cServ', 'comExt'], true)) $after = $child;
    }
    if ($after && $after->nextSibling) $serv->insertBefore($obra, $after->nextSibling);
    else $serv->appendChild($obra);
  }
}
