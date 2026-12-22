# Columns that grow with the number of files, columns or values of a deposit outgrow TEXT (64 KB), and the table of the
# preparations of a simulation or an import is new. Each statement runs only where it is still needed, so the script can
# be played again, and after a fresh TheliaMain.sql.

SET @statement := (SELECT IF(
    (SELECT `DATA_TYPE` FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'catalog_assistant_supplier_model' AND `COLUMN_NAME` = 'headers') = 'text',
    'ALTER TABLE `catalog_assistant_supplier_model` MODIFY `headers` MEDIUMTEXT NOT NULL',
    'DO 0'
));
PREPARE `statement` FROM @statement;
EXECUTE `statement`;
DEALLOCATE PREPARE `statement`;

SET @statement := (SELECT IF(
    (SELECT `DATA_TYPE` FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'catalog_assistant_supplier_model' AND `COLUMN_NAME` = 'file_patterns') = 'text',
    'ALTER TABLE `catalog_assistant_supplier_model` MODIFY `file_patterns` MEDIUMTEXT NOT NULL',
    'DO 0'
));
PREPARE `statement` FROM @statement;
EXECUTE `statement`;
DEALLOCATE PREPARE `statement`;

SET @statement := (SELECT IF(
    (SELECT `DATA_TYPE` FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'catalog_assistant_supplier_model' AND `COLUMN_NAME` = 'files') = 'text',
    'ALTER TABLE `catalog_assistant_supplier_model` MODIFY `files` MEDIUMTEXT NOT NULL',
    'DO 0'
));
PREPARE `statement` FROM @statement;
EXECUTE `statement`;
DEALLOCATE PREPARE `statement`;

SET @statement := (SELECT IF(
    (SELECT `DATA_TYPE` FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'catalog_assistant_supplier_model' AND `COLUMN_NAME` = 'profile') = 'text',
    'ALTER TABLE `catalog_assistant_supplier_model` MODIFY `profile` MEDIUMTEXT NOT NULL',
    'DO 0'
));
PREPARE `statement` FROM @statement;
EXECUTE `statement`;
DEALLOCATE PREPARE `statement`;

SET @statement := (SELECT IF(
    (SELECT `DATA_TYPE` FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'catalog_assistant_supplier_model' AND `COLUMN_NAME` = 'dictionaries') = 'text',
    'ALTER TABLE `catalog_assistant_supplier_model` MODIFY `dictionaries` MEDIUMTEXT NOT NULL',
    'DO 0'
));
PREPARE `statement` FROM @statement;
EXECUTE `statement`;
DEALLOCATE PREPARE `statement`;

SET @statement := (SELECT IF(
    (SELECT `DATA_TYPE` FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'catalog_assistant_deposit' AND `COLUMN_NAME` = 'files') = 'text',
    'ALTER TABLE `catalog_assistant_deposit` MODIFY `files` MEDIUMTEXT NOT NULL',
    'DO 0'
));
PREPARE `statement` FROM @statement;
EXECUTE `statement`;
DEALLOCATE PREPARE `statement`;

SET @statement := (SELECT IF(
    (SELECT `DATA_TYPE` FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'catalog_assistant_analysis_series' AND `COLUMN_NAME` = 'proposed_model') = 'text',
    'ALTER TABLE `catalog_assistant_analysis_series` MODIFY `proposed_model` MEDIUMTEXT',
    'DO 0'
));
PREPARE `statement` FROM @statement;
EXECUTE `statement`;
DEALLOCATE PREPARE `statement`;

SET @statement := (SELECT IF(
    (SELECT `DATA_TYPE` FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'catalog_assistant_analysis_series' AND `COLUMN_NAME` = 'pending_marks') = 'text',
    'ALTER TABLE `catalog_assistant_analysis_series` MODIFY `pending_marks` MEDIUMTEXT',
    'DO 0'
));
PREPARE `statement` FROM @statement;
EXECUTE `statement`;
DEALLOCATE PREPARE `statement`;

SET @statement := (SELECT IF(
    (SELECT `DATA_TYPE` FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'catalog_assistant_analysis_question' AND `COLUMN_NAME` = 'proposal') = 'text',
    'ALTER TABLE `catalog_assistant_analysis_question` MODIFY `proposal` MEDIUMTEXT NOT NULL',
    'DO 0'
));
PREPARE `statement` FROM @statement;
EXECUTE `statement`;
DEALLOCATE PREPARE `statement`;

SET @statement := (SELECT IF(
    (SELECT `DATA_TYPE` FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'catalog_assistant_analysis_question' AND `COLUMN_NAME` = 'given_answer') = 'text',
    'ALTER TABLE `catalog_assistant_analysis_question` MODIFY `given_answer` MEDIUMTEXT',
    'DO 0'
));
PREPARE `statement` FROM @statement;
EXECUTE `statement`;
DEALLOCATE PREPARE `statement`;

SET @statement := (SELECT IF(
    (SELECT `DATA_TYPE` FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'catalog_assistant_analysis_run' AND `COLUMN_NAME` = 'outcome') = 'text',
    'ALTER TABLE `catalog_assistant_analysis_run` MODIFY `outcome` MEDIUMTEXT',
    'DO 0'
));
PREPARE `statement` FROM @statement;
EXECUTE `statement`;
DEALLOCATE PREPARE `statement`;

# Not CREATE TABLE IF NOT EXISTS: it commits the transaction of the update even when the table is there
SET @statement := (SELECT IF(
    (SELECT COUNT(*) FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'catalog_assistant_import_run') = 0,
    'CREATE TABLE `catalog_assistant_import_run`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `deposit_id` INTEGER NOT NULL,
    `dry_run` TINYINT(1) DEFAULT 0 NOT NULL,
    `status` VARCHAR(16) NOT NULL,
    `job_started` TINYINT(1) DEFAULT 0 NOT NULL,
    `error` TEXT,
    `error_domain` VARCHAR(64),
    `error_parameters` TEXT,
    `previous_import_job_id` INTEGER,
    `owner_token` VARCHAR(64),
    `heartbeat_at` TIMESTAMP NULL,
    `admin_id` INTEGER,
    `created_at` TIMESTAMP NULL,
    `updated_at` TIMESTAMP NULL,
    PRIMARY KEY (`id`),
    INDEX `idx_catalog_assistant_import_run_deposit` (`deposit_id`, `id`),
    CONSTRAINT `fk_catalog_assistant_import_run_deposit`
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
