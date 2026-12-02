<?php
declare(strict_types=1);

/**
 * Rotinas e Tarefas — V2 Rotinas (db/20261202_rotinas_tarefas_v2.sql). Carregado no fim de
 * config/tarefas_module.php.
 *
 * Rotina (rt_rotinas + itens em rt_rotina_itens) = checklist que se repete: em dias da semana
 * (frequencia SEMANA, dias_semana "1,2,3,4,5" com 1 = segunda … 7 = domingo) ou uma vez por mês
 * (MENSAL, dia_mes 1–31; dia que não existe no mês = último dia do mês). Prazo = o próprio dia, até
 * hora_limite (sem hora = fim do dia).
 *
 * Geração (tf_rotinas_gerar, sem rotina agendada): a cada tela de Rotinas e Tarefas aberta, cria as
 * tarefas dos dias que faltam (desde gerada_ate, no máximo 7 dias para trás) com origem ROTINA,
 * origem_ref = id da rotina e data_ref = dia; a chave única (company_id, origem, origem_ref, data_ref)
 * impede gerar duas vezes. Os itens da rotina são COPIADOS para o checklist da tarefa (mudar a rotina
 * depois não mexe nas tarefas já criadas). Ao gerar um dia novo, a tarefa anterior da mesma rotina que
 * ficou aberta é encerrada como "Não feita" (CANCELADA sem cancelada_por). Rotina não avisa pelo Chat.
 * Rotina só pausa (ativo = 0), nunca é apagada.
 */

if (!function_exists('tf_rot_dias_semana')) {
  function tf_rot_dias_semana(): array {
    return [1 => 'Seg', 2 => 'Ter', 3 => 'Qua', 4 => 'Qui', 5 => 'Sex', 6 => 'Sáb', 7 => 'Dom'];
  }
  /** "1,2,3" → [1,2,3] (só 1–7, sem repetir, em ordem). */
  function tf_rot_dias(?string $csv): array {
    $d = array_values(array_unique(array_filter(array_map('intval', explode(',', (string)$csv)), static fn($n) => $n >= 1 && $n <= 7)));
    sort($d);
    return $d;
  }
  /** A rotina acontece no dia (AAAA-MM-DD)? Respeita início e fim. */
  function tf_rot_ocorre(array $r, string $date): bool {
    if ($date < (string)$r['data_inicio']) return false;
    if (!empty($r['data_fim']) && $date > (string)$r['data_fim']) return false;
    $ts = strtotime($date . ' 12:00:00');
    if ($ts === false) return false;
    if ((string)$r['frequencia'] === 'MENSAL') {
      $dia = max(1, min(31, (int)$r['dia_mes']));
      return (int)date('j', $ts) === min($dia, (int)date('t', $ts));
    }
    return in_array((int)date('N', $ts), tf_rot_dias((string)$r['dias_semana']), true);
  }
  /** Próximo dia em que a rotina acontece, a partir de $from (inclusive), em até 62 dias. */
  function tf_rot_proxima(array $r, string $from): ?string {
    $ts = strtotime($from . ' 12:00:00');
    for ($i = 0; $i < 62; $i++) {
      $d = date('Y-m-d', strtotime('+' . $i . ' days', $ts));
      if (tf_rot_ocorre($r, $d)) return $d;
      if (!empty($r['data_fim']) && $d > (string)$r['data_fim']) return null;
    }
    return null;
  }
  /** "Seg a Sex · até 08:30", "Todos os dias", "Toda segunda", "Todo dia 5 do mês". */
  function tf_rot_quando(array $r): string {
    $hora = !empty($r['hora_limite']) ? ' · até ' . substr((string)$r['hora_limite'], 0, 5) : '';
    if ((string)$r['frequencia'] === 'MENSAL') {
      $d = (int)$r['dia_mes'];
      return ($d >= 31 ? 'Último dia do mês' : 'Todo dia ' . $d . ' do mês') . $hora;
    }
    $dias = tf_rot_dias((string)$r['dias_semana']);
    $nomes = tf_rot_dias_semana();
    $longos = [1 => 'segunda', 2 => 'terça', 3 => 'quarta', 4 => 'quinta', 5 => 'sexta', 6 => 'sábado', 7 => 'domingo'];
    if ($dias === [1, 2, 3, 4, 5, 6, 7]) $txt = 'Todos os dias';
    elseif ($dias === [1, 2, 3, 4, 5]) $txt = 'Seg a Sex';
    elseif ($dias === [1, 2, 3, 4, 5, 6]) $txt = 'Seg a Sáb';
    elseif (count($dias) === 1) $txt = ($dias[0] >= 6 ? 'Todo ' : 'Toda ') . $longos[$dias[0]];
    else $txt = implode(', ', array_map(static fn($n) => $nomes[$n], $dias));
    return $txt . $hora;
  }
}

if (!function_exists('tf_rot_get')) {
  function tf_rot_get(PDO $pdo, int $companyId, int $id): ?array {
    if (!tf_v2_ready($pdo)) return null;
    $st = $pdo->prepare('SELECT r.*, s.nome AS setor_nome, s.cor AS setor_cor FROM rt_rotinas r LEFT JOIN rt_setores s ON s.id = r.setor_id AND s.company_id = r.company_id WHERE r.company_id = ? AND r.id = ? LIMIT 1');
    $st->execute([$companyId, $id]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
  }
  function tf_rot_itens(PDO $pdo, int $companyId, int $rotinaId): array {
    $st = $pdo->prepare('SELECT id, ordem, texto, exige_foto FROM rt_rotina_itens WHERE company_id = ? AND rotina_id = ? ORDER BY ordem, id');
    $st->execute([$companyId, $rotinaId]);
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
  }
  /** Rotinas da empresa (ativas primeiro) com a quantidade de itens. */
  function tf_rot_list(PDO $pdo, int $companyId): array {
    if (!tf_v2_ready($pdo)) return [];
    $st = $pdo->prepare('SELECT r.*, s.nome AS setor_nome, s.cor AS setor_cor,
        (SELECT COUNT(*) FROM rt_rotina_itens i WHERE i.company_id = r.company_id AND i.rotina_id = r.id) AS n_itens
      FROM rt_rotinas r LEFT JOIN rt_setores s ON s.id = r.setor_id AND s.company_id = r.company_id
      WHERE r.company_id = ? ORDER BY r.ativo DESC, r.titulo, r.id');
    $st->execute([$companyId]);
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
  }
}

if (!function_exists('tf_rot_save')) {
  /**
   * Cria ($id = 0) ou altera uma rotina (só gestor). $in: titulo, descricao, responsavel_id, setor_id,
   * prioridade, frequencia (SEMANA|MENSAL), dias[] (1–7), dia_mes, hora_limite (HH:MM ou vazio),
   * exige_foto, data_inicio, data_fim, item_texto[i], item_foto[i]. Mudanças valem para as próximas tarefas.
   */
  function tf_rot_save(PDO $pdo, int $companyId, int $uid, array $in, int $id = 0): int {
    if (!tf_v2_ready($pdo)) throw new RuntimeException('Aplique a atualização "Rotinas e Tarefas v2" no Atualizador do Banco.');
    $titulo = trim(preg_replace('/\s+/', ' ', (string)($in['titulo'] ?? '')) ?? '');
    if ($titulo === '' || mb_strlen($titulo) > 160) throw new RuntimeException('Informe o nome da rotina (até 160 letras).');
    $descricao = trim((string)($in['descricao'] ?? ''));
    if (mb_strlen($descricao) > 5000) throw new RuntimeException('As instruções podem ter no máximo 5.000 caracteres.');
    $prioridade = strtoupper(trim((string)($in['prioridade'] ?? 'NORMAL')));
    if (!isset(tf_prioridades()[$prioridade])) $prioridade = 'NORMAL';
    $freq = (string)($in['frequencia'] ?? 'SEMANA') === 'MENSAL' ? 'MENSAL' : 'SEMANA';
    $dias = tf_rot_dias(implode(',', array_map('strval', (array)($in['dias'] ?? []))));
    $diaMes = (int)($in['dia_mes'] ?? 0);
    if ($freq === 'SEMANA' && !$dias) throw new RuntimeException('Marque pelo menos um dia da semana.');
    if ($freq === 'MENSAL' && ($diaMes < 1 || $diaMes > 31)) throw new RuntimeException('Escolha o dia do mês.');
    $hora = trim((string)($in['hora_limite'] ?? ''));
    if ($hora !== '' && !preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $hora)) throw new RuntimeException('Hora limite inválida.');
    $ini = trim((string)($in['data_inicio'] ?? '')) ?: date('Y-m-d');
    $fim = trim((string)($in['data_fim'] ?? ''));
    foreach ([$ini, $fim] as $d) {
      if ($d === '') continue;
      $o = DateTime::createFromFormat('!Y-m-d', $d);
      if (!$o || $o->format('Y-m-d') !== $d || (int)$o->format('Y') < 2000 || (int)$o->format('Y') > 2100) throw new RuntimeException('Data inválida.');
    }
    if ($fim !== '' && $fim < $ini) throw new RuntimeException('A data final não pode ser antes do início.');
    $resp = (int)($in['responsavel_id'] ?? 0);
    $setor = (int)($in['setor_id'] ?? 0);
    if ($resp > 0 && !isset(tf_users($pdo, $companyId)[$resp])) throw new RuntimeException('Responsável não encontrado entre os usuários ativos da empresa.');
    if ($setor > 0 && !isset(tf_setores($pdo, $companyId, true)[$setor])) throw new RuntimeException('Setor não encontrado.');
    if ($resp === 0 && $setor === 0) throw new RuntimeException('Escolha o responsável ou o setor da rotina.');
    $itens = [];
    $textos = (array)($in['item_texto'] ?? []);
    $fotos = (array)($in['item_foto'] ?? []);
    foreach ($textos as $k => $txt) {
      $txt = trim(preg_replace('/\s+/u', ' ', (string)$txt) ?? '');
      if ($txt === '') continue;
      if (mb_strlen($txt) > 200) throw new RuntimeException('Cada item do checklist pode ter no máximo 200 letras.');
      $itens[] = [$txt, !empty($fotos[$k])];
    }
    if (count($itens) > 60) throw new RuntimeException('O checklist pode ter no máximo 60 itens.');
    $exigeFoto = !empty($in['exige_foto']) ? 1 : 0;
    $now = date('Y-m-d H:i:s');
    $vals = [$titulo, $descricao !== '' ? $descricao : null, $resp ?: null, $setor ?: null, $prioridade, $freq,
      $freq === 'SEMANA' ? implode(',', $dias) : null, $freq === 'MENSAL' ? $diaMes : null, $hora !== '' ? $hora . ':00' : null,
      $exigeFoto, $ini, $fim !== '' ? $fim : null];
    $pdo->beginTransaction();
    try {
      if ($id > 0) {
        $old = tf_rot_get($pdo, $companyId, $id);
        if (!$old) throw new RuntimeException('Rotina não encontrada.');
        $pdo->prepare('UPDATE rt_rotinas SET titulo = ?, descricao = ?, responsavel_id = ?, setor_id = ?, prioridade = ?, frequencia = ?, dias_semana = ?, dia_mes = ?, hora_limite = ?, exige_foto = ?, data_inicio = ?, data_fim = ?, updated_at = ? WHERE company_id = ? AND id = ?')
          ->execute(array_merge($vals, [$now, $companyId, $id]));
        $pdo->prepare('DELETE FROM rt_rotina_itens WHERE company_id = ? AND rotina_id = ?')->execute([$companyId, $id]);
      } else {
        // Nunca gera dias antes de hoje (gerada_ate = ontem), mesmo com início no passado.
        $pdo->prepare('INSERT INTO rt_rotinas (titulo, descricao, responsavel_id, setor_id, prioridade, frequencia, dias_semana, dia_mes, hora_limite, exige_foto, data_inicio, data_fim, company_id, ativo, gerada_ate, created_by, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,1,?,?,?)')
          ->execute(array_merge($vals, [$companyId, date('Y-m-d', strtotime('-1 day')), $uid ?: null, $now]));
        $id = (int)$pdo->lastInsertId();
      }
      $ins = $pdo->prepare('INSERT INTO rt_rotina_itens (company_id, rotina_id, ordem, texto, exige_foto, created_at) VALUES (?,?,?,?,?,?)');
      foreach ($itens as $n => [$txt, $foto]) $ins->execute([$companyId, $id, $n + 1, $txt, $foto ? 1 : 0, $now]);
      $pdo->commit();
    } catch (Throwable $e) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      throw $e;
    }
    return $id;
  }
  /** Pausar (false) ou reativar (true). Reativar não gera os dias em que ficou pausada. */
  function tf_rot_set_ativo(PDO $pdo, int $companyId, int $id, bool $ativo): void {
    $r = tf_rot_get($pdo, $companyId, $id);
    if (!$r) throw new RuntimeException('Rotina não encontrada.');
    $ontem = date('Y-m-d', strtotime('-1 day'));
    $sql = 'UPDATE rt_rotinas SET ativo = ?, updated_at = ?' . ($ativo ? ', gerada_ate = GREATEST(COALESCE(gerada_ate, ?), ?)' : '') . ' WHERE company_id = ? AND id = ?';
    $p = $ativo ? [1, date('Y-m-d H:i:s'), $ontem, $ontem, $companyId, $id] : [0, date('Y-m-d H:i:s'), $companyId, $id];
    $pdo->prepare($sql)->execute($p);
  }
}

if (!function_exists('tf_rotinas_gerar')) {
  /**
   * Cria as tarefas das rotinas ativas até hoje (no máximo 7 dias para trás). Idempotente e seguro
   * com duas telas abrindo ao mesmo tempo (trava a rotina e a chave única impede repetir).
   * Devolve quantas tarefas criou. Nunca derruba a tela (erro vai para o log).
   */
  function tf_rotinas_gerar(PDO $pdo, int $companyId, ?string $hoje = null): int {
    if ($companyId <= 0 || !tf_v2_ready($pdo)) return 0;
    $hoje = $hoje ?? date('Y-m-d');
    static $feito = [];
    $key = $companyId . '|' . $hoje;
    if (isset($feito[$key])) return 0;
    $feito[$key] = true;
    $criadas = 0;
    try {
      $st = $pdo->prepare('SELECT id FROM rt_rotinas WHERE company_id = ? AND ativo = 1 AND data_inicio <= ? AND (gerada_ate IS NULL OR gerada_ate < ?) ORDER BY id');
      $st->execute([$companyId, $hoje, $hoje]);
      $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []);
    } catch (Throwable $e) {
      error_log('[tarefas] rotinas: ' . $e->getMessage());
      return 0;
    }
    foreach ($ids as $rid) {
      try {
        $pdo->beginTransaction();
        $lk = $pdo->prepare('SELECT * FROM rt_rotinas WHERE company_id = ? AND id = ? AND ativo = 1 FOR UPDATE');
        $lk->execute([$companyId, $rid]);
        $r = $lk->fetch(PDO::FETCH_ASSOC);
        if (!$r || (!empty($r['gerada_ate']) && (string)$r['gerada_ate'] >= $hoje)) { $pdo->commit(); continue; }
        $ini = max((string)$r['data_inicio'], date('Y-m-d', strtotime($hoje . ' -6 days')));
        if (!empty($r['gerada_ate'])) $ini = max($ini, date('Y-m-d', strtotime((string)$r['gerada_ate'] . ' +1 day')));
        $fim = (!empty($r['data_fim']) && (string)$r['data_fim'] < $hoje) ? (string)$r['data_fim'] : $hoje;
        $itens = tf_rot_itens($pdo, $companyId, $rid);
        for ($d = $ini; $d <= $fim; $d = date('Y-m-d', strtotime($d . ' +1 day'))) {
          if (tf_rot_ocorre($r, $d) && tf_rot_criar_tarefa($pdo, $companyId, $r, $itens, $d)) $criadas++;
        }
        $pdo->prepare('UPDATE rt_rotinas SET gerada_ate = ? WHERE company_id = ? AND id = ?')->execute([$hoje, $companyId, $rid]);
        $pdo->commit();
      } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('[tarefas] rotina ' . $rid . ': ' . $e->getMessage());
      }
    }
    return $criadas;
  }

  /** Tarefa da rotina para o dia $d (dentro da transação de tf_rotinas_gerar). false = já existia. */
  function tf_rot_criar_tarefa(PDO $pdo, int $companyId, array $r, array $itens, string $d): bool {
    $users = tf_users($pdo, $companyId);
    $setores = tf_setores($pdo, $companyId, true);
    $resp = (int)$r['responsavel_id'];
    if (!isset($users[$resp])) $resp = 0;
    $setor = (int)$r['setor_id'];
    if (!isset($setores[$setor])) $setor = 0;
    if ($resp === 0 && $setor === 0 && isset($users[(int)$r['created_by']])) $resp = (int)$r['created_by'];
    $comHora = !empty($r['hora_limite']) ? 1 : 0;
    $prazo = $d . ' ' . ($comHora ? substr((string)$r['hora_limite'], 0, 5) . ':00' : '23:59:59');
    $now = date('Y-m-d H:i:s');
    $st = $pdo->prepare('INSERT IGNORE INTO rt_tarefas (company_id, titulo, descricao, responsavel_id, setor_id, prioridade, prazo, prazo_com_hora, exige_foto, status, origem, origem_ref, data_ref, created_by, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    $st->execute([$companyId, (string)$r['titulo'], $r['descricao'] ?: null, $resp ?: null, $setor ?: null, (string)$r['prioridade'], $prazo, $comHora, (int)$r['exige_foto'], 'A_FAZER', 'ROTINA', (string)(int)$r['id'], $d, $r['created_by'] ?: null, $now]);
    if ($st->rowCount() < 1) return false;
    $taskId = (int)$pdo->lastInsertId();
    if ($itens) tf_itens_sync($pdo, $companyId, $taskId, array_map(static fn($i) => [(string)$i['texto'], !empty($i['exige_foto'])], $itens));
    tf_event($pdo, $companyId, $taskId, 0, 'CRIADA', 'Gerada pela rotina "' . $r['titulo'] . '" para ' . date('d/m/Y', strtotime($d)) . '.');
    // A tarefa anterior da mesma rotina que ficou aberta é encerrada como "Não feita".
    $old = $pdo->prepare("SELECT id, data_ref FROM rt_tarefas WHERE company_id = ? AND origem = 'ROTINA' AND origem_ref = ? AND data_ref < ? AND status IN ('A_FAZER','FAZENDO')");
    $old->execute([$companyId, (string)(int)$r['id'], $d]);
    foreach ($old->fetchAll(PDO::FETCH_ASSOC) ?: [] as $o) {
      $pdo->prepare("UPDATE rt_tarefas SET status = 'CANCELADA', cancelada_em = ?, cancelada_por = NULL, updated_at = ? WHERE company_id = ? AND id = ? AND status IN ('A_FAZER','FAZENDO')")
        ->execute([$now, $now, $companyId, (int)$o['id']]);
      tf_event($pdo, $companyId, (int)$o['id'], 0, 'STATUS', 'Não feita: encerrada automaticamente quando a rotina gerou a tarefa de ' . date('d/m/Y', strtotime($d)) . '.');
    }
    return true;
  }
}

if (!function_exists('tf_rot_stats')) {
  /**
   * Por rotina, nos últimos $dias (pelo dia da tarefa): geradas, concluídas, no prazo, não feitas,
   * abertas e a tarefa de hoje (id e situação). [rotina_id => [...]].
   */
  function tf_rot_stats(PDO $pdo, int $companyId, int $dias = 30): array {
    if (!tf_v2_ready($pdo)) return [];
    $hoje = date('Y-m-d');
    $desde = date('Y-m-d', strtotime('-' . max(1, $dias - 1) . ' days'));
    $st = $pdo->prepare("SELECT origem_ref,
        COUNT(*) AS geradas,
        SUM(status = 'CONCLUIDA') AS concluidas,
        SUM(status = 'CONCLUIDA' AND concluida_em <= prazo) AS no_prazo,
        SUM(status = 'CANCELADA' AND cancelada_por IS NULL) AS nao_feitas,
        SUM(status IN ('A_FAZER','FAZENDO')) AS abertas
      FROM rt_tarefas WHERE company_id = ? AND origem = 'ROTINA' AND data_ref >= ? AND data_ref <= ? GROUP BY origem_ref");
    $st->execute([$companyId, $desde, $hoje]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
      $out[(int)$r['origem_ref']] = array_map('intval', $r) + ['hoje_id' => 0, 'hoje_status' => ''];
    }
    $h = $pdo->prepare("SELECT origem_ref, id, status FROM rt_tarefas WHERE company_id = ? AND origem = 'ROTINA' AND data_ref = ?");
    $h->execute([$companyId, $hoje]);
    foreach ($h->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
      $k = (int)$r['origem_ref'];
      $out[$k] = ($out[$k] ?? ['geradas' => 0, 'concluidas' => 0, 'no_prazo' => 0, 'nao_feitas' => 0, 'abertas' => 0]);
      $out[$k]['hoje_id'] = (int)$r['id'];
      $out[$k]['hoje_status'] = (string)$r['status'];
    }
    return $out;
  }
  /** Tarefas geradas pela rotina nos últimos $dias (mais recente primeiro). */
  function tf_rot_historico(PDO $pdo, int $companyId, int $rotinaId, int $dias = 30): array {
    if (!tf_v2_ready($pdo)) return [];
    $st = $pdo->prepare("SELECT t.id, t.data_ref, t.status, t.prazo, t.prazo_com_hora, t.concluida_em, t.concluida_por, t.cancelada_por, t.responsavel_id,
        (SELECT COUNT(*) FROM rt_tarefa_itens i WHERE i.company_id = t.company_id AND i.tarefa_id = t.id) AS n_itens,
        (SELECT COUNT(*) FROM rt_tarefa_itens i WHERE i.company_id = t.company_id AND i.tarefa_id = t.id AND i.feito = 1) AS n_feitos
      FROM rt_tarefas t WHERE t.company_id = ? AND t.origem = 'ROTINA' AND t.origem_ref = ? AND t.data_ref >= ? ORDER BY t.data_ref DESC, t.id DESC");
    $st->execute([$companyId, (string)$rotinaId, date('Y-m-d', strtotime('-' . max(1, $dias - 1) . ' days'))]);
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
  }
}

if (!function_exists('tf_rot_modelos')) {
  /** Modelos prontos para começar uma rotina (preenchem o formulário; o gestor ajusta). */
  function tf_rot_modelos(): array {
    return [
      'abertura' => ['titulo' => 'Abertura da loja', 'frequencia' => 'SEMANA', 'dias' => [1, 2, 3, 4, 5, 6], 'hora' => '08:30', 'prioridade' => 'ALTA',
        'descricao' => 'Fazer antes de abrir as portas para os clientes.',
        'itens' => [['Desligar o alarme e acender as luzes', 0], ['Conferir o troco do caixa', 0], ['Ligar computadores, impressoras e máquinas de cartão', 0], ['Conferir a limpeza da loja e da calçada', 0], ['Abrir as portas no horário (foto da fachada)', 1]]],
      'fechamento' => ['titulo' => 'Fechamento da loja', 'frequencia' => 'SEMANA', 'dias' => [1, 2, 3, 4, 5, 6], 'hora' => '19:00', 'prioridade' => 'ALTA',
        'descricao' => 'Fazer depois que o último cliente sair.',
        'itens' => [['Fechar o caixa e fazer a sangria', 0], ['Conferir portas dos fundos e janelas', 0], ['Desligar equipamentos, ar-condicionado e luzes', 0], ['Retirar o lixo', 0], ['Ligar o alarme e trancar a loja (foto)', 1]]],
      'banheiro' => ['titulo' => 'Limpeza do banheiro', 'frequencia' => 'SEMANA', 'dias' => [1, 2, 3, 4, 5, 6, 7], 'hora' => '10:00', 'prioridade' => 'NORMAL',
        'descricao' => '',
        'itens' => [['Repor papel higiênico e papel toalha', 0], ['Repor sabonete', 0], ['Limpar pia, vaso e chão', 0], ['Esvaziar o lixo', 0], ['Foto do banheiro limpo', 1]]],
      'validade' => ['titulo' => 'Conferência de validade', 'frequencia' => 'SEMANA', 'dias' => [1], 'hora' => '12:00', 'prioridade' => 'ALTA',
        'descricao' => 'Produtos que vencem nos próximos 15 dias vão para a frente da prateleira ou para promoção (combinar com o gestor).',
        'itens' => [['Conferir geladeiras e freezers', 0], ['Conferir as prateleiras', 0], ['Separar vencidos e avariados (foto)', 1], ['Avisar o gestor sobre os produtos que vão vencer', 0]]],
      'compras' => ['titulo' => 'Conferência de faltas para compras', 'frequencia' => 'SEMANA', 'dias' => [5], 'hora' => '15:00', 'prioridade' => 'NORMAL',
        'descricao' => 'Levantar o que está faltando ou acabando para o pedido da semana.',
        'itens' => [['Anotar os produtos em falta na loja', 0], ['Conferir o estoque mínimo no Nexa (Consulta de estoque)', 0], ['Montar a lista de compras no Nexa', 0], ['Avisar o gestor para aprovar', 0]]],
      'mensal' => ['titulo' => 'Limpeza e organização geral', 'frequencia' => 'MENSAL', 'dia_mes' => 1, 'hora' => '', 'prioridade' => 'NORMAL',
        'descricao' => '',
        'itens' => [['Limpar prateleiras e vitrines', 0], ['Limpar atrás e embaixo de geladeiras e balcões', 0], ['Organizar o depósito', 0], ['Conferir a validade dos extintores', 0], ['Foto do depósito organizado', 1]]],
    ];
  }
}
