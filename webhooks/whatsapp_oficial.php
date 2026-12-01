<?php
declare(strict_types=1);

/**
 * Webhook da API Oficial do WhatsApp (Meta / WhatsApp Cloud API).
 * Endereço para colocar no app da Meta (WhatsApp > Configuração > Webhook), campo "messages":
 *   https://<endereço do sistema>/webhooks/whatsapp_oficial.php
 *
 * GET  — verificação da Meta: devolve hub.challenge quando o hub.verify_token é de alguma empresa.
 * POST — mensagens recebidas e situação (✓✓) das enviadas. Só aceita aviso assinado
 *        (X-Hub-Signature-256) com o "app secret" da empresa dona do número (phone_number_id).
 *        Responde 200 na hora e trata em seguida, com o mesmo robô/Atendimento do QR Code.
 */

require_once __DIR__ . '/../config/pdo.php';
require_once __DIR__ . '/../config/helpers.php';
require_once __DIR__ . '/../config/whatsapp_chatbot.php';
require_once __DIR__ . '/../config/whatsapp_oficial.php';
// Mesmo horário das telas (Brasília) nas datas das conversas e da janela de 24 h.
app_apply_company_timezone($pdo, 'America/Sao_Paulo');

$method = (string)($_SERVER['REQUEST_METHOD'] ?? '');

if ($method === 'GET') {
  // O PHP troca o ponto por sublinhado: hub.verify_token -> hub_verify_token.
  $token = (string)($_GET['hub_verify_token'] ?? '');
  if (($_GET['hub_mode'] ?? '') === 'subscribe' && $token !== '' && whatsapp_oficial_table_ready($pdo)) {
    $st = $pdo->prepare('SELECT COUNT(*) FROM whatsapp_oficial WHERE verify_token = ?');
    $st->execute([$token]);
    if ((int)$st->fetchColumn() > 0) {
      header('Content-Type: text/plain; charset=UTF-8');
      echo preg_replace('/[^0-9A-Za-z_.\-]/', '', (string)($_GET['hub_challenge'] ?? ''));
      exit;
    }
  }
  http_response_code(403);
  exit('forbidden');
}

header('Content-Type: application/json; charset=UTF-8');
if ($method !== 'POST') {
  http_response_code(405);
  exit('{"ok":false}');
}

$raw = (string)file_get_contents('php://input');
$signature = (string)($_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '');
$payload = json_decode($raw, true);
if (!is_array($payload) || ($payload['object'] ?? '') !== 'whatsapp_business_account' || !whatsapp_oficial_table_ready($pdo)) {
  exit('{"ok":true,"ignored":true}');
}

// Separa os avisos por empresa (pelo phone_number_id) e confere a assinatura com o app secret de cada uma.
$byCompany = [];
$ofByCompany = [];
$cfgs = [];
$badSignature = false;
foreach ((array)($payload['entry'] ?? []) as $entry) {
  foreach ((array)($entry['changes'] ?? []) as $change) {
    if (($change['field'] ?? 'messages') !== 'messages') continue;
    $value = is_array($change['value'] ?? null) ? $change['value'] : [];
    $pnid = preg_replace('/\D+/', '', (string)($value['metadata']['phone_number_id'] ?? '')) ?? '';
    if ($pnid === '') continue;
    if (!array_key_exists($pnid, $cfgs)) {
      $cfgs[$pnid] = null;
      $st = $pdo->prepare('SELECT company_id FROM whatsapp_oficial WHERE phone_number_id = ? AND active = 1 LIMIT 1');
      $st->execute([$pnid]);
      $cid = (int)$st->fetchColumn();
      if ($cid > 0) {
        try { $cfgs[$pnid] = wa_of_cfg($pdo, $cid); } catch (Throwable $e) { error_log('[whatsapp_oficial] ' . $e->getMessage()); }
      }
    }
    $of = $cfgs[$pnid];
    if (!$of) continue; // número que não é de nenhuma empresa do sistema
    if (!wa_of_signature_ok($raw, $signature, (string)$of['app_secret'])) { $badSignature = true; continue; }
    $cid = (int)$of['company_id'];
    $ofByCompany[$cid] = $of;
    $sid = whatsapp_service_company_id(whatsapp_load_config($pdo, $cid, false, true), $cid);
    foreach (wa_of_events($sid, $value) as $ev) $byCompany[$cid][] = $ev;
    if (!isset($byCompany[$cid])) $byCompany[$cid] = [];
  }
}

if (!$byCompany) {
  // App secret errado na tela: 403 aparece como falha no painel da Meta. Número desconhecido: 200 e nada é feito.
  http_response_code($badSignature ? 403 : 200);
  exit($badSignature ? '{"ok":false,"message":"assinatura inválida"}' : '{"ok":true,"ignored":true}');
}

// Libera a Meta imediatamente; o atendimento (boletos em PDF etc.) segue em segundo plano.
echo '{"ok":true}';
ignore_user_abort(true);
if (function_exists('fastcgi_finish_request')) {
  fastcgi_finish_request();
} else {
  @ob_end_flush();
  @flush();
}
@set_time_limit(180);

foreach ($byCompany as $cid => $events) {
  try {
    $pdo->prepare('UPDATE whatsapp_oficial SET last_webhook_at = ? WHERE company_id = ?')->execute([date('Y-m-d H:i:s'), $cid]);
  } catch (Throwable $e) {}
  foreach ($events as $ev) {
    try {
      if ($ev['event'] === 'message') {
        // Abre (ou renova) a janela de 24 h deste número antes de o robô responder.
        $at = !empty($ev['timestamp']) ? date('Y-m-d H:i:s', (int)$ev['timestamp']) : null;
        wa_of_window_touch($pdo, (int)$cid, (string)$ev['from'], $at);
        $r = whatsapp_bot_handle($pdo, $ev);
        // Respondida pelo robô: marca como lida (✓✓ azul para o cliente). Na fila ou com atendente,
        // fica como entregue até alguém responder.
        if (!in_array($r, ['repetida', 'empresa não encontrada', 'módulo não liberado', 'tabelas ausentes', 'na fila', 'em atendimento humano'], true)) {
          try {
            $of = $ofByCompany[$cid];
            wa_of_graph($of, 'POST', '/' . rawurlencode((string)$of['phone_number_id']) . '/messages',
              ['messaging_product' => 'whatsapp', 'status' => 'read', 'message_id' => (string)$ev['message_id']], null, 10);
          } catch (Throwable $e) {}
        }
      } elseif ((int)$ev['status'] === -1) {
        wa_of_mark_failed($pdo, (int)$cid, (string)$ev['message_id'], (string)$ev['error']);
      } else {
        whatsapp_bot_status_update($pdo, $ev);
      }
    } catch (Throwable $e) {
      error_log('[whatsapp_oficial] ' . $e->getMessage());
    }
  }
}
