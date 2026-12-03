<?php
declare(strict_types=1);

/**
 * Agendador das Campanhas e da régua de Cobranças do WhatsApp (WhatsApp > Campanhas / Cobranças).
 *
 * Roda pelo timer nexa-whatsapp-campanhas (a cada minuto) e termina em seguida:
 *  - campanhas programadas que chegaram na hora: põe a lista conferida na fila de envio;
 *  - campanha automática de aniversário: uma vez por dia, a partir da hora marcada;
 *  - régua de cobrança: uma vez por dia, a partir da hora marcada (config/whatsapp_cobrancas.php);
 *  - traz da fila o resultado de cada envio e encerra as campanhas que terminaram;
 *  - mensagens programadas no Atendimento (config/whatsapp_programadas.php): envia na hora;
 *  - Rotinas e Tarefas (config/tarefas_alertas.php): resumo do dia e aviso de rotina que passou da hora;
 *  - Link de consulta de parcelas (config/portal_parcelas.php): confere no banco os Pix aguardando e dá baixa.
 * O envio em si é feito pelo processo da fila (nexa-whatsapp-outbox), espaçado.
 *
 * Uso manual: php workers/whatsapp_campanhas_worker.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Execução permitida somente por linha de comando.\n");
}

$root = dirname(__DIR__);
require_once $root . '/config/nexa_env.php';
require $root . '/config/pdo.php';
require_once $root . '/config/whatsapp_campanhas.php';
require_once $root . '/config/whatsapp_cobrancas.php';
require_once $root . '/config/whatsapp_programadas.php';
if (is_file($root . '/config/tarefas_alertas.php')) require_once $root . '/config/tarefas_alertas.php';
if (is_file($root . '/config/brain_ia.php')) require_once $root . '/config/brain_ia.php';
if (is_file($root . '/config/portal_parcelas.php')) require_once $root . '/config/portal_parcelas.php';
app_apply_company_timezone($pdo, 'America/Sao_Paulo');

$lock = fopen(sys_get_temp_dir() . '/nexa_whatsapp_campanhas.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) exit(0);

try {
    $items = [];
    // Mensagens programadas no Atendimento (botão 🕒): saem na hora marcada.
    if (whatsapp_sched_ready($pdo)) $items = whatsapp_sched_dispatch($pdo);
    if (wa_camp_ready($pdo)) $items = array_merge($items, wa_camp_dispatch($pdo), wa_cob_dispatch($pdo));
    // Rotinas e Tarefas (V4): resumo do dia e avisos de atraso para o gestor (nunca derruba as campanhas).
    if (function_exists('tf_wa_dispatch')) {
        try { $items = array_merge($items, tf_wa_dispatch($pdo)); }
        catch (Throwable $e) { $items[] = ['tarefas' => 'erro', 'mensagem' => $e->getMessage()]; }
    }
    // Nexa Brain com IA: resumos programados por WhatsApp/e-mail (nunca derruba as campanhas).
    if (function_exists('bia_agendados_dispatch')) {
        try { $items = array_merge($items, bia_agendados_dispatch($pdo)); }
        catch (Throwable $e) { $items[] = ['brain_ia' => 'erro', 'mensagem' => $e->getMessage()]; }
    }
    // Link de consulta de parcelas: Pix pagos com a página fechada também são baixados (nunca derruba o resto).
    if (function_exists('pp_dispatch')) {
        try { $items[] = ['portal_parcelas' => pp_dispatch($pdo)]; }
        catch (Throwable $e) { $items[] = ['portal_parcelas' => 'erro', 'mensagem' => $e->getMessage()]; }
    }
    foreach ($items as $item) {
        echo '[' . date('c') . '] ' . json_encode($item, JSON_UNESCAPED_UNICODE) . "\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, '[' . date('c') . '] ' . $e->getMessage() . "\n");
    exit(1);
}
