<?php
/**
 * Auto-migration helper for GenTree database schema updates.
 * Safely adds new tables and columns if they do not yet exist in the target database.
 */

function ensureDailySuvicharSchema(PDO $pdo, bool $force = false): array {
    $flagFile = sys_get_temp_dir() . '/.daily_suvichars_migrated_v1';
    if (!$force && file_exists($flagFile)) {
        return ['status' => true, 'cached' => true];
    }

    $added = [];
    $existing = [];

    try {
        $cols = $pdo->query("SHOW COLUMNS FROM daily_suvichars")->fetchAll(PDO::FETCH_COLUMN);
        if (empty($cols)) {
            return ['status' => false, 'message' => 'Table daily_suvichars not found'];
        }

        $needed = [
            'user_id'           => "ADD COLUMN user_id INT UNSIGNED NULL DEFAULT NULL AFTER author",
            'family_id'         => "ADD COLUMN family_id INT UNSIGNED NULL DEFAULT NULL AFTER user_id",
            'is_user_submitted' => "ADD COLUMN is_user_submitted TINYINT(1) NOT NULL DEFAULT 0 AFTER is_active",
            'is_delete'         => "ADD COLUMN is_delete TINYINT(1) NOT NULL DEFAULT 0 AFTER is_user_submitted",
        ];

        foreach ($needed as $col => $alterSql) {
            if (!in_array($col, $cols, true)) {
                $pdo->exec("ALTER TABLE daily_suvichars {$alterSql}");
                $added[] = $col;
            } else {
                $existing[] = $col;
            }
        }

        @file_put_contents($flagFile, (string)time());

        return [
            'status' => true,
            'added' => $added,
            'existing' => $existing
        ];
    } catch (Throwable $e) {
        error_log("[ensureDailySuvicharSchema Error] " . $e->getMessage());
        return [
            'status' => false,
            'error' => $e->getMessage()
        ];
    }
}

/**
 * Ensures Smart Document Manager tables & columns exist on Aiven MySQL.
 */
function ensureSmartDocumentsSchema(PDO $pdo, bool $force = false): array {
    $flagFile = sys_get_temp_dir() . '/.smart_documents_migrated_v1';
    if (!$force && file_exists($flagFile)) {
        return ['status' => true, 'cached' => true];
    }

    $results = [];

    try {
        // 1. Folders table
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `document_folders` (
              `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
              `user_id` INT UNSIGNED NULL,
              `name` VARCHAR(150) NOT NULL,
              `color` BIGINT UNSIGNED DEFAULT 4280391411,
              `icon` VARCHAR(50) DEFAULT 'folder',
              `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
              `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              KEY `idx_folder_user` (`user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
        ");
        $results['document_folders'] = 'ready';

        // Seed default folders if table is empty
        $count = (int)$pdo->query("SELECT COUNT(*) FROM `document_folders`")->fetchColumn();
        if ($count === 0) {
            $defaultFolders = [
                ['Personal & IDs', 4280391411, 'badge'],
                ['Bills & Receipts', 4283215696, 'receipt'],
                ['Medical & Health', 4293467747, 'medical_services'],
                ['Insurance & Policies', 4294940672, 'security'],
                ['Certificates & Degrees', 4288423856, 'school'],
                ['General Documents', 4284511051, 'folder']
            ];
            $stmt = $pdo->prepare("INSERT INTO `document_folders` (`name`, `color`, `icon`) VALUES (?, ?, ?)");
            foreach ($defaultFolders as $f) {
                $stmt->execute($f);
            }
            $results['folders_seeded'] = count($defaultFolders);
        }

        // 2. Smart Documents Table
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `smart_documents` (
              `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
              `user_id` INT UNSIGNED NULL,
              `folder_id` INT UNSIGNED NULL,
              `name` VARCHAR(255) NOT NULL,
              `original_path` VARCHAR(500) NOT NULL,
              `enhanced_path` VARCHAR(500) NULL,
              `pdf_path` VARCHAR(500) NULL,
              `thumbnail_path` VARCHAR(500) NOT NULL,
              `page_count` INT NOT NULL DEFAULT 1,
              `file_size` BIGINT NOT NULL DEFAULT 0,
              `format` VARCHAR(20) NOT NULL DEFAULT 'pdf',
              `category` VARCHAR(100) NOT NULL DEFAULT 'General',
              `is_favorite` TINYINT(1) NOT NULL DEFAULT 0,
              `ocr_text` LONGTEXT NULL,
              `ocr_status` VARCHAR(50) NOT NULL DEFAULT 'none',
              `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
              `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              KEY `idx_smart_docs_user` (`user_id`),
              KEY `idx_smart_docs_folder` (`folder_id`),
              KEY `idx_smart_docs_fav` (`is_favorite`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
        ");
        $results['smart_documents'] = 'ready';

        // 3. Smart Document Pages Table
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `smart_document_pages` (
              `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
              `document_id` INT UNSIGNED NOT NULL,
              `page_number` INT NOT NULL DEFAULT 1,
              `original_path` VARCHAR(500) NOT NULL,
              `enhanced_path` VARCHAR(500) NOT NULL,
              `filter_applied` VARCHAR(50) NOT NULL DEFAULT 'magic',
              `rotation` INT NOT NULL DEFAULT 0,
              `page_ocr_text` LONGTEXT NULL,
              `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              KEY `idx_smart_pages_doc` (`document_id`),
              CONSTRAINT `fk_smart_document_pages_doc` FOREIGN KEY (`document_id`) REFERENCES `smart_documents` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
        ");
        $results['smart_document_pages'] = 'ready';

        // 4. Also add columns to existing `documents` table for backward compatibility
        try {
            $docCols = $pdo->query("SHOW COLUMNS FROM `documents`")->fetchAll(PDO::FETCH_COLUMN);
            $docNeeded = [
                'folder_id'      => "ADD COLUMN `folder_id` INT UNSIGNED NULL AFTER `user_id`",
                'page_count'     => "ADD COLUMN `page_count` INT NOT NULL DEFAULT 1 AFTER `title`",
                'format'         => "ADD COLUMN `format` VARCHAR(20) NOT NULL DEFAULT 'pdf' AFTER `page_count`",
                'category'       => "ADD COLUMN `category` VARCHAR(100) NOT NULL DEFAULT 'General' AFTER `document_type`",
                'is_favorite'    => "ADD COLUMN `is_favorite` TINYINT(1) NOT NULL DEFAULT 0 AFTER `isdelete`",
                'pdf_path'       => "ADD COLUMN `pdf_path` VARCHAR(500) NULL AFTER `file_path`",
                'enhanced_path'  => "ADD COLUMN `enhanced_path` VARCHAR(500) NULL AFTER `pdf_path`",
                'thumbnail_path' => "ADD COLUMN `thumbnail_path` VARCHAR(500) NULL AFTER `enhanced_path`",
                'ocr_status'     => "ADD COLUMN `ocr_status` VARCHAR(50) NOT NULL DEFAULT 'none' AFTER `status`"
            ];

            foreach ($docNeeded as $col => $alterSql) {
                if (!in_array($col, $docCols, true)) {
                    $pdo->exec("ALTER TABLE `documents` {$alterSql}");
                    $results['documents_added'][] = $col;
                }
            }
        } catch (Throwable $e) {
            error_log("[ensureSmartDocumentsSchema documents alter Warning] " . $e->getMessage());
        }

        @file_put_contents($flagFile, (string)time());

        return [
            'status' => true,
            'message' => 'Smart Documents schema successfully verified/created',
            'details' => $results
        ];

    } catch (Throwable $e) {
        error_log("[ensureSmartDocumentsSchema Error] " . $e->getMessage());
        return [
            'status' => false,
            'error' => $e->getMessage()
        ];
    }
}

/**
 * Ensures Indian Rasoi (recipes & favorites) tables exist and seeds curated recipes.
 */
function ensureRasoiSchema(PDO $pdo, bool $force = false): array {
    $flagFile = sys_get_temp_dir() . '/.rasoi_migrated_v1';
    if (!$force && file_exists($flagFile)) {
        return ['status' => true, 'cached' => true];
    }

    $results = [];

    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `rasoi_recipes` (
              `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
              `slug` VARCHAR(120) NOT NULL,
              `title` VARCHAR(150) NOT NULL,
              `native_title` VARCHAR(150) NULL,
              `cuisine` VARCHAR(60) NOT NULL,
              `dietary` VARCHAR(60) NOT NULL DEFAULT 'Vegetarian',
              `prep_time` INT NOT NULL DEFAULT 15,
              `cook_time` INT NOT NULL DEFAULT 20,
              `servings` INT NOT NULL DEFAULT 4,
              `difficulty` VARCHAR(30) NOT NULL DEFAULT 'Easy',
              `image` VARCHAR(500) NULL,
              `description` TEXT NULL,
              `ingredients` LONGTEXT NOT NULL,
              `instructions` LONGTEXT NOT NULL,
              `secret_tip` TEXT NULL,
              `tags` TEXT NULL,
              `user_id` INT UNSIGNED NULL DEFAULT NULL,
              `is_curated` TINYINT(1) NOT NULL DEFAULT 1,
              `is_delete` TINYINT(1) NOT NULL DEFAULT 0,
              `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
              `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              UNIQUE KEY `uniq_rasoi_slug` (`slug`),
              KEY `idx_rasoi_cuisine` (`cuisine`),
              KEY `idx_rasoi_dietary` (`dietary`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
        ");
        $results['rasoi_recipes'] = 'ready';

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `rasoi_favorites` (
              `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
              `user_id` INT UNSIGNED NOT NULL,
              `recipe_id` INT UNSIGNED NOT NULL,
              `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              UNIQUE KEY `unique_user_recipe` (`user_id`, `recipe_id`),
              KEY `idx_rasoi_fav_user` (`user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
        ");
        $results['rasoi_favorites'] = 'ready';

        // Seed curated recipes if needed
        $seedFile = __DIR__ . '/rasoi_seed.json';
        if (file_exists($seedFile)) {
            $seedData = json_decode(file_get_contents($seedFile), true);
            if (is_array($seedData) && !empty($seedData)) {
                $existingSlugs = $pdo->query("SELECT `slug` FROM `rasoi_recipes`")->fetchAll(PDO::FETCH_COLUMN);
                $existingMap = array_flip($existingSlugs);
                $stmt = $pdo->prepare("
                    INSERT IGNORE INTO `rasoi_recipes`
                    (`slug`, `title`, `native_title`, `cuisine`, `dietary`, `prep_time`, `cook_time`, `servings`, `difficulty`, `image`, `description`, `ingredients`, `instructions`, `secret_tip`, `tags`, `is_curated`)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)
                ");
                $inserted = 0;
                foreach ($seedData as $r) {
                    $slug = $r['id'] ?? '';
                    if ($slug === '' || isset($existingMap[$slug])) {
                        continue;
                    }
                    $stmt->execute([
                        $slug,
                        $r['title'] ?? '',
                        $r['nativeTitle'] ?? null,
                        $r['cuisine'] ?? 'Gujarati',
                        $r['dietary'] ?? 'Vegetarian',
                        (int)($r['prepTime'] ?? 15),
                        (int)($r['cookTime'] ?? 20),
                        (int)($r['servings'] ?? 4),
                        $r['difficulty'] ?? 'Easy',
                        $r['image'] ?? null,
                        $r['description'] ?? null,
                        json_encode($r['ingredients'] ?? [], JSON_UNESCAPED_UNICODE),
                        json_encode($r['instructions'] ?? [], JSON_UNESCAPED_UNICODE),
                        $r['secretTip'] ?? null,
                        json_encode($r['tags'] ?? [], JSON_UNESCAPED_UNICODE),
                    ]);
                    if ($stmt->rowCount() > 0) {
                        $inserted++;
                    }
                }
                $results['seeded_new'] = $inserted;
            }
        }

        @file_put_contents($flagFile, (string)time());

        return [
            'status' => true,
            'message' => 'Rasoi schema verified/seeded',
            'details' => $results
        ];
    } catch (Throwable $e) {
        error_log("[ensureRasoiSchema Error] " . $e->getMessage());
        return [
            'status' => false,
            'error' => $e->getMessage()
        ];
    }
}

/**
 * Safely extends life_events, relationships, and notification_preferences
 * for Unified Family Events & Celebrations without modifying existing data.
 */
function ensureCelebrationsSchema(PDO $pdo, bool $force = false): array {
    $flagFile = sys_get_temp_dir() . '/.celebrations_schema_migrated_v1';
    if (!$force && file_exists($flagFile)) {
        return ['status' => true, 'cached' => true];
    }

    $added = [];
    $existing = [];

    try {
        // 1. life_events columns
        $eventCols = $pdo->query("SHOW COLUMNS FROM `life_events`")->fetchAll(PDO::FETCH_COLUMN);
        $neededEventCols = [
            'event_category'      => "ADD COLUMN `event_category` VARCHAR(50) NOT NULL DEFAULT 'other' AFTER `audience_type`",
            'start_time'          => "ADD COLUMN `start_time` TIME NULL DEFAULT NULL AFTER `date_precision`",
            'end_time'            => "ADD COLUMN `end_time` TIME NULL DEFAULT NULL AFTER `start_time`",
            'venue_name'          => "ADD COLUMN `venue_name` VARCHAR(255) NULL DEFAULT NULL AFTER `end_time`",
            'organizer_member_id' => "ADD COLUMN `organizer_member_id` INT UNSIGNED NULL DEFAULT NULL AFTER `location`",
            'is_recurring'        => "ADD COLUMN `is_recurring` TINYINT(1) NOT NULL DEFAULT 0 AFTER `emoji`",
            'recurrence_type'     => "ADD COLUMN `recurrence_type` ENUM('none','yearly') NOT NULL DEFAULT 'none' AFTER `is_recurring`",
            'status'              => "ADD COLUMN `status` VARCHAR(30) NOT NULL DEFAULT 'scheduled' AFTER `recurrence_type`",
            'updated_at'          => "ADD COLUMN `updated_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER `created_at`",
        ];

        foreach ($neededEventCols as $col => $alterSql) {
            if (!in_array($col, $eventCols, true)) {
                $pdo->exec("ALTER TABLE `life_events` {$alterSql}");
                $added[] = "life_events.{$col}";
            } else {
                $existing[] = "life_events.{$col}";
            }
        }

        // Backfill seeded birthday life_events once cleanly
        $pdo->exec("
            UPDATE `life_events`
            SET `event_category` = 'birthday',
                `is_recurring` = 1,
                `recurrence_type` = 'yearly'
            WHERE `emoji` = '🎂'
              AND (`event_category` IS NULL OR `event_category` = 'other')
        ");

        // 2. relationships.marriage_date column
        $relCols = $pdo->query("SHOW COLUMNS FROM `relationships`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('marriage_date', $relCols, true)) {
            $pdo->exec("ALTER TABLE `relationships` ADD COLUMN `marriage_date` DATE NULL DEFAULT NULL AFTER `relation_type`");
            $added[] = 'relationships.marriage_date';
        } else {
            $existing[] = 'relationships.marriage_date';
        }

        // 3. Indexes (check SHOW INDEX to stay MySQL 5.7/8.0 compatible)
        $eventIdx = $pdo->query("SHOW INDEX FROM `life_events`")->fetchAll(PDO::FETCH_COLUMN, 2);
        if (!in_array('idx_life_events_cat_date', $eventIdx, true)) {
            $pdo->exec("ALTER TABLE `life_events` ADD INDEX `idx_life_events_cat_date` (`event_category`, `event_date`)");
            $added[] = 'idx_life_events_cat_date';
        }

        $relIdx = $pdo->query("SHOW INDEX FROM `relationships`")->fetchAll(PDO::FETCH_COLUMN, 2);
        if (!in_array('idx_rel_marriage', $relIdx, true)) {
            $pdo->exec("ALTER TABLE `relationships` ADD INDEX `idx_rel_marriage` (`relation_type`, `marriage_date`)");
            $added[] = 'idx_rel_marriage';
        }

        // 4. notification_preferences table
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `notification_preferences` (
              `user_id` INT UNSIGNED NOT NULL,
              `birthday_reminders` TINYINT(1) NOT NULL DEFAULT 1,
              `anniversary_reminders` TINYINT(1) NOT NULL DEFAULT 1,
              `event_reminders` TINYINT(1) NOT NULL DEFAULT 1,
              `festival_reminders` TINYINT(1) NOT NULL DEFAULT 1,
              `document_reminders` TINYINT(1) NOT NULL DEFAULT 1,
              `reminder_days_json` VARCHAR(100) NOT NULL DEFAULT '[7,3,1,0]',
              `timezone` VARCHAR(64) NOT NULL DEFAULT 'Asia/Kolkata',
              `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              PRIMARY KEY (`user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
        ");

        @file_put_contents($flagFile, (string)time());

        return [
            'status' => true,
            'added' => $added,
            'existing' => $existing,
        ];
    } catch (Throwable $e) {
        error_log("[ensureCelebrationsSchema Error] " . $e->getMessage());
        return [
            'status' => false,
            'error' => $e->getMessage(),
        ];
    }
}

/**
 * Ensures rate-limiting storage and performance indexes exist (idempotent & non-destructive).
 */
function ensureSecurityAndPerformanceSchema(PDO $pdo, bool $force = false): array {
    $flagFile = sys_get_temp_dir() . '/.security_perf_schema_v1';
    if (!$force && file_exists($flagFile)) {
        return ['status' => true, 'cached' => true];
    }

    $added = [];
    $existing = [];

    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `api_rate_limits` (
              `scope_key` VARCHAR(128) NOT NULL,
              `window_start` INT UNSIGNED NOT NULL,
              `request_count` INT UNSIGNED NOT NULL DEFAULT 1,
              `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              PRIMARY KEY (`scope_key`),
              INDEX `idx_arl_window` (`window_start`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
        ");

        $indexesByTable = [
            'relationships' => [
                'idx_rel_fam_active_person'  => '(`family_id`, `is_active`, `person_id`)',
                'idx_rel_fam_active_related' => '(`family_id`, `is_active`, `related_person_id`)',
                'idx_rel_person_type_active' => '(`person_id`, `relation_type`, `is_active`)',
            ],
            'user_member_links' => [
                'idx_uml_family_member' => '(`family_id`, `member_id`)',
                'idx_uml_member'        => '(`member_id`)',
            ],
            'family_memberships' => [
                'idx_fmship_fam_user_role' => '(`family_id`, `user_id`, `role`)',
            ],
            'family_members' => [
                'idx_fm_del_fname' => '(`iddelete`, `first_name`)',
                'idx_fm_user_del'  => '(`user_id`, `iddelete`)',
            ],
            'life_events' => [
                'idx_le_del_date'   => '(`iddelete`, `event_date`)',
                'idx_le_member_del' => '(`member_id`, `iddelete`)',
            ],
            'notifications' => [
                'idx_notif_user_read_created' => '(`user_id`, `is_read`, `created_at`)',
                'idx_notif_ref_token'         => '(`reference_token`(64))',
            ],
        ];

        foreach ($indexesByTable as $table => $defs) {
            $present = $pdo->query("SHOW INDEX FROM `{$table}`")->fetchAll(PDO::FETCH_COLUMN, 2);
            foreach ($defs as $idxName => $colsSql) {
                if (!in_array($idxName, $present, true)) {
                    $pdo->exec("ALTER TABLE `{$table}` ADD INDEX `{$idxName}` {$colsSql}");
                    $added[] = "{$table}.{$idxName}";
                } else {
                    $existing[] = "{$table}.{$idxName}";
                }
            }
        }

        @file_put_contents($flagFile, (string)time());

        return [
            'status'   => true,
            'added'    => $added,
            'existing' => $existing,
        ];
    } catch (Throwable $e) {
        error_log("[ensureSecurityAndPerformanceSchema Error] " . $e->getMessage());
        return [
            'status' => false,
            'error'  => $e->getMessage(),
        ];
    }
}
