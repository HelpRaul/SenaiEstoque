<?php
/**
 * Instalação e migração automática do banco de dados
 * Sistema de Gestão de Estoque e Endereçamento 2D - SENAI
 *
 * Chamado pela tela de login (por onde todo usuário passa). Em um banco vazio,
 * cria todas as tabelas — não é preciso importar o database.sql na hospedagem.
 * Em bancos antigos, aplica as colunas/índices que faltam. É seguro rodar sempre.
 */

require_once __DIR__ . '/config.php';

const SCHEMA_TABLES = [
    'products' => "
        CREATE TABLE IF NOT EXISTS `products` (
            `id` VARCHAR(64) NOT NULL PRIMARY KEY,
            `sku` VARCHAR(32) NOT NULL,
            `name` VARCHAR(255) NOT NULL,
            `category` VARCHAR(64) NOT NULL,
            `unit` VARCHAR(16) NOT NULL DEFAULT 'un',
            `min_stock` INT NOT NULL DEFAULT 5,
            `max_stock` INT NULL DEFAULT NULL,
            `default_expiry` VARCHAR(10) NULL DEFAULT NULL,
            `storage` VARCHAR(128) NULL DEFAULT NULL,
            `flag_perecivel` TINYINT(1) NOT NULL DEFAULT 0,
            `flag_epi` TINYINT(1) NOT NULL DEFAULT 0,
            `flag_controlado` TINYINT(1) NOT NULL DEFAULT 0,
            `photo` TEXT NULL,
            `observations` TEXT NULL,
            `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY `uq_products_sku` (`sku`),
            INDEX `idx_category` (`category`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    // Lotes do estoque (o nome da tabela vem da época do mapa 2D, quando eram os lotes "não alocados")
    'unallocated_lots' => "
        CREATE TABLE IF NOT EXISTS `unallocated_lots` (
            `id` VARCHAR(64) NOT NULL PRIMARY KEY,
            `product_id` VARCHAR(64) NOT NULL,
            `qty` INT NOT NULL DEFAULT 0,
            `entry_date` VARCHAR(10) NULL DEFAULT NULL,
            `expiry_date` VARCHAR(10) NULL DEFAULT NULL,
            `lot` VARCHAR(64) NULL DEFAULT NULL,
            `observations` TEXT NULL,
            `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX `idx_unalloc_prod` (`product_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    'history' => "
        CREATE TABLE IF NOT EXISTS `history` (
            `id` VARCHAR(64) NOT NULL PRIMARY KEY,
            `timestamp` VARCHAR(32) NOT NULL,
            `type` VARCHAR(32) NOT NULL,
            `product_name` VARCHAR(255) NOT NULL,
            `slot_code` VARCHAR(64) NOT NULL,
            `qty_text` VARCHAR(64) NOT NULL,
            `note` TEXT NULL,
            `user_id` INT UNSIGNED NULL DEFAULT NULL,
            `username` VARCHAR(32) NULL DEFAULT NULL,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX `idx_hist_type` (`type`),
            INDEX `idx_hist_user` (`user_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    'users' => "
        CREATE TABLE IF NOT EXISTS `users` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `username` VARCHAR(32) NOT NULL,
            `display_name` VARCHAR(100) NOT NULL,
            `password_hash` VARCHAR(255) NOT NULL,
            `role` ENUM('admin','operador') NOT NULL DEFAULT 'operador',
            `active` TINYINT(1) NOT NULL DEFAULT 1,
            `must_change_password` TINYINT(1) NOT NULL DEFAULT 0,
            `failed_attempts` INT NOT NULL DEFAULT 0,
            `locked_until` DATETIME NULL DEFAULT NULL,
            `last_login_at` DATETIME NULL DEFAULT NULL,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY `uq_users_username` (`username`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
];

function ensureSchema(PDO $pdo): void {
    // Tabelas já existentes: evita rodar DDL à toa a cada acesso
    $existingTables = $pdo->query("
        SELECT `TABLE_NAME` FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE()
    ")->fetchAll(PDO::FETCH_COLUMN);
    $existingTables = array_map('strtolower', $existingTables);

    foreach (SCHEMA_TABLES as $table => $ddl) {
        if (!in_array($table, $existingTables, true)) {
            $pdo->exec($ddl);
        }
    }

    // Bancos criados antes do login: colunas de autoria no histórico
    $cols = $pdo->query("
        SELECT `COLUMN_NAME` FROM `information_schema`.`COLUMNS`
         WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'history'
    ")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('user_id', $cols, true)) {
        $pdo->exec("ALTER TABLE `history` ADD COLUMN `user_id` INT UNSIGNED NULL DEFAULT NULL AFTER `note`, ADD INDEX `idx_hist_user` (`user_id`)");
    }
    if (!in_array('username', $cols, true)) {
        $pdo->exec("ALTER TABLE `history` ADD COLUMN `username` VARCHAR(32) NULL DEFAULT NULL AFTER `user_id`");
    }

    // Número do lote nos lotes do estoque (antes só existia nas posições do mapa)
    $lotCols = $pdo->query("
        SELECT `COLUMN_NAME` FROM `information_schema`.`COLUMNS`
         WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'unallocated_lots'
    ")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('lot', $lotCols, true)) {
        $pdo->exec("ALTER TABLE `unallocated_lots` ADD COLUMN `lot` VARCHAR(64) NULL DEFAULT NULL AFTER `expiry_date`");
    }

    // Mapa 2D descontinuado: o saldo das posições vira lote do estoque e as tabelas do mapa saem
    if (in_array('slots', $existingTables, true)) {
        migrateSlotsToLots($pdo);
        $pdo->exec('DROP TABLE IF EXISTS `slots`');
    }
    if (in_array('custom_slots', $existingTables, true)) {
        $pdo->exec('DROP TABLE IF EXISTS `custom_slots`');
    }

    // SKU único no banco (garantia final contra duplicidade, além da validação da API)
    $idx = $pdo->query("
        SELECT COUNT(*) FROM `information_schema`.`STATISTICS`
         WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'products' AND `INDEX_NAME` = 'uq_products_sku'
    ")->fetchColumn();
    if ((int)$idx === 0) {
        $dup = $pdo->query("SELECT `sku` FROM `products` GROUP BY `sku` HAVING COUNT(*) > 1 LIMIT 1")->fetchColumn();
        if ($dup === false) {
            $pdo->exec("ALTER TABLE `products` ADD UNIQUE KEY `uq_products_sku` (`sku`)");
        } else {
            // Não bloqueia o sistema: a API continua impedindo novos duplicados.
            error_log("[senai-estoque] Índice único de SKU não criado: existem SKUs duplicados (ex.: {$dup}). Corrija-os e acesse o login novamente.");
        }
    }
}

/**
 * Copia o saldo de cada posição do antigo mapa 2D para um lote do estoque.
 * A cópia e o esvaziamento de `slots` ficam na mesma transação: se o DROP
 * seguinte falhar, a próxima execução encontra a tabela vazia e não duplica saldo.
 */
function migrateSlotsToLots(PDO $pdo): void {
    $pdo->beginTransaction();
    try {
        // FOR UPDATE: dois acessos simultâneos não copiam o mesmo saldo duas vezes
        $rows = $pdo->query('SELECT * FROM `slots` WHERE `qty` > 0 FOR UPDATE')->fetchAll();
        $insert = $pdo->prepare('
            INSERT INTO `unallocated_lots` (`id`, `product_id`, `qty`, `entry_date`, `expiry_date`, `lot`, `observations`)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ');
        $units = 0;
        foreach ($rows as $s) {
            $insert->execute([
                'lot-' . bin2hex(random_bytes(6)),
                $s['product_id'],
                (int)$s['qty'],
                $s['entry_date'] ?: date('Y-m-d'),
                (string)($s['expiry_date'] ?? ''),
                (string)($s['lot'] ?? ''),
                (string)($s['observations'] ?? ''),
            ]);
            $units += (int)$s['qty'];
        }
        $pdo->exec('DELETE FROM `slots`');
        if ($rows) {
            $pdo->prepare("
                INSERT INTO `history` (`id`, `timestamp`, `type`, `product_name`, `slot_code`, `qty_text`, `note`)
                VALUES (?, ?, 'SISTEMA', 'Mapa 2D descontinuado', '-', ?, ?)
            ")->execute([
                'hist-' . bin2hex(random_bytes(8)),
                date('d/m/Y H:i:s'),
                "{$units} unidades",
                count($rows) . ' posição(ões) do mapa convertida(s) em lotes do estoque',
            ]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}
