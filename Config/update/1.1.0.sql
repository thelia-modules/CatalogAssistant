# Taking offline the products a new file of a supplier no longer holds: the withdrawal of a sheet, the origin of a product, the choice
# made when an import is asked and the references of the files. Each statement runs only where it is still needed, so the script can be
# played again, and after a fresh TheliaMain.sql.

# The products a later file of a supplier no longer holds: taken offline when the merchant asks for it
SET @statement := (SELECT IF(
    (SELECT COUNT(*) FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'catalog_assistant_sheet_state' AND `COLUMN_NAME` = 'withdrawn_at') = 0,
    'ALTER TABLE `catalog_assistant_sheet_state` ADD `withdrawn_at` TIMESTAMP NULL AFTER `supplier_model_id`',
    'DO 0'
));
PREPARE `statement` FROM @statement;
EXECUTE `statement`;
DEALLOCATE PREPARE `statement`;

SET @statement := (SELECT IF(
    (SELECT COUNT(*) FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'catalog_assistant_sheet_state' AND `COLUMN_NAME` = 'state_before_withdrawal') = 0,
    'ALTER TABLE `catalog_assistant_sheet_state` ADD `state_before_withdrawal` VARCHAR(16) AFTER `withdrawn_at`',
    'DO 0'
));
PREPARE `statement` FROM @statement;
EXECUTE `statement`;
DEALLOCATE PREPARE `statement`;

# The supplier model whose import created the product. A sheet older than the column keeps no origin: it is never
# taken offline
SET @statement := (SELECT IF(
    (SELECT COUNT(*) FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'catalog_assistant_sheet_state' AND `COLUMN_NAME` = 'created_by_model_id') = 0,
    'ALTER TABLE `catalog_assistant_sheet_state`
        ADD `created_by_model_id` INTEGER AFTER `state_before_withdrawal`,
        ADD INDEX `fi_catalog_assistant_sheet_state_created_by_model` (`created_by_model_id`),
        ADD CONSTRAINT `fk_catalog_assistant_sheet_state_created_by_model` FOREIGN KEY (`created_by_model_id`) REFERENCES `catalog_assistant_supplier_model` (`id`) ON UPDATE CASCADE ON DELETE SET NULL',
    'DO 0'
));
PREPARE `statement` FROM @statement;
EXECUTE `statement`;
DEALLOCATE PREPARE `statement`;

# What the merchant asked with an import, until its job is made
SET @statement := (SELECT IF(
    (SELECT COUNT(*) FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'catalog_assistant_import_run' AND `COLUMN_NAME` = 'withdraw_absent') = 0,
    'ALTER TABLE `catalog_assistant_import_run` ADD `withdraw_absent` TINYINT(1) DEFAULT 0 NOT NULL AFTER `admin_id`',
    'DO 0'
));
PREPARE `statement` FROM @statement;
EXECUTE `statement`;
DEALLOCATE PREPARE `statement`;

SET @statement := (SELECT IF(
    (SELECT COUNT(*) FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'catalog_assistant_import_run' AND `COLUMN_NAME` = 'announced_absent') = 0,
    'ALTER TABLE `catalog_assistant_import_run` ADD `announced_absent` INTEGER AFTER `withdraw_absent`',
    'DO 0'
));
PREPARE `statement` FROM @statement;
EXECUTE `statement`;
DEALLOCATE PREPARE `statement`;

SET @statement := (SELECT IF(
    (SELECT COUNT(*) FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'catalog_assistant_file_list') = 0,
    'CREATE TABLE `catalog_assistant_file_list`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `deposit_id` INTEGER NOT NULL,
    `job_id` INTEGER,
    `unreadable_lines` INTEGER DEFAULT 0 NOT NULL,
    `empty_reference_lines` INTEGER DEFAULT 0 NOT NULL,
    `applied_at` TIMESTAMP NULL,
    `withdrawn_count` INTEGER DEFAULT 0 NOT NULL,
    `returned_count` INTEGER DEFAULT 0 NOT NULL,
    `withdraw_absent` TINYINT(1) DEFAULT 0 NOT NULL,
    `announced_absent` INTEGER,
    `withdrawal_refused` TINYINT(1) DEFAULT 0 NOT NULL,
    `created_at` TIMESTAMP NULL,
    `updated_at` TIMESTAMP NULL,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `catalog_assistant_file_list_job_unique` (`job_id`),
    INDEX `idx_catalog_assistant_file_list_deposit` (`deposit_id`, `id`),
    CONSTRAINT `fk_catalog_assistant_file_list_deposit`
        FOREIGN KEY (`deposit_id`)
        REFERENCES `catalog_assistant_deposit` (`id`)
        ON UPDATE CASCADE
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET=''utf8mb4'' COLLATE=''utf8mb4_general_ci'' ROW_FORMAT=DYNAMIC',
    'DO 0'
));
PREPARE `statement` FROM @statement;
EXECUTE `statement`;
DEALLOCATE PREPARE `statement`;

# A list table made before these columns were
SET @statement := (SELECT IF(
    (SELECT COUNT(*) FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'catalog_assistant_file_list' AND `COLUMN_NAME` = 'empty_reference_lines') = 0,
    'ALTER TABLE `catalog_assistant_file_list` ADD `empty_reference_lines` INTEGER DEFAULT 0 NOT NULL AFTER `unreadable_lines`',
    'DO 0'
));
PREPARE `statement` FROM @statement;
EXECUTE `statement`;
DEALLOCATE PREPARE `statement`;

SET @statement := (SELECT IF(
    (SELECT COUNT(*) FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'catalog_assistant_file_list' AND `COLUMN_NAME` = 'withdraw_absent') = 0,
    'ALTER TABLE `catalog_assistant_file_list` ADD `withdraw_absent` TINYINT(1) DEFAULT 0 NOT NULL AFTER `returned_count`',
    'DO 0'
));
PREPARE `statement` FROM @statement;
EXECUTE `statement`;
DEALLOCATE PREPARE `statement`;

SET @statement := (SELECT IF(
    (SELECT COUNT(*) FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'catalog_assistant_file_list' AND `COLUMN_NAME` = 'announced_absent') = 0,
    'ALTER TABLE `catalog_assistant_file_list` ADD `announced_absent` INTEGER AFTER `withdraw_absent`',
    'DO 0'
));
PREPARE `statement` FROM @statement;
EXECUTE `statement`;
DEALLOCATE PREPARE `statement`;

SET @statement := (SELECT IF(
    (SELECT COUNT(*) FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'catalog_assistant_file_list' AND `COLUMN_NAME` = 'withdrawal_refused') = 0,
    'ALTER TABLE `catalog_assistant_file_list` ADD `withdrawal_refused` TINYINT(1) DEFAULT 0 NOT NULL AFTER `announced_absent`',
    'DO 0'
));
PREPARE `statement` FROM @statement;
EXECUTE `statement`;
DEALLOCATE PREPARE `statement`;

SET @statement := (SELECT IF(
    (SELECT COUNT(*) FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'catalog_assistant_file_reference') = 0,
    'CREATE TABLE `catalog_assistant_file_reference`
(
    `list_id` INTEGER NOT NULL,
    `reference` VARCHAR(255) NOT NULL,
    PRIMARY KEY (`list_id`,`reference`),
    CONSTRAINT `fk_catalog_assistant_file_reference_list`
        FOREIGN KEY (`list_id`)
        REFERENCES `catalog_assistant_file_list` (`id`)
        ON UPDATE CASCADE
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET=''utf8mb4'' COLLATE=''utf8mb4_general_ci'' ROW_FORMAT=DYNAMIC',
    'DO 0'
));
PREPARE `statement` FROM @statement;
EXECUTE `statement`;
DEALLOCATE PREPARE `statement`;
