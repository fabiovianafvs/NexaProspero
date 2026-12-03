<?php
declare(strict_types=1);

/*
 * Reemissão de NFC-e/NF-e que voltaram com DUPLICIDADE (204/539) porque o número
 * já tinha sido usado por OUTRO sistema (ex.: troca de sistema sem continuar a
 * sequência da série).
 *
 * Regra de segurança (nunca gerar duas notas para a mesma venda):
 *  1) consulta a SEFAZ pela chave deste documento;
 *     - autorizada  -> só recupera o protocolo (não renumera);
 *     - cancelada   -> para;
 *     - 217 (chave não existe na SEFAZ) ou 562 (a SEFAZ tem OUTRA chave com
 *       esta série/número, de outro sistema) -> pode renumerar;
 *     - qualquer outro retorno -> para, sem mexer na numeração.
 *  2) se a chave que já usa o número (vem no texto da rejeição 539) aparecer no
 *     histórico deste mesmo documento, foi uma tentativa anterior do próprio Nexa:
 *     não renumera (orienta a recuperar).
 *  3) pega o próximo número da série ATIVA (Configurações fiscais > Séries), pulando
 *     números já usados por outros documentos do Nexa e faixas inutilizadas,
 *     gera chave nova com data/hora atual e transmite de novo.
 *  4) se a SEFAZ responder 539 outra vez (o outro sistema também usou o número
 *     seguinte), repete com o próximo número, até 5 vezes.
 * Tudo fica registrado no histórico do documento (evento RENUMERACAO_DUPLICIDADE).
 */

if (!function_exists('fiscal_dup_doc')) {
  function fiscal_dup_doc(PDO $pdo, int $companyId, int $docId, bool $forUpdate = false): ?array {
    $st = $pdo->prepare("SELECT * FROM fiscal_documents WHERE company_id=? AND id=? AND model IN ('55','65') LIMIT 1" . ($forUpdate ? ' FOR UPDATE' : ''));
    $st->execute([$companyId, $docId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
  }
}

if (!function_exists('fiscal_dup_had_duplicity')) {
  /** O documento já recebeu duplicidade da SEFAZ (no status atual ou no histórico)? */
  function fiscal_dup_had_duplicity(PDO $pdo, int $companyId, array $doc): bool {
    $status = strtoupper(trim((string)($doc['status'] ?? '')));
    if ($status === 'DUPLICIDADE') return true;
    if (fiscal_nfce_is_duplicate_response((string)($doc['sefaz_status_code'] ?? ''), (string)($doc['sefaz_status_message'] ?? ''))) return true;
    try {
      $st = $pdo->prepare("SELECT 1 FROM fiscal_document_events WHERE company_id=? AND fiscal_document_id=? AND event_type IN ('DUPLICIDADE_NFCE','DUPLICIDADE_NFE') LIMIT 1");
      $st->execute([$companyId, (int)$doc['id']]);
      return (bool)$st->fetchColumn();
    } catch (Throwable $e) {
      return false;
    }
  }
}

if (!function_exists('fiscal_dup_eligible')) {
  /** Pode usar "Reemitir com nova numeração"? (só para a tela decidir se mostra o botão) */
  function fiscal_dup_eligible(PDO $pdo, int $companyId, array $doc): bool {
    if (!in_array((string)($doc['model'] ?? ''), ['55','65'], true)) return false;
    $status = strtoupper(trim((string)($doc['status'] ?? '')));
    if ($status === 'DUPLICIDADE') return true;
    if ($status !== 'CONSULTADA') return false;
    return fiscal_dup_had_duplicity($pdo, $companyId, $doc);
  }
}

if (!function_exists('fiscal_dup_conflict_keys')) {
  /** Chaves (44 dígitos) citadas nas rejeições de duplicidade deste documento, menos a dele. */
  function fiscal_dup_conflict_keys(PDO $pdo, int $companyId, array $doc): array {
    $own = preg_replace('/\D+/', '', (string)($doc['access_key'] ?? ''));
    $texts = [(string)($doc['sefaz_status_message'] ?? '')];
    try {
      $st = $pdo->prepare("SELECT status_message, response_xml FROM fiscal_document_events WHERE company_id=? AND fiscal_document_id=? AND event_type IN ('DUPLICIDADE_NFCE','DUPLICIDADE_NFE') ORDER BY id DESC LIMIT 10");
      $st->execute([$companyId, (int)$doc['id']]);
      foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $ev) {
        $texts[] = (string)($ev['status_message'] ?? '');
        if (preg_match_all('~<xMotivo>([^<]*)</xMotivo>~i', (string)($ev['response_xml'] ?? ''), $m)) {
          foreach ($m[1] as $mot) $texts[] = (string)$mot;
        }
      }
    } catch (Throwable $e) {}
    $keys = [];
    foreach ($texts as $t) {
      if (preg_match_all('/(?<!\d)(\d{44})(?!\d)/', $t, $m)) {
        foreach ($m[1] as $k) if ($k !== $own) $keys[$k] = true;
      }
    }
    return array_keys($keys);
  }
}

if (!function_exists('fiscal_dup_keys_in_text')) {
  /** Chaves de 44 dígitos citadas num texto (menos a informada). */
  function fiscal_dup_keys_in_text(string $text, string $except = ''): array {
    $out = [];
    if (preg_match_all('/(?<!\d)(\d{44})(?!\d)/', $text, $m)) {
      foreach ($m[1] as $k) if ($k !== $except) $out[$k] = true;
    }
    return array_keys($out);
  }
}

if (!function_exists('fiscal_dup_key_same_sale')) {
  /** A chave é de outro documento do Nexa da MESMA venda/origem? */
  function fiscal_dup_key_same_sale(PDO $pdo, int $companyId, array $doc, string $key): bool {
    try {
      $st = $pdo->prepare('SELECT source_type, source_id FROM fiscal_documents WHERE company_id=? AND access_key=? AND id<>? LIMIT 1');
      $st->execute([$companyId, $key, (int)$doc['id']]);
      $row = $st->fetch(PDO::FETCH_ASSOC);
      if (!$row) return false;
      return (string)($row['source_type'] ?? '') === (string)($doc['source_type'] ?? '')
        && (int)($row['source_id'] ?? 0) === (int)($doc['source_id'] ?? 0)
        && (int)($row['source_id'] ?? 0) > 0;
    } catch (Throwable $e) {
      return true; // na dúvida, não renumera
    }
  }
}

if (!function_exists('fiscal_dup_key_is_own_attempt')) {
  /** A chave aparece no histórico deste mesmo documento (tentativa anterior do Nexa)? */
  function fiscal_dup_key_is_own_attempt(PDO $pdo, int $companyId, int $docId, string $key): bool {
    if (strlen($key) !== 44) return false;
    try {
      $st = $pdo->prepare("SELECT 1 FROM fiscal_document_events WHERE company_id=? AND fiscal_document_id=? AND event_type NOT IN ('DUPLICIDADE_NFCE','DUPLICIDADE_NFE','CONSULTA_CHAVE_NFCE','CONSULTA_CHAVE_NFE') AND (notes LIKE ? OR request_xml LIKE ?) LIMIT 1");
      $like = '%' . $key . '%';
      $st->execute([$companyId, $docId, $like, $like]);
      return (bool)$st->fetchColumn();
    } catch (Throwable $e) {
      return true; // na dúvida, não renumera
    }
  }
}

if (!function_exists('fiscal_dup_number_in_use')) {
  /** Número já usado por outro documento do Nexa (mesmo modelo/série/ambiente) ou inutilizado. */
  function fiscal_dup_number_in_use(PDO $pdo, int $companyId, string $model, int $series, string $environment, int $number, int $exceptDocId): bool {
    $st = $pdo->prepare("SELECT 1 FROM fiscal_documents WHERE company_id=? AND model=? AND CAST(COALESCE(NULLIF(series,''),'0') AS UNSIGNED)=? AND environment=? AND number=? AND id<>? LIMIT 1");
    $st->execute([$companyId, $model, $series, $environment, $number, $exceptDocId]);
    if ($st->fetchColumn()) return true;
    try {
      $st = $pdo->prepare("SELECT 1 FROM fiscal_inutilizations WHERE company_id=? AND model=? AND series=? AND environment=? AND status='HOMOLOGADA' AND fiscal_year=? AND ? BETWEEN start_number AND end_number LIMIT 1");
      $st->execute([$companyId, $model, $series, $environment, date('y'), $number]);
      if ($st->fetchColumn()) return true;
    } catch (Throwable $e) {}
    return false;
  }
}

if (!function_exists('fiscal_dup_renumber')) {
  /**
   * Troca série/número/chave do documento pelo próximo número livre da série ativa.
   * Deve ser chamada só depois de a SEFAZ confirmar que a chave atual não existe.
   */
  function fiscal_dup_renumber(PDO $pdo, int $companyId, int $docId, array $cfg, string $reason): array {
    $own = !$pdo->inTransaction();
    if ($own) $pdo->beginTransaction();
    try {
      $doc = fiscal_dup_doc($pdo, $companyId, $docId, true);
      if (!$doc) throw new RuntimeException('Documento fiscal não encontrado.');
      if (!fiscal_dup_eligible($pdo, $companyId, $doc)) {
        throw new RuntimeException('Este documento não está mais em duplicidade (situação atual: ' . ($doc['status'] ?? '-') . '). Atualize a tela.');
      }
      $model = (string)$doc['model'];
      $env = strtoupper(trim((string)($doc['environment'] ?? '')));
      $series = fiscal_nfce_active_series($pdo, $companyId, $model, $env);
      if (!$series) {
        throw new RuntimeException('Não há série ativa de ' . fiscal_doc_model_label($model) . ' no ambiente ' . $env . '. Cadastre/ative a série em Configurações fiscais > Séries.');
      }
      $seriesId = (int)$series['id'];
      $stS = $pdo->prepare('SELECT * FROM fiscal_document_series WHERE company_id=? AND id=? LIMIT 1 FOR UPDATE');
      $stS->execute([$companyId, $seriesId]);
      $seriesRow = $stS->fetch(PDO::FETCH_ASSOC) ?: $series;
      $seriesValue = preg_replace('/\D+/', '', (string)($seriesRow['series'] ?? '1')) ?: '1';
      $seriesInt = (int)$seriesValue;
      $number = max(1, (int)($seriesRow['next_number'] ?? 1));
      $guard = 0;
      while (fiscal_dup_number_in_use($pdo, $companyId, $model, $seriesInt, $env, $number, $docId)) {
        $number++;
        if (++$guard > 5000) throw new RuntimeException('Não foi possível achar um número livre na série ' . $seriesValue . '. Confira o próximo número em Configurações fiscais > Séries.');
      }
      if ($number > 999999999) throw new RuntimeException('A série ' . $seriesValue . ' chegou ao número máximo. Cadastre uma série nova.');
      $pdo->prepare('UPDATE fiscal_document_series SET last_number=?, next_number=?, updated_at=NOW() WHERE company_id=? AND id=?')
        ->execute([$number, $number + 1, $companyId, $seriesId]);

      $issue = date('Y-m-d H:i:s');
      $newKey = fiscal_nfce_make_access_key($cfg, $model, $seriesValue, $number, $issue, '1');
      $oldKey = preg_replace('/\D+/', '', (string)($doc['access_key'] ?? ''));
      $oldSeries = (string)($doc['series'] ?? '');
      $oldNumber = (int)($doc['number'] ?? 0);
      $pdo->prepare("UPDATE fiscal_documents
          SET series=?, number=?, access_key=?,
              operation_datetime=COALESCE(operation_datetime,issue_datetime,created_at),
              issue_datetime=?, exit_entry_datetime=?, emission_type='NORMAL',
              status=?, sefaz_status_code=NULL, sefaz_status_message=?, protocol_number=NULL,
              xml_raw=NULL, xml_hash=NULL, updated_at=NOW()
        WHERE company_id=? AND id=?")
        ->execute([
          $seriesValue, $number, $newKey, $issue, $issue,
          $model === '55' ? 'PRE_NFE' : 'PRE_NFCE',
          'Renumerado após duplicidade: série ' . $oldSeries . ' nº ' . $oldNumber . ' → série ' . $seriesValue . ' nº ' . $number . '.',
          $companyId, $docId,
        ]);
      fiscal_nfce_append_event(
        $pdo, $companyId, $docId, 'RENUMERACAO_DUPLICIDADE', 'INFO',
        'Nova numeração: série ' . $seriesValue . ' nº ' . $number . ' (antes série ' . $oldSeries . ' nº ' . $oldNumber . ').',
        '', '', '',
        'Chave anterior: ' . ($oldKey !== '' ? $oldKey : '-') . ' | Nova chave: ' . $newKey . ' | dhEmi: ' . $issue . ' | Motivo: ' . $reason
      );
      if ($own) $pdo->commit();
      return ['series'=>$seriesValue, 'number'=>$number, 'access_key'=>$newKey, 'old_series'=>$oldSeries, 'old_number'=>$oldNumber];
    } catch (Throwable $e) {
      if ($own && $pdo->inTransaction()) $pdo->rollBack();
      throw $e;
    }
  }
}

if (!function_exists('fiscal_dup_check_before_renumber')) {
  /**
   * Confere na SEFAZ e no histórico se é seguro renumerar.
   * Devolve ['action'=>'recovered', 'result'=>...] quando a chave já estava autorizada,
   * ou ['action'=>'renumber', 'reason'=>...]. Qualquer dúvida = exceção (nada muda).
   */
  function fiscal_dup_check_before_renumber(PDO $pdo, int $companyId, int $docId): array {
    $doc = fiscal_dup_doc($pdo, $companyId, $docId);
    if (!$doc) throw new RuntimeException('Documento fiscal não encontrado.');
    $model = (string)$doc['model'];
    $label = fiscal_doc_model_label($model);
    if (function_exists('fiscal_multi_company_document_homologation_is_cross') && fiscal_multi_company_document_homologation_is_cross($pdo, $model)) {
      throw new RuntimeException('A reemissão com nova numeração não é feita no Multiempresa (F11). Entre direto na empresa.');
    }
    if (!fiscal_dup_eligible($pdo, $companyId, $doc)) {
      throw new RuntimeException('Esta ' . $label . ' não está em duplicidade (situação: ' . ($doc['status'] ?? '-') . ').');
    }
    $cfg = fiscal_company_config($pdo, $companyId);
    $cfgEnv = strtoupper(trim((string)($cfg['environment'] ?? 'HOMOLOGACAO')));
    $docEnv = strtoupper(trim((string)($doc['environment'] ?? '')));
    if ($docEnv !== $cfgEnv) {
      throw new RuntimeException('Esta ' . $label . ' foi gerada em ' . $docEnv . ' e a empresa está em ' . $cfgEnv . '. Não é possível reemitir.');
    }
    foreach (fiscal_dup_conflict_keys($pdo, $companyId, $doc) as $k) {
      if (fiscal_dup_key_is_own_attempt($pdo, $companyId, $docId, $k)) {
        throw new RuntimeException('O número desta ' . $label . ' está numa chave que o próprio Nexa já enviou antes (' . $k . '). Não vamos renumerar para não gerar nota em dobro: use "Recuperar" ou fale com o suporte.');
      }
    }

    if (function_exists('nexa_progress')) nexa_progress('Consultando a ' . $label . ' na SEFAZ pela chave de acesso...');
    $consult = fiscal_nfce_consult_document_status($pdo, $companyId, $docId);
    $status = (string)($consult['status'] ?? '');
    $code = trim((string)($consult['code'] ?? ''));
    if (!empty($consult['ok']) && $status === 'AUTORIZADA') {
      return ['action'=>'recovered', 'result'=>$consult + ['recovered'=>true]];
    }
    if ($status === 'CANCELADA') {
      throw new RuntimeException('A SEFAZ informa que esta ' . $label . ' está cancelada. Nada foi alterado.');
    }
    if ($code === '562') {
      // 562 = "Código Numérico informado na Chave de Acesso difere do Código Numérico da NF-e [chNFe:...]":
      // a SEFAZ tem OUTRA nota com esta série/número (a do sistema antigo) e a nossa chave não existe lá.
      // Só aceita se a chave citada for de outra nota e não de uma tentativa do próprio Nexa para esta venda.
      $own = preg_replace('/\D+/', '', (string)($doc['access_key'] ?? ''));
      $other = fiscal_dup_keys_in_text((string)($consult['message'] ?? ''), $own);
      if (!$other) {
        throw new RuntimeException('A SEFAZ respondeu 562 sem informar a chave da outra nota. Nada foi alterado; confira a ' . $label . ' com o suporte.');
      }
      foreach ($other as $k) {
        if (fiscal_dup_key_is_own_attempt($pdo, $companyId, $docId, $k) || fiscal_dup_key_same_sale($pdo, $companyId, $doc, $k)) {
          throw new RuntimeException('A outra nota com este número (' . $k . ') foi gerada pelo próprio Nexa para esta venda. Não vamos renumerar para não gerar nota em dobro: fale com o suporte.');
        }
      }
    } elseif ($code !== '217') {
      throw new RuntimeException('A SEFAZ não confirmou que a chave desta ' . $label . ' está livre (retorno ' . ($code !== '' ? $code : '-') . ' - ' . (string)($consult['message'] ?? '-') . '). Nada foi alterado; tente de novo mais tarde.');
    }
    return ['action'=>'renumber', 'cfg'=>$cfg, 'reason'=>'SEFAZ ' . $code . ': ' . (string)($consult['message'] ?? 'chave não encontrada')];
  }
}

if (!function_exists('fiscal_dup_reissue')) {
  /**
   * Reemite o documento em duplicidade com o próximo número da série ativa.
   * $send(int $docId): array = como transmitir depois de renumerar (padrão: fiscal_nfce_authorize_document).
   */
  function fiscal_dup_reissue(PDO $pdo, int $companyId, int $docId, ?callable $send = null): array {
    if (function_exists('set_time_limit')) @set_time_limit(300);
    $send = $send ?: static function (int $id) use ($pdo, $companyId): array {
      return fiscal_nfce_authorize_document($pdo, $companyId, $id);
    };
    $attempts = [];
    $result = [];
    for ($try = 1; $try <= 5; $try++) {
      $check = fiscal_dup_check_before_renumber($pdo, $companyId, $docId);
      if ($check['action'] === 'recovered') {
        $r = $check['result'];
        $r['renumbered'] = $attempts;
        return $r;
      }
      $info = fiscal_dup_renumber($pdo, $companyId, $docId, $check['cfg'], $check['reason']);
      $attempts[] = $info;
      if (function_exists('nexa_progress')) nexa_progress('Nova numeração: série ' . $info['series'] . ' nº ' . $info['number'] . '. Transmitindo...');
      $result = $send($docId);
      $result['renumbered'] = $attempts;
      $result['series'] = $info['series'];
      $result['number'] = $info['number'];
      $code = trim((string)($result['code'] ?? ''));
      // 539 = o número novo também já foi usado pelo outro sistema: tenta o próximo.
      if (empty($result['ok']) && ($result['status'] ?? '') === 'DUPLICIDADE' && $code === '539') continue;
      return $result;
    }
    return $result;
  }
}

if (!function_exists('fiscal_dup_pending_docs')) {
  /** Documentos da empresa que podem ser reemitidos (mais antigos primeiro). */
  function fiscal_dup_pending_docs(PDO $pdo, int $companyId, int $limit = 200): array {
    $st = $pdo->prepare("SELECT id, company_id, model, series, number, access_key, status, environment, sefaz_status_code, sefaz_status_message FROM fiscal_documents WHERE company_id=? AND model IN ('55','65') AND status IN ('DUPLICIDADE','CONSULTADA') ORDER BY id ASC LIMIT " . max(1, min(1000, $limit)));
    $st->execute([$companyId]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $doc) {
      if (fiscal_dup_eligible($pdo, $companyId, $doc)) $out[] = $doc;
    }
    return $out;
  }
}
