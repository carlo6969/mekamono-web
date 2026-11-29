<?php
/*
 * MEKAMONO · Correos al cliente (confirmación de compra y aviso de envío).
 * Envía por SMTP con el buzón de la tienda (p. ej. pedidos@mekamono.com en smtp.hostinger.com:465).
 * Si no hay buzón configurado, usa mail() del servidor (puede caer en spam).
 * Claves en el archivo privado de configuración (se capturan en pagos/configurar.php):
 *   smtp_host, smtp_port, smtp_user, smtp_pass, correo_remitente, correo_nombre, correo_copia
 *
 * Uso desde el panel:
 *   require_once __DIR__ . '/../../pagos/inc/correo.php';
 *   mkp_correo_pedido('confirmado', $pedido);   // al aprobarse el pago con tarjeta
 *   mkp_correo_pedido('recibido',   $pedido);   // pedido por WhatsApp registrado (opcional)
 *   mkp_correo_pedido('enviado',    $pedido);   // al marcarlo como entregado a la paquetería
 * $pedido = ['folio','nombre','email','items'=>[['n','opts','qty','precio','eng'=>[]]],'subtotal',
 *            'envio'=>['desc','precio']|null,'total','entrega'=>'tienda'|'envio','direccion',
 *            'paqueteria','guia']
 */
declare(strict_types=1);
require_once __DIR__ . '/comun.php';

function mkp_correo_h($s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
function mkp_correo_dinero($n): string { return '$' . number_format((float) $n, 2) . ' MXN'; }
function mkp_correo_hdr(string $s): string { return preg_match('/[^\x20-\x7E]/', $s) ? '=?UTF-8?B?' . base64_encode($s) . '?=' : $s; }

/* Envío de bajo nivel. Devuelve true si el servidor de correo lo aceptó. */
function mkp_correo_enviar(string $para, string $asunto, string $html, string $texto = ''): bool {
    $para = trim(strtolower($para));
    if (!filter_var($para, FILTER_VALIDATE_EMAIL)) return false;
    $smtp = mkp_c('smtp_host') && mkp_c('smtp_user') && mkp_c('smtp_pass');
    $de = $smtp ? (string) mkp_c('correo_remitente', mkp_c('smtp_user', '')) : '';
    $host = (string) ($_SERVER['HTTP_HOST'] ?? 'mekamono.com');
    if ($de === '') $de = 'pedidos@' . preg_replace('/^www\./', '', preg_replace('/:\d+$/', '', $host));
    $nombre = (string) mkp_c('correo_nombre', 'MEKAMONO');
    $copia = (string) mkp_c('correo_copia', '');
    $texto = $texto !== '' ? $texto : trim(html_entity_decode(strip_tags(preg_replace('/<(br|\/p|\/tr|\/h\d)[^>]*>/i', "\n", $html)), ENT_QUOTES, 'UTF-8'));
    $b = 'mk' . bin2hex(random_bytes(8));
    $cab = ['Date: ' . date('r'), 'From: ' . mkp_correo_hdr($nombre) . ' <' . $de . '>', 'To: <' . $para . '>', 'Reply-To: ' . (string) mkp_c('correo_responder', $copia !== '' ? $copia : $de),
        'Subject: ' . mkp_correo_hdr($asunto), 'Message-ID: <' . bin2hex(random_bytes(10)) . '@' . substr(strrchr($de, '@'), 1) . '>',
        'MIME-Version: 1.0', 'Content-Type: multipart/alternative; boundary="' . $b . '"'];
    $cuerpo = "--$b\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($texto))
        . "--$b\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($html)) . "--$b--\r\n";
    $dest = [$para]; if ($copia !== '' && filter_var($copia, FILTER_VALIDATE_EMAIL) && strtolower($copia) !== $para) $dest[] = $copia;
    $ok = $smtp
        ? mkp_smtp($de, $dest, implode("\r\n", $cab) . "\r\n\r\n" . $cuerpo)
        : @mail($para, mkp_correo_hdr($asunto), $cuerpo, implode("\r\n", array_filter($cab, fn($h) => !preg_match('/^(To|Subject):/', $h))) . ($copia !== '' ? "\r\nBcc: " . $copia : ''), '-f' . $de);
    mkp_log($ok ? 'correo' : 'correo_error', ['para' => $para, 'asunto' => $asunto]);
    return $ok;
}

/* Cliente SMTP mínimo (SSL directo en 465, o STARTTLS en 587). */
function mkp_smtp(string $de, array $dest, string $msg): bool {
    $host = (string) mkp_c('smtp_host'); $port = (int) mkp_c('smtp_port', 465);
    $s = @stream_socket_client(($port === 465 ? 'ssl://' : 'tcp://') . $host . ':' . $port, $en, $es, 15);
    if (!$s) { mkp_log('smtp_error', ['e' => "$en $es"]); return false; }
    stream_set_timeout($s, 15);
    $lee = function () use ($s): string { $r = ''; while (($l = fgets($s, 1024)) !== false) { $r .= $l; if (isset($l[3]) && $l[3] === ' ') break; } return $r; };
    $cmd = function (string $c, array $esp) use ($s, $lee): bool { if ($c !== '') fwrite($s, $c . "\r\n"); $r = $lee(); if (!in_array((int) substr($r, 0, 3), $esp, true)) { mkp_log('smtp_error', ['cmd' => preg_replace('/^(AUTH|[A-Za-z0-9+\/=]{12,}).*/', '***', $c), 'r' => trim($r)]); return false; } return true; };
    $yo = 'mekamono.com';
    $ok = $cmd('', [220]) && $cmd('EHLO ' . $yo, [250]);
    if ($ok && $port !== 465) $ok = $cmd('STARTTLS', [220]) && stream_socket_enable_crypto($s, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) && $cmd('EHLO ' . $yo, [250]);
    $ok = $ok && $cmd('AUTH LOGIN', [334]) && $cmd(base64_encode((string) mkp_c('smtp_user')), [334]) && $cmd(base64_encode((string) mkp_c('smtp_pass')), [235]) && $cmd('MAIL FROM:<' . $de . '>', [250]);
    foreach ($dest as $d) $ok = $ok && $cmd('RCPT TO:<' . $d . '>', [250, 251]);
    $ok = $ok && $cmd('DATA', [354]) && $cmd(preg_replace('/^\./m', '..', str_replace(["\r\n", "\n"], ["\n", "\r\n"], $msg)) . "\r\n.", [250]);
    @fwrite($s, "QUIT\r\n"); fclose($s);
    return $ok;
}

/* Enlace de rastreo por paquetería (si no se conoce, la página de la paquetería). */
function mkp_rastreo(string $paq, string $guia): string {
    $g = rawurlencode(trim($guia)); $p = strtolower($paq);
    if (str_contains($p, 'fedex')) return 'https://www.fedex.com/fedextrack/?trknbr=' . $g;
    if (str_contains($p, 'dhl')) return 'https://www.dhl.com/mx-es/home/rastreo.html?tracking-id=' . $g;
    if (str_contains($p, 'estafeta')) return 'https://www.estafeta.com';
    if (str_contains($p, 'paquetexpress')) return 'https://www.paquetexpress.com.mx';
    return '';
}

/* Correo con el diseño de la tienda. $tipo: confirmado | recibido | enviado */
function mkp_correo_pedido(string $tipo, array $p): bool {
    $m = mkp_correo_html($tipo, $p);
    return $m ? mkp_correo_enviar((string) ($p['email'] ?? ''), $m[0], $m[1]) : false;
}

/* Devuelve [asunto, html] o null. */
function mkp_correo_html(string $tipo, array $p): ?array {
    $sitio = rtrim((string) mkp_c('sitio_url', 'https://mekamono.com/'), '/') . '/';
    $nom = trim(explode(' ', trim((string) ($p['nombre'] ?? '')))[0] ?? '');
    $folio = (string) ($p['folio'] ?? '');
    $t = [
        'confirmado' => ['¡Gracias por tu compra' . ($nom ? ', ' . $nom : '') . '!', 'Recibimos tu pago y tu pedido ya está en preparación. Te avisaremos por este medio cuando lo entreguemos a la paquetería.', 'Compra confirmada'],
        'recibido'   => ['Recibimos tu pedido' . ($nom ? ', ' . $nom : ''), 'Te escribiremos por WhatsApp para confirmar los detalles y el pago. Aquí tienes el resumen.', 'Pedido recibido'],
        'enviado'    => ['¡Tu pedido va en camino' . ($nom ? ', ' . $nom : '') . '!', 'Ya entregamos tu pedido a la paquetería. Con el número de guía puedes seguirlo.', 'Pedido enviado'],
    ][$tipo] ?? null;
    if (!$t) return null;
    [$titulo, $intro, $etq] = $t;
    $asunto = $etq . ($folio ? ' · ' . $folio : '') . ' · MEKAMONO';

    $filas = '';
    foreach ((array) ($p['items'] ?? []) as $it) {
        $eng = array_filter((array) ($it['eng'] ?? []));
        $filas .= '<tr><td style="padding:10px 0;border-bottom:1px solid #eee9df;font-size:14px;color:#121214"><b>' . mkp_correo_h($it['n'] ?? '') . '</b>'
            . (!empty($it['opts']) ? '<br><span style="color:#6d6a63;font-size:13px">' . mkp_correo_h($it['opts']) . '</span>' : '')
            . ($eng ? '<br><span style="color:#6d6a63;font-size:13px">Grabado: ' . mkp_correo_h(implode(' / ', $eng)) . '</span>' : '')
            . '</td><td style="padding:10px 0;border-bottom:1px solid #eee9df;font-size:14px;color:#121214;text-align:right;white-space:nowrap">× ' . (int) ($it['qty'] ?? 1)
            . '<br>' . mkp_correo_dinero(((float) ($it['precio'] ?? 0)) * (int) ($it['qty'] ?? 1)) . '</td></tr>';
    }
    $env = (array) ($p['envio'] ?? []);
    $tot = '<tr><td style="padding:8px 0 0;font-size:14px;color:#6d6a63">Subtotal</td><td style="padding:8px 0 0;text-align:right;font-size:14px">' . mkp_correo_dinero($p['subtotal'] ?? 0) . '</td></tr>'
        . ($env ? '<tr><td style="padding:4px 0;font-size:14px;color:#6d6a63">Envío · ' . mkp_correo_h($env['desc'] ?? '') . '</td><td style="padding:4px 0;text-align:right;font-size:14px">' . mkp_correo_dinero($env['precio'] ?? 0) . '</td></tr>' : '')
        . '<tr><td style="padding:8px 0;font-size:16px;font-weight:700">Total</td><td style="padding:8px 0;text-align:right;font-size:16px;font-weight:700">' . mkp_correo_dinero($p['total'] ?? (($p['subtotal'] ?? 0) + ($env['precio'] ?? 0))) . '</td></tr>';

    $entrega = ($p['entrega'] ?? '') === 'envio'
        ? 'Envío a domicilio' . (!empty($p['direccion']) ? ': ' . mkp_correo_h($p['direccion']) : '')
        : 'Recoger en tienda: Av. Revolución 503, Local C, Col. Periodistas, Pachuca, Hgo.';
    $guia = '';
    if ($tipo === 'enviado') {
        $url = mkp_rastreo((string) ($p['paqueteria'] ?? ''), (string) ($p['guia'] ?? ''));
        $guia = '<div style="background:#f6f3ed;border-radius:14px;padding:16px 18px;margin:0 0 20px"><div style="font-size:12px;letter-spacing:.12em;text-transform:uppercase;color:#a07632;font-weight:700">Paquetería</div>'
            . '<div style="font-size:16px;font-weight:700;margin:4px 0 10px">' . mkp_correo_h($p['paqueteria'] ?? '') . '</div>'
            . '<div style="font-size:12px;letter-spacing:.12em;text-transform:uppercase;color:#a07632;font-weight:700">Número de guía</div>'
            . '<div style="font-size:18px;font-weight:700;letter-spacing:.04em;margin-top:4px">' . mkp_correo_h($p['guia'] ?? '') . '</div>'
            . ($url ? '<a href="' . mkp_correo_h($url) . '" style="display:inline-block;margin-top:14px;background:#121214;color:#fff;text-decoration:none;padding:12px 20px;border-radius:999px;font-weight:600;font-size:14px">Rastrear mi pedido</a>' : '') . '</div>';
    }
    $html = '<!doctype html><html lang="es"><body style="margin:0;background:#f6f3ed;font-family:Helvetica,Arial,sans-serif;color:#121214">'
        . '<div style="max-width:560px;margin:0 auto;padding:24px 16px"><div style="text-align:center;padding:10px 0 18px"><img src="' . $sitio . 'img/logo-correo.png" alt="MEKAMONO" width="170" style="height:auto"></div>'
        . '<div style="background:#fff;border-radius:20px;padding:28px 26px;border:1px solid #eee9df">'
        . '<div style="font-size:12px;letter-spacing:.16em;text-transform:uppercase;color:#a07632;font-weight:700">' . mkp_correo_h($etq) . ($folio ? ' · ' . mkp_correo_h($folio) : '') . '</div>'
        . '<h1 style="font-size:24px;line-height:1.2;margin:10px 0 10px">' . mkp_correo_h($titulo) . '</h1>'
        . '<p style="font-size:15px;line-height:1.55;color:#4b4945;margin:0 0 20px">' . mkp_correo_h($intro) . '</p>' . $guia
        . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="border-collapse:collapse">' . $filas . $tot . '</table>'
        . '<p style="font-size:14px;line-height:1.5;color:#4b4945;margin:18px 0 0"><b>Entrega:</b> ' . $entrega . '</p>'
        . '<p style="font-size:14px;line-height:1.5;color:#4b4945;margin:18px 0 0">¿Dudas? Escríbenos por WhatsApp: <a href="https://wa.me/525659206025" style="color:#8a6224">56 5920 6025</a></p>'
        . '</div><p style="text-align:center;font-size:12px;color:#8f8a7e;margin:18px 0 0">MEKAMONO · Bisutería y grabado láser · Pachuca, Hidalgo<br><a href="' . $sitio . '" style="color:#8a6224">' . mkp_correo_h(preg_replace('#^https?://|/$#', '', $sitio)) . '</a></p></div></body></html>';
    return [$asunto, $html];
}
