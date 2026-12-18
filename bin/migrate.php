<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';

$pdo = db();
if (!$pdo->query("SELECT GET_LOCK('ponto_whatsapp_migrations',30)")->fetchColumn()) {
    throw new RuntimeException('Não foi possível obter a trava das migrações.');
}
try {
    $pdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations (version VARCHAR(190) PRIMARY KEY, applied_at DATETIME NOT NULL)');
    $applied = $pdo->query('SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
    foreach (glob(__DIR__ . '/../migrations/*.php') as $file) {
        $version = basename($file);
        if (in_array($version, $applied, true)) continue;
        $migration = require $file;
        if (!is_callable($migration)) throw new RuntimeException("Migração inválida: {$version}");
        $migration($pdo);
        $stmt = $pdo->prepare('INSERT INTO schema_migrations(version,applied_at) VALUES(?,NOW())');
        $stmt->execute([$version]);
        echo "Migração aplicada: {$version}\n";
    }
} finally {
    $pdo->query("SELECT RELEASE_LOCK('ponto_whatsapp_migrations')");
}
