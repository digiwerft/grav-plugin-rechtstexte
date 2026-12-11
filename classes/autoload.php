<?php
/**
 * PSR-4-Lader fuer Grav\Plugin\Rechtstexte\*. Die CLI-Befehle brauchen ihn auch dann, wenn das Plugin
 * abgeschaltet ist und sein onPluginsInitialized-Autoloader deshalb nicht laeuft.
 */
spl_autoload_register(static function (string $class): void {
    $prefix = 'Grav\\Plugin\\Rechtstexte\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
});
