<?php
declare(strict_types=1);

/* Mueve existencia de una variante y deja registro en movimientos. */
function mover(int $vid, int $cantidad, string $motivo, ?string $ref = null, ?int $uid = null, string $notas = ''): void {
    if (!$cantidad) return;
    q('UPDATE variantes SET existencia=existencia+? WHERE id=?', [$cantidad, $vid]);
    insert('movimientos', ['variante_id' => $vid, 'fecha' => ahora(), 'cantidad' => $cantidad, 'motivo' => $motivo, 'ref' => $ref, 'usuario_id' => $uid, 'notas' => $notas ?: null]);
}

/* Variantes en o por debajo de su existencia mínima. */
function faltantes(int $lim = 50): array {
    return rows('SELECT v.id, v.producto_id, p.nombre, v.etiqueta, v.existencia, v.minimo, p.fotos, v.foto FROM variantes v JOIN productos p ON p.id=v.producto_id
        WHERE p.activo=1 AND v.activo=1 AND v.existencia<=v.minimo ORDER BY v.existencia, p.nombre LIMIT ' . $lim);
}

/* Carpeta para fotos subidas desde el panel: <sitio>/subidas/ (ignorada en .gitignore, git pull no la toca). */
function dir_subidas(): string {
    $c = mk_config();
    $dir = !empty($c['dir_subidas']) ? rtrim($c['dir_subidas'], '/') : dirname(__DIR__, 2) . '/subidas';
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    // Solo imágenes: nada ejecutable dentro de la carpeta de fotos.
    if (is_dir($dir) && !is_file($dir . '/.htaccess'))
        @file_put_contents($dir . '/.htaccess', "Options -Indexes\n<FilesMatch \"\\.(?i:php\\d?|phtml|phar|cgi|pl|py|sh)$\">\n  Require all denied\n</FilesMatch>\n");
    return $dir;
}
