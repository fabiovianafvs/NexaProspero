<?php
declare(strict_types=1);

/**
 * Rotinas e Tarefas — V1 Tarefas (db/20261202_rotinas_tarefas_v1.sql; módulo do SaaS rotinas_tarefas).
 *
 * Tarefa (rt_tarefas): título, descrição, responsável (usuário), setor (rt_setores, membros em
 * rt_setor_usuarios), prioridade, prazo (data; hora opcional — sem hora = fim do dia) e
 * "exige foto para concluir". Situações A_FAZER → FAZENDO → CONCLUIDA (ou CANCELADA).
 * Tarefa só do setor (sem responsável) aparece para todos do setor; quem começar/concluir "pega" a tarefa.
 * Tudo o que acontece fica em rt_tarefa_eventos (criação, comentários, fotos, troca de situação,
 * responsável e prazo) — nada é apagado (cancelar = situação CANCELADA).
 * Quem pode:
 *  - gestor (administrador da empresa ou permissão tarefas_equipe): vê, cria, atribui e altera todas;
 *  - demais (permissão tarefas): veem as próprias, as que passaram e as do setor sem responsável;
 *    criam tarefas para si ou para o próprio setor; trabalham nas próprias/do setor; editam/cancelam
 *    só as que criaram.
 * Avisos pelo Chat interno (nunca bloqueiam): tarefa atribuída → responsável; concluída → quem criou;
 * cancelada/reaberta → responsável.
 * Fotos fora da pasta pública em /var/www/nexa_private/tarefas/<pasta do app>/ (ou env NEXA_TAREFAS_DIR),
 * servidas por admin/tarefa_arquivo.php. Toda consulta filtra por company_id.
 *
 * V2 (db/20261202_rotinas_tarefas_v2.sql; sem ela tudo da V1 continua igual): checklist na tarefa
 * (rt_tarefa_itens; item pode exigir foto; concluir exige todos os itens marcados) e rotinas
 * (config/tarefas_rotinas.php, carregado no fim deste arquivo).
 */

if (!function_exists('tf_h')) {
  function tf_h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
}

if (!function_exists('tf_ready')) {
  /** Migração "Rotinas e Tarefas v1" aplicada? */
  function tf_ready(PDO $pdo): bool {
    static $memo = [];
    $k = spl_object_id($pdo);
    if (isset($memo[$k])) return $memo[$k];
    try {
      foreach (['rt_tarefas', 'rt_tarefa_eventos', 'rt_setores', 'rt_setor_usuarios'] as $t) $pdo->query('SELECT 1 FROM ' . $t . ' LIMIT 0');
      return $memo[$k] = true;
    } catch (Throwable $e) {
      return $memo[$k] = false;
    }
  }
}

if (!function_exists('tf_v2_ready')) {
  /** Migração "Rotinas e Tarefas v2" aplicada? (checklist e rotinas) */
  function tf_v2_ready(PDO $pdo): bool {
    static $memo = [];
    $k = spl_object_id($pdo);
    if (isset($memo[$k])) return $memo[$k];
    if (!tf_ready($pdo)) return $memo[$k] = false;
    try {
      foreach (['rt_rotinas', 'rt_rotina_itens', 'rt_tarefa_itens'] as $t) $pdo->query('SELECT 1 FROM ' . $t . ' LIMIT 0');
      $pdo->query('SELECT data_ref FROM rt_tarefas LIMIT 0');
      return $memo[$k] = true;
    } catch (Throwable $e) {
      return $memo[$k] = false;
    }
  }
}

if (!function_exists('tf_prioridades')) {
  /** Código => [rótulo, cor, peso para ordenar]. */
  function tf_prioridades(): array {
    return [
      'URGENTE' => ['Urgente', '#dc2626', 4],
      'ALTA' => ['Alta', '#d97706', 3],
      'NORMAL' => ['Normal', '#2563eb', 2],
      'BAIXA' => ['Baixa', '#64748b', 1],
    ];
  }
  function tf_status_list(): array {
    return ['A_FAZER' => 'A fazer', 'FAZENDO' => 'Fazendo', 'CONCLUIDA' => 'Concluída', 'CANCELADA' => 'Cancelada'];
  }
  function tf_cor(string $c, string $default = '#2563eb'): string {
    $c = trim($c);
    return preg_match('/^#[0-9a-fA-F]{6}$/', $c) ? strtolower($c) : $default;
  }
}

if (!function_exists('tf_user_id')) {
  function tf_user_id(): int {
    if (function_exists('auth_user_id')) return (int)(auth_user_id() ?? 0);
    return (int)($_SESSION['user_id'] ?? 0);
  }
}

if (!function_exists('tf_is_gestor')) {
  function tf_is_gestor(PDO $pdo, int $companyId): bool {
    if (function_exists('access_is_company_master') && access_is_company_master()) return true;
    return function_exists('access_has_permission') && access_has_permission($pdo, $companyId, 'tarefas_equipe');
  }
}

if (!function_exists('tf_users')) {
  /** Usuários ativos da empresa: [id => nome]. */
  function tf_users(PDO $pdo, int $companyId): array {
    static $memo = [];
    if (isset($memo[$companyId])) return $memo[$companyId];
    $sql = function_exists('access_company_users_sql') ? access_company_users_sql($pdo, 'u') : '(u.company_id = ?)';
    $params = function_exists('access_company_users_params') ? access_company_users_params($pdo, $companyId) : [$companyId];
    $st = $pdo->prepare('SELECT u.id, u.name FROM users u WHERE ' . $sql . ' AND u.is_active = 1 ORDER BY u.name, u.id');
    $st->execute($params);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) $out[(int)$r['id']] = trim((string)$r['name']) ?: ('Usuário ' . (int)$r['id']);
    return $memo[$companyId] = $out;
  }
  /** Nome de qualquer usuário (mesmo inativo), para o histórico. */
  function tf_user_name(PDO $pdo, int $companyId, ?int $userId): string {
    if (!$userId) return '';
    $all = tf_users($pdo, $companyId);
    if (isset($all[$userId])) return $all[$userId];
    $st = $pdo->prepare('SELECT name FROM users WHERE id = ? LIMIT 1');
    $st->execute([$userId]);
    return trim((string)$st->fetchColumn()) ?: ('Usuário ' . $userId);
  }
}

if (!function_exists('tf_setores')) {
  /** Setores da empresa com os membros: [id => [id,nome,cor,ativo,membros=>[uid,...]]]. */
  function tf_setores(PDO $pdo, int $companyId, bool $onlyActive = true): array {
    $st = $pdo->prepare('SELECT id, nome, cor, ativo FROM rt_setores WHERE company_id = ?' . ($onlyActive ? ' AND ativo = 1' : '') . ' ORDER BY ativo DESC, nome, id');
    $st->execute([$companyId]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) { $r['membros'] = []; $out[(int)$r['id']] = $r; }
    if ($out) {
      $m = $pdo->prepare('SELECT setor_id, user_id FROM rt_setor_usuarios WHERE company_id = ?');
      $m->execute([$companyId]);
      foreach ($m->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) if (isset($out[(int)$r['setor_id']])) $out[(int)$r['setor_id']]['membros'][] = (int)$r['user_id'];
    }
    return $out;
  }
  /** Ids dos setores ATIVOS de que o usuário participa. */
  function tf_my_setores(PDO $pdo, int $companyId, int $userId): array {
    $st = $pdo->prepare('SELECT su.setor_id FROM rt_setor_usuarios su JOIN rt_setores s ON s.id = su.setor_id AND s.company_id = su.company_id AND s.ativo = 1 WHERE su.company_id = ? AND su.user_id = ?');
    $st->execute([$companyId, $userId]);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []);
  }
  function tf_setor_save(PDO $pdo, int $companyId, int $id, string $nome, string $cor, bool $ativo, array $membros): int {
    $nome = trim(preg_replace('/\s+/', ' ', $nome) ?? '');
    if ($nome === '' || mb_strlen($nome) > 80) throw new RuntimeException('Informe o nome do setor (até 80 letras).');
    $users = tf_users($pdo, $companyId);
    $membros = array_values(array_unique(array_filter(array_map('intval', $membros), static fn($u) => isset($users[$u]))));
    $now = date('Y-m-d H:i:s');
    $pdo->beginTransaction();
    try {
      if ($id > 0) {
        $st = $pdo->prepare('UPDATE rt_setores SET nome = ?, cor = ?, ativo = ?, updated_at = ? WHERE company_id = ? AND id = ?');
        $st->execute([$nome, tf_cor($cor), $ativo ? 1 : 0, $now, $companyId, $id]);
        $chk = $pdo->prepare('SELECT 1 FROM rt_setores WHERE company_id = ? AND id = ?');
        $chk->execute([$companyId, $id]);
        if (!$chk->fetchColumn()) throw new RuntimeException('Setor não encontrado.');
      } else {
        $pdo->prepare('INSERT INTO rt_setores (company_id, nome, cor, ativo, created_at) VALUES (?,?,?,?,?)')->execute([$companyId, $nome, tf_cor($cor), $ativo ? 1 : 0, $now]);
        $id = (int)$pdo->lastInsertId();
      }
      $pdo->prepare('DELETE FROM rt_setor_usuarios WHERE company_id = ? AND setor_id = ?')->execute([$companyId, $id]);
      $ins = $pdo->prepare('INSERT INTO rt_setor_usuarios (company_id, setor_id, user_id, created_at) VALUES (?,?,?,?)');
      foreach ($membros as $u) $ins->execute([$companyId, $id, $u, $now]);
      $pdo->commit();
    } catch (Throwable $e) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      throw $e;
    }
    return $id;
  }
}

if (!function_exists('tf_files_root')) {
  function tf_files_root(): string {
    $app = realpath(dirname(__DIR__)) ?: dirname(__DIR__);
    $base = trim((string)(getenv('NEXA_TAREFAS_DIR') ?: ''));
    if ($base === '') $base = dirname($app) . '/nexa_private/tarefas/' . basename($app);
    if ($base[0] !== '/') throw new RuntimeException('A pasta de fotos das tarefas precisa ser um caminho absoluto.');
    if (!is_dir($base) && !@mkdir($base, 0700, true)) throw new RuntimeException('Não foi possível criar a pasta de fotos das tarefas.');
    $root = realpath($base);
    if ($root === false || !is_writable($root)) throw new RuntimeException('A pasta de fotos das tarefas está sem permissão de gravação.');
    if ($root === $app || str_starts_with($root, $app . '/')) throw new RuntimeException('A pasta de fotos das tarefas não pode ficar dentro da pasta pública.');
    return $root;
  }
  /** Caminho de uma foto gravada (só aceita o formato que o próprio módulo gera). */
  function tf_file_path(int $companyId, string $rel): ?string {
    if (!preg_match('#^' . $companyId . '/\d{6}/[a-f0-9]{24}\.(jpg|png|webp)$#', $rel)) return null;
    $path = tf_files_root() . '/' . $rel;
    return is_file($path) ? $path : null;
  }
  /** Foto enviada ($_FILES): só JPG/PNG/WEBP de verdade, até 10 MB. Devolve o caminho relativo. */
  function tf_store_photo(int $companyId, array $file): string {
    $err = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err !== UPLOAD_ERR_OK) throw new RuntimeException($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE ? 'A foto passou do tamanho permitido pelo servidor.' : 'Selecione a foto.');
    $tmp = (string)($file['tmp_name'] ?? '');
    if ($tmp === '' || !is_uploaded_file($tmp)) throw new RuntimeException('Envio de foto inválido.');
    if ((int)($file['size'] ?? 0) > 10 * 1024 * 1024) throw new RuntimeException('A foto pode ter no máximo 10 MB.');
    $info = @getimagesize($tmp);
    $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][(string)($info['mime'] ?? '')] ?? '';
    if ($ext === '') throw new RuntimeException('Envie uma foto em JPG, PNG ou WEBP.');
    $relDir = $companyId . '/' . date('Ym');
    $dir = tf_files_root() . '/' . $relDir;
    if (!is_dir($dir) && !@mkdir($dir, 0700, true)) throw new RuntimeException('Não foi possível criar a pasta da foto.');
    $rel = $relDir . '/' . bin2hex(random_bytes(12)) . '.' . $ext;
    if (!@move_uploaded_file($tmp, tf_files_root() . '/' . $rel)) throw new RuntimeException('Não foi possível gravar a foto.');
    return $rel;
  }
}

if (!function_exists('tf_get')) {
  /** Tarefa da empresa (com nomes de setor). null = não existe. */
  function tf_get(PDO $pdo, int $companyId, int $id): ?array {
    $st = $pdo->prepare('SELECT t.*, s.nome AS setor_nome, s.cor AS setor_cor FROM rt_tarefas t LEFT JOIN rt_setores s ON s.id = t.setor_id AND s.company_id = t.company_id WHERE t.company_id = ? AND t.id = ? LIMIT 1');
    $st->execute([$companyId, $id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
  }
}

if (!function_exists('tf_can')) {
  /**
   * O que o usuário pode fazer na tarefa: view, work (situação/comentar/foto), edit (campos),
   * cancel, take (pegar tarefa do setor sem responsável).
   */
  function tf_can(array $t, int $uid, bool $gestor, array $mySetores): array {
    $resp = (int)($t['responsavel_id'] ?? 0);
    $mine = $resp === $uid;
    $creator = (int)($t['created_by'] ?? 0) === $uid;
    $sector = $resp === 0 && (int)($t['setor_id'] ?? 0) > 0 && in_array((int)$t['setor_id'], $mySetores, true);
    $open = in_array((string)$t['status'], ['A_FAZER', 'FAZENDO'], true);
    $view = $gestor || $mine || $creator || $sector;
    return [
      'view' => $view,
      'work' => $view,
      'edit' => ($gestor || $creator) && $open,
      'cancel' => ($gestor || $creator) && $open,
      'reopen' => !$open && ($gestor || $creator || $mine),
      'take' => $open && $resp === 0 && ($sector || $gestor),
    ];
  }
}

if (!function_exists('tf_prazo_parse')) {
  /** Data (AAAA-MM-DD) + hora opcional (HH:MM) → [datetime|null, com_hora]. */
  function tf_prazo_parse(string $data, string $hora): array {
    $data = trim($data);
    $hora = trim($hora);
    if ($data === '') return [null, 0];
    $d = DateTime::createFromFormat('!Y-m-d', $data);
    if (!$d || $d->format('Y-m-d') !== $data) throw new RuntimeException('Data do prazo inválida.');
    if ((int)$d->format('Y') < 2000 || (int)$d->format('Y') > 2100) throw new RuntimeException('Data do prazo inválida.');
    if ($hora === '') return [$data . ' 23:59:59', 0];
    if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $hora)) throw new RuntimeException('Hora do prazo inválida.');
    return [$data . ' ' . $hora . ':00', 1];
  }
  /** Situação do prazo de uma tarefa aberta: atrasada | hoje | proxima | sem. */
  function tf_prazo_estado(array $t, ?int $now = null): string {
    $now = $now ?? time();
    if (empty($t['prazo'])) return 'sem';
    $ts = strtotime((string)$t['prazo']);
    if ($ts === false) return 'sem';
    if ($ts < $now) return 'atrasada';
    return date('Y-m-d', $ts) === date('Y-m-d', $now) ? 'hoje' : 'proxima';
  }
  /** "Hoje 18:00", "Amanhã", "Ontem", "03/12" ou "03/12 18:00". */
  function tf_prazo_label(array $t, ?int $now = null): string {
    if (empty($t['prazo'])) return 'Sem prazo';
    $now = $now ?? time();
    $ts = strtotime((string)$t['prazo']);
    if ($ts === false) return '';
    $hora = !empty($t['prazo_com_hora']) ? ' ' . date('H:i', $ts) : '';
    $d = date('Y-m-d', $ts);
    if ($d === date('Y-m-d', $now)) return 'Hoje' . $hora;
    if ($d === date('Y-m-d', strtotime('+1 day', $now))) return 'Amanhã' . $hora;
    if ($d === date('Y-m-d', strtotime('-1 day', $now))) return 'Ontem' . $hora;
    return date(date('Y', $ts) === date('Y', $now) ? 'd/m' : 'd/m/Y', $ts) . $hora;
  }
}

if (!function_exists('tf_event')) {
  function tf_event(PDO $pdo, int $companyId, int $taskId, int $userId, string $tipo, ?string $texto = null, ?string $arquivo = null): void {
    $pdo->prepare('INSERT INTO rt_tarefa_eventos (company_id, tarefa_id, user_id, tipo, texto, arquivo, created_at) VALUES (?,?,?,?,?,?,?)')
      ->execute([$companyId, $taskId, $userId ?: null, $tipo, $texto !== null ? mb_substr($texto, 0, 5000) : null, $arquivo, date('Y-m-d H:i:s')]);
  }
  /** Histórico da tarefa (mais antigo primeiro), com o nome de quem fez. */
  function tf_events(PDO $pdo, int $companyId, int $taskId): array {
    $st = $pdo->prepare('SELECT id, user_id, tipo, texto, arquivo, created_at FROM rt_tarefa_eventos WHERE company_id = ? AND tarefa_id = ? ORDER BY id');
    $st->execute([$companyId, $taskId]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    foreach ($rows as &$r) $r['user_name'] = tf_user_name($pdo, $companyId, (int)$r['user_id']);
    unset($r);
    return $rows;
  }
  function tf_has_photo(PDO $pdo, int $companyId, int $taskId): bool {
    $st = $pdo->prepare("SELECT 1 FROM rt_tarefa_eventos WHERE company_id = ? AND tarefa_id = ? AND tipo = 'FOTO' AND arquivo IS NOT NULL LIMIT 1");
    $st->execute([$companyId, $taskId]);
    return (bool)$st->fetchColumn();
  }
}

if (!function_exists('tf_notify')) {
  /** Aviso pelo Chat interno (conversa direta de quem fez para a outra pessoa). Nunca bloqueia. */
  function tf_notify(PDO $pdo, int $companyId, int $fromUid, int $toUid, string $text): void {
    if ($fromUid <= 0 || $toUid <= 0 || $fromUid === $toUid) return;
    try {
      if (!function_exists('chat_send')) {
        $f = __DIR__ . '/chat_interno.php';
        if (!is_file($f)) return;
        require_once $f;
      }
      if (!function_exists('chat_ready') || !chat_ready($pdo)) return;
      $users = chat_users($pdo, $companyId);
      if (!isset($users[$fromUid], $users[$toUid])) return;
      $conv = chat_open_direct($pdo, $companyId, $fromUid, $toUid);
      chat_send($pdo, $companyId, $fromUid, $conv, $text);
    } catch (Throwable $e) {
      error_log('[tarefas] aviso pelo chat: ' . $e->getMessage());
    }
  }
  function tf_notify_text(array $t, string $head): string {
    $p = tf_prioridades()[(string)$t['prioridade']][0] ?? 'Normal';
    $txt = $head . "\n#" . (int)$t['id'] . ' · ' . (string)$t['titulo'];
    $txt .= "\nPrazo: " . tf_prazo_label($t) . ' · Prioridade: ' . $p;
    return $txt . "\nAbrir: tarefa.php?id=" . (int)$t['id'];
  }
}

if (!function_exists('tf_itens')) {
  /** Itens do checklist da tarefa (V2), na ordem. [] sem a migração. */
  function tf_itens(PDO $pdo, int $companyId, int $taskId): array {
    if (!tf_v2_ready($pdo)) return [];
    $st = $pdo->prepare('SELECT * FROM rt_tarefa_itens WHERE company_id = ? AND tarefa_id = ? ORDER BY ordem, id');
    $st->execute([$companyId, $taskId]);
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
  }
  /** Quantos itens ainda impedem concluir (não marcados, ou marcados sem a foto pedida). */
  function tf_itens_pendentes(PDO $pdo, int $companyId, int $taskId): int {
    if (!tf_v2_ready($pdo)) return 0;
    $st = $pdo->prepare('SELECT COUNT(*) FROM rt_tarefa_itens WHERE company_id = ? AND tarefa_id = ? AND (feito = 0 OR (exige_foto = 1 AND arquivo IS NULL))');
    $st->execute([$companyId, $taskId]);
    return (int)$st->fetchColumn();
  }
  /** Texto do formulário (um item por linha; "(foto)" no fim = exige foto) → [[texto, exige_foto], ...]. */
  function tf_itens_parse(string $txt): array {
    $out = [];
    foreach (preg_split('/\R/u', $txt) ?: [] as $line) {
      $line = trim(preg_replace('/\s+/u', ' ', $line) ?? '');
      $line = preg_replace('/^[\-•*☐☑✓\s]+/u', '', $line) ?? $line;
      $foto = false;
      if (preg_match('/^(.*?)\s*\((?:foto|📷)\)$/iu', $line, $m)) { $line = trim($m[1]); $foto = true; }
      if (preg_match('/^📷\s*(.+)$/u', $line, $m)) { $line = trim($m[1]); $foto = true; }
      if ($line === '') continue;
      if (mb_strlen($line) > 200) throw new RuntimeException('Cada item do checklist pode ter no máximo 200 letras.');
      $out[] = [$line, $foto];
    }
    if (count($out) > 60) throw new RuntimeException('O checklist pode ter no máximo 60 itens.');
    return $out;
  }
  /** Itens → texto do formulário. */
  function tf_itens_text(array $itens): string {
    return implode("\n", array_map(static fn($i) => (string)$i['texto'] . (!empty($i['exige_foto']) ? ' (foto)' : ''), $itens));
  }
  /**
   * Grava o checklist da tarefa a partir da lista [[texto, exige_foto], ...]: itens com o mesmo texto
   * ficam (com a marcação e a foto), os que saíram são apagados e os novos entram. true = mudou algo.
   */
  function tf_itens_sync(PDO $pdo, int $companyId, int $taskId, array $lista): bool {
    $atuais = tf_itens($pdo, $companyId, $taskId);
    $porTexto = [];
    foreach ($atuais as $i) $porTexto[mb_strtolower((string)$i['texto'])][] = $i;
    $now = date('Y-m-d H:i:s');
    $mudou = false;
    $ficam = [];
    $upd = $pdo->prepare('UPDATE rt_tarefa_itens SET ordem = ?, exige_foto = ? WHERE company_id = ? AND id = ?');
    $ins = $pdo->prepare('INSERT INTO rt_tarefa_itens (company_id, tarefa_id, ordem, texto, exige_foto, created_at) VALUES (?,?,?,?,?,?)');
    foreach (array_values($lista) as $n => [$texto, $foto]) {
      $k = mb_strtolower((string)$texto);
      if (!empty($porTexto[$k])) {
        $i = array_shift($porTexto[$k]);
        $ficam[(int)$i['id']] = true;
        if ((int)$i['ordem'] !== $n + 1 || (int)$i['exige_foto'] !== ($foto ? 1 : 0)) { $upd->execute([$n + 1, $foto ? 1 : 0, $companyId, (int)$i['id']]); $mudou = true; }
      } else {
        $ins->execute([$companyId, $taskId, $n + 1, (string)$texto, $foto ? 1 : 0, $now]);
        $mudou = true;
      }
    }
    $del = $pdo->prepare('DELETE FROM rt_tarefa_itens WHERE company_id = ? AND id = ?');
    foreach ($atuais as $i) if (empty($ficam[(int)$i['id']])) { $del->execute([$companyId, (int)$i['id']]); $mudou = true; }
    return $mudou;
  }
  /**
   * Marca/desmarca um item do checklist (com foto opcional, obrigatória se o item exigir).
   * Marcar o primeiro item de uma tarefa "A fazer" já a coloca em "Fazendo".
   * Devolve ['feitos', 'total', 'pendentes', 'mudou_status'].
   */
  function tf_item_set(PDO $pdo, int $companyId, int $uid, bool $gestor, int $taskId, int $itemId, bool $feito, ?array $file = null): array {
    if (!tf_v2_ready($pdo)) throw new RuntimeException('O checklist precisa da atualização "Rotinas e Tarefas v2" no banco.');
    $t = tf_get($pdo, $companyId, $taskId);
    if (!$t) throw new RuntimeException('Tarefa não encontrada.');
    if (!tf_can($t, $uid, $gestor, tf_my_setores($pdo, $companyId, $uid))['work']) throw new RuntimeException('Esta tarefa não é sua nem do seu setor.');
    if (!in_array((string)$t['status'], ['A_FAZER', 'FAZENDO'], true)) throw new RuntimeException('A tarefa está fechada. Reabra para mexer no checklist.');
    $st = $pdo->prepare('SELECT * FROM rt_tarefa_itens WHERE company_id = ? AND tarefa_id = ? AND id = ? LIMIT 1');
    $st->execute([$companyId, $taskId, $itemId]);
    $item = $st->fetch(PDO::FETCH_ASSOC);
    if (!$item) throw new RuntimeException('Item do checklist não encontrado.');
    $hasFile = $file && (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
    if ($feito && !empty($item['exige_foto']) && empty($item['arquivo']) && !$hasFile) throw new RuntimeException('O item "' . $item['texto'] . '" exige foto: tire a foto para marcar.');
    $rel = $hasFile ? tf_store_photo($companyId, $file) : null;
    $now = date('Y-m-d H:i:s');
    $pdo->prepare('UPDATE rt_tarefa_itens SET feito = ?, feito_em = ?, feito_por = ?, arquivo = COALESCE(?, arquivo) WHERE company_id = ? AND id = ?')
      ->execute([$feito ? 1 : 0, $feito ? $now : null, $feito ? $uid : null, $rel, $companyId, $itemId]);
    if ($rel) tf_event($pdo, $companyId, $taskId, $uid, 'FOTO', '☑ ' . (string)$item['texto'], $rel);
    $pdo->prepare('UPDATE rt_tarefas SET updated_at = ? WHERE company_id = ? AND id = ?')->execute([$now, $companyId, $taskId]);
    $mudouStatus = false;
    if ($feito && (string)$t['status'] === 'A_FAZER') { tf_set_status($pdo, $companyId, $uid, $gestor, $taskId, 'FAZENDO'); $mudouStatus = true; }
    $c = $pdo->prepare('SELECT COUNT(*) total, COALESCE(SUM(feito),0) feitos FROM rt_tarefa_itens WHERE company_id = ? AND tarefa_id = ?');
    $c->execute([$companyId, $taskId]);
    $r = $c->fetch(PDO::FETCH_ASSOC) ?: ['total' => 0, 'feitos' => 0];
    return ['feitos' => (int)$r['feitos'], 'total' => (int)$r['total'], 'pendentes' => tf_itens_pendentes($pdo, $companyId, $taskId), 'mudou_status' => $mudouStatus];
  }
}

if (!function_exists('tf_brain_alert')) {
  /** Alerta do Nexa Brain da empresa (para criar tarefa a partir dele). null = não existe / Brain não instalado. */
  function tf_brain_alert(PDO $pdo, int $companyId, int $alertId): ?array {
    if ($alertId <= 0) return null;
    try {
      $st = $pdo->prepare('SELECT id, module_code, severity, title, description, recommendation, action_url, status FROM brain_alerts WHERE company_id = ? AND id = ? LIMIT 1');
      $st->execute([$companyId, $alertId]);
      $a = $st->fetch(PDO::FETCH_ASSOC) ?: null;
      // Só telas do próprio painel (ex.: "ponto_tratamento.php?so=1").
      if ($a && !preg_match('/^[a-z0-9_]+\.php(\?[A-Za-z0-9_=&%.,\[\]+-]*)?$/', (string)$a['action_url'])) $a['action_url'] = '';
      return $a;
    } catch (Throwable $e) {
      return null;
    }
  }
  /** Anotação no histórico do alerta do Brain (nunca bloqueia). */
  function tf_brain_note(PDO $pdo, int $companyId, int $alertId, string $note, int $userId = 0): void {
    try {
      if (!function_exists('brain_actions_history_add') && is_file(__DIR__ . '/brain_actions.php')) require_once __DIR__ . '/brain_actions.php';
      if (function_exists('brain_actions_history_add')) brain_actions_history_add($pdo, $alertId, $companyId, 'tarefa', null, null, $note, $userId ?: null);
    } catch (Throwable $e) {
      error_log('[tarefas] brain: ' . $e->getMessage());
    }
  }
  /** Tarefa mais recente criada para cada alerta: [alert_id => ['id', 'status']]. */
  function tf_brain_tarefas(PDO $pdo, int $companyId, array $alertIds): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', $alertIds))));
    if (!$ids || !tf_ready($pdo)) return [];
    try {
      $st = $pdo->prepare("SELECT id, origem_ref, status FROM rt_tarefas WHERE company_id = ? AND origem = 'BRAIN' AND origem_ref IN (" . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY id');
      $st->execute(array_merge([$companyId], array_map('strval', $ids)));
      $out = [];
      foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) $out[(int)$r['origem_ref']] = ['id' => (int)$r['id'], 'status' => (string)$r['status']];
      return $out;
    } catch (Throwable $e) {
      return [];
    }
  }
  /** Valores iniciais do formulário de tarefa a partir do alerta. */
  function tf_brain_preset(array $a): array {
    $desc = trim((string)$a['description']);
    if (trim((string)($a['recommendation'] ?? '')) !== '') $desc .= "\n\nAção recomendada: " . trim((string)$a['recommendation']);
    $desc .= "\n\n(Alerta do Nexa Brain #" . (int)$a['id'] . ')';
    return [
      'titulo' => mb_substr(trim((string)$a['title']), 0, 160),
      'descricao' => mb_substr($desc, 0, 5000),
      'prioridade' => in_array((string)$a['severity'], ['critical', 'high'], true) ? 'ALTA' : 'NORMAL',
      'brain_alert_id' => (int)$a['id'],
    ];
  }
}

if (!function_exists('tf_save')) {
  /**
   * Cria ($id = 0) ou altera uma tarefa. $in: titulo, descricao, responsavel_id, setor_id, prioridade,
   * prazo_data, prazo_hora, exige_foto. Devolve o id.
   */
  function tf_save(PDO $pdo, int $companyId, int $uid, bool $gestor, array $in, int $id = 0): int {
    $titulo = trim(preg_replace('/\s+/', ' ', (string)($in['titulo'] ?? '')) ?? '');
    if ($titulo === '' || mb_strlen($titulo) > 160) throw new RuntimeException('Informe o título da tarefa (até 160 letras).');
    $descricao = trim((string)($in['descricao'] ?? ''));
    if (mb_strlen($descricao) > 5000) throw new RuntimeException('A descrição pode ter no máximo 5.000 caracteres.');
    $prioridade = strtoupper(trim((string)($in['prioridade'] ?? 'NORMAL')));
    if (!isset(tf_prioridades()[$prioridade])) $prioridade = 'NORMAL';
    [$prazo, $comHora] = tf_prazo_parse((string)($in['prazo_data'] ?? ''), (string)($in['prazo_hora'] ?? ''));
    $exigeFoto = !empty($in['exige_foto']) ? 1 : 0;
    $resp = (int)($in['responsavel_id'] ?? 0);
    $setor = (int)($in['setor_id'] ?? 0);
    $users = tf_users($pdo, $companyId);
    if ($resp > 0 && !isset($users[$resp])) throw new RuntimeException('Responsável não encontrado entre os usuários ativos da empresa.');
    $setores = tf_setores($pdo, $companyId, true);
    if ($setor > 0 && !isset($setores[$setor])) throw new RuntimeException('Setor não encontrado.');
    if (!$gestor) {
      // Sem "Tarefas da equipe": só para si mesmo ou para um setor de que participa.
      $mine = tf_my_setores($pdo, $companyId, $uid);
      if ($resp > 0 && $resp !== $uid) throw new RuntimeException('Seu usuário só pode passar tarefas para você mesmo ou para o seu setor.');
      if ($setor > 0 && $resp === 0 && !in_array($setor, $mine, true)) throw new RuntimeException('Seu usuário só pode passar tarefas para um setor de que participa.');
    }
    if ($resp === 0 && $setor === 0) $resp = $uid; // sem responsável e sem setor = para quem criou
    // Checklist (V2): só quando o formulário traz o campo; um item por linha, "(foto)" no fim = exige foto.
    $checklist = (array_key_exists('checklist', $in) && tf_v2_ready($pdo)) ? tf_itens_parse((string)$in['checklist']) : null;
    // V4: tarefa criada a partir de um alerta do Nexa Brain (só na criação; o alerta tem de ser da empresa).
    $brain = ($id <= 0 && (int)($in['brain_alert_id'] ?? 0) > 0) ? tf_brain_alert($pdo, $companyId, (int)$in['brain_alert_id']) : null;
    $now = date('Y-m-d H:i:s');

    if ($id <= 0) {
      $pdo->prepare('INSERT INTO rt_tarefas (company_id, titulo, descricao, responsavel_id, setor_id, prioridade, prazo, prazo_com_hora, exige_foto, status, origem, created_by, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$companyId, $titulo, $descricao !== '' ? $descricao : null, $resp ?: null, $setor ?: null, $prioridade, $prazo, $comHora, $exigeFoto, 'A_FAZER', $brain ? 'BRAIN' : 'MANUAL', $uid ?: null, $now]);
      $id = (int)$pdo->lastInsertId();
      $quem = $resp ? tf_user_name($pdo, $companyId, $resp) : ('setor ' . ($setores[$setor]['nome'] ?? ''));
      tf_event($pdo, $companyId, $id, $uid, 'CRIADA', 'Tarefa criada para ' . $quem . ($brain ? ' a partir de um alerta do Nexa Brain' : '') . '.');
      if ($brain) {
        $pdo->prepare('UPDATE rt_tarefas SET origem_ref = ? WHERE company_id = ? AND id = ?')->execute([(string)(int)$brain['id'], $companyId, $id]);
        tf_brain_note($pdo, $companyId, (int)$brain['id'], 'Tarefa #' . $id . ' criada para ' . $quem . ' por ' . tf_user_name($pdo, $companyId, $uid) . '.', $uid);
      }
      if ($checklist) tf_itens_sync($pdo, $companyId, $id, $checklist);
      $t = tf_get($pdo, $companyId, $id);
      if ($t && $resp) tf_notify($pdo, $companyId, $uid, $resp, tf_notify_text($t, '📋 Nova tarefa para você'));
      elseif ($t && $setor) foreach ($setores[$setor]['membros'] ?? [] as $m) tf_notify($pdo, $companyId, $uid, (int)$m, tf_notify_text($t, '📋 Nova tarefa para o setor ' . ($setores[$setor]['nome'] ?? '')));
      return $id;
    }

    $old = tf_get($pdo, $companyId, $id);
    if (!$old) throw new RuntimeException('Tarefa não encontrada.');
    $can = tf_can($old, $uid, $gestor, tf_my_setores($pdo, $companyId, $uid));
    if (!$can['edit']) throw new RuntimeException('Só quem criou a tarefa (ou o gestor) pode alterá-la, e só enquanto estiver aberta.');
    $pdo->prepare('UPDATE rt_tarefas SET titulo = ?, descricao = ?, responsavel_id = ?, setor_id = ?, prioridade = ?, prazo = ?, prazo_com_hora = ?, exige_foto = ?, updated_at = ? WHERE company_id = ? AND id = ?')
      ->execute([$titulo, $descricao !== '' ? $descricao : null, $resp ?: null, $setor ?: null, $prioridade, $prazo, $comHora, $exigeFoto, $now, $companyId, $id]);
    $t = tf_get($pdo, $companyId, $id);
    if ((int)$old['responsavel_id'] !== $resp || (int)$old['setor_id'] !== $setor) {
      $quem = $resp ? tf_user_name($pdo, $companyId, $resp) : ('setor ' . ($setores[$setor]['nome'] ?? ''));
      tf_event($pdo, $companyId, $id, $uid, 'RESPONSAVEL', 'Tarefa passada para ' . $quem . '.');
      if ($t && $resp && $resp !== (int)$old['responsavel_id']) tf_notify($pdo, $companyId, $uid, $resp, tf_notify_text($t, '📋 Tarefa passada para você'));
    }
    if ((string)$old['prazo'] !== (string)$prazo || (int)$old['prazo_com_hora'] !== $comHora) {
      tf_event($pdo, $companyId, $id, $uid, 'PRAZO', 'Prazo alterado: ' . tf_prazo_label($old) . ' → ' . tf_prazo_label((array)$t) . '.');
    }
    $mudou = [];
    if ((string)$old['titulo'] !== $titulo) $mudou[] = 'título';
    if ((string)($old['descricao'] ?? '') !== $descricao) $mudou[] = 'descrição';
    if ((string)$old['prioridade'] !== $prioridade) $mudou[] = 'prioridade (' . tf_prioridades()[$prioridade][0] . ')';
    if ((int)$old['exige_foto'] !== $exigeFoto) $mudou[] = $exigeFoto ? 'passou a exigir foto' : 'deixou de exigir foto';
    if ($checklist !== null && tf_itens_sync($pdo, $companyId, $id, $checklist)) $mudou[] = 'checklist';
    if ($mudou) tf_event($pdo, $companyId, $id, $uid, 'EDITADA', 'Alterou: ' . implode(', ', $mudou) . '.');
    return $id;
  }
}

if (!function_exists('tf_set_status')) {
  /** Troca a situação da tarefa, com as regras de quem pode. Devolve a mensagem para a tela. */
  function tf_set_status(PDO $pdo, int $companyId, int $uid, bool $gestor, int $id, string $novo, string $nota = ''): string {
    $novo = strtoupper(trim($novo));
    if (!isset(tf_status_list()[$novo])) throw new RuntimeException('Situação inválida.');
    $pdo->beginTransaction();
    try {
      $st = $pdo->prepare('SELECT * FROM rt_tarefas WHERE company_id = ? AND id = ? FOR UPDATE');
      $st->execute([$companyId, $id]);
      $t = $st->fetch(PDO::FETCH_ASSOC);
      if (!$t) throw new RuntimeException('Tarefa não encontrada.');
      $atual = (string)$t['status'];
      $can = tf_can($t, $uid, $gestor, tf_my_setores($pdo, $companyId, $uid));
      if (!$can['view']) throw new RuntimeException('Esta tarefa não é sua nem do seu setor.');
      if ($atual === $novo) { $pdo->commit(); return 'A tarefa já está como ' . tf_status_list()[$novo] . '.'; }
      $open = in_array($atual, ['A_FAZER', 'FAZENDO'], true);
      $now = date('Y-m-d H:i:s');
      $sets = ['status = ?', 'updated_at = ?'];
      $params = [$novo, $now];
      $pegou = false;
      if ($open && in_array($novo, ['FAZENDO', 'CONCLUIDA'], true) && (int)$t['responsavel_id'] === 0) {
        $sets[] = 'responsavel_id = ?'; $params[] = $uid; $pegou = true; // tarefa do setor: quem trabalha nela vira o responsável
      }
      if ($novo === 'CANCELADA') {
        if (!$open) throw new RuntimeException('A tarefa já está fechada. Reabra antes de cancelar.');
        if (!$can['cancel']) throw new RuntimeException('Só quem criou a tarefa (ou o gestor) pode cancelá-la.');
        $sets[] = 'cancelada_em = ?'; $params[] = $now; $sets[] = 'cancelada_por = ?'; $params[] = $uid;
      } elseif (!$open) {
        if (!$can['reopen']) throw new RuntimeException('Só quem criou, o responsável ou o gestor pode reabrir a tarefa.');
        if ($novo === 'CONCLUIDA') throw new RuntimeException('Reabra a tarefa antes de concluí-la.');
        $sets[] = 'concluida_em = NULL'; $sets[] = 'concluida_por = NULL'; $sets[] = 'cancelada_em = NULL'; $sets[] = 'cancelada_por = NULL';
      } elseif ($novo === 'CONCLUIDA') {
        if (!empty($t['exige_foto']) && !tf_has_photo($pdo, $companyId, $id)) throw new RuntimeException('Esta tarefa exige foto: envie a foto antes de concluir.');
        $pend = tf_itens_pendentes($pdo, $companyId, $id);
        if ($pend > 0) throw new RuntimeException('Falta' . ($pend > 1 ? 'm ' . $pend . ' itens' : ' 1 item') . ' do checklist: marque todos (e envie as fotos pedidas) antes de concluir.');
        $sets[] = 'concluida_em = ?'; $params[] = $now; $sets[] = 'concluida_por = ?'; $params[] = $uid;
        if (empty($t['iniciada_em'])) { $sets[] = 'iniciada_em = ?'; $params[] = $now; }
      } elseif ($novo === 'FAZENDO' && empty($t['iniciada_em'])) {
        $sets[] = 'iniciada_em = ?'; $params[] = $now;
      }
      $params[] = $companyId; $params[] = $id;
      $pdo->prepare('UPDATE rt_tarefas SET ' . implode(', ', $sets) . ' WHERE company_id = ? AND id = ?')->execute($params);
      if ($pegou) tf_event($pdo, $companyId, $id, $uid, 'RESPONSAVEL', tf_user_name($pdo, $companyId, $uid) . ' pegou a tarefa do setor.');
      $txt = ($open || $novo === 'CANCELADA' ? '' : 'Reaberta: ') . tf_status_list()[$atual] . ' → ' . tf_status_list()[$novo] . '.';
      $nota = trim($nota);
      tf_event($pdo, $companyId, $id, $uid, 'STATUS', $txt . ($nota !== '' ? "\n" . mb_substr($nota, 0, 1000) : ''));
      $pdo->commit();
    } catch (Throwable $e) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      throw $e;
    }
    $t = tf_get($pdo, $companyId, $id);
    if ($t) {
      if ($novo === 'CONCLUIDA' && (string)$t['origem'] === 'BRAIN' && (int)$t['origem_ref'] > 0) tf_brain_note($pdo, $companyId, (int)$t['origem_ref'], 'Tarefa #' . $id . ' concluída por ' . tf_user_name($pdo, $companyId, $uid) . '.', $uid);
      if ($novo === 'CONCLUIDA' && (string)$t['origem'] !== 'ROTINA') tf_notify($pdo, $companyId, $uid, (int)$t['created_by'], tf_notify_text($t, '✅ Tarefa concluída por ' . tf_user_name($pdo, $companyId, $uid)));
      if ($novo === 'CANCELADA') tf_notify($pdo, $companyId, $uid, (int)$t['responsavel_id'], tf_notify_text($t, '🚫 Tarefa cancelada'));
      if (!$open && $novo !== 'CANCELADA') tf_notify($pdo, $companyId, $uid, (int)$t['responsavel_id'], tf_notify_text($t, '↩️ Tarefa reaberta'));
    }
    return ['A_FAZER' => 'Tarefa marcada como "A fazer".', 'FAZENDO' => 'Tarefa em andamento.', 'CONCLUIDA' => 'Tarefa concluída.', 'CANCELADA' => 'Tarefa cancelada.'][$novo];
  }
}

if (!function_exists('tf_take')) {
  /** Pegar a tarefa do setor (sem responsável) para si. */
  function tf_take(PDO $pdo, int $companyId, int $uid, bool $gestor, int $id): void {
    $t = tf_get($pdo, $companyId, $id);
    if (!$t) throw new RuntimeException('Tarefa não encontrada.');
    if (!tf_can($t, $uid, $gestor, tf_my_setores($pdo, $companyId, $uid))['take']) throw new RuntimeException('Esta tarefa já tem responsável ou não é do seu setor.');
    $st = $pdo->prepare('UPDATE rt_tarefas SET responsavel_id = ?, updated_at = ? WHERE company_id = ? AND id = ? AND responsavel_id IS NULL');
    $st->execute([$uid, date('Y-m-d H:i:s'), $companyId, $id]);
    if ($st->rowCount() < 1) throw new RuntimeException('Outra pessoa acabou de pegar esta tarefa.');
    tf_event($pdo, $companyId, $id, $uid, 'RESPONSAVEL', tf_user_name($pdo, $companyId, $uid) . ' pegou a tarefa do setor.');
  }
}

if (!function_exists('tf_comment')) {
  /** Comentário e/ou foto ($file de $_FILES, opcional). */
  function tf_comment(PDO $pdo, int $companyId, int $uid, bool $gestor, int $id, string $texto, ?array $file = null): void {
    $t = tf_get($pdo, $companyId, $id);
    if (!$t) throw new RuntimeException('Tarefa não encontrada.');
    if (!tf_can($t, $uid, $gestor, tf_my_setores($pdo, $companyId, $uid))['work']) throw new RuntimeException('Esta tarefa não é sua nem do seu setor.');
    $texto = trim($texto);
    if (mb_strlen($texto) > 3000) throw new RuntimeException('O comentário pode ter no máximo 3.000 caracteres.');
    $hasFile = $file && (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
    if ($texto === '' && !$hasFile) throw new RuntimeException('Escreva o comentário ou escolha uma foto.');
    $rel = $hasFile ? tf_store_photo($companyId, $file) : null;
    tf_event($pdo, $companyId, $id, $uid, $rel ? 'FOTO' : 'COMENTARIO', $texto !== '' ? $texto : null, $rel);
    $pdo->prepare('UPDATE rt_tarefas SET updated_at = ? WHERE company_id = ? AND id = ?')->execute([date('Y-m-d H:i:s'), $companyId, $id]);
  }
}

if (!function_exists('tf_list')) {
  /**
   * Tarefas visíveis ao usuário. $f: escopo (minhas | passei | setor | todas — "todas" só gestor),
   * status (lista), responsavel, setor, prioridade, prazo (atrasadas | hoje | semana | sem), q,
   * concluidas_dias (quantos dias de concluídas/canceladas trazer; padrão 7), limit.
   */
  function tf_list(PDO $pdo, int $companyId, int $uid, bool $gestor, array $f = []): array {
    $where = ['t.company_id = ?'];
    $p = [$companyId];
    $mine = tf_my_setores($pdo, $companyId, $uid);
    $inSet = $mine ? implode(',', array_map('intval', $mine)) : '0';
    $escopo = (string)($f['escopo'] ?? 'minhas');
    if ($escopo === 'todas' && !$gestor) $escopo = 'minhas';
    if ($escopo === 'minhas') {
      $where[] = "(t.responsavel_id = ? OR (t.responsavel_id IS NULL AND t.setor_id IN ($inSet)))";
      $p[] = $uid;
    } elseif ($escopo === 'passei') {
      $where[] = '(t.created_by = ? AND (t.responsavel_id IS NULL OR t.responsavel_id <> ?))';
      $p[] = $uid; $p[] = $uid;
    } elseif ($escopo === 'setor') {
      $where[] = "t.setor_id IN ($inSet)";
    } elseif (!$gestor) {
      $where[] = "(t.responsavel_id = ? OR t.created_by = ? OR (t.responsavel_id IS NULL AND t.setor_id IN ($inSet)))";
      $p[] = $uid; $p[] = $uid;
    }
    $dias = max(1, min(90, (int)($f['concluidas_dias'] ?? 7)));
    $status = array_values(array_intersect((array)($f['status'] ?? []), array_keys(tf_status_list())));
    if ($status) {
      $where[] = 't.status IN (' . implode(',', array_fill(0, count($status), '?')) . ')';
      array_push($p, ...$status);
      if (array_intersect($status, ['CONCLUIDA', 'CANCELADA'])) {
        $where[] = "(t.status IN ('A_FAZER','FAZENDO') OR COALESCE(t.concluida_em, t.cancelada_em, t.updated_at) >= ?)";
        $p[] = date('Y-m-d H:i:s', strtotime('-' . $dias . ' days'));
      }
    } else {
      $where[] = "(t.status IN ('A_FAZER','FAZENDO') OR COALESCE(t.concluida_em, t.cancelada_em, t.updated_at) >= ?)";
      $p[] = date('Y-m-d H:i:s', strtotime('-' . $dias . ' days'));
    }
    if (!empty($f['responsavel'])) {
      if ((string)$f['responsavel'] === 'sem') $where[] = 't.responsavel_id IS NULL';
      else { $where[] = 't.responsavel_id = ?'; $p[] = (int)$f['responsavel']; }
    }
    if (!empty($f['setor'])) { $where[] = 't.setor_id = ?'; $p[] = (int)$f['setor']; }
    if (($f['origem'] ?? '') === 'rotina') $where[] = "t.origem = 'ROTINA'";
    elseif (($f['origem'] ?? '') === 'avulsa') $where[] = "t.origem <> 'ROTINA'";
    if (!empty($f['prioridade']) && isset(tf_prioridades()[(string)$f['prioridade']])) { $where[] = 't.prioridade = ?'; $p[] = (string)$f['prioridade']; }
    $prazo = (string)($f['prazo'] ?? '');
    $now = date('Y-m-d H:i:s');
    if ($prazo === 'atrasadas') { $where[] = "t.status IN ('A_FAZER','FAZENDO') AND t.prazo < ?"; $p[] = $now; }
    elseif ($prazo === 'hoje') { $where[] = 't.prazo >= ? AND t.prazo <= ?'; $p[] = date('Y-m-d 00:00:00'); $p[] = date('Y-m-d 23:59:59'); }
    elseif ($prazo === 'semana') { $where[] = 't.prazo <= ?'; $p[] = date('Y-m-d 23:59:59', strtotime('+7 days')); }
    elseif ($prazo === 'sem') $where[] = 't.prazo IS NULL';
    $q = trim((string)($f['q'] ?? ''));
    if ($q !== '') {
      if (preg_match('/^#?(\d{1,9})$/', $q, $m)) { $where[] = '(t.id = ? OR t.titulo LIKE ?)'; $p[] = (int)$m[1]; $p[] = '%' . $q . '%'; }
      else { $where[] = '(t.titulo LIKE ? OR t.descricao LIKE ?)'; $p[] = '%' . $q . '%'; $p[] = '%' . $q . '%'; }
    }
    $limit = max(1, min(1000, (int)($f['limit'] ?? 500)));
    $sql = 'SELECT t.*, s.nome AS setor_nome, s.cor AS setor_cor,
              (SELECT COUNT(*) FROM rt_tarefa_eventos e WHERE e.company_id = t.company_id AND e.tarefa_id = t.id AND e.tipo IN (\'COMENTARIO\',\'FOTO\')) AS n_coment,
              (SELECT COUNT(*) FROM rt_tarefa_eventos e WHERE e.company_id = t.company_id AND e.tarefa_id = t.id AND e.tipo = \'FOTO\') AS n_fotos'
              . (tf_v2_ready($pdo) ? ',
              (SELECT COUNT(*) FROM rt_tarefa_itens i WHERE i.company_id = t.company_id AND i.tarefa_id = t.id) AS n_itens,
              (SELECT COUNT(*) FROM rt_tarefa_itens i WHERE i.company_id = t.company_id AND i.tarefa_id = t.id AND (i.feito = 0 OR (i.exige_foto = 1 AND i.arquivo IS NULL))) AS n_itens_pend' : ', 0 AS n_itens, 0 AS n_itens_pend') . '
            FROM rt_tarefas t LEFT JOIN rt_setores s ON s.id = t.setor_id AND s.company_id = t.company_id
            WHERE ' . implode(' AND ', $where) . '
            ORDER BY (t.status IN (\'CONCLUIDA\',\'CANCELADA\')), (t.prazo IS NULL), t.prazo,
              FIELD(t.prioridade, \'URGENTE\', \'ALTA\', \'NORMAL\', \'BAIXA\'), t.id
            LIMIT ' . $limit;
    $st = $pdo->prepare($sql);
    $st->execute($p);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    foreach ($rows as &$r) {
      $r['responsavel_nome'] = tf_user_name($pdo, $companyId, (int)$r['responsavel_id']);
      $r['criador_nome'] = tf_user_name($pdo, $companyId, (int)$r['created_by']);
      $r['prazo_estado'] = in_array((string)$r['status'], ['A_FAZER', 'FAZENDO'], true) ? tf_prazo_estado($r) : 'fechada';
      $r['can'] = tf_can($r, $uid, $gestor, $mine);
    }
    unset($r);
    return $rows;
  }
}

if (!function_exists('tf_resumo_pessoas')) {
  /**
   * Resumo por responsável: abertas, atrasadas, concluídas nos últimos $dias e % concluídas no prazo
   * (concluídas com prazo, concluída_em <= prazo). Só tarefas com responsável.
   */
  function tf_resumo_pessoas(PDO $pdo, int $companyId, int $dias = 30): array {
    $now = date('Y-m-d H:i:s');
    $desde = date('Y-m-d H:i:s', strtotime('-' . max(1, $dias) . ' days'));
    $st = $pdo->prepare("SELECT responsavel_id,
        SUM(status IN ('A_FAZER','FAZENDO')) AS abertas,
        SUM(status IN ('A_FAZER','FAZENDO') AND prazo IS NOT NULL AND prazo < ?) AS atrasadas,
        SUM(status = 'CONCLUIDA' AND concluida_em >= ?) AS concluidas,
        SUM(status = 'CONCLUIDA' AND concluida_em >= ? AND prazo IS NOT NULL) AS com_prazo,
        SUM(status = 'CONCLUIDA' AND concluida_em >= ? AND prazo IS NOT NULL AND concluida_em <= prazo) AS no_prazo,
        SUM(status = 'CANCELADA' AND origem = 'ROTINA' AND cancelada_por IS NULL AND cancelada_em >= ?) AS nao_feitas
      FROM rt_tarefas WHERE company_id = ? AND responsavel_id IS NOT NULL GROUP BY responsavel_id");
    $st->execute([$now, $desde, $desde, $desde, $desde, $companyId]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
      $uid = (int)$r['responsavel_id'];
      $comPrazo = (int)$r['com_prazo'];
      $out[] = [
        'user_id' => $uid,
        'nome' => tf_user_name($pdo, $companyId, $uid),
        'abertas' => (int)$r['abertas'],
        'atrasadas' => (int)$r['atrasadas'],
        'concluidas' => (int)$r['concluidas'],
        'nao_feitas' => (int)$r['nao_feitas'],
        'pct_prazo' => $comPrazo > 0 ? (int)round((int)$r['no_prazo'] * 100 / $comPrazo) : null,
      ];
    }
    usort($out, static fn($a, $b) => [$b['atrasadas'], $b['abertas'], $a['nome']] <=> [$a['atrasadas'], $a['abertas'], $b['nome']]);
    return $out;
  }
}

require_once __DIR__ . '/tarefas_rotinas.php';
require_once __DIR__ . '/tarefas_hoje.php';
require_once __DIR__ . '/tarefas_indicadores.php';
