<?php
declare(strict_types=1);

// API JSON da tela WhatsApp > Atendimento (sempre da empresa de login, sem F11).
require __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../config/whatsapp_atendimento.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

$cid = (int)COMPANY_ID;
$uid = (int)(auth_user_id() ?? 0);
$supervisor = access_is_company_master() || access_has_permission($pdo, $cid, 'whatsapp_chatbot');
$out = static function (array $data, int $code = 200): void {
  http_response_code($code);
  echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  exit;
};

if ($uid <= 0) $out(['ok' => false, 'error' => 'Sessão expirada. Entre novamente.'], 401);
if (!whatsapp_bot_ready($pdo)) $out(['ok' => false, 'error' => 'Aplique "WhatsApp - Atendimento" no Atualizador do Banco.'], 409);

$action = (string)($_GET['action'] ?? $_POST['action'] ?? '');
$isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
// Arquivo maior que o limite do PHP do servidor (post_max_size): o PHP descarta tudo e
// parecia "sessão expirada". Avisa o motivo certo.
$waaIniBytes = static function (string $v): int { $v = trim($v); $n = (int)$v; $u = strtolower(substr($v, -1)); return $u === 'g' ? $n * 1073741824 : ($u === 'm' ? $n * 1048576 : ($u === 'k' ? $n * 1024 : $n)); };
if ($isPost && !$_POST && !$_FILES && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > $waaIniBytes((string)ini_get('post_max_size'))) {
  $out(['ok' => false, 'error' => 'Arquivo maior que o permitido pelo servidor (' . ini_get('post_max_size') . '). Peça ao suporte para aumentar o limite de envio de arquivos.'], 413);
}
if ($isPost) {
  $token = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? $_POST['csrf'] ?? '');
  $expected = (string)($_SESSION['nexa_waa_csrf'] ?? '');
  if ($expected === '' || !hash_equals($expected, $token)) $out(['ok' => false, 'error' => 'Sessão expirada. Atualize a página.'], 403);
}
// Libera a sessão para não travar outras abas enquanto envia arquivos.
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();

$chatId = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$loadChat = static function () use ($pdo, $cid, $uid, $supervisor, $chatId, $out): array {
  $chat = $chatId > 0 ? whatsapp_att_can_see($pdo, $cid, $uid, $supervisor, $chatId) : null;
  if (!$chat) $out(['ok' => false, 'error' => 'Conversa não encontrada.'], 404);
  return $chat;
};

// Ações que gravam só por POST (com o token CSRF conferido acima).
if (!$isPost && !in_array($action, ['list', 'targets', 'chat', 'photo', 'options', 'profile', 'people', 'quick', 'contacts', 'sched'], true)) {
  $out(['ok' => false, 'error' => 'Use POST para esta ação.'], 405);
}

try {
  switch ($action) {
    case 'list':
      $out(['ok' => true, 'v3' => whatsapp_chat_has_v3($pdo), 'groups' => !empty(whatsapp_bot_config($pdo, $cid)['groups_enabled'])] + whatsapp_att_list($pdo, $cid, $uid, $supervisor, (string)($_GET['tab'] ?? 'fila'), (string)($_GET['q'] ?? '')));

    case 'photo':
      // Foto de perfil do contato/grupo (lista, topo da conversa e dados do contato). 404 = a tela mostra as iniciais.
      $photo = null;
      try { $photo = whatsapp_att_photo($pdo, $cid, $loadChat()); } catch (Throwable $e) { $photo = null; }
      header_remove('Content-Type');
      if (!$photo) {
        header('Cache-Control: private, max-age=600');
        http_response_code(404);
        exit;
      }
      header('Content-Type: ' . $photo[1]);
      header('Cache-Control: private, max-age=86400');
      header('X-Content-Type-Options: nosniff');
      header('Content-Length: ' . strlen($photo[0]));
      echo $photo[0];
      exit;
    case 'targets':
      // Encaminhar: conversas recentes (qualquer situação) que o usuário pode ver.
      [$scope, $scopeParams] = whatsapp_att_scope($pdo, $cid, $uid, $supervisor);
      $q = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 80);
      $ct = whatsapp_att_contact_sql($pdo);
      $where = "s.company_id=? AND $scope";
      $params = array_merge([$cid], $scopeParams);
      if ($q !== '') {
        $digits = whatsapp_bot_digits($q);
        $where .= ' AND (s.push_name LIKE ? OR p.name LIKE ? OR p.fantasy_name LIKE ?' . ($ct['search'] !== '' ? ' OR ' . $ct['search'] : '') . ($digits !== '' ? ' OR s.phone LIKE ?' : '') . ')';
        array_push($params, '%' . $q . '%', '%' . $q . '%', '%' . $q . '%');
        if ($ct['search'] !== '') $params[] = '%' . $q . '%';
        if ($digits !== '') $params[] = '%' . $digits . '%';
      }
      $st = $pdo->prepare("SELECT s.id, s.contact, s.phone, s.push_name, s.status, s.department_id, s.user_id, s.unread, s.last_preview, s.last_direction, s.last_message_at, s.queued_at, s.person_id, p.name AS person_name, p.fantasy_name AS person_fantasy, NULL AS department_name, u.name AS user_name{$ct['cols']}
        FROM whatsapp_bot_sessions s
        LEFT JOIN finance_people p ON p.company_id=s.company_id AND p.id=s.person_id
        LEFT JOIN users u ON u.company_id=s.company_id AND u.id=s.user_id{$ct['join']}
        WHERE $where ORDER BY s.last_message_at DESC, s.id DESC LIMIT 30");
      $st->execute($params);
      $out(['ok' => true, 'items' => array_map(static fn($r) => whatsapp_att_row($r), $st->fetchAll(PDO::FETCH_ASSOC) ?: [])]);

    case 'chat':
      $chat = $loadChat();
      $after = max(0, (int)($_GET['after'] ?? 0));
      if ((int)$chat['unread'] > 0 && ((int)$chat['user_id'] === $uid || (int)$chat['user_id'] === 0)) {
        whatsapp_chat_update($pdo, $cid, $chatId, ['unread' => 0]);
      }
      $out(['ok' => true, 'chat' => whatsapp_att_chat_info($pdo, $cid, $chatId), 'messages' => whatsapp_att_messages($pdo, $cid, $chatId, $after), 'ticks' => whatsapp_att_ticks($pdo, $cid, $chatId), 'me' => $uid, 'supervisor' => $supervisor,
        // Mensagens programadas que ainda vão sair (barra acima da caixa de mensagem).
        'sched' => whatsapp_sched_list($pdo, $cid, $chatId, $uid, $supervisor, true), 'sched_ready' => whatsapp_sched_ready($pdo), 'sched_can' => whatsapp_sched_can_write($chat, $uid, $supervisor),
        // API Oficial (Meta): janela de 24 h desta conversa (null = QR Code).
        'oficial' => whatsapp_att_oficial_info($pdo, $cid, $chat)]);

    case 'sched':
      $chat = $loadChat();
      $out(['ok' => true, 'ready' => whatsapp_sched_ready($pdo), 'can' => whatsapp_sched_can_write($chat, $uid, $supervisor), 'items' => whatsapp_sched_list($pdo, $cid, $chatId, $uid, $supervisor)]);

    case 'options':
      $st = $pdo->prepare('SELECT id, name FROM users WHERE ' . (function_exists('access_company_users_sql') ? access_company_users_sql($pdo) : '(company_id = ?)') . ' AND is_active=1 ORDER BY name, id');
      $st->execute((function_exists('access_company_users_params') ? access_company_users_params($pdo, $cid) : [$cid]));
      $out(['ok' => true, 'departments' => array_map(static fn($d) => ['id' => (int)$d['id'], 'name' => (string)$d['name']], whatsapp_departments($pdo, $cid)), 'users' => $st->fetchAll(PDO::FETCH_ASSOC) ?: []]);

    case 'profile':
      $chat = $loadChat();
      $out(['ok' => true, 'profile' => whatsapp_att_profile($pdo, $cid, $chat)]);

    case 'people':
      // Busca de cliente para ligar ao contato (nome, fantasia ou CPF/CNPJ).
      $q = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 80);
      $items = [];
      if (mb_strlen($q) >= 2) {
        $like = '%' . $q . '%';
        $digits = preg_replace('/\D+/', '', $q) ?? '';
        $sql = 'SELECT id, name, fantasy_name, document FROM finance_people WHERE company_id = ? AND (name LIKE ? OR fantasy_name LIKE ? OR document LIKE ?';
        $params = [$cid, $like, $like, $like];
        if (strlen($digits) >= 4) { $sql .= " OR REPLACE(REPLACE(REPLACE(COALESCE(document,''),'.',''),'/',''),'-','') LIKE ?"; $params[] = '%' . $digits . '%'; }
        $st = $pdo->prepare($sql . ') ORDER BY name, id LIMIT 20');
        $st->execute($params);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
          $items[] = ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'fantasy' => (string)($r['fantasy_name'] ?? ''), 'document' => whatsapp_att_doc_label((string)($r['document'] ?? ''))];
        }
      }
      $out(['ok' => true, 'items' => $items]);

    case 'quick':
      // Mensagens rápidas ativas + dados para trocar {atendente} e {empresa}.
      $out(['ok' => true, 'items' => array_map(static fn($r) => ['shortcut' => $r['shortcut'], 'title' => $r['title'], 'text' => $r['text']], whatsapp_quick_replies($pdo, $cid, true)),
        'me' => whatsapp_bot_user_name($pdo, $cid, $uid), 'company' => whatsapp_bot_company_name($pdo, $cid)]);

    case 'contacts':
      // Nova conversa: busca no cadastro de Contatos e no WhatsApp/telefone das pessoas.
      require_once __DIR__ . '/../config/person_contacts.php';
      $q = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 80);
      $items = [];
      if (mb_strlen($q) >= 2) {
        foreach (person_contacts_search($pdo, $cid, $q, 15, true) as $r) {
          $ph = trim((string)($r['whatsapp'] ?? '')) ?: trim((string)($r['phone'] ?? ''));
          if ($ph === '') continue;
          $items[] = ['name' => (string)$r['name'], 'role' => (string)($r['role'] ?? ''), 'company' => trim((string)($r['person_fantasy'] ?? '')) ?: (string)($r['person_name'] ?? ''), 'document' => whatsapp_att_doc_label((string)($r['person_document'] ?? '')), 'phone' => $ph];
        }
        $like = '%' . $q . '%';
        $digits = person_contact_digits($q);
        $sql = "SELECT name, fantasy_name, document, whatsapp, phone FROM finance_people WHERE company_id=? AND (COALESCE(whatsapp,'')<>'' OR COALESCE(phone,'')<>'') AND (name LIKE ? OR fantasy_name LIKE ? OR document LIKE ?";
        $params = [$cid, $like, $like, $like];
        if (strlen($digits) >= 4) { $sql .= " OR REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(whatsapp,''),'(',''),')',''),'-',''),' ','') LIKE ?"; $params[] = '%' . $digits . '%'; }
        $st = $pdo->prepare($sql . ') ORDER BY name LIMIT 15');
        $st->execute($params);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
          $ph = trim((string)($r['whatsapp'] ?? '')) ?: trim((string)($r['phone'] ?? ''));
          $items[] = ['name' => trim((string)($r['fantasy_name'] ?? '')) ?: (string)$r['name'], 'role' => 'Cadastro', 'company' => trim((string)($r['fantasy_name'] ?? '')) !== '' ? (string)$r['name'] : '', 'document' => whatsapp_att_doc_label((string)($r['document'] ?? '')), 'phone' => $ph];
        }
      }
      $out(['ok' => true, 'items' => array_slice($items, 0, 25)]);
  }

  if (!$isPost) $out(['ok' => false, 'error' => 'Ação inválida.'], 400);

  switch ($action) {
    case 'accept':
      whatsapp_att_accept($pdo, $cid, $loadChat(), $uid, $supervisor, true);
      $out(['ok' => true]);

    case 'send':
      $ok = whatsapp_att_send_text($pdo, $cid, $loadChat(), $uid, $supervisor, (string)($_POST['text'] ?? ''), (int)($_POST['reply_to'] ?? 0));
      $out(['ok' => true, 'sent' => $ok, 'warning' => $ok ? '' : 'A mensagem não saiu. Confira a conexão do WhatsApp.']);

    case 'file':
      $voice = !empty($_POST['voice']);
      $ok = whatsapp_att_send_file($pdo, $cid, $loadChat(), $uid, $supervisor, $_FILES['file'] ?? [], (string)($_POST['caption'] ?? ''), $voice, (int)($_POST['reply_to'] ?? 0));
      $out(['ok' => true, 'sent' => $ok, 'warning' => $ok ? '' : ($voice ? 'O áudio não saiu.' : 'O arquivo não saiu.') . ' Confira a conexão do WhatsApp.']);

    case 'transfer':
      whatsapp_att_transfer($pdo, $cid, $loadChat(), $uid, $supervisor, (int)($_POST['department_id'] ?? 0), (int)($_POST['user_id'] ?? 0));
      $out(['ok' => true]);

    case 'finish':
      whatsapp_att_finish($pdo, $cid, $loadChat(), $uid, $supervisor, !empty($_POST['notify']));
      $out(['ok' => true]);

    case 'crm':
      $id = whatsapp_att_crm($pdo, $cid, $loadChat(), $uid, (string)($_POST['note'] ?? ''));
      $out(['ok' => true, 'crm_id' => $id]);

    case 'send_contact':
      $ok = whatsapp_att_send_contact($pdo, $cid, $loadChat(), $uid, $supervisor, (string)($_POST['name'] ?? ''), (string)($_POST['phone'] ?? ''), (string)($_POST['company'] ?? ''));
      $out(['ok' => true, 'sent' => $ok, 'warning' => $ok ? '' : 'O contato não saiu. Confira a conexão do WhatsApp (o motor precisa estar atualizado).']);

    case 'contact_save':
      $id = whatsapp_att_contact_save($pdo, $cid, $loadChat(), $_POST);
      $out(['ok' => true, 'contact_id' => $id]);

    case 'delete':
      $msg = whatsapp_att_delete($pdo, $cid, $loadChat(), $uid, $supervisor, (int)($_POST['message_id'] ?? 0));
      $out(['ok' => true, 'message' => $msg]);

    case 'edit':
      $msg = whatsapp_att_edit($pdo, $cid, $loadChat(), $uid, $supervisor, (int)($_POST['message_id'] ?? 0), (string)($_POST['text'] ?? ''));
      $out(['ok' => true, 'message' => $msg]);

    case 'forward':
      $targets = array_map('intval', explode(',', (string)($_POST['targets'] ?? '')));
      $n = whatsapp_att_forward($pdo, $cid, $uid, $supervisor, $chatId, (int)($_POST['message_id'] ?? 0), $targets, (string)($_POST['phone'] ?? ''));
      $out(['ok' => true, 'sent' => $n, 'warning' => $n ? '' : 'O encaminhamento não saiu. Confira a conexão do WhatsApp.']);

    case 'groups_on':
    case 'groups_off':
      if (!$supervisor) $out(['ok' => false, 'error' => 'Só o administrador ou quem configura o chatbot pode ligar os grupos.'], 403);
      whatsapp_att_groups_set($pdo, $cid, $action === 'groups_on');
      $n = 0;
      if ($action === 'groups_on') { try { $n = whatsapp_att_groups_sync($pdo, $cid); } catch (Throwable $e) {} }
      $out(['ok' => true, 'groups' => $n]);

    case 'groups_sync':
      $out(['ok' => true, 'groups' => whatsapp_att_groups_sync($pdo, $cid)]);

    case 'sched_save':
      $id = whatsapp_sched_save($pdo, $cid, $loadChat(), $uid, $supervisor, (int)($_POST['sched_id'] ?? 0), (string)($_POST['date'] ?? ''), (string)($_POST['time'] ?? ''), (string)($_POST['text'] ?? ''));
      $out(['ok' => true, 'sched_id' => $id]);

    case 'sched_cancel':
      whatsapp_sched_cancel($pdo, $cid, $loadChat(), $uid, $supervisor, (int)($_POST['sched_id'] ?? 0));
      $out(['ok' => true]);

    case 'new':
      $tpl = json_decode((string)($_POST['tpl'] ?? ''), true);
      $id = whatsapp_att_new_chat($pdo, $cid, $uid, (string)($_POST['phone'] ?? ''), (string)($_POST['text'] ?? ''), is_array($tpl) && !empty($tpl['name']) ? $tpl : null);
      $out(['ok' => true, 'id' => $id]);

    case 'template':
      // API Oficial: modelo aprovado (fora da janela de 24 h ou para retomar a conversa).
      $tpl = json_decode((string)($_POST['tpl'] ?? ''), true);
      whatsapp_att_send_template($pdo, $cid, $loadChat(), $uid, $supervisor, is_array($tpl) ? $tpl : []);
      $out(['ok' => true, 'sent' => true]);
  }
  $out(['ok' => false, 'error' => 'Ação inválida.'], 400);
} catch (Throwable $e) {
  $out(['ok' => false, 'error' => $e->getMessage()], 422);
}
