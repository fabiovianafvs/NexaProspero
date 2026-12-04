<?php
declare(strict_types=1);

/**
 * Transporte da NF-e emitida pelas Saídas fiscais (devolução a fornecedor e demais saídas manuais).
 *
 * Grava em fiscal_documents.transport_json (db/20261204_nfe_transporte_saidas_v1.sql):
 *   {"mod":"0".."4"|"9", "freight":float, "veic":{"placa","uf","rntc"}|null,
 *    "vol":{"qvol":int|null,"esp":"","marca":"","nvol":"","peso_l":float|null,"peso_b":float|null}}
 * A transportadora fica em fiscal_document_participants com role TRANSPORTADOR (o mesmo
 * lugar que o Pedido Detalhado usa), e o XML monta <transp> com modFrete, <transporta> e <vol>.
 * Sem a migração nada muda: a seção não aparece e o XML continua com modFrete 9.
 * Valor do frete: rateado entre os itens pelo valor (fiscal_transp_allocate) e somado ao total da
 * nota (vFrete do item e do total; entra na base do ICMS calculada e do IBS/CBS).
 * Veículo (placa/UF/RNTC): só vai no grupo <veicTransp> em operação interna (idDest=1); em
 * operação interestadual a SEFAZ recusa (rejeição 868), então a placa vai nas Informações Complementares.
 */

if (!function_exists('fiscal_transp_ready')) {
  function fiscal_transp_ready(PDO $pdo): bool {
    static $cache = null;
    if ($cache !== null) return $cache;
    try { $cache = fiscal_column_exists($pdo, 'fiscal_documents', 'transport_json'); } catch (Throwable $e) { $cache = false; }
    return $cache;
  }
}

if (!function_exists('fiscal_transp_modes')) {
  function fiscal_transp_modes(): array {
    return [
      '9' => '9 - Sem ocorrência de transporte',
      '0' => '0 - Por conta do remetente (CIF) — nós pagamos',
      '1' => '1 - Por conta do destinatário (FOB) — o fornecedor paga',
      '2' => '2 - Por conta de terceiros',
      '3' => '3 - Transporte próprio por conta do remetente',
      '4' => '4 - Transporte próprio por conta do destinatário',
    ];
  }
}

if (!function_exists('fiscal_transp_text')) {
  function fiscal_transp_text($value, int $max): string {
    $s = trim(preg_replace('/\s+/u', ' ', (string)$value) ?? '');
    return function_exists('mb_substr') ? mb_substr($s, 0, $max, 'UTF-8') : substr($s, 0, $max);
  }
}

if (!function_exists('fiscal_transp_decimal')) {
  /** Aceita 1.234,567 / 1234,567 / 1234.567; vazio = null. */
  function fiscal_transp_decimal($value): ?float {
    $s = trim((string)$value);
    if ($s === '') return null;
    if (str_contains($s, ',')) $s = str_replace('.', '', $s);
    $s = str_replace(',', '.', $s);
    $s = preg_replace('/[^0-9.]/', '', $s) ?: '';
    if ($s === '' || !is_numeric($s)) return null;
    return round((float)$s, 3);
  }
}

if (!function_exists('fiscal_transp_from_post')) {
  /**
   * Lê e confere os campos "transp_*" do formulário. Devolve null quando o formulário não
   * trouxe a seção (campo transp_form), para outros formulários não apagarem o que foi gravado.
   * Lança RuntimeException com a mensagem para o usuário quando algo está errado.
   */
  function fiscal_transp_from_post(array $post): ?array {
    if (empty($post['transp_form'])) return null;
    $mode = (string)(preg_replace('/\D+/', '', (string)($post['transp_mod'] ?? '9')) ?? '');
    if (!array_key_exists($mode, fiscal_transp_modes())) $mode = '9';

    $carrier = null;
    if ($mode !== '9') {
      $doc = preg_replace('/\D+/', '', (string)($post['transp_doc'] ?? '')) ?: '';
      $name = fiscal_transp_text($post['transp_name'] ?? '', 60);
      $ieRaw = strtoupper(trim((string)($post['transp_ie'] ?? '')));
      $ie = $ieRaw === 'ISENTO' ? 'ISENTO' : (preg_replace('/\D+/', '', $ieRaw) ?: '');
      $uf = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', (string)($post['transp_uf'] ?? '')) ?: '', 0, 2));
      $address = fiscal_transp_text($post['transp_address'] ?? '', 60);
      $city = fiscal_transp_text($post['transp_city'] ?? '', 60);
      if ($doc !== '' || $name !== '' || $ie !== '' || $address !== '' || $city !== '' || $uf !== '') {
        if ($doc !== '' && !in_array(strlen($doc), [11, 14], true)) throw new RuntimeException('Transporte: o CPF/CNPJ da transportadora está incompleto.');
        if ($name === '') throw new RuntimeException('Transporte: informe o nome da transportadora (ou deixe todos os campos dela em branco).');
        if ($ie !== '' && $ie !== 'ISENTO' && (strlen($ie) < 2 || strlen($ie) > 14)) throw new RuntimeException('Transporte: a IE da transportadora deve ter de 2 a 14 dígitos ou ser ISENTO.');
        if ($ie !== '' && $uf === '') throw new RuntimeException('Transporte: com a IE da transportadora informada, a UF dela é obrigatória.');
        if ($uf !== '' && !in_array($uf, ['AC','AL','AP','AM','BA','CE','DF','ES','GO','MA','MT','MS','MG','PA','PB','PR','PE','PI','RJ','RN','RS','RO','RR','SC','SP','SE','TO','EX'], true)) {
          throw new RuntimeException('Transporte: UF da transportadora inválida.');
        }
        $carrier = ['person_id' => max(0, (int)($post['transp_person_id'] ?? 0)), 'document' => $doc, 'name' => $name, 'ie' => $ie, 'address' => $address, 'city' => $city, 'uf' => $uf];
      }
    }

    // Valor do frete e veículo só valem com transporte (modalidade diferente de 9).
    $freight = 0.0;
    $veic = null;
    if ($mode !== '9') {
      $fRaw = trim((string)($post['transp_freight'] ?? ''));
      if ($fRaw !== '') {
        $fVal = fiscal_transp_decimal($fRaw);
        if ($fVal === null) throw new RuntimeException('Transporte: valor do frete inválido.');
        $freight = round($fVal, 2);
      }
      $placa = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)($post['transp_placa'] ?? '')) ?: '');
      $vUf = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', (string)($post['transp_veic_uf'] ?? '')) ?: '', 0, 2));
      $rntc = fiscal_transp_text($post['transp_rntc'] ?? '', 20);
      if ($placa !== '' || $vUf !== '' || $rntc !== '') {
        if (!preg_match('/^[A-Z]{3}[0-9][A-Z0-9][0-9]{2}$/', $placa)) throw new RuntimeException('Transporte: placa do veículo inválida (ex.: ABC1234 ou ABC1D23).');
        if ($vUf === '' || !in_array($vUf, ['AC','AL','AP','AM','BA','CE','DF','ES','GO','MA','MT','MS','MG','PA','PB','PR','PE','PI','RJ','RN','RS','RO','RR','SC','SP','SE','TO','EX'], true)) {
          throw new RuntimeException('Transporte: informe a UF da placa do veículo.');
        }
        $veic = ['placa' => $placa, 'uf' => $vUf, 'rntc' => $rntc];
      }
    }

    $qvolRaw = trim((string)($post['transp_qvol'] ?? ''));
    $qvol = null;
    if ($qvolRaw !== '') {
      if (!preg_match('/^\d{1,15}$/', $qvolRaw)) throw new RuntimeException('Transporte: a quantidade de volumes deve ser um número inteiro.');
      $qvol = (int)$qvolRaw;
    }
    $pesoL = fiscal_transp_decimal($post['transp_peso_l'] ?? '');
    $pesoB = fiscal_transp_decimal($post['transp_peso_b'] ?? '');
    if (trim((string)($post['transp_peso_l'] ?? '')) !== '' && $pesoL === null) throw new RuntimeException('Transporte: peso líquido inválido.');
    if (trim((string)($post['transp_peso_b'] ?? '')) !== '' && $pesoB === null) throw new RuntimeException('Transporte: peso bruto inválido.');
    if ($pesoL !== null && $pesoB !== null && $pesoB + 0.0005 < $pesoL) throw new RuntimeException('Transporte: o peso bruto não pode ser menor que o peso líquido.');
    $vol = [
      'qvol' => $qvol,
      'esp' => fiscal_transp_text($post['transp_esp'] ?? '', 60),
      'marca' => fiscal_transp_text($post['transp_marca'] ?? '', 60),
      'nvol' => fiscal_transp_text($post['transp_nvol'] ?? '', 60),
      'peso_l' => $pesoL,
      'peso_b' => $pesoB,
    ];
    $hasVol = $qvol !== null || $vol['esp'] !== '' || $vol['marca'] !== '' || $vol['nvol'] !== '' || $pesoL !== null || $pesoB !== null;
    return ['mod' => $mode, 'carrier' => $carrier, 'freight' => $freight, 'veic' => $veic, 'vol' => $hasVol ? $vol : null];
  }
}

if (!function_exists('fiscal_transp_save')) {
  /** Grava o transporte do documento (dentro da transação de quem chama). */
  function fiscal_transp_save(PDO $pdo, int $companyId, int $docId, array $data): void {
    if (!fiscal_transp_ready($pdo)) return;
    $json = json_encode(['mod' => (string)($data['mod'] ?? '9'), 'freight' => round((float)($data['freight'] ?? 0), 2), 'veic' => $data['veic'] ?? null, 'vol' => $data['vol'] ?? null], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $pdo->prepare('UPDATE fiscal_documents SET transport_json=?, updated_at=NOW() WHERE company_id=? AND id=?')->execute([$json, $companyId, $docId]);
    $pdo->prepare('DELETE FROM fiscal_document_participants WHERE company_id=? AND fiscal_document_id=? AND role=?')->execute([$companyId, $docId, 'TRANSPORTADOR']);
    $c = $data['carrier'] ?? null;
    if (!is_array($c) || ($c['name'] ?? '') === '') return;
    $personId = (int)($c['person_id'] ?? 0);
    if ($personId > 0) {
      // Só aceita pessoa da própria empresa.
      $st = $pdo->prepare('SELECT id FROM finance_people WHERE company_id=? AND id=? LIMIT 1');
      try { $st->execute([$companyId, $personId]); if (!$st->fetchColumn()) $personId = 0; } catch (Throwable $e) { $personId = 0; }
    }
    $pdo->prepare('INSERT INTO fiscal_document_participants (fiscal_document_id, company_id, role, person_id, document, state_registration, name, email, phone, zip_code, address, number, complement, district, city, city_ibge, state, country_code, country_name, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW())')
      ->execute([$docId, $companyId, 'TRANSPORTADOR', $personId ?: null, (string)$c['document'], (string)$c['ie'], (string)$c['name'], '', '', '', (string)$c['address'], '', '', '', (string)$c['city'], '', (string)$c['uf'], '1058', 'BRASIL']);
  }
}

if (!function_exists('fiscal_transp_save_from_post')) {
  function fiscal_transp_save_from_post(PDO $pdo, int $companyId, int $docId, array $post): void {
    if (!fiscal_transp_ready($pdo)) return;
    $data = fiscal_transp_from_post($post);
    if ($data === null) return;
    fiscal_transp_save($pdo, $companyId, $docId, $data);
  }
}

if (!function_exists('fiscal_transp_doc_data')) {
  /** Transporte gravado no documento (linha de fiscal_documents); [] = nada gravado. */
  function fiscal_transp_doc_data(array $doc): array {
    $raw = trim((string)($doc['transport_json'] ?? ''));
    if ($raw === '') return [];
    $d = json_decode($raw, true);
    if (!is_array($d)) return [];
    $mode = (string)(preg_replace('/\D+/', '', (string)($d['mod'] ?? '9')) ?? '');
    if (!array_key_exists($mode, fiscal_transp_modes())) $mode = '9';
    $veic = is_array($d['veic'] ?? null) && ($d['veic']['placa'] ?? '') !== '' ? $d['veic'] : null;
    return ['mod' => $mode, 'freight' => $mode === '9' ? 0.0 : max(0.0, round((float)($d['freight'] ?? 0), 2)), 'veic' => $mode === '9' ? null : $veic, 'vol' => is_array($d['vol'] ?? null) ? $d['vol'] : null];
  }
}

if (!function_exists('fiscal_transp_doc_values')) {
  /** Valores para o formulário de edição: transport_json + transportadora gravada no documento. */
  function fiscal_transp_doc_values(PDO $pdo, int $companyId, array $doc): array {
    $d = fiscal_transp_doc_data($doc);
    $out = ['mod' => (string)($d['mod'] ?? '9'), 'carrier' => [], 'freight' => (float)($d['freight'] ?? 0), 'veic' => $d['veic'] ?? [], 'vol' => $d['vol'] ?? []];
    try {
      $p = fiscal_nfce_document_participant($pdo, $companyId, (int)($doc['id'] ?? 0), 'TRANSPORTADOR');
      if ($p) $out['carrier'] = ['person_id' => (int)($p['person_id'] ?? 0), 'name' => (string)($p['name'] ?? ''), 'document' => (string)($p['document'] ?? ''), 'ie' => (string)($p['state_registration'] ?? ''), 'address' => (string)($p['address'] ?? ''), 'city' => (string)($p['city'] ?? ''), 'uf' => (string)($p['state'] ?? '')];
    } catch (Throwable $e) {}
    return $out;
  }
}

if (!function_exists('fiscal_transp_allocate')) {
  /** Rateia o valor do frete entre os itens pelo valor de cada um (a sobra de centavos fica no último). */
  function fiscal_transp_allocate(float $amount, array $weights): array {
    $amount = round($amount, 2);
    $n = count($weights);
    if ($n === 0) return [];
    if ($amount <= 0) return array_fill(0, $n, 0.0);
    $total = 0.0; foreach ($weights as $w) $total += max(0.0, (float)$w);
    $out = []; $sum = 0.0;
    foreach (array_values($weights) as $i => $w) {
      $v = $total > 0 ? round($amount * max(0.0, (float)$w) / $total, 2) : round($amount / $n, 2);
      if ($i === $n - 1) $v = round($amount - $sum, 2);
      $out[] = $v; $sum = round($sum + $v, 2);
    }
    return $out;
  }
}

if (!function_exists('fiscal_transp_add_veic_xml')) {
  /**
   * Grupo <veicTransp> (depois de transporta). Só em operação interna: em interestadual
   * (idDest=2) a SEFAZ recusa com a rejeição 868. Devolve o texto para as Informações
   * Complementares quando o veículo não pôde ir no grupo ('' = foi no grupo ou não há veículo).
   */
  function fiscal_transp_add_veic_xml(callable $add, $transp, array $data, string $idDest): string {
    $v = $data['veic'] ?? null;
    if (!is_array($v) || ($v['placa'] ?? '') === '') return '';
    if ($idDest !== '1') {
      return 'Veículo: placa ' . $v['placa'] . '/' . ($v['uf'] ?? '') . (($v['rntc'] ?? '') !== '' ? ' RNTC ' . $v['rntc'] : '') . '.';
    }
    $veic = $add($transp, 'veicTransp', '');
    $add($veic, 'placa', (string)$v['placa']);
    $add($veic, 'UF', (string)($v['uf'] ?? ''));
    $rntc = function_exists('fiscal_nfce_safe_xml_text') ? fiscal_nfce_safe_xml_text((string)($v['rntc'] ?? ''), 20) : trim((string)($v['rntc'] ?? ''));
    if ($rntc !== '') $add($veic, 'RNTC', $rntc);
    return '';
  }
}

if (!function_exists('fiscal_transp_add_vol_xml')) {
  /** Grupo <vol> dentro de <transp> (depois de modFrete/transporta, como pede o leiaute). */
  function fiscal_transp_add_vol_xml(callable $add, $transp, array $data): void {
    $v = $data['vol'] ?? null;
    if (!is_array($v)) return;
    $vol = $add($transp, 'vol', '');
    if (($v['qvol'] ?? null) !== null && $v['qvol'] !== '') $add($vol, 'qVol', (string)(int)$v['qvol']);
    $clean = static function ($s): string {
      $s = function_exists('fiscal_nfce_safe_xml_text') ? fiscal_nfce_safe_xml_text((string)$s, 60) : trim((string)$s);
      return $s;
    };
    foreach (['esp' => 'esp', 'marca' => 'marca', 'nvol' => 'nVol'] as $k => $tag) {
      $txt = $clean($v[$k] ?? '');
      if ($txt !== '') $add($vol, $tag, $txt);
    }
    if (($v['peso_l'] ?? null) !== null && $v['peso_l'] !== '') $add($vol, 'pesoL', number_format((float)$v['peso_l'], 3, '.', ''));
    if (($v['peso_b'] ?? null) !== null && $v['peso_b'] !== '') $add($vol, 'pesoB', number_format((float)$v['peso_b'], 3, '.', ''));
  }
}

if (!function_exists('fiscal_transp_carriers')) {
  /** Transportadoras do cadastro de Pessoas (marcadas como transportadora). */
  function fiscal_transp_carriers(PDO $pdo, int $companyId): array {
    try {
      if (!fiscal_column_exists($pdo, 'finance_people', 'is_carrier')) return [];
      $st = $pdo->prepare('SELECT id, name, document, state_registration, address, number, district, city, state FROM finance_people WHERE company_id=? AND active=1 AND is_carrier=1 ORDER BY name ASC, id ASC LIMIT 300');
      $st->execute([$companyId]);
      return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) { return []; }
  }
}

if (!function_exists('fiscal_transp_from_xml')) {
  /** Transporte de uma NF-e (XML da compra): transportadora e volumes somados, para sugerir na devolução. */
  function fiscal_transp_from_xml(string $xml): array {
    if (trim($xml) === '' || !class_exists('DOMDocument')) return [];
    $dom = new DOMDocument();
    $old = libxml_use_internal_errors(true);
    $ok = $dom->loadXML($xml, LIBXML_NONET | LIBXML_NOBLANKS);
    libxml_clear_errors(); libxml_use_internal_errors($old);
    if (!$ok) return [];
    $xp = new DOMXPath($dom);
    $t = $xp->query('//*[local-name()="transp"]')->item(0);
    if (!$t) return [];
    $get = static function (DOMNode $ctx, string $name) use ($xp): string {
      $n = $xp->query('./*[local-name()="' . $name . '"]', $ctx)->item(0);
      return $n ? trim((string)$n->textContent) : '';
    };
    $out = ['mod' => $get($t, 'modFrete'), 'carrier' => null, 'vol' => null];
    $tr = $xp->query('./*[local-name()="transporta"]', $t)->item(0);
    if ($tr) {
      $out['carrier'] = [
        'document' => $get($tr, 'CNPJ') ?: $get($tr, 'CPF'), 'name' => $get($tr, 'xNome'), 'ie' => $get($tr, 'IE'),
        'address' => $get($tr, 'xEnder'), 'city' => $get($tr, 'xMun'), 'uf' => $get($tr, 'UF'),
      ];
      if ($out['carrier']['name'] === '') $out['carrier'] = null;
    }
    $q = 0; $pl = 0.0; $pb = 0.0; $esp = ''; $marca = ''; $any = false;
    foreach ($xp->query('./*[local-name()="vol"]', $t) ?: [] as $v) {
      $any = true;
      $q += (int)$get($v, 'qVol');
      $pl += (float)$get($v, 'pesoL');
      $pb += (float)$get($v, 'pesoB');
      if ($esp === '') $esp = $get($v, 'esp');
      if ($marca === '') $marca = $get($v, 'marca');
    }
    if ($any) $out['vol'] = ['qvol' => $q ?: null, 'esp' => $esp, 'marca' => $marca, 'nvol' => '', 'peso_l' => $pl > 0 ? round($pl, 3) : null, 'peso_b' => $pb > 0 ? round($pb, 3) : null];
    return $out;
  }
}

if (!function_exists('fiscal_transp_form_html')) {
  /**
   * Seção "Transporte" do formulário. $values = ['mod','carrier'=>[...],'vol'=>[...]].
   * $suggest = transporte da nota de compra (botão "Copiar da nota de compra").
   */
  function fiscal_transp_form_html(PDO $pdo, int $companyId, array $values, array $suggest = [], bool $locked = false, string $wrapClass = 'fiscal-section', string $titleTag = 'h3'): string {
    $h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    if (!fiscal_transp_ready($pdo)) {
      return '<div class="' . $h($wrapClass) . '"><' . $titleTag . '>Transporte e volumes</' . $titleTag . '><div class="fiscal-muted">Para informar transportadora, pesos e volumes na NF-e, aplique a migração “NF-e - transporte e volumes nas Saídas fiscais v1” no Atualizador do Banco.</div></div>';
    }
    $mode = (string)($values['mod'] ?? '9');
    if (!array_key_exists($mode, fiscal_transp_modes())) $mode = '9';
    $c = is_array($values['carrier'] ?? null) ? $values['carrier'] : [];
    $v = is_array($values['vol'] ?? null) ? $values['vol'] : [];
    $dis = $locked ? ' disabled' : '';
    $fmtW = static fn($n): string => ($n === null || $n === '') ? '' : number_format((float)$n, 3, ',', '');
    $carriers = fiscal_transp_carriers($pdo, $companyId);

    $html = '<div class="' . $h($wrapClass) . ' transp-box" id="transpBox"><input type="hidden" name="transp_form" value="1">';
    $html .= '<div class="fiscal-list-head"><div><' . $titleTag . '>Transporte e volumes</' . $titleTag . '><div class="fiscal-muted">Saem no quadro “Transportador / volumes transportados” da NF-e.</div></div>';
    if ($suggest && !$locked && (!empty($suggest['carrier']) || !empty($suggest['vol']))) {
      $html .= '<button type="button" class="btn btn-sm" id="transpCopy" data-sug="' . $h(json_encode($suggest, JSON_UNESCAPED_UNICODE)) . '">Copiar da nota de compra</button>';
    }
    $html .= '</div><div class="fiscal-form-grid">';
    $html .= '<div class="span-2"><label>Modalidade do frete</label><select name="transp_mod" id="transpMod"' . $dis . '>';
    foreach (fiscal_transp_modes() as $k => $label) $html .= '<option value="' . $h($k) . '"' . ($k === $mode ? ' selected' : '') . '>' . $h($label) . '</option>';
    $html .= '</select></div>';
    $html .= '<div class="span-2 transp-carrier"><label>Transportadora do cadastro</label><select id="transpPick"' . $dis . '><option value="">' . ($carriers ? 'Escolha ou preencha abaixo' : 'Nenhuma pessoa marcada como transportadora') . '</option>';
    foreach ($carriers as $p) {
      $addr = trim((string)($p['address'] ?? '') . (trim((string)($p['number'] ?? '')) !== '' ? ', ' . $p['number'] : '') . (trim((string)($p['district'] ?? '')) !== '' ? ' - ' . $p['district'] : ''));
      $data = ['person_id' => (int)$p['id'], 'document' => preg_replace('/\D+/', '', (string)($p['document'] ?? '')), 'name' => (string)($p['name'] ?? ''), 'ie' => (string)($p['state_registration'] ?? ''), 'address' => $addr, 'city' => (string)($p['city'] ?? ''), 'uf' => (string)($p['state'] ?? '')];
      $html .= '<option value="' . (int)$p['id'] . '" data-c="' . $h(json_encode($data, JSON_UNESCAPED_UNICODE)) . '"' . ((int)($c['person_id'] ?? 0) === (int)$p['id'] ? ' selected' : '') . '>' . $h(($p['name'] ?? '') . (($p['document'] ?? '') !== '' ? ' · ' . $p['document'] : '')) . '</option>';
    }
    $html .= '</select><input type="hidden" name="transp_person_id" id="transp_person_id" value="' . $h((int)($c['person_id'] ?? 0) ?: '') . '"></div>';
    $fields = [
      ['transp_name', 'Nome / razão social', $c['name'] ?? '', 'span-2', 60],
      ['transp_doc', 'CPF/CNPJ', $c['document'] ?? '', '', 18],
      ['transp_ie', 'IE (ou ISENTO)', $c['ie'] ?? '', '', 14],
      ['transp_address', 'Endereço', $c['address'] ?? '', 'span-2', 60],
      ['transp_city', 'Município', $c['city'] ?? '', '', 60],
      ['transp_uf', 'UF', $c['uf'] ?? '', '', 2],
    ];
    foreach ($fields as [$name, $label, $val, $cls, $max]) {
      $html .= '<div class="transp-carrier ' . $cls . '"><label>' . $h($label) . '</label><input name="' . $name . '" id="' . $name . '" value="' . $h($val) . '" maxlength="' . (int)$max . '"' . $dis . '></div>';
    }
    $vk = is_array($values['veic'] ?? null) ? $values['veic'] : [];
    $fr = (float)($values['freight'] ?? 0);
    $vehicle = [
      ['transp_freight', 'Valor do frete (R$)', $fr > 0 ? number_format($fr, 2, ',', '.') : '', 'inputmode="decimal" placeholder="0,00"'],
      ['transp_placa', 'Placa do veículo', $vk['placa'] ?? '', 'maxlength="8" placeholder="ABC1D23" style="text-transform:uppercase"'],
      ['transp_veic_uf', 'UF da placa', $vk['uf'] ?? '', 'maxlength="2" style="text-transform:uppercase"'],
      ['transp_rntc', 'RNTC (ANTT)', $vk['rntc'] ?? '', 'maxlength="20"'],
    ];
    foreach ($vehicle as [$name, $label, $val, $attr]) {
      $html .= '<div class="transp-carrier"><label>' . $h($label) . '</label><input name="' . $name . '" id="' . $name . '" value="' . $h($val) . '" ' . $attr . $dis . '></div>';
    }
    $html .= '<div class="transp-carrier span-4 fiscal-muted" style="grid-column:1/-1;margin-top:-4px">O frete é somado ao total da NF-e e dividido entre os itens pelo valor. Em operação para outro estado a placa não pode ir no quadro do transportador (a SEFAZ recusa): ela sai nas Informações Complementares.</div>';
    $vf = [
      ['transp_qvol', 'Quantidade de volumes', ($v['qvol'] ?? null) === null ? '' : (string)(int)$v['qvol'], 'inputmode="numeric" placeholder="Ex.: 3"'],
      ['transp_esp', 'Espécie', $v['esp'] ?? '', 'maxlength="60" placeholder="Ex.: CAIXA"'],
      ['transp_marca', 'Marca', $v['marca'] ?? '', 'maxlength="60"'],
      ['transp_nvol', 'Numeração', $v['nvol'] ?? '', 'maxlength="60"'],
      ['transp_peso_l', 'Peso líquido (kg)', $fmtW($v['peso_l'] ?? null), 'inputmode="decimal" placeholder="0,000"'],
      ['transp_peso_b', 'Peso bruto (kg)', $fmtW($v['peso_b'] ?? null), 'inputmode="decimal" placeholder="0,000"'],
    ];
    foreach ($vf as [$name, $label, $val, $attr]) {
      $html .= '<div><label>' . $h($label) . '</label><input name="' . $name . '" id="' . $name . '" value="' . $h($val) . '" ' . $attr . $dis . '></div>';
    }
    $html .= '</div></div>';
    $html .= <<<'JS'
<script>
(function(){
  var box=document.getElementById('transpBox'); if(!box) return;
  var mod=document.getElementById('transpMod'), pick=document.getElementById('transpPick');
  function sync(){ var off=mod&&mod.value==='9'; box.querySelectorAll('.transp-carrier').forEach(function(el){ el.style.display=off?'none':''; }); }
  function setC(c){ if(!c) return; var map={person_id:'transp_person_id',name:'transp_name',document:'transp_doc',ie:'transp_ie',address:'transp_address',city:'transp_city',uf:'transp_uf'};
    Object.keys(map).forEach(function(k){ var el=document.getElementById(map[k]); if(el && c[k]!==undefined && c[k]!==null) el.value=String(c[k]); }); }
  function br(n){ return (n===null||n===undefined||n==='')?'':Number(n).toFixed(3).replace('.',','); }
  if(mod) mod.addEventListener('change', sync);
  if(pick) pick.addEventListener('change', function(){ var o=pick.options[pick.selectedIndex]; if(!o||!o.value){ document.getElementById('transp_person_id').value=''; return; }
    try{ setC(JSON.parse(o.getAttribute('data-c')||'{}')); }catch(e){} if(mod&&mod.value==='9'){ mod.value='0'; sync(); } });
  ['transp_name','transp_doc'].forEach(function(id){ var el=document.getElementById(id); if(el) el.addEventListener('input', function(){ if(pick&&pick.value){ pick.value=''; document.getElementById('transp_person_id').value=''; } }); });
  var cp=document.getElementById('transpCopy');
  if(cp) cp.addEventListener('click', function(){ var s={}; try{ s=JSON.parse(cp.getAttribute('data-sug')||'{}'); }catch(e){}
    if(s.carrier){ setC(Object.assign({person_id:''}, s.carrier)); if(pick) pick.value=''; if(mod&&mod.value==='9'){ mod.value='0'; } }
    if(s.vol){ var v=s.vol; var set=function(id,val){ var el=document.getElementById(id); if(el) el.value=(val===null||val===undefined)?'':String(val); };
      set('transp_qvol',v.qvol); set('transp_esp',v.esp); set('transp_marca',v.marca); set('transp_peso_l',br(v.peso_l)); set('transp_peso_b',br(v.peso_b)); }
    sync(); });
  sync();
})();
</script>
JS;
    return $html;
  }
}
