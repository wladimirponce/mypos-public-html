<?php

declare(strict_types=1);

/**
 * Runner CLI de seguimientos inteligentes programados del CRM WhatsApp.
 *
 * Uso:
 *   php bin/crm-seguimiento.php          # todas las empresas
 *   php bin/crm-seguimiento.php 18       # solo la empresa 18
 *
 * Cron recomendado en cPanel (cada 5 minutos):
 *   *\/5 * * * * php /home/zylajdcb/public_html/api/bin/crm-seguimiento.php >> /home/zylajdcb/public_html/api/storage/logs/crm-seguimiento.log 2>&1
 *
 * Nota: bin/agente-alertas.php también invoca este procesador cada 15 minutos
 * si ese cron ya está configurado en cPanel.
 */

use Mypos\Config\Database;
use Mypos\Services\CrmSeguimientoService;
use Mypos\Support\Env;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Este script solo puede ejecutarse por CLI.\n");
    exit(1);
}

$root = dirname(__DIR__);

$autoload = $root . '/vendor/autoload.php';
if (is_file($autoload)) {
    require $autoload;
} else {
    spl_autoload_register(static function (string $class) use ($root): void {
        $prefix = 'Mypos\\';
        if (strncmp($prefix, $class, strlen($prefix)) !== 0) {
            return;
        }
        $file = $root . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    });
}

Env::loadFile(dirname($root) . '/.env');
Env::loadFile($root . '/.env');
date_default_timezone_set((string) (Env::get('APP_TIMEZONE', 'America/Santiago')));

$lockDir = $root . '/storage';
if (!is_dir($lockDir)) {
    @mkdir($lockDir, 0775, true);
}
$lockFile = $lockDir . '/crm-seguimiento.lock';
$lock = fopen($lockFile, 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    echo '[' . date('Y-m-d H:i:s') . "] pasada anterior aun en curso, salto.\n";
    exit(0);
}

$onlyEmpresa = isset($argv[1]) && ctype_digit((string) $argv[1]) ? (int) $argv[1] : null;

try {
    Database::connection();
    $res = (new CrmSeguimientoService())->procesarProgramados($onlyEmpresa);
    printf(
        "[%s] procesados=%d enviados=%d errores=%d\n",
        date('Y-m-d H:i:s'),
        $res['procesados'],
        $res['enviados'],
        $res['errores']
    );
    exit($res['errores'] > 0 ? 1 : 0);
} catch (Throwable $e) {
    fwrite(STDERR, '[' . date('Y-m-d H:i:s') . '] [crm-seguimiento] ' . $e->getMessage() . "\n");
    exit(1);
} finally {
    flock($lock, LOCK_UN);
    fclose($lock);
}
