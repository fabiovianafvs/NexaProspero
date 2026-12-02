<?php
declare(strict_types=1);

/**
 * Rotinas e Tarefas — V4: avisos pelo WhatsApp para o dono/gestores (sem migração).
 * Configuração em app_config chave 'tarefas' (tela admin/tarefas_config.php):
 *  - wa_resumo + wa_resumo_hora: resumo do dia (concluídas, rotinas feitas/faltando, atrasadas por pessoa);
 *  - wa_atraso: aviso na hora em que uma rotina (ou tarefa urgente com hora) passa do horário sem ser concluída;
 *  - wa_numeros: até 5 números de WhatsApp que recebem.
 * Envio pela fila do WhatsApp da empresa (whatsapp_queue_message, tipos tarefas_resumo / tarefas_atraso).
 * Quem dispara é o agendador das campanhas (workers/whatsapp_campanhas_worker.php, a cada minuto),
 * chamando tf_wa_dispatch: resumo uma vez por dia (app_config 'tarefas_run'), até 3 h depois da hora;
 * aviso de atraso uma vez por tarefa (evento WHATSAPP no histórico), só de atrasos das últimas 3 h.
 * Na homologação nada é enviado (simulado). Só com o módulo rotinas_tarefas ligado.
 */
require_once __DIR__ . '/tarefas_module.php';
require_once __DIR__ . '/config_store.php';
if (is_file(__DIR__ . '/ambiente.php')) require_once __DIR__ . '/ambiente.php';

const TF_CFG_KEY = 'tarefas';
const TF_RUN_KEY = 'tarefas_run';

if (!function_exists('tf_cfg')) {
  function tf_cfg_defaults(): array {
    return ['wa_resumo' => 0, 'wa_resumo_hora' => '18:30', 'wa_atraso' => 0, 'wa_numeros' => []];
  }
  function tf_cfg(PDO $pdo, int $companyId): array {
    $saved = [];
    try { $saved = config_store_get($pdo, $companyId, TF_CFG_KEY) ?? []; } catch (Throwable $e) { $saved = []; }
    $cfg = array_merge(tf_cfg_defaults(), array_intersect_key($saved, tf_cfg_defaults()));
    $cfg['wa_numeros'] = array_values(array_filter(array_map('strval', (array)$cfg['wa_numeros'])));
    return $cfg;
  }
  /** Número em dígitos com 55 (ou '' se inválido). */
  function tf_cfg_numero(string $v): string {
    $n = preg_replace('/\D+/', '', $v) ?? '';
    if ((strlen($n) === 10 || strlen($n) === 11) && !str_starts_with($n, '55')) $n = '55' . $n;
    return (strlen($n) >= 12 && strlen($n) <= 13 && str_starts_with($n, '55')) ? $n : '';
  }
  function tf_cfg_save(PDO $pdo, int $companyId, array $in): array {
    $cfg = tf_cfg($pdo, $companyId);
    $cfg['wa_resumo'] = empty($in['wa_resumo']) ? 0 : 1;
    $cfg['wa_atraso'] = empty($in['wa_atraso']) ? 0 : 1;
    $hora = trim((string)($in['wa_resumo_hora'] ?? '18:30'));
    if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $hora)) throw new RuntimeException('Hora do resumo inválida.');
    $cfg['wa_resumo_hora'] = $hora;
    $nums = [];
    foreach (preg_split('/[\r\n,;]+/', (string)($in['wa_numeros'] ?? '')) ?: [] as $linha) {
      if (trim($linha) === '') continue;
      $n = tf_cfg_numero($linha);
      if ($n === '') throw new RuntimeException('Número de WhatsApp inválido: "' . trim($linha) . '". Use DDD + número, ex.: (31) 99999-9999.');
      if (!in_array($n, $nums, true)) $nums[] = $n;
    }
    if (count($nums) > 5) throw new RuntimeException('Informe no máximo 5 números.');
    if (($cfg['wa_resumo'] || $cfg['wa_atraso']) && !$nums) throw new RuntimeException('Informe pelo menos um número de WhatsApp para receber os avisos.');
    $cfg['wa_numeros'] = $nums;
    config_store_set($pdo, $companyId, TF_CFG_KEY, $cfg);
    return $cfg;
  }
  function tf_fmt_numero(string $n): string {
    $d = substr($n, 2);
    return strlen($d) === 11 ? '(' . substr($d, 0, 2) . ') ' . substr($d, 2, 5) . '-' . substr($d, 7) : (strlen($d) === 10 ? '(' . substr($d, 0, 2) . ') ' . substr($d, 2, 4) . '-' . substr($d, 6) : $n);
  }
}

if (!function_exists('tf_resumo_dia')) {
  /** Números do dia para o resumo (data local AAAA-MM-DD). */
  function tf_resumo_dia(PDO $pdo, int $companyId, ?string $data = null): array {
    $data = $data ?? date('Y-m-d');
    $ini = $data . ' 00:00:00'; $fim = $data . ' 23:59:59';
    $now = date('Y-m-d H:i:s');
    $out = ['data' => $data, 'concluidas' => 0, 'rotinas_total' => 0, 'rotinas_feitas' => 0, 'rotinas_faltando' => [], 'atrasadas' => 0, 'atrasadas_por' => [], 'sem_responsavel' => 0, 'nao_feitas_ontem' => 0];
    $st = $pdo->prepare("SELECT COUNT(*) FROM rt_tarefas WHERE company_id = ? AND status = 'CONCLUIDA' AND concluida_em BETWEEN ? AND ?");
    $st->execute([$companyId, $ini, $fim]);
    $out['concluidas'] = (int)$st->fetchColumn();
    if (tf_v2_ready($pdo)) {
      $st = $pdo->prepare("SELECT t.titulo, t.status, t.responsavel_id, s.nome AS setor_nome FROM rt_tarefas t LEFT JOIN rt_setores s ON s.id = t.setor_id AND s.company_id = t.company_id
        WHERE t.company_id = ? AND t.origem = 'ROTINA' AND t.data_ref = ? ORDER BY t.prazo, t.id");
      $st->execute([$companyId, $data]);
      foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
        $out['rotinas_total']++;
        if ((string)$r['status'] === 'CONCLUIDA') { $out['rotinas_feitas']++; continue; }
        if ((string)$r['status'] === 'CANCELADA') continue;
        $quem = (int)$r['responsavel_id'] ? tf_user_name($pdo, $companyId, (int)$r['responsavel_id']) : ((string)($r['setor_nome'] ?? '') !== '' ? 'setor ' . $r['setor_nome'] : '');
        $out['rotinas_faltando'][] = (string)$r['titulo'] . ($quem !== '' ? ' (' . $quem . ')' : '');
      }
      $st = $pdo->prepare("SELECT COUNT(*) FROM rt_tarefas WHERE company_id = ? AND origem = 'ROTINA' AND data_ref = ? AND status = 'CANCELADA' AND cancelada_por IS NULL");
      $st->execute([$companyId, date('Y-m-d', strtotime($data . ' -1 day'))]);
      $out['nao_feitas_ontem'] = (int)$st->fetchColumn();
    }
    $st = $pdo->prepare("SELECT responsavel_id, COUNT(*) AS n FROM rt_tarefas WHERE company_id = ? AND status IN ('A_FAZER','FAZENDO') AND prazo IS NOT NULL AND prazo < ? GROUP BY responsavel_id ORDER BY n DESC");
    $st->execute([$companyId, $now]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
      $out['atrasadas'] += (int)$r['n'];
      $out['atrasadas_por'][] = [(int)$r['responsavel_id'] ? tf_user_name($pdo, $companyId, (int)$r['responsavel_id']) : 'sem responsável', (int)$r['n']];
    }
    $st = $pdo->prepare("SELECT COUNT(*) FROM rt_tarefas WHERE company_id = ? AND status = 'A_FAZER' AND responsavel_id IS NULL");
    $st->execute([$companyId]);
    $out['sem_responsavel'] = (int)$st->fetchColumn();
    return $out;
  }

  function tf_empresa_nome(PDO $pdo, int $companyId): string {
    try {
      $st = $pdo->prepare('SELECT * FROM companies WHERE id = ? LIMIT 1');
      $st->execute([$companyId]);
      $c = $st->fetch(PDO::FETCH_ASSOC) ?: [];
      return trim((string)($c['fantasy_name'] ?? '')) ?: trim((string)($c['name'] ?? ''));
    } catch (Throwable $e) {
      return '';
    }
  }

  /** Texto do resumo para o WhatsApp. */
  function tf_resumo_texto(array $d, string $empresa = ''): string {
    $l = ['📋 *Resumo das tarefas' . ($empresa !== '' ? ' — ' . $empresa : '') . '*', date('d/m/Y', strtotime($d['data'])), ''];
    $l[] = '✅ Concluídas hoje: ' . $d['concluidas'];
    if ($d['rotinas_total'] > 0) {
      $l[] = '🔁 Rotinas de hoje: ' . $d['rotinas_feitas'] . ' de ' . $d['rotinas_total'] . ' feitas';
      foreach (array_slice($d['rotinas_faltando'], 0, 8) as $f) $l[] = '   ⚠ Falta: ' . $f;
      if (count($d['rotinas_faltando']) > 8) $l[] = '   … e mais ' . (count($d['rotinas_faltando']) - 8);
    }
    if ($d['nao_feitas_ontem'] > 0) $l[] = '❌ Rotinas não feitas ontem: ' . $d['nao_feitas_ontem'];
    $l[] = '⏰ Atrasadas agora: ' . $d['atrasadas'];
    foreach (array_slice($d['atrasadas_por'], 0, 8) as [$nome, $n]) $l[] = '   • ' . $nome . ': ' . $n;
    if ($d['sem_responsavel'] > 0) $l[] = '👤 De setor sem ninguém pegar: ' . $d['sem_responsavel'];
    $l[] = '';
    $l[] = 'Detalhes no Nexa: Rotinas e Tarefas > Quadro da equipe.';
    return implode("\n", $l);
  }
}

if (!function_exists('tf_atrasos_novos')) {
  /**
   * Rotinas e tarefas urgentes com hora que passaram do horário nas últimas 3 h, ainda abertas e
   * sem aviso enviado. Devolve as linhas (no máximo 20).
   */
  function tf_atrasos_novos(PDO $pdo, int $companyId, int $nowTs): array {
    $st = $pdo->prepare("SELECT t.id, t.titulo, t.prazo, t.responsavel_id, t.origem, s.nome AS setor_nome
      FROM rt_tarefas t LEFT JOIN rt_setores s ON s.id = t.setor_id AND s.company_id = t.company_id
      WHERE t.company_id = ? AND t.status IN ('A_FAZER','FAZENDO') AND t.prazo_com_hora = 1 AND t.prazo < ? AND t.prazo >= ?
        AND (t.origem = 'ROTINA' OR t.prioridade = 'URGENTE')
        AND NOT EXISTS (SELECT 1 FROM rt_tarefa_eventos e WHERE e.company_id = t.company_id AND e.tarefa_id = t.id AND e.tipo = 'WHATSAPP')
      ORDER BY t.prazo, t.id LIMIT 20");
    $st->execute([$companyId, date('Y-m-d H:i:s', $nowTs), date('Y-m-d H:i:s', $nowTs - 3 * 3600)]);
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
  }
  function tf_atrasos_texto(PDO $pdo, int $companyId, array $rows, string $empresa = ''): string {
    $l = ['⏰ *Passou da hora' . ($empresa !== '' ? ' — ' . $empresa : '') . '*', ''];
    foreach ($rows as $r) {
      $quem = (int)$r['responsavel_id'] ? tf_user_name($pdo, $companyId, (int)$r['responsavel_id']) : ((string)($r['setor_nome'] ?? '') !== '' ? 'setor ' . $r['setor_nome'] : 'sem responsável');
      $ck = '';
      if (tf_v2_ready($pdo)) {
        $c = $pdo->prepare('SELECT COUNT(*) total, COALESCE(SUM(feito),0) feitos FROM rt_tarefa_itens WHERE company_id = ? AND tarefa_id = ?');
        $c->execute([$companyId, (int)$r['id']]);
        $x = $c->fetch(PDO::FETCH_ASSOC) ?: [];
        if ((int)($x['total'] ?? 0) > 0) $ck = ' · checklist ' . (int)$x['feitos'] . '/' . (int)$x['total'];
      }
      $l[] = ((string)$r['origem'] === 'ROTINA' ? '🔁 ' : '🔴 ') . $r['titulo'] . ' (até ' . date('H:i', strtotime((string)$r['prazo'])) . ') — ' . $quem . $ck;
    }
    $l[] = '';
    $l[] = 'Ainda não foi concluída. Veja no Nexa: Rotinas e Tarefas.';
    return implode("\n", $l);
  }
}

if (!function_exists('tf_wa_enviar')) {
  /** Coloca a mensagem na fila do WhatsApp para cada número. Devolve [enviados, erro|'' ]. Homologação = simulado. */
  function tf_wa_enviar(PDO $pdo, int $companyId, array $numeros, string $texto, string $tipo): array {
    if (function_exists('nexa_is_homologacao') && nexa_is_homologacao()) return [0, 'Homologação: o WhatsApp não envia (simulado).'];
    if (!function_exists('whatsapp_queue_message')) {
      $f = __DIR__ . '/whatsapp_service.php';
      if (is_file($f)) require_once $f;
    }
    if (!function_exists('whatsapp_queue_message')) return [0, 'WhatsApp não instalado.'];
    $ok = 0;
    foreach ($numeros as $n) {
      try { if (whatsapp_queue_message($pdo, $companyId, (string)$n, $texto, $tipo)) $ok++; }
      catch (Throwable $e) { error_log('[tarefas] whatsapp: ' . $e->getMessage()); }
    }
    return [$ok, $ok === 0 && $numeros ? 'O WhatsApp da empresa não está ligado ou recusou a mensagem (veja o menu WhatsApp).' : ''];
  }
}

if (!function_exists('tf_wa_dispatch')) {
  /** Chamado a cada minuto pelo agendador. Devolve o que fez (para o log do worker). */
  function tf_wa_dispatch(PDO $pdo, ?int $onlyCompany = null, ?int $nowTs = null): array {
    if (!tf_ready($pdo)) return [];
    $nowTs = $nowTs ?? time();
    $today = date('Y-m-d', $nowTs);
    $log = [];
    try {
      $sql = "SELECT company_id FROM app_config WHERE cfg_key = '" . TF_CFG_KEY . "'" . ($onlyCompany ? ' AND company_id = ' . (int)$onlyCompany : '');
      $cids = array_map('intval', $pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN) ?: []);
    } catch (Throwable $e) {
      return [['tarefas' => 0, 'erro' => $e->getMessage()]];
    }
    if (!function_exists('saas_company_has_module') && is_file(__DIR__ . '/saas_modules.php')) require_once __DIR__ . '/saas_modules.php';
    foreach ($cids as $cid) {
      try {
        $cfg = tf_cfg($pdo, $cid);
        if ((!$cfg['wa_resumo'] && !$cfg['wa_atraso']) || !$cfg['wa_numeros']) continue;
        if (function_exists('saas_company_has_module') && !saas_company_has_module($pdo, $cid, 'rotinas_tarefas')) continue;
        tf_rotinas_gerar($pdo, $cid, $today);
        $empresa = tf_empresa_nome($pdo, $cid);
        if ($cfg['wa_resumo']) {
          $start = strtotime($today . ' ' . $cfg['wa_resumo_hora'] . ':00');
          if ($nowTs >= $start && $nowTs <= $start + 3 * 3600) {
            $run = config_store_get($pdo, $cid, TF_RUN_KEY) ?: [];
            if ((string)($run['resumo'] ?? '') !== $today) {
              // Marca antes de enviar: dois agendadores juntos não repetem o resumo.
              config_store_set($pdo, $cid, TF_RUN_KEY, ['resumo' => $today, 'at' => date('Y-m-d H:i:s', $nowTs)] + $run);
              [$n, $err] = tf_wa_enviar($pdo, $cid, $cfg['wa_numeros'], tf_resumo_texto(tf_resumo_dia($pdo, $cid, $today), $empresa), 'tarefas_resumo');
              $log[] = ['tarefas_resumo' => $cid, 'enviados' => $n] + ($err !== '' ? ['aviso' => $err] : []);
            }
          }
        }
        if ($cfg['wa_atraso']) {
          $rows = tf_atrasos_novos($pdo, $cid, $nowTs);
          if ($rows) {
            // Marca cada tarefa antes de enviar (um aviso por tarefa, mesmo se o envio falhar).
            foreach ($rows as $r) tf_event($pdo, $cid, (int)$r['id'], 0, 'WHATSAPP', 'Passou da hora: aviso enviado pelo WhatsApp para o gestor.');
            [$n, $err] = tf_wa_enviar($pdo, $cid, $cfg['wa_numeros'], tf_atrasos_texto($pdo, $cid, $rows, $empresa), 'tarefas_atraso');
            $log[] = ['tarefas_atraso' => $cid, 'tarefas' => count($rows), 'enviados' => $n] + ($err !== '' ? ['aviso' => $err] : []);
          }
        }
      } catch (Throwable $e) {
        $log[] = ['tarefas' => $cid, 'erro' => $e->getMessage()];
      }
    }
    return $log;
  }
}
