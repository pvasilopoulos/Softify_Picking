<?php
declare(strict_types=1);

define('ROOT', dirname(__DIR__));

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'App\\')) {
        $file = ROOT . '/app/' . str_replace('\\', '/', substr($class, 4)) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

spl_autoload_register([App\Core\Modules::class, 'autoload']);   // Modules\<Κωδικός>\… → modules/<κωδικός>/src/

require ROOT . '/app/helpers.php';

$configFile = ROOT . '/config/config.php';
if (!is_file($configFile)) {
    $configFile = ROOT . '/config/config.example.php';
}
App\Core\App::boot(require $configFile);
