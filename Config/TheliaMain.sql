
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
    `headers` TEXT NOT NULL,
    `file_patterns` TEXT NOT NULL,
    `files` TEXT NOT NULL,
    `join_key` VARCHAR(255) NOT NULL,
    `decimal_separator` VARCHAR(1),
    `profile_id` INTEGER,
    `profile` TEXT NOT NULL,
    `dictionaries` TEXT NOT NULL,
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
    `created_at` TIMESTAMP NULL,
    `updated_at` TIMESTAMP NULL,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `catalog_assistant_sheet_state_product_unique` (`product_id`),
    INDEX `idx_catalog_assistant_sheet_state_state` (`state`),
    INDEX `fi_catalog_assistant_sheet_state_model` (`supplier_model_id`),
    CONSTRAINT `fk_catalog_assistant_sheet_state_product`
        FOREIGN KEY (`product_id`)
        REFERENCES `product` (`id`)
        ON UPDATE CASCADE
        ON DELETE CASCADE,
    CONSTRAINT `fk_catalog_assistant_sheet_state_model`
        FOREIGN KEY (`supplier_model_id`)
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
    `proposed_model` TEXT,
    `pending_marks` TEXT,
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
    `proposal` TEXT NOT NULL,
    `given_answer` TEXT,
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
# This restores the fkey checks, after having unset them earlier
SET FOREIGN_KEY_CHECKS = 1;
