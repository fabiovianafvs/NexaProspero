<?php
declare(strict_types=1);
/** Recursos adicionais da O.S. por empresa; estrutura aplicada por migration controlada. */
if (!function_exists('os_extra_options')) {
function os_extra_options(PDO $pdo, int $companyId): array {
    $defaults = [
        'auto_fill_contact'=>1, 'require_contact_name'=>0,
        'require_contact_phone'=>0,
        // Cliente obrigatório na O.S. (migração 20261201_os_cliente_obrigatorio_v1; sem ela = 0).
        'require_customer'=>0,
    ];
    try {
        $q=$pdo->prepare('SELECT auto_fill_contact,require_contact_name,require_contact_phone FROM os_settings WHERE company_id=? LIMIT 1');
        $q->execute([$companyId]);$r=$q->fetch(PDO::FETCH_ASSOC);
        if ($r) foreach(['auto_fill_contact','require_contact_name','require_contact_phone'] as $key) $defaults[$key]=(int)$r[$key];
    } catch (PDOException $e) {
        // Instalações ainda sem migration: comportamento anterior sem habilitar novos controles.
        error_log('[OS_EXTRA_OPTIONS] Migration ainda não aplicada: '.$e->getCode());
    }
    if (os_extra_has_require_customer($pdo)) {
        try {
            $q=$pdo->prepare('SELECT require_customer FROM os_settings WHERE company_id=? LIMIT 1');
            $q->execute([$companyId]);$v=$q->fetchColumn();
            if ($v!==false) $defaults['require_customer']=(int)$v;
        } catch (PDOException $e) {}
    }
    return $defaults;
}
}

if (!function_exists('os_extra_has_require_customer')) {
/** A coluna os_settings.require_customer (Cliente obrigatório) já existe? */
function os_extra_has_require_customer(PDO $pdo): bool {
    static $ok = null;
    if ($ok !== null) return $ok;
    try {
        $st=$pdo->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='os_settings' AND column_name='require_customer'");
        return $ok = ((int)$st->fetchColumn() > 0);
    } catch (Throwable $e) {
        return $ok = false;
    }
}
}
