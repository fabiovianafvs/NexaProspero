<?php
declare(strict_types=1);

// Foto do usuário (Chat interno, Painel Ao Vivo). GET ?id= mostra a foto (só para usuários logados da
// mesma empresa; 404 = sem foto). POST action=save (arquivo "foto") / action=delete grava ou remove:
// a própria foto qualquer um; a de outro usuário só o administrador da empresa ou quem tem "Usuários".
require __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../config/user_photo.php';

$cid = (int)COMPANY_ID;
$uid = (int)(auth_user_id() ?? 0);
$isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';

if (!$isPost) {
  if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
  $id = max(0, (int)($_GET['id'] ?? 0));
  $path = '';
  try { $path = $uid > 0 && $id > 0 ? user_photo_file($cid, $id) : ''; } catch (Throwable $e) { $path = ''; }
  if ($path === '' || !is_file($path)) {
    http_response_code(404);
    header('Cache-Control: private, max-age=300');
    exit;
  }
  header('Content-Type: image/jpeg');
  header('X-Content-Type-Options: nosniff');
  header('Cache-Control: private, max-age=' . (!empty($_GET['v']) ? '2592000' : '300'));
  header('Content-Length: ' . (string)filesize($path));
  readfile($path);
  exit;
}

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
$out = static function (array $data, int $code = 200): void {
  http_response_code($code);
  echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  exit;
};
if ($uid <= 0) $out(['ok' => false, 'error' => 'Sessão expirada. Entre novamente.'], 401);
if (!$_POST && !$_FILES && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) $out(['ok' => false, 'error' => 'Foto maior que o permitido pelo servidor.'], 413);
$token = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? $_POST['csrf'] ?? '');
$expected = (string)($_SESSION['nexa_user_photo_csrf'] ?? '');
if ($expected === '' || !hash_equals($expected, $token)) $out(['ok' => false, 'error' => 'Sessão expirada. Atualize a página.'], 403);
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();

$target = (int)($_POST['user_id'] ?? 0);
if ($target <= 0) $target = $uid;
if ($target !== $uid) {
  if (!access_is_company_master() && !access_has_permission($pdo, $cid, 'usuarios')) $out(['ok' => false, 'error' => 'Só o administrador pode trocar a foto de outro usuário.'], 403);
  $sql = function_exists('access_company_users_sql') ? access_company_users_sql($pdo, 'u') : '(u.company_id = ?)';
  $params = function_exists('access_company_users_params') ? access_company_users_params($pdo, $cid) : [$cid];
  $st = $pdo->prepare('SELECT COUNT(*) FROM users u WHERE u.id = ? AND ' . $sql);
  $st->execute(array_merge([$target], $params));
  if ((int)$st->fetchColumn() === 0) $out(['ok' => false, 'error' => 'Usuário não encontrado.'], 404);
}

try {
  $action = (string)($_POST['action'] ?? '');
  if ($action === 'save') {
    user_photo_save($cid, $target, (array)($_FILES['foto'] ?? []));
    $v = user_photo_versions($cid)[$target] ?? time();
    $out(['ok' => true, 'url' => 'usuario_foto.php?id=' . $target . '&v=' . $v, 'version' => $v]);
  }
  if ($action === 'delete') {
    user_photo_delete($cid, $target);
    $out(['ok' => true]);
  }
  $out(['ok' => false, 'error' => 'Ação inválida.'], 400);
} catch (Throwable $e) {
  $out(['ok' => false, 'error' => $e instanceof RuntimeException ? $e->getMessage() : 'Não foi possível gravar a foto.'], 422);
}
