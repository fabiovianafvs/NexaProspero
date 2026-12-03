<?php
declare(strict_types=1);

/**
 * Foto do usuário do Nexa (Chat interno, Painel Ao Vivo do WhatsApp).
 * Sem migração: a foto é um arquivo por usuário, fora da pasta pública, em
 * /var/www/nexa_private/usuarios/<pasta do app>/<empresa>/<usuário>.jpg (ou env NEXA_USER_PHOTO_DIR).
 * Enviada pelo próprio usuário (botão "Minha foto" no Chat interno) ou pelo administrador
 * no cadastro do usuário; servida por admin/usuario_foto.php só para usuários logados da mesma empresa.
 */

if (!defined('USER_PHOTO_MAX_BYTES')) define('USER_PHOTO_MAX_BYTES', 8 * 1024 * 1024);

if (!function_exists('user_photo_root')) {
  function user_photo_root(): string {
    $app = realpath(dirname(__DIR__)) ?: dirname(__DIR__);
    $base = trim((string)(getenv('NEXA_USER_PHOTO_DIR') ?: ''));
    if ($base === '') $base = dirname($app) . '/nexa_private/usuarios/' . basename($app);
    if ($base[0] !== '/') throw new RuntimeException('A pasta das fotos dos usuários precisa ser um caminho absoluto.');
    if (!is_dir($base) && !@mkdir($base, 0700, true)) throw new RuntimeException('Não foi possível criar a pasta das fotos dos usuários (' . $base . ').');
    $root = realpath($base);
    if ($root === false || !is_writable($root)) throw new RuntimeException('A pasta das fotos dos usuários está sem permissão de gravação (' . $base . ').');
    if ($root === $app || str_starts_with($root, $app . '/')) throw new RuntimeException('A pasta das fotos dos usuários não pode ficar dentro da pasta pública.');
    return $root;
  }
}

if (!function_exists('user_photo_file')) {
  function user_photo_file(int $companyId, int $userId): string {
    return user_photo_root() . '/' . max(0, $companyId) . '/' . max(0, $userId) . '.jpg';
  }
}

if (!function_exists('user_photo_versions')) {
  /** [usuário => versão] dos usuários da empresa que têm foto (a versão muda quando a foto é trocada). */
  function user_photo_versions(int $companyId): array {
    try {
      $dir = user_photo_root() . '/' . max(0, $companyId);
    } catch (Throwable $e) {
      return [];
    }
    $out = [];
    foreach (glob($dir . '/*.jpg') ?: [] as $f) {
      $id = (int)basename($f, '.jpg');
      if ($id > 0) $out[$id] = (int)@filemtime($f);
    }
    return $out;
  }
}

if (!function_exists('user_photo_save')) {
  /** Grava a foto enviada ($_FILES[...]) já recortada em quadrado 256×256 (JPEG). */
  function user_photo_save(int $companyId, int $userId, array $file): void {
    if ($companyId <= 0 || $userId <= 0) throw new RuntimeException('Usuário inválido.');
    $err = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err === UPLOAD_ERR_NO_FILE) throw new RuntimeException('Escolha a foto.');
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) throw new RuntimeException('Foto muito grande (até 8 MB).');
    if ($err !== UPLOAD_ERR_OK || (!is_uploaded_file((string)($file['tmp_name'] ?? '')) && empty($GLOBALS['NEXA_USER_PHOTO_TEST']))) throw new RuntimeException('Não foi possível receber a foto. Tente de novo.');
    $tmp = (string)$file['tmp_name'];
    $size = (int)@filesize($tmp);
    if ($size <= 0 || $size > USER_PHOTO_MAX_BYTES) throw new RuntimeException('Foto muito grande (até 8 MB).');
    $bytes = (string)@file_get_contents($tmp);
    $info = @getimagesizefromstring($bytes);
    $mime = (string)($info['mime'] ?? '');
    if (!$info || !in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) throw new RuntimeException('Envie uma foto JPG, PNG, WEBP ou GIF.');
    $out = $bytes;
    if (function_exists('imagecreatefromstring') && function_exists('imagejpeg')) {
      $src = @imagecreatefromstring($bytes);
      if ($src === false) throw new RuntimeException('Não foi possível ler a foto. Tente outra imagem.');
      $w = imagesx($src);
      $h = imagesy($src);
      $side = min($w, $h);
      $dst = imagecreatetruecolor(256, 256);
      imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
      imagecopyresampled($dst, $src, 0, 0, (int)(($w - $side) / 2), (int)(($h - $side) / 2), 256, 256, $side, $side);
      ob_start();
      imagejpeg($dst, null, 86);
      $out = (string)ob_get_clean();
      imagedestroy($src);
      imagedestroy($dst);
    } elseif ($mime !== 'image/jpeg') {
      throw new RuntimeException('Envie a foto em JPG (o servidor não converte outros formatos).');
    }
    $path = user_photo_file($companyId, $userId);
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0700, true)) throw new RuntimeException('Não foi possível gravar a foto.');
    $tmpOut = $path . '.tmp' . bin2hex(random_bytes(4));
    if (@file_put_contents($tmpOut, $out) === false || !@rename($tmpOut, $path)) {
      @unlink($tmpOut);
      throw new RuntimeException('Não foi possível gravar a foto.');
    }
  }
}

if (!function_exists('user_photo_delete')) {
  function user_photo_delete(int $companyId, int $userId): void {
    $path = user_photo_file($companyId, $userId);
    if (is_file($path)) @unlink($path);
  }
}

if (!function_exists('user_photo_csrf')) {
  function user_photo_csrf(): string {
    if (session_status() === PHP_SESSION_ACTIVE && empty($_SESSION['nexa_user_photo_csrf'])) $_SESSION['nexa_user_photo_csrf'] = bin2hex(random_bytes(20));
    return (string)($_SESSION['nexa_user_photo_csrf'] ?? '');
  }
}
