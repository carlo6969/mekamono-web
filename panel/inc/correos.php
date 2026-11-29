<?php
/* Correos al cliente desde el panel. El envío y las plantillas viven en pagos/inc/correo.php
 * (las credenciales SMTP se capturan en pagos/configurar.php; aquí no se guarda ninguna). */
declare(strict_types=1);
require_once __DIR__ . '/db.php';

/* Arma el pedido con los datos guardados y manda el correo.
 * Devuelve true si salió, false si falló o no hay correo, null si no aplica (ya se había mandado).
 * $forzar: manda aunque ya se haya mandado antes (reenvío o nueva guía). Nunca rompe el flujo. */
function mk_correo_venta(int $vid, string $tipo, bool $forzar = false): ?bool {
    try {
        $v = row('SELECT v.*, c.email cemail FROM ventas v LEFT JOIN clientes c ON c.id=v.cliente_id WHERE v.id=?', [$vid]);
        if (!$v) return false;
        $hechos = array_filter(explode(',', (string) ($v['correos'] ?? '')));
        if (!$forzar && in_array($tipo, $hechos, true)) return null;
        $email = (string) ($v['email'] ?: $v['cemail']);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return false;
        $lib = dirname(__DIR__, 2) . '/pagos/inc/correo.php';
        if (!is_file($lib)) return false;
        require_once $lib;
        if (!function_exists('mkp_correo_pedido')) return false;

        $items = []; $envio = null; $sub = 0.0;
        foreach (rows('SELECT * FROM venta_items WHERE venta_id=? ORDER BY id', [$vid]) as $it) {
            $d = (string) $it['descripcion'];
            if (!$it['variante_id'] && preg_match('/^Envío(?: · (.*))?$/u', $d, $m)) { $envio = ['desc' => $m[1] ?? 'Paquetería', 'precio' => (float) $it['precio'] * (int) $it['cantidad']]; continue; }
            [$n, $opts] = array_pad(explode(' · ', $d, 2), 2, '');
            $items[] = ['n' => $n, 'opts' => $opts, 'qty' => (int) $it['cantidad'], 'precio' => (float) $it['precio'],
                'eng' => $it['grabado'] ? array_map('trim', explode('|', (string) $it['grabado'])) : []];
            $sub += (float) $it['precio'] * (int) $it['cantidad'];
        }
        $dir = preg_match('/^Dirección: (.+)$/mu', (string) $v['notas'], $m) ? trim($m[1]) : '';
        $ok = (bool) mkp_correo_pedido($tipo, [
            'folio' => $v['folio'], 'nombre' => (string) $v['nombre'], 'email' => $email, 'items' => $items,
            'subtotal' => round($sub - (float) $v['descuento'], 2), 'envio' => $envio, 'total' => (float) $v['total'],
            'entrega' => $v['envio'] === 'envio' ? 'envio' : 'tienda', 'direccion' => $dir,
            'paqueteria' => (string) ($v['paqueteria'] ?? ''), 'guia' => (string) ($v['guia'] ?? ''),
        ]);
        if ($ok && !in_array($tipo, $hechos, true)) q('UPDATE ventas SET correos=? WHERE id=?', [implode(',', [...$hechos, $tipo]), $vid]);
        return $ok;
    } catch (Throwable $e) {
        error_log('[mekamono-panel] correo ' . $tipo . ' ' . $vid . ': ' . $e->getMessage());
        return false;
    }
}
