<?php
declare(strict_types=1);
/**
 * Lista de Compras em PDF: imprimir, enviar por e-mail ou WhatsApp.
 * Com ?fornecedor= (fornecedor da cotação da lista) = "Solicitação de cotação" com o nome dele;
 * sem fornecedor = "Lista de compras" (para levar às compras ou mandar a quem for cotar).
 * Só leitura: não altera a lista, a cotação, estoque, financeiro ou fiscal.
 */
require __DIR__ . '/_bootstrap.php';
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
require_once __DIR__ . '/../config/compras_lista_documento.php';
if (function_exists('multi_company_feature_enabled') && multi_company_feature_enabled($pdo, (int)COMPANY_ID)) {
    $companyId = function_exists('multi_company_operational_company_id')
        ? (int)multi_company_operational_company_id($pdo, 'stock_read') : (int)COMPANY_ID;
    if ($companyId !== (int)COMPANY_ID && function_exists('multi_company_context_permission_allowed')
        && !multi_company_context_permission_allowed($pdo, 'produtos')) {
        http_response_code(403); exit('Sem permissão para a empresa selecionada.');
    }
} else $companyId = (int)COMPANY_ID;
$userId = function_exists('auth_user_id') ? (int)(auth_user_id() ?? 0) : (int)($_SESSION['user_id'] ?? 0);
if ($userId <= 0) { http_response_code(403); exit('Sessão inválida.'); }
function cle_h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }

$listaId = filter_var($_GET['lista'] ?? $_POST['lista'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
$canal = (string)($_GET['canal'] ?? $_POST['canal'] ?? '');
if (!in_array($canal, ['email', 'whatsapp', 'pdf'], true)) { http_response_code(400); exit('Canal inválido.'); }
$fornecedor = trim((string)($_GET['fornecedor'] ?? $_POST['fornecedor'] ?? ''));
if (mb_strlen($fornecedor) > 150) { http_response_code(400); exit('Fornecedor inválido.'); }
$voltar = (string)($_GET['voltar'] ?? $_POST['voltar'] ?? '');
if (!in_array($voltar, ['listas', 'lista', 'fornecedores'], true)) $voltar = $fornecedor !== '' ? 'fornecedores' : 'lista';

try { $data = compras_lista_doc_load($pdo, $companyId, (int)$listaId); }
catch (Throwable $e) { http_response_code(404); exit('Lista de compras não encontrada nesta empresa.'); }

// O fornecedor precisa ser um dos fornecedores da cotação desta lista (nunca um nome livre vindo da tela).
if ($fornecedor !== '') {
    $ok = false;
    foreach ([
        'SELECT 1 FROM compras_cotacao_fornecedores f JOIN compras_cotacoes c ON c.id=f.cotacao_id AND c.company_id=f.company_id WHERE f.company_id=? AND c.lista_id=? AND f.nome=? LIMIT 1',
        'SELECT 1 FROM compras_cotacao_ofertas o JOIN compras_cotacoes c ON c.id=o.cotacao_id AND c.company_id=o.company_id WHERE o.company_id=? AND c.lista_id=? AND o.fornecedor_nome=? LIMIT 1',
    ] as $sql) {
        try { $s = $pdo->prepare($sql); $s->execute([$companyId, $listaId, $fornecedor]); if ($s->fetchColumn()) { $ok = true; break; } } catch (Throwable $e) {}
    }
    if (!$ok) { http_response_code(404); exit('Fornecedor não está na cotação desta lista.'); }
}

if ($canal === 'pdf') {
    try {
        $doc = compras_lista_doc_pdf($data, $fornecedor);
        header('Content-Type: application/pdf');
        header('Content-Disposition: ' . (($_GET['baixar'] ?? '') === '1' ? 'attachment' : 'inline') . '; filename="' . $doc['filename'] . '"');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');
        echo $doc['content'];
        exit;
    } catch (Throwable $e) {
        error_log('[compras_lista_pdf] ' . $e->getMessage());
        http_response_code(500); exit('Não foi possível gerar o PDF.');
    }
}

require_once __DIR__ . '/../config/email_service.php';
require_once __DIR__ . '/../config/whatsapp_service.php';
if (empty($_SESSION['compras_lista_envio_csrf'])) $_SESSION['compras_lista_envio_csrf'] = bin2hex(random_bytes(24));
$csrf = (string)$_SESSION['compras_lista_envio_csrf'];
$cot = $fornecedor !== '';
$lista = $data['lista'];
$nItens = count($data['itens']);
$contato = $cot ? compras_lista_doc_supplier($pdo, $companyId, $fornecedor) : ['email' => '', 'whatsapp' => ''];
$back = $voltar === 'listas' ? 'compras_listas.php'
    : 'compras_lista_editar.php?id=' . (int)$listaId . ($voltar === 'fornecedores' ? '#suppliers' : '');

$defaultSubject = $cot
    ? 'Solicitação de cotação — ' . $data['empresa'] . ' — Lista nº ' . (int)$lista['id']
    : 'Lista de compras nº ' . (int)$lista['id'] . ' — ' . $data['empresa'];
$defaultText = $cot
    ? "Olá, {$fornecedor}!\n\nSegue em anexo a nossa lista de produtos para cotação ({$nItens} itens).\nPor favor, informe o preço unitário de cada item, o prazo de entrega, a condição de pagamento e a validade da proposta.\n\nObrigado,\n{$data['empresa']}"
    : "Olá!\n\nSegue em anexo a lista de compras nº " . (int)$lista['id'] . " ({$nItens} itens).\n\n{$data['empresa']}";

$subjectText = $defaultSubject;
$bodyText = $defaultText;
$recipient = $canal === 'email' ? $contato['email'] : $contato['whatsapp'];
$msg = ''; $success = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $subjectText = trim((string)($_POST['assunto'] ?? $subjectText));
    $bodyText = trim((string)($_POST['mensagem'] ?? $bodyText));
    $recipient = trim((string)($_POST['destino'] ?? ''));
    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
        $msg = 'Sessão de envio expirada. Atualize a página.';
    } else {
        try {
            if ($bodyText === '' || mb_strlen($bodyText) > 12000) throw new RuntimeException('Informe uma mensagem de até 12.000 caracteres.');
            if (!$data['itens']) throw new RuntimeException('A lista não tem produtos.');
            if ($canal === 'email') {
                if (!filter_var($recipient, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Informe um e-mail válido.');
                if ($subjectText === '' || mb_strlen($subjectText) > 255) throw new RuntimeException('Informe um assunto de até 255 caracteres.');
                $doc = compras_lista_doc_pdf($data, $fornecedor);
                $r = email_send_for_user($pdo, $companyId, $userId, [['email' => $recipient, 'name' => $cot ? $fornecedor : $recipient]],
                    $subjectText, nl2br(cle_h($bodyText)), [$doc], $cot ? 'compra_cotacao' : 'compra_lista', (int)$listaId);
                $success = !empty($r['ok']);
                $msg = $success ? 'E-mail enviado com a lista em PDF anexa.' : ('Falha no e-mail: ' . (string)($r['error'] ?? 'Confira sua configuração SMTP.'));
            } else {
                $phone = whatsapp_digits($recipient);
                if (strlen($phone) < 10 || strlen($phone) > 13) throw new RuntimeException('Informe um telefone válido com DDD.');
                if ((string)($_POST['modo'] ?? 'api') === 'web') {
                    // WhatsApp Web não leva anexo: a lista vai escrita na mensagem.
                    $text = $bodyText . "\n\n" . compras_lista_doc_texto($data, $fornecedor);
                    header('Location: https://wa.me/' . rawurlencode(whatsapp_normalize_phone($phone)) . '?text=' . rawurlencode(mb_substr($text, 0, 6000)));
                    exit;
                }
                $cfg = whatsapp_load_config($pdo, $companyId);
                $cfg['enabled'] = true;
                $doc = compras_lista_doc_pdf($data, $fornecedor);
                $r = whatsapp_send_document($pdo, $companyId, $phone, $bodyText, $doc['filename'], $doc['mimetype'], $doc['content'],
                    $cot ? 'compras_cotacao_documento' : 'compras_lista_documento', null, $cfg);
                $success = !empty($r['ok']);
                $msg = $success ? 'Lista em PDF enviada pelo WhatsApp.' : ('Falha no WhatsApp: ' . (string)($r['error'] ?? 'Confira a conexão do WhatsApp.'));
            }
        } catch (Throwable $e) {
            error_log('[compras_lista_enviar] ' . $e->getMessage());
            $msg = $e instanceof RuntimeException ? $e->getMessage() : 'Falha no envio; consulte o log PHP.';
        }
    }
}
$pdfUrl = 'compras_lista_enviar.php?lista=' . (int)$listaId . '&canal=pdf' . ($cot ? '&fornecedor=' . rawurlencode($fornecedor) : '');
require __DIR__ . '/_chrome.php';
require_once __DIR__ . '/_compras_ui.php';
compras_ui_topbar($cot ? 'Enviar cotação ao fornecedor' : 'Enviar Lista de Compras', 'produtos');
?>
<style>.cpe-wrap{width:min(680px,calc(100% - 32px));margin:20px auto;font-family:inherit;color:#19365a;font-size:13px}.cpe-card{background:#fff;border:1px solid #d8e3f1;border-radius:10px;padding:22px}.cpe-label{display:block;margin:14px 0 5px;font-weight:600}.cpe-input{padding:10px;border:1px solid #bfcfe3;border-radius:6px;width:100%;box-sizing:border-box}.cpe-btn{display:inline-block;background:#1758b6;border:0;color:#fff;border-radius:6px;padding:10px 15px;margin-top:16px;cursor:pointer;font:inherit}.cpe-alert{background:#eff5fc;border:1px solid #c1d7ef;padding:12px;border-radius:6px;margin-top:12px}.cpe-alert.cpe-ok{background:#ecfdf3;border-color:#a7e3bf}.cpe-choices{display:flex;gap:14px;margin-top:8px;flex-wrap:wrap}.cpe-hint{color:#64748b;font-size:12px;margin:4px 0 0}</style>
<main class="cpe-wrap cmp"><div class="cpe-card">
<h1><?= $cot ? 'Enviar cotação' : 'Enviar Lista de Compras' ?> — Lista nº <?= (int)$listaId ?></h1>
<p><?php if ($cot): ?><b>Fornecedor:</b> <?= cle_h($fornecedor) ?> · <?php endif; ?><b>Lista:</b> <?= cle_h($lista['nome']) ?> · <b><?= $nItens ?></b> itens
 · <a href="<?= cle_h($pdfUrl) ?>" target="_blank" rel="noopener">Ver o PDF</a></p>
<p class="cpe-hint"><?= $cot ? 'O PDF sai com o nome do fornecedor e as colunas de preço em branco para ele preencher.' : 'O PDF sai sem fornecedor, com uma caixinha em cada item para marcar o que já foi comprado.' ?></p>
<?php if ($msg !== ''): ?><div class="cpe-alert<?= $success ? ' cpe-ok' : '' ?>" role="status"><?= cle_h($msg) ?></div><?php endif; ?>
<form method="post">
<input type="hidden" name="lista" value="<?= (int)$listaId ?>"><input type="hidden" name="canal" value="<?= cle_h($canal) ?>">
<input type="hidden" name="fornecedor" value="<?= cle_h($fornecedor) ?>"><input type="hidden" name="voltar" value="<?= cle_h($voltar) ?>">
<input type="hidden" name="csrf" value="<?= cle_h($csrf) ?>">
<label class="cpe-label" for="cpe-to"><?= $canal === 'email' ? 'E-mail' . ($cot ? ' do fornecedor' : ' de destino') : 'WhatsApp' . ($cot ? ' do fornecedor' : ' de destino') . ' (DDD + número)' ?></label>
<input class="cpe-input" id="cpe-to" name="destino" value="<?= cle_h($recipient) ?>" <?= $canal === 'email' ? 'type="email"' : 'type="tel"' ?> required autocomplete="off" autofocus>
<?php if ($cot && $recipient !== '' && $_SERVER['REQUEST_METHOD'] !== 'POST'): ?><p class="cpe-hint">Preenchido pelo cadastro do fornecedor em Pessoas.</p><?php endif; ?>
<?php if ($canal === 'email'): ?><label class="cpe-label" for="cpe-subject">Assunto</label><input class="cpe-input" id="cpe-subject" name="assunto" maxlength="255" required value="<?= cle_h($subjectText) ?>"><?php endif; ?>
<label class="cpe-label" for="cpe-message">Mensagem (pode editar antes de enviar)</label>
<textarea class="cpe-input" id="cpe-message" name="mensagem" rows="8" maxlength="12000" required><?= cle_h($bodyText) ?></textarea>
<?php if ($canal === 'whatsapp'): ?><label class="cpe-label">Forma de envio</label><div class="cpe-choices"><label><input type="radio" name="modo" value="api" checked> Enviar o PDF pelo WhatsApp conectado</label><label><input type="radio" name="modo" value="web"> Abrir o WhatsApp Web (lista escrita na mensagem, sem PDF)</label></div><?php endif; ?>
<button class="cpe-btn" type="submit">Confirmar envio</button> <a style="margin-left:15px;color:#1758b6" href="<?= cle_h($back) ?>">Voltar</a>
</form>
<p style="margin-top:18px;color:#64748b">O e-mail usa a configuração de e-mail do usuário; o WhatsApp usa a conexão da empresa. Enviar não altera a lista, a cotação, o estoque, o financeiro nem o fiscal.</p>
</div></main>
<?php admin_footer(); ?>
