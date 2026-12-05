<?php
// Preserve local credentials when restarting development; never print dotenv values.
$root = dirname(__DIR__);
require $root.'/vendor/autoload.php';
try {
    if (is_file($root.'/.env')) {
        $settings = Dotenv\Dotenv::parse(file_get_contents($root.'/.env'));
        if (($settings['APP_ENV'] ?? null) !== 'local') {
            fwrite(STDERR, "Existing .env is not local. Switch environments explicitly; file was not overwritten.\n");
            exit(1);
        }
        echo "Existing local .env preserved.\n";
        exit(0);
    }
    $settings = Dotenv\Dotenv::parse(file_get_contents($root.'/.env.local'));
    if (($settings['APP_ENV'] ?? null) !== 'local' || !copy($root.'/.env.local', $root.'/.env')) exit(1);
    echo "Local .env created.\n";
} catch (Throwable) {
    fwrite(STDERR, "Cannot activate local environment; check dotenv files.\n");
    exit(1);
}
