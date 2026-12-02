<?php
declare(strict_types=1);

// Rotinas e Tarefas: entrega as fotos das tarefas (arquivos fora da pasta pública).
// Só para quem pode ver a tarefa da foto.
require __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../config/tarefas_module.php';

$cid = (int)COMPANY_ID;
$ok = access_is_company_master() || access_has_permission($pdo, $cid, 'tarefas') || access_has_permission($pdo, $cid, 'tarefas_equipe');
if (!$ok || !tf_ready($pdo)) { http_response_code(403); exit('Sem permissão.'); }
$rel = (string)($_GET['f'] ?? '');
$st = $pdo->prepare("SELECT tarefa_id FROM rt_tarefa_eventos WHERE company_id = ? AND arquivo = ? AND tipo = 'FOTO' LIMIT 1");
$st->execute([$cid, $rel]);
$taskId = (int)$st->fetchColumn();
$t = $taskId ? tf_get($pdo, $cid, $taskId) : null;
$uid = tf_user_id();
if (!$t || !tf_can($t, $uid, tf_is_gestor($pdo, $cid), tf_my_setores($pdo, $cid, $uid))['view']) { http_response_code(404); exit('Arquivo não encontrado.'); }
$path = null;
try { $path = tf_file_path($cid, $rel); } catch (Throwable $e) { $path = null; }
if (!$path) { http_response_code(404); exit('Arquivo não encontrado.'); }
$ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
header('Content-Type: ' . (['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'][$ext] ?? 'application/octet-stream'));
header('Content-Length: ' . (string)filesize($path));
header('Cache-Control: private, max-age=86400');
header('X-Content-Type-Options: nosniff');
readfile($path);
