
# This is a fix for InnoDB in MySQL >= 4.1.x
# It "suspends judgement" for fkey relationships until are tables are set.
SET FOREIGN_KEY_CHECKS = 0;

-- ---------------------------------------------------------------------
-- catalog_assistant_supplier_model
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `catalog_assistant_supplier_model`;

CREATE TABLE `catalog_assistant_supplier_model`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `name` VARCHAR(100) NOT NULL,
    `version` INTEGER DEFAULT 1 NOT NULL,
    `headers` MEDIUMTEXT NOT NULL,
    `file_patterns` MEDIUMTEXT NOT NULL,
    `files` MEDIUMTEXT NOT NULL,
    `join_key` VARCHAR(255) NOT NULL,
    `decimal_separator` VARCHAR(1),
    `profile_id` INTEGER,
    `profile` MEDIUMTEXT NOT NULL,
    `dictionaries` MEDIUMTEXT NOT NULL,
    `instruction` TEXT,
    `settings` TEXT,
    `created_at` TIMESTAMP NULL,
    `updated_at` TIMESTAMP NULL,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `catalog_assistant_supplier_model_name_unique` (`name`)
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- catalog_assistant_fingerprint
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `catalog_assistant_fingerprint`;

CREATE TABLE `catalog_assistant_fingerprint`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `product_id` INTEGER NOT NULL,
    `product_sale_elements_id` INTEGER DEFAULT 0 NOT NULL,
    `field` VARCHAR(32) NOT NULL,
    `name` VARCHAR(255) DEFAULT '' NOT NULL,
    `locale` VARCHAR(8) DEFAULT '' NOT NULL,
    `fingerprint` CHAR(64) NOT NULL,
    `origin` VARCHAR(16) DEFAULT 'import' NOT NULL,
    `source_fingerprint` CHAR(64),
    `written_at` TIMESTAMP NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `catalog_assistant_fingerprint_target_unique` (`product_id`, `product_sale_elements_id`, `field`, `name`, `locale`),
    CONSTRAINT `fk_catalog_assistant_fingerprint_product`
        FOREIGN KEY (`product_id`)
        REFERENCES `product` (`id`)
        ON UPDATE CASCADE
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- catalog_assistant_sheet_state
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `catalog_assistant_sheet_state`;

CREATE TABLE `catalog_assistant_sheet_state`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `product_id` INTEGER NOT NULL,
    `state` VARCHAR(16) NOT NULL,
    `reasons` TEXT,
    `supplier_model_id` INTEGER,
    `withdrawn_at` TIMESTAMP NULL,
    `state_before_withdrawal` VARCHAR(16),
    `created_by_model_id` INTEGER,
    `created_at` TIMESTAMP NULL,
    `updated_at` TIMESTAMP NULL,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `catalog_assistant_sheet_state_product_unique` (`product_id`),
    INDEX `idx_catalog_assistant_sheet_state_state` (`state`),
    INDEX `idx_catalog_assistant_sheet_state_model_state` (`supplier_model_id`, `state`),
    INDEX `fi_catalog_assistant_sheet_state_created_by_model` (`created_by_model_id`),
    CONSTRAINT `fk_catalog_assistant_sheet_state_product`
        FOREIGN KEY (`product_id`)
        REFERENCES `product` (`id`)
        ON UPDATE CASCADE
        ON DELETE CASCADE,
    CONSTRAINT `fk_catalog_assistant_sheet_state_model`
        FOREIGN KEY (`supplier_model_id`)
        REFERENCES `catalog_assistant_supplier_model` (`id`)
        ON UPDATE CASCADE
        ON DELETE SET NULL,
    CONSTRAINT `fk_catalog_assistant_sheet_state_created_by_model`
        FOREIGN KEY (`created_by_model_id`)
        REFERENCES `catalog_assistant_supplier_model` (`id`)
        ON UPDATE CASCADE
        ON DELETE SET NULL
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- catalog_assistant_work_row
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `catalog_assistant_work_row`;

CREATE TABLE `catalog_assistant_work_row`
(
    `id` BIGINT NOT NULL AUTO_INCREMENT,
    `batch` VARCHAR(32) NOT NULL,
    `article_key` VARBINARY(255) NOT NULL,
    `column_name` VARBINARY(255) NOT NULL,
    `value` MEDIUMTEXT NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `catalog_assistant_work_row_cell_unique` (`batch`, `article_key`, `column_name`)
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- catalog_assistant_analysis_series
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `catalog_assistant_analysis_series`;

CREATE TABLE `catalog_assistant_analysis_series`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `supplier_model_id` INTEGER,
    `name` VARCHAR(100) NOT NULL,
    `locale` VARCHAR(8) NOT NULL,
    `status` VARCHAR(16) DEFAULT 'open' NOT NULL,
    `proposed_model` MEDIUMTEXT,
    `pending_marks` MEDIUMTEXT,
    `created_at` TIMESTAMP NULL,
    `updated_at` TIMESTAMP NULL,
    PRIMARY KEY (`id`),
    INDEX `fi_catalog_assistant_analysis_series_model` (`supplier_model_id`),
    CONSTRAINT `fk_catalog_assistant_analysis_series_model`
        FOREIGN KEY (`supplier_model_id`)
        REFERENCES `catalog_assistant_supplier_model` (`id`)
        ON UPDATE CASCADE
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- catalog_assistant_analysis_question
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `catalog_assistant_analysis_question`;

CREATE TABLE `catalog_assistant_analysis_question`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `series_id` INTEGER NOT NULL,
    `position` INTEGER NOT NULL,
    `kind` VARCHAR(24) NOT NULL,
    `rows_concerned` INTEGER DEFAULT 0 NOT NULL,
    `certainty` DOUBLE NOT NULL,
    `status` VARCHAR(16) DEFAULT 'open' NOT NULL,
    `proposal` MEDIUMTEXT NOT NULL,
    `given_answer` MEDIUMTEXT,
    PRIMARY KEY (`id`),
    INDEX `idx_catalog_assistant_analysis_question_series` (`series_id`, `position`),
    CONSTRAINT `fk_catalog_assistant_analysis_question_series`
        FOREIGN KEY (`series_id`)
        REFERENCES `catalog_assistant_analysis_series` (`id`)
        ON UPDATE CASCADE
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- catalog_assistant_review_mark
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `catalog_assistant_review_mark`;

CREATE TABLE `catalog_assistant_review_mark`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `supplier_model_id` INTEGER NOT NULL,
    `column_name` VARCHAR(255) NOT NULL,
    `value` VARCHAR(255),
    `reason` TEXT NOT NULL,
    PRIMARY KEY (`id`),
    INDEX `fi_catalog_assistant_review_mark_model` (`supplier_model_id`),
    CONSTRAINT `fk_catalog_assistant_review_mark_model`
        FOREIGN KEY (`supplier_model_id`)
        REFERENCES `catalog_assistant_supplier_model` (`id`)
        ON UPDATE CASCADE
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- catalog_assistant_writing_sheet
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `catalog_assistant_writing_sheet`;

CREATE TABLE `catalog_assistant_writing_sheet`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `product_id` INTEGER NOT NULL,
    `supplier_model_id` INTEGER NOT NULL,
    `source` MEDIUMTEXT NOT NULL,
    `source_fingerprint` CHAR(64) NOT NULL,
    `written_fingerprint` CHAR(64),
    `created_at` TIMESTAMP NULL,
    `updated_at` TIMESTAMP NULL,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `catalog_assistant_writing_sheet_product_unique` (`product_id`),
    INDEX `fi_catalog_assistant_writing_sheet_model` (`supplier_model_id`),
    CONSTRAINT `fk_catalog_assistant_writing_sheet_product`
        FOREIGN KEY (`product_id`)
        REFERENCES `product` (`id`)
        ON UPDATE CASCADE
        ON DELETE CASCADE,
    CONSTRAINT `fk_catalog_assistant_writing_sheet_model`
        FOREIGN KEY (`supplier_model_id`)
        REFERENCES `catalog_assistant_supplier_model` (`id`)
        ON UPDATE CASCADE
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- catalog_assistant_writing_run
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `catalog_assistant_writing_run`;

CREATE TABLE `catalog_assistant_writing_run`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `supplier_model_id` INTEGER NOT NULL,
    `locales` TEXT NOT NULL,
    `status` VARCHAR(16) NOT NULL,
    `message` TEXT,
    `cost` VARCHAR(32) DEFAULT '0' NOT NULL,
    `admin_id` INTEGER,
    `heartbeat_at` TIMESTAMP NULL,
    `owner_token` VARCHAR(32),
    `created_at` TIMESTAMP NULL,
    `updated_at` TIMESTAMP NULL,
    PRIMARY KEY (`id`),
    INDEX `idx_catalog_assistant_writing_run_status` (`supplier_model_id`, `status`),
    CONSTRAINT `fk_catalog_assistant_writing_run_model`
        FOREIGN KEY (`supplier_model_id`)
        REFERENCES `catalog_assistant_supplier_model` (`id`)
        ON UPDATE CASCADE
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- catalog_assistant_writing_item
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `catalog_assistant_writing_item`;

CREATE TABLE `catalog_assistant_writing_item`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `run_id` INTEGER NOT NULL,
    `product_id` INTEGER NOT NULL,
    `status` VARCHAR(16) NOT NULL,
    `locales_done` TEXT NOT NULL,
    `reason` TEXT,
    `kept` TEXT,
    `created_at` TIMESTAMP NULL,
    `updated_at` TIMESTAMP NULL,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `catalog_assistant_writing_item_target_unique` (`run_id`, `product_id`),
    INDEX `idx_catalog_assistant_writing_item_status` (`run_id`, `status`),
    INDEX `fi_catalog_assistant_writing_item_product` (`product_id`),
    CONSTRAINT `fk_catalog_assistant_writing_item_run`
        FOREIGN KEY (`run_id`)
        REFERENCES `catalog_assistant_writing_run` (`id`)
        ON UPDATE CASCADE
        ON DELETE CASCADE,
    CONSTRAINT `fk_catalog_assistant_writing_item_product`
        FOREIGN KEY (`product_id`)
        REFERENCES `product` (`id`)
        ON UPDATE CASCADE
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- catalog_assistant_writing_cost
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `catalog_assistant_writing_cost`;

CREATE TABLE `catalog_assistant_writing_cost`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `supplier_model_id` INTEGER NOT NULL,
    `kind` VARCHAR(16) NOT NULL,
    `units` INTEGER NOT NULL,
    `cost` VARCHAR(32) NOT NULL,
    `created_at` TIMESTAMP NULL,
    `updated_at` TIMESTAMP NULL,
    PRIMARY KEY (`id`),
    INDEX `idx_catalog_assistant_writing_cost_kind` (`supplier_model_id`, `kind`),
    CONSTRAINT `fk_catalog_assistant_writing_cost_model`
        FOREIGN KEY (`supplier_model_id`)
        REFERENCES `catalog_assistant_supplier_model` (`id`)
        ON UPDATE CASCADE
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- catalog_assistant_feature_reference_proposal
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `catalog_assistant_feature_reference_proposal`;

CREATE TABLE `catalog_assistant_feature_reference_proposal`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `supplier_model_id` INTEGER NOT NULL,
    `status` VARCHAR(16) DEFAULT 'pending' NOT NULL,
    `payload` MEDIUMTEXT NOT NULL,
    `created_at` TIMESTAMP NULL,
    `updated_at` TIMESTAMP NULL,
    PRIMARY KEY (`id`),
    INDEX `idx_catalog_assistant_feature_reference_proposal_status` (`supplier_model_id`, `status`),
    CONSTRAINT `fk_catalog_assistant_feature_reference_proposal_model`
        FOREIGN KEY (`supplier_model_id`)
        REFERENCES `catalog_assistant_supplier_model` (`id`)
        ON UPDATE CASCADE
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- catalog_assistant_deposit
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `catalog_assistant_deposit`;

CREATE TABLE `catalog_assistant_deposit`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `supplier_model_id` INTEGER,
    `model_name` VARCHAR(100),
    `files` MEDIUMTEXT NOT NULL,
    `simulation_job_id` INTEGER,
    `simulation_fingerprint` VARCHAR(64),
    `simulated_at` TIMESTAMP NULL,
    `import_job_id` INTEGER,
    `files_held_at` TIMESTAMP NULL,
    `category_exclusions` TEXT,
    `admin_id` INTEGER,
    `created_at` TIMESTAMP NULL,
    `updated_at` TIMESTAMP NULL,
    PRIMARY KEY (`id`),
    INDEX `idx_catalog_assistant_deposit_created_at` (`created_at`),
    INDEX `fi_catalog_assistant_deposit_model` (`supplier_model_id`),
    CONSTRAINT `fk_catalog_assistant_deposit_model`
        FOREIGN KEY (`supplier_model_id`)
        REFERENCES `catalog_assistant_supplier_model` (`id`)
        ON UPDATE CASCADE
        ON DELETE SET NULL
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- catalog_assistant_analysis_run
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `catalog_assistant_analysis_run`;

CREATE TABLE `catalog_assistant_analysis_run`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `deposit_id` INTEGER NOT NULL,
    `status` VARCHAR(16) NOT NULL,
    `locale` VARCHAR(10) NOT NULL,
    `outcome` MEDIUMTEXT,
    `error` VARCHAR(255),
    `error_parameters` TEXT,
    `retry_later` TINYINT(1) DEFAULT 0 NOT NULL,
    `owner_token` VARCHAR(64),
    `heartbeat_at` TIMESTAMP NULL,
    `admin_id` INTEGER,
    `series_id` INTEGER,
    `created_at` TIMESTAMP NULL,
    `updated_at` TIMESTAMP NULL,
    PRIMARY KEY (`id`),
    INDEX `idx_catalog_assistant_analysis_run_deposit` (`deposit_id`, `id`),
    INDEX `idx_catalog_assistant_analysis_run_series` (`series_id`),
    CONSTRAINT `fk_catalog_assistant_analysis_run_deposit`
        FOREIGN KEY (`deposit_id`)
        REFERENCES `catalog_assistant_deposit` (`id`)
        ON UPDATE CASCADE
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- catalog_assistant_feature_run
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `catalog_assistant_feature_run`;

CREATE TABLE `catalog_assistant_feature_run`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `supplier_model_id` INTEGER NOT NULL,
    `deposit_id` INTEGER NOT NULL,
    `locales` TEXT NOT NULL,
    `mapping_table` VARCHAR(255),
    `status` VARCHAR(16) NOT NULL,
    `error` VARCHAR(255),
    `error_parameters` TEXT,
    `retry_later` TINYINT(1) DEFAULT 0 NOT NULL,
    `owner_token` VARCHAR(64),
    `heartbeat_at` TIMESTAMP NULL,
    `proposal_id` INTEGER,
    `admin_id` INTEGER,
    `created_at` TIMESTAMP NULL,
    `updated_at` TIMESTAMP NULL,
    PRIMARY KEY (`id`),
    INDEX `idx_catalog_assistant_feature_run_model` (`supplier_model_id`, `id`),
    INDEX `idx_catalog_assistant_feature_run_deposit` (`deposit_id`),
    CONSTRAINT `fk_catalog_assistant_feature_run_model`
        FOREIGN KEY (`supplier_model_id`)
        REFERENCES `catalog_assistant_supplier_model` (`id`)
        ON UPDATE CASCADE
        ON DELETE CASCADE,
    CONSTRAINT `fk_catalog_assistant_feature_run_deposit`
        FOREIGN KEY (`deposit_id`)
        REFERENCES `catalog_assistant_deposit` (`id`)
        ON UPDATE CASCADE
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- catalog_assistant_import_run
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `catalog_assistant_import_run`;

CREATE TABLE `catalog_assistant_import_run`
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
    `withdraw_absent` TINYINT(1) DEFAULT 0 NOT NULL,
    `announced_absent` INTEGER,
    `created_at` TIMESTAMP NULL,
    `updated_at` TIMESTAMP NULL,
    PRIMARY KEY (`id`),
    INDEX `idx_catalog_assistant_import_run_deposit` (`deposit_id`, `id`),
    CONSTRAINT `fk_catalog_assistant_import_run_deposit`
        FOREIGN KEY (`deposit_id`)
        REFERENCES `catalog_assistant_deposit` (`id`)
        ON UPDATE CASCADE
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- catalog_assistant_file_list
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `catalog_assistant_file_list`;

CREATE TABLE `catalog_assistant_file_list`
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
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

-- ---------------------------------------------------------------------
-- catalog_assistant_file_reference
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS `catalog_assistant_file_reference`;

CREATE TABLE `catalog_assistant_file_reference`
(
    `list_id` INTEGER NOT NULL,
    `reference` VARCHAR(255) NOT NULL,
    PRIMARY KEY (`list_id`,`reference`),
    CONSTRAINT `fk_catalog_assistant_file_reference_list`
        FOREIGN KEY (`list_id`)
        REFERENCES `catalog_assistant_file_list` (`id`)
        ON UPDATE CASCADE
        ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_general_ci' ROW_FORMAT=DYNAMIC;

# This restores the fkey checks, after having unset them earlier
SET FOREIGN_KEY_CHECKS = 1;
