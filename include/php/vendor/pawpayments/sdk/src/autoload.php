<?php
/**
 * The SDK without Composer: a PSR-4 autoloader for PawPayments\Sdk\, the
 * mapping composer.json declares (this directory). Code that ships the SDK in
 * its own vendor/, as the PawPayments plugins do, requires this one file;
 * each class then loads when it is first used, so no list of SDK files has to
 * be kept anywhere else. With Composer, its own autoloader does the same.
 */

spl_autoload_register(static function (string $class): void {
    $prefix = 'PawPayments\\Sdk\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
});
