-- ================================================================
-- Centrix ERP DATABASE SCHEMA  v3.0
-- ================================================================
-- Engine    : MySQL 8.0+  |  Collation: utf8mb4_0900_ai_ci
--
-- PRICING (application layer):
--   Wholesale line: (unit_price + wholesale_markup) * qty
--   Retail line:    (unit_price / uom.conversion_factor) * qty + markup
--
-- STOCK:
--   Ledger: inventory_transactions (always base units)
--   Cache:  current_stock per branch (shop_quantity + store_quantity)
--   location on each transaction: 'shop' | 'store'
--
-- CHANNELS (sales.channel) — same cart/checkout services, different clients:
--   pos     = POS terminal (cashiers)
--   mobile  = van / route salesperson app
--   backend = admin / warehouse / small-shop sales module (no till)
--
-- DEPLOYMENT (organizations.deployment_profile + enabled_modules JSON):
--   small_shop        = backend sales + inventory; no POS/mobile
--   wholesale_retail  = full stack: POS + mobile + backend + HR
--   distribution      = backend + mobile + warehouse fulfillment; no POS
--
-- CUSTOMERS: debtors + route customers only (no walk-ins)
--   Walk-in name: sales.customer_name_override
--
-- ================================================================

SET FOREIGN_KEY_CHECKS = 0;

-- ================================================================
-- SECTION 1: PLATFORM
-- ================================================================

DROP TABLE IF EXISTS organizations;
CREATE TABLE organizations (
    id              INT           PRIMARY KEY AUTO_INCREMENT,
    company_code    VARCHAR(45)   UNIQUE NOT NULL,
    company_code_aliases JSON     NULL,
    logo            VARCHAR(200),
    org_name        VARCHAR(200)  NOT NULL,
    business_type   VARCHAR(100),
    business_category VARCHAR(20) NOT NULL DEFAULT 'other',
    product_catalogue_mode VARCHAR(20) NOT NULL DEFAULT 'standard',
    billing_cycle_preference VARCHAR(16) NOT NULL DEFAULT 'both',
    org_email       VARCHAR(200)  NOT NULL,
    primary_tel     VARCHAR(45)   NOT NULL,
    secondary_tel   VARCHAR(45),
    addn_tel1       VARCHAR(45),
    addn_tel2       VARCHAR(45),
    org_address     VARCHAR(400)  NOT NULL,
    org_pin         VARCHAR(45),
    vat_regno            VARCHAR(50),
    additional_info      TEXT          NULL,
    deployment_profile   VARCHAR(60) NOT NULL DEFAULT 'wholesale_retail',
    -- Profiles: small_shop, wholesale_retail, distribution, supermarket, custom, hotel_bar, …
    enabled_modules      JSON          NULL,  -- override profile defaults per module key
    module_settings      JSON          NULL,  -- per-module options (auto truck, stages, etc.)
    created_at           TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    updated_at           TIMESTAMP     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_deployment_profile (deployment_profile)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP TABLE IF EXISTS branches;
CREATE TABLE branches (
    id             INT           PRIMARY KEY AUTO_INCREMENT,
    organization_id INT          NOT NULL,
    branch_code    VARCHAR(45)   NOT NULL,
    branch_name    VARCHAR(200)  NOT NULL,
    branch_address VARCHAR(400),
    branch_phone   VARCHAR(45),
    branch_email   VARCHAR(200),
    branch_type    ENUM('supermarket','wholesale','retail','distribution','small_shop')
                   NOT NULL DEFAULT 'retail',
    is_active      BOOLEAN       DEFAULT TRUE,
    settings       JSON,         -- stock_alert_mode, global_low_stock_threshold, default_sale_location
    created_at     TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    updated_at     TIMESTAMP     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (organization_id) REFERENCES organizations(id),
    UNIQUE KEY uq_org_branch_code (organization_id, branch_code),
    INDEX idx_branch_type (branch_type),
    INDEX idx_is_active   (is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP TABLE IF EXISTS roles;
CREATE TABLE roles (
    id          INT           PRIMARY KEY AUTO_INCREMENT,
    role_name   VARCHAR(250)  UNIQUE NOT NULL,
    scope       ENUM('org','branch') NOT NULL DEFAULT 'branch',
    is_active   BOOLEAN       DEFAULT TRUE,
    created_at  TIMESTAMP     DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP TABLE IF EXISTS permissions;
CREATE TABLE permissions (
    id              INT           PRIMARY KEY AUTO_INCREMENT,
    permission_name VARCHAR(100)  UNIQUE NOT NULL,
    permission_code VARCHAR(50)   UNIQUE NOT NULL,
    module          VARCHAR(50)   NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP TABLE IF EXISTS role_permissions;
CREATE TABLE role_permissions (
    role_id       INT NOT NULL,
    permission_id INT NOT NULL,
    PRIMARY KEY (role_id, permission_id),
    FOREIGN KEY (role_id)       REFERENCES roles(id)       ON DELETE CASCADE,
    FOREIGN KEY (permission_id) REFERENCES permissions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP TABLE IF EXISTS user_permission_overrides;
CREATE TABLE user_permission_overrides (
    user_id       INT NOT NULL,
    permission_id INT NOT NULL,
    effect        ENUM('grant','deny') NOT NULL,
    PRIMARY KEY (user_id, permission_id),
    FOREIGN KEY (user_id)       REFERENCES users(id)       ON DELETE CASCADE,
    FOREIGN KEY (permission_id) REFERENCES permissions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP TABLE IF EXISTS users;
CREATE TABLE users (
    id             INT           PRIMARY KEY AUTO_INCREMENT,
    organization_id INT          NOT NULL,
    branch_id      INT           NULL,
    role_id        INT           NOT NULL,
    username       VARCHAR(50)   NOT NULL,
    email          VARCHAR(255),
    password       VARCHAR(255)  NOT NULL,
    full_name      VARCHAR(200)  NOT NULL,
    is_admin       TINYINT       DEFAULT 0,
    is_super_admin TINYINT       DEFAULT 0,
    access_scope   ENUM('org','branch') NOT NULL DEFAULT 'org',
    is_mobile_user TINYINT       DEFAULT 0,
    login_channels JSON          NULL,
    mobile_order_scope ENUM('route_only','normal_only','both') NULL DEFAULT 'both',
    assigned_route_id INT         NULL,
    is_active      BOOLEAN       DEFAULT TRUE,
    last_login     TIMESTAMP     NULL,
    created_at     TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    updated_at     TIMESTAMP     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_by     INT           NULL,
    deleted_at     TIMESTAMP     NULL,
    FOREIGN KEY (organization_id) REFERENCES organizations(id),
    FOREIGN KEY (branch_id)     REFERENCES branches(id),
    FOREIGN KEY (role_id)         REFERENCES roles(id),
    FOREIGN KEY (deleted_by)      REFERENCES users(id),
    UNIQUE KEY uq_org_username (organization_id, username),
    INDEX idx_username   (username),
    INDEX idx_is_mobile  (is_mobile_user),
    INDEX idx_is_active  (is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP TABLE IF EXISTS personal_access_tokens;
CREATE TABLE personal_access_tokens (
    id                  BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    tokenable_type      VARCHAR(255)    NOT NULL,
    tokenable_id        BIGINT UNSIGNED NOT NULL,
    organization_id     INT             NULL,
    user_membership_id  BIGINT UNSIGNED NULL,
    login_channel       VARCHAR(20)     NOT NULL DEFAULT 'backoffice',
    name                VARCHAR(255)    NOT NULL,
    token               VARCHAR(64)     NOT NULL,
    abilities           TEXT            NULL,
    last_used_at        TIMESTAMP       NULL,
    expires_at          TIMESTAMP       NULL,
    created_at          TIMESTAMP       NULL,
    updated_at          TIMESTAMP       NULL,
    UNIQUE KEY personal_access_tokens_token_unique (token),
    INDEX personal_access_tokens_tokenable_index (tokenable_type, tokenable_id),
    INDEX personal_access_tokens_expires_at_index (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP TABLE IF EXISTS tills;
CREATE TABLE tills (
    id              INT           PRIMARY KEY AUTO_INCREMENT,
    branch_id       INT           NOT NULL,
    till_number     VARCHAR(200)  NOT NULL,
    till_name       VARCHAR(200)  NULL,
    description     TEXT          NULL,
    is_active       BOOLEAN       DEFAULT TRUE,
    ip_address      VARCHAR(45)   UNIQUE,
    cashier_id      INT           NULL,
    lock_mode       VARCHAR(20)   NULL,
    created_at      TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    updated_at      TIMESTAMP     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (branch_id)  REFERENCES branches(id),
    FOREIGN KEY (cashier_id) REFERENCES users(id),
    INDEX idx_branch_id  (branch_id),
    INDEX idx_cashier_id (cashier_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP TABLE IF EXISTS till_float_sessions;
CREATE TABLE till_float_sessions (
    id               BIGINT        PRIMARY KEY AUTO_INCREMENT,
    till_id          INT           NOT NULL,
    branch_id        INT           NOT NULL,
    cashier_id       INT           NOT NULL,
    handed_over_from BIGINT        NULL,
    handed_over_at   TIMESTAMP     NULL,
    session_date     DATE          NOT NULL,
    working_amount   INT           NOT NULL DEFAULT 0,
    float_breakdown  JSON,
    closing_amount   DECIMAL(10,2) NULL,
    expected_amount  DECIMAL(10,2) NULL,
    cash_sales       DECIMAL(10,2) DEFAULT 0,
    expenses_total   DECIMAL(10,2) DEFAULT 0,
    opened_at        TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    suspended_at     TIMESTAMP     NULL,
    closed_at        TIMESTAMP     NULL,
    status           ENUM('open','closed','suspended') DEFAULT 'open',
    notes            TEXT,
    FOREIGN KEY (till_id)    REFERENCES tills(id),
    FOREIGN KEY (branch_id)  REFERENCES branches(id),
    FOREIGN KEY (cashier_id) REFERENCES users(id),
    INDEX idx_till_id      (till_id),
    INDEX idx_cashier_id   (cashier_id),
    INDEX idx_session_date (session_date),
    INDEX idx_status       (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ================================================================
-- SECTION 2: CATALOGUE
-- ================================================================

DROP TABLE IF EXISTS suppliers;
CREATE TABLE suppliers (
    id              INT           PRIMARY KEY AUTO_INCREMENT,
    supplier_code   VARCHAR(50)   NOT NULL,
    supplier_name   VARCHAR(200)  NOT NULL,
    contact_person  VARCHAR(200),
    email           VARCHAR(100),
    phone           VARCHAR(45),
    alternate_phone VARCHAR(45),
    address         TEXT,
    town            VARCHAR(100),
    tax_pin         VARCHAR(45),
    terms_of_payment VARCHAR(45),
    additional_info TEXT,
    contacts        JSON,         -- [{ "label","phone","email" }, ...]
    organization_id INT           NULL,
    branch_id       INT           NULL,
    is_active       BOOLEAN       DEFAULT TRUE,
    created_by      INT           NULL,
    created_at      TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    updated_at      TIMESTAMP     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_by      INT           NULL,
    deleted_at      TIMESTAMP     NULL,
    FOREIGN KEY (created_by)      REFERENCES users(id),
    FOREIGN KEY (organization_id) REFERENCES organizations(id),
    FOREIGN KEY (branch_id) REFERENCES branches(id),
    UNIQUE KEY uq_org_supplier_code (organization_id, supplier_code),
    INDEX idx_is_active (is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP TABLE IF EXISTS vats;
CREATE TABLE vats (
    id             INT           PRIMARY KEY AUTO_INCREMENT,
    vat_code       VARCHAR(20)   UNIQUE NOT NULL,
    vat_name       VARCHAR(100)  NOT NULL,
    vat_percentage DECIMAL(5,2)  NOT NULL,
    is_active      BOOLEAN       DEFAULT TRUE,
    created_by     INT           NULL,
    created_at     TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP TABLE IF EXISTS uoms;
CREATE TABLE uoms (
    id                INT           PRIMARY KEY AUTO_INCREMENT,
    conversion_factor FLOAT         NOT NULL DEFAULT 1,
    full_name         VARCHAR(200)  NOT NULL,
    measure_name      VARCHAR(120)  NULL,
    small_packaging_label VARCHAR(45) NULL,
    middle_packaging_label VARCHAR(45) NULL,
    middle_factor     FLOAT         NULL,
    uom_type          VARCHAR(45)   NOT NULL,
    is_base_unit      BOOLEAN       DEFAULT FALSE,
    is_active         BOOLEAN       DEFAULT TRUE,
    created_by        INT           NULL,
    deleted_by        INT           NULL,
    deleted_at        DATETIME      NULL,
    created_at        TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (created_by) REFERENCES users(id),
    FOREIGN KEY (deleted_by) REFERENCES users(id),
    INDEX idx_is_active (is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP TABLE IF EXISTS categories;
CREATE TABLE categories (
    id            INT           PRIMARY KEY AUTO_INCREMENT,
    category_name VARCHAR(200)  NOT NULL,
    created_by    INT           NULL,
    created_at    TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    updated_at    TIMESTAMP     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP TABLE IF EXISTS sub_categories;
CREATE TABLE sub_categories (
    id               INT           PRIMARY KEY AUTO_INCREMENT,
    category_id      INT           NOT NULL,
    subcategory_name VARCHAR(200)  NOT NULL,
    created_by       INT           NULL,
    created_at       TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (category_id) REFERENCES categories(id),
    FOREIGN KEY (created_by)  REFERENCES users(id),
    INDEX idx_category_id (category_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP TABLE IF EXISTS products;
CREATE TABLE products (
    id                      INT           PRIMARY KEY AUTO_INCREMENT,
    product_code            VARCHAR(200)  NOT NULL,
    product_name            VARCHAR(200)  NOT NULL,
    style_code              VARCHAR(80)   NULL,
    size_label              VARCHAR(40)   NULL,
    subcategory_id          INT           NOT NULL,
    unit_id                 INT           NOT NULL,
    unit_price              FLOAT         NULL,
    last_selling_price      FLOAT         DEFAULT 0,
    last_cost_price         FLOAT,
    discount_type           ENUM('fixed','percentage') DEFAULT 'percentage',
    discount_percentage     FLOAT         NOT NULL DEFAULT 0,
    discount_value          FLOAT         DEFAULT 0,
    product_weight          DOUBLE,
    product_volume_m3       DECIMAL(12,6) NULL,
    stock_in_shop           FLOAT         NOT NULL DEFAULT 0,
    stock_in_store          FLOAT         DEFAULT 0,
    supplier_id             INT,
    sell_on_retail          TINYINT       DEFAULT 0,
    sell_by_amount          BOOLEAN       NOT NULL DEFAULT FALSE,
    is_service              BOOLEAN       NOT NULL DEFAULT FALSE,
    uses_expenses           BOOLEAN       NOT NULL DEFAULT FALSE,
    sell_by_amount_quantity DECIMAL(18,4) NULL,
    sell_by_amount_price    DECIMAL(12,2) NULL,
    extra_attributes        JSON          NULL,
    manage_stock            BOOLEAN       NOT NULL DEFAULT TRUE,
    track_imei              BOOLEAN       NOT NULL DEFAULT FALSE,
    vat_id                  INT           NOT NULL,
    organization_id         INT           NOT NULL,
    branch_id               INT           NULL,
    reorder_point           DECIMAL(10,2) DEFAULT 0,
    low_stock_alert_enabled BOOLEAN       DEFAULT TRUE,
    created_by              INT           NULL,
    updated_by              INT           NULL,
    created_at              TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    updated_at              TIMESTAMP     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at              DATETIME      NULL,
    deleted_by              INT           NULL,
    FOREIGN KEY (subcategory_id)  REFERENCES sub_categories(id),
    FOREIGN KEY (unit_id)         REFERENCES uoms(id),
    FOREIGN KEY (vat_id)          REFERENCES vats(id),
    FOREIGN KEY (supplier_id)     REFERENCES suppliers(id),
    FOREIGN KEY (organization_id) REFERENCES organizations(id),
    FOREIGN KEY (branch_id)         REFERENCES branches(id),
    FOREIGN KEY (created_by)      REFERENCES users(id),
    FOREIGN KEY (updated_by)      REFERENCES users(id),
    UNIQUE KEY uq_org_product_code (organization_id, product_code),
    INDEX idx_product_code (product_code),
    INDEX idx_subcategory_id (subcategory_id),
    INDEX idx_deleted_at   (deleted_at),
    INDEX idx_products_org_branch (organization_id, branch_id),
    INDEX products_org_style_code_idx (organization_id, style_code),
    INDEX products_org_size_label_idx (organization_id, size_label)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE product_attribute_definitions (
    id              BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    organization_id INT           NOT NULL,
    branch_id       INT           NOT NULL,
    attribute_key   VARCHAR(48)   NOT NULL,
    label           VARCHAR(64)   NOT NULL,
    value_type      VARCHAR(16)   NOT NULL DEFAULT 'text',
    enabled         BOOLEAN       NOT NULL DEFAULT TRUE,
    is_required     BOOLEAN       NOT NULL DEFAULT FALSE,
    sort_order      SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    created_at      TIMESTAMP     NULL,
    updated_at      TIMESTAMP     NULL,
    FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE,
    FOREIGN KEY (branch_id) REFERENCES branches(id) ON DELETE CASCADE,
    UNIQUE KEY product_attribute_definition_org_branch_key_unique
        (organization_id, branch_id, attribute_key),
    INDEX product_attribute_definition_branch_enabled_order_idx
        (organization_id, branch_id, enabled, sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP TABLE IF EXISTS retail_package_settings;
CREATE TABLE retail_package_settings (
    id                     INT           PRIMARY KEY AUTO_INCREMENT,
    product_code           VARCHAR(200)  NOT NULL,
    organization_id        INT           NULL,
    product_id             INT           NULL,
    backfill_source_id     INT           NULL,
    max_qty_measure        FLOAT,
    markup_price           FLOAT         DEFAULT 0,
    min_uom_measure        VARCHAR(45),
    wholesale_qty_measure  FLOAT         DEFAULT 0,
    wholesale_markup_price FLOAT         DEFAULT 0,
    max_uom_measure        VARCHAR(45),
    pricing_tiers          JSON          NULL,
    sell_retail_packages_only BOOLEAN    NOT NULL DEFAULT FALSE,
    enable_retail_package_quantity_selection BOOLEAN NOT NULL DEFAULT FALSE,
    created_at             TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_product_code (product_code),
    INDEX rps_org_product_idx (organization_id, product_code),
    INDEX rps_product_id_idx (product_id),
    UNIQUE KEY uq_rps_org_product_code (organization_id, product_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP TABLE IF EXISTS price_history;
CREATE TABLE price_history (
    id              BIGINT        PRIMARY KEY AUTO_INCREMENT,
    product_code    VARCHAR(200)  NOT NULL,
    unit_price      DECIMAL(10,2) NOT NULL,
    cost_price      DECIMAL(10,2) NOT NULL,
    discount_pct    DECIMAL(10,2) DEFAULT 0,
    changed_by      INT           NOT NULL,
    organization_id INT           NOT NULL,
    branch_id       INT           NULL,
    changed_at      TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (changed_by)      REFERENCES users(id),
    FOREIGN KEY (organization_id) REFERENCES organizations(id),
    INDEX idx_product_code (product_code),
    INDEX idx_changed_at   (changed_at),
    INDEX price_history_org_branch_changed_idx (organization_id, branch_id, changed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP TABLE IF EXISTS hospitality_recipe_ingredients;
DROP TABLE IF EXISTS hospitality_recipes;
CREATE TABLE hospitality_recipes (
    id                  BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    organization_id     INT           NOT NULL,
    branch_id           INT           NULL,
    menu_product_code   VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci NOT NULL,
    deduct_mode         VARCHAR(16)   NOT NULL DEFAULT 'recipe',
    is_active           BOOLEAN       NOT NULL DEFAULT TRUE,
    notes               VARCHAR(255)  NULL,
    created_at          TIMESTAMP     NULL,
    updated_at          TIMESTAMP     NULL,
    FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE,
    UNIQUE KEY hosp_recipe_menu_uq (organization_id, menu_product_code),
    INDEX hosp_recipe_active_idx (organization_id, is_active),
    INDEX hosp_recipe_org_branch_idx (organization_id, branch_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE hospitality_recipe_ingredients (
    id                       BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    recipe_id                BIGINT UNSIGNED NOT NULL,
    organization_id          INT              NOT NULL,
    ingredient_product_code  VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci NOT NULL,
    quantity                 DECIMAL(14,4)    NOT NULL,
    waste_percent            DECIMAL(8,2)     NOT NULL DEFAULT 0,
    sort_order               SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    created_at               TIMESTAMP        NULL,
    updated_at               TIMESTAMP        NULL,
    FOREIGN KEY (recipe_id) REFERENCES hospitality_recipes(id) ON DELETE CASCADE,
    FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE,
    UNIQUE KEY hosp_recipe_ing_uq (recipe_id, ingredient_product_code),
    INDEX hosp_recipe_ing_org_idx (organization_id, ingredient_product_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ================================================================
-- SECTION 3: ROUTES & CUSTOMERS
-- ================================================================

DROP TABLE IF EXISTS routes;
CREATE TABLE routes (
    id                 INT           PRIMARY KEY AUTO_INCREMENT,
    organization_id    INT           NOT NULL,
    route_name         VARCHAR(255)  NOT NULL,
    route_markup_price INT           DEFAULT 0,
    direction          VARCHAR(45),
    is_active          BOOLEAN       DEFAULT TRUE,
    created_at         TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (organization_id) REFERENCES organizations(id),
    UNIQUE KEY uq_org_route_name (organization_id, route_name),
    INDEX idx_is_active (is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP TABLE IF EXISTS customers;
CREATE TABLE customers (
    id                BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    customer_num      INT           NOT NULL,
    branch_id         INT           NOT NULL,
    organization_id   INT           NOT NULL,
    customer_name     VARCHAR(200)  NOT NULL,
    customer_type     ENUM('debtor','route','regular') NOT NULL DEFAULT 'debtor',
    phone_number      VARCHAR(45),
    additional_phone  VARCHAR(45),
    email             VARCHAR(200)  NULL,
    town              VARCHAR(200),
    address           TEXT          NULL,
    latitude          DECIMAL(10,7) NULL,
    longitude         DECIMAL(10,7) NULL,
    shop_image        VARCHAR(255)  NULL,
    route_id          INT           NULL,
    created_by        INT           NOT NULL,
    customer_status   INT           DEFAULT 0,
    kra_pin           VARCHAR(45),
    terms_of_payment  VARCHAR(45),
    credit_limit      DECIMAL(10,2) DEFAULT 0,
    current_balance   DECIMAL(10,2) DEFAULT 0,
    deleted_by        INT           NULL,
    deleted_at        DATE          NULL,
    created_at        TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    updated_at        TIMESTAMP     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (branch_id)       REFERENCES branches(id),
    FOREIGN KEY (organization_id) REFERENCES organizations(id),
    FOREIGN KEY (route_id)        REFERENCES routes(id) ON DELETE SET NULL,
    FOREIGN KEY (created_by)      REFERENCES users(id),
    FOREIGN KEY (deleted_by)      REFERENCES users(id),
    UNIQUE KEY uq_org_customer_num (organization_id, customer_num),
    INDEX idx_phone         (phone_number),
    INDEX idx_branch_id     (branch_id),
    INDEX idx_route_id      (route_id),
    INDEX idx_customer_type (customer_type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ================================================================
-- SECTION 4: INVENTORY
-- ================================================================

DROP TABLE IF EXISTS current_stock;
CREATE TABLE current_stock (
    product_code    VARCHAR(200)  NOT NULL,
    branch_id       INT           NOT NULL,
    shop_quantity   FLOAT         NOT NULL DEFAULT 0,
    store_quantity  FLOAT         NOT NULL DEFAULT 0,
    last_updated    TIMESTAMP     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (product_code, branch_id),
    FOREIGN KEY (branch_id)    REFERENCES branches(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP TABLE IF EXISTS inventory_transactions;
CREATE TABLE inventory_transactions (
    id               BIGINT        PRIMARY KEY AUTO_INCREMENT,
    branch_id        INT           NOT NULL,
    product_code     VARCHAR(200)  NOT NULL,
    stock_location   ENUM('shop','store') NOT NULL DEFAULT 'shop',
    transaction_type ENUM(
        'PURCHASE','POS_SALE','MOBILE_SALE','BACKEND_SALE','RETURN',
        'DAMAGE','ADJUSTMENT','STOCK_TAKE','TRANSFER','WRITE_OFF','SUPPLIER_RETURN'
    ) NOT NULL,
    reference_type   VARCHAR(50),
    reference_id     BIGINT,
    quantity_change  FLOAT         NOT NULL,
    quantity_before  FLOAT         NOT NULL,
    quantity_after   FLOAT         NOT NULL,
    unit_cost        DECIMAL(10,2),
    notes            TEXT,
    created_by       INT           NOT NULL,
    created_at       TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (branch_id)     REFERENCES branches(id),
    FOREIGN KEY (created_by)    REFERENCES users(id),
    INDEX idx_branch_product   (branch_id, product_code),
    INDEX idx_transaction_type (transaction_type),
    INDEX idx_reference        (reference_type, reference_id),
    INDEX idx_created_at       (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE serialized_inventory_units (
    id               BIGINT        PRIMARY KEY AUTO_INCREMENT,
    organization_id  BIGINT        NOT NULL,
    product_code     VARCHAR(100)  NOT NULL,
    branch_id        BIGINT        NOT NULL,
    stock_location   VARCHAR(16)   NOT NULL,
    status           VARCHAR(20)   NOT NULL DEFAULT 'available',
    assigned_user_id BIGINT        NULL,
    sale_id          BIGINT        NULL,
    sale_item_id     BIGINT        NULL,
    created_by       BIGINT        NULL,
    created_at       TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    updated_at       TIMESTAMP     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX serial_units_stock_lookup_idx
        (organization_id, product_code, branch_id, stock_location, status),
    INDEX serial_units_rep_lookup_idx (organization_id, assigned_user_id, status),
    INDEX serial_units_sale_status_idx (sale_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE serialized_inventory_identifiers (
    id               BIGINT        PRIMARY KEY AUTO_INCREMENT,
    organization_id  BIGINT        NOT NULL,
    unit_id          BIGINT        NOT NULL,
    slot             TINYINT       NOT NULL,
    imei             VARCHAR(16)   NOT NULL,
    normalized_imei  CHAR(15)      NOT NULL,
    created_at       TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY serial_identifiers_org_imei_unique (organization_id, normalized_imei),
    UNIQUE KEY serial_identifiers_unit_slot_unique (unit_id, slot),
    INDEX serial_identifiers_unit_idx (organization_id, unit_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE serialized_inventory_movements (
    id               BIGINT        PRIMARY KEY AUTO_INCREMENT,
    organization_id  BIGINT        NOT NULL,
    unit_id          BIGINT        NOT NULL,
    movement_type    VARCHAR(32)   NOT NULL,
    from_branch_id   BIGINT        NULL,
    to_branch_id     BIGINT        NULL,
    from_location    VARCHAR(16)   NULL,
    to_location      VARCHAR(16)   NULL,
    from_user_id     BIGINT        NULL,
    to_user_id       BIGINT        NULL,
    sale_id          BIGINT        NULL,
    reference_type   VARCHAR(40)   NULL,
    reference_id     BIGINT        NULL,
    created_by       BIGINT        NULL,
    created_at       TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    INDEX serial_movements_unit_history_idx (organization_id, unit_id, created_at),
    INDEX serial_movements_type_date_idx (organization_id, movement_type, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DELIMITER $$
DROP TRIGGER IF EXISTS trg_sync_stock$$
CREATE TRIGGER trg_sync_stock
AFTER INSERT ON inventory_transactions
FOR EACH ROW
BEGIN
    INSERT INTO current_stock (product_code, branch_id, shop_quantity, store_quantity)
    VALUES (
        NEW.product_code,
        NEW.branch_id,
        IF(NEW.stock_location = 'shop', NEW.quantity_after, 0),
        IF(NEW.stock_location = 'store', NEW.quantity_after, 0)
    )
    ON DUPLICATE KEY UPDATE
        shop_quantity  = IF(NEW.stock_location = 'shop', NEW.quantity_after, shop_quantity),
        store_quantity = IF(NEW.stock_location = 'store', NEW.quantity_after, store_quantity),
        last_updated   = CURRENT_TIMESTAMP;
END$$
DELIMITER ;

DROP TABLE IF EXISTS branch_stock_transfers;
CREATE TABLE branch_stock_transfers (
    id               BIGINT        PRIMARY KEY AUTO_INCREMENT,
    organization_id  INT           NOT NULL,
    from_branch_id   INT           NOT NULL,
    to_branch_id     INT           NOT NULL,
    product_code     VARCHAR(200)  NOT NULL,
    quantity         DOUBLE        NOT NULL,
    from_location    ENUM('shop','store') NOT NULL DEFAULT 'store',
    to_location      ENUM('shop','store') NOT NULL DEFAULT 'store',
    notes            TEXT          NULL,
    status           VARCHAR(20)   NOT NULL DEFAULT 'completed',
    created_by       INT           NOT NULL,
    accepted_by      INT           NULL,
    accepted_at      TIMESTAMP     NULL,
    created_at       TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_org_created (organization_id, created_at),
    INDEX idx_branch_pair (from_branch_id, to_branch_id),
    INDEX branch_stock_transfer_acceptance_lookup (organization_id, to_branch_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP TABLE IF EXISTS stock_movement_history;
CREATE TABLE stock_movement_history (
    id              BIGINT        PRIMARY KEY AUTO_INCREMENT,
    product_code    VARCHAR(200)  NOT NULL,
    branch_id       INT           NOT NULL,
    quantity_moved  DOUBLE        NOT NULL,
    from_location   ENUM('shop','store') NOT NULL,
    to_location     ENUM('shop','store') NOT NULL,
    moved_by        INT           NOT NULL,
    move_status     INT           DEFAULT 0,
    created_at      TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (branch_id)    REFERENCES branches(id),
    FOREIGN KEY (moved_by)     REFERENCES users(id),
    INDEX idx_product_code (product_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP TABLE IF EXISTS damages;
CREATE TABLE damages (
    id              INT           PRIMARY KEY AUTO_INCREMENT,
    product_code    VARCHAR(200)  NOT NULL,
    branch_id       INT           NOT NULL,
    quantity        DOUBLE        NOT NULL,
    package_type    ENUM('full_package','partial','pieces') NOT NULL DEFAULT 'partial',
    uom_label       VARCHAR(45),
    stock_location  ENUM('shop','store') NOT NULL DEFAULT 'shop',
    reason          TEXT,
    reported_by     INT           NOT NULL,
    created_at      TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (branch_id)    REFERENCES branches(id),
    FOREIGN KEY (reported_by)  REFERENCES users(id),
    INDEX idx_product_code (product_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP TABLE IF EXISTS stock_receipts;
CREATE TABLE stock_receipts (
    id              INT           PRIMARY KEY AUTO_INCREMENT,
    product_code    VARCHAR(200)  NOT NULL,
    branch_id       INT           NOT NULL,
    organization_id INT           NOT NULL,
    units_received  FLOAT         NOT NULL,
    stock_location  ENUM('shop','store') NOT NULL DEFAULT 'store',
    invoice_number  VARCHAR(45),
    batch_no        VARCHAR(100)  NULL,
    expiry_date     DATE          NULL,
    cost_price      FLOAT,
    received_by     INT           NOT NULL,
    created_at      TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (branch_id)       REFERENCES branches(id),
    FOREIGN KEY (organization_id) REFERENCES organizations(id),
    FOREIGN KEY (received_by)     REFERENCES users(id),
    INDEX idx_product_code (product_code),
    INDEX stock_receipts_org_product_id_idx (organization_id, product_code, id),
    INDEX stock_receipts_org_batch_no_idx (organization_id, batch_no)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP TABLE IF EXISTS supplier_return_document_lines;
DROP TABLE IF EXISTS supplier_return_documents;
CREATE TABLE supplier_return_documents (
    id                  BIGINT        PRIMARY KEY AUTO_INCREMENT,
    organization_id     INT           NOT NULL,
    supplier_id         INT           NOT NULL,
    branch_id           INT           NOT NULL,
    source_type         ENUM('lpo','manual') NOT NULL DEFAULT 'manual',
    lpo_no              INT           NULL,
    supplier_invoice_no VARCHAR(100)  NULL,
    reason_scope        ENUM('order','per_product') NOT NULL DEFAULT 'order',
    return_reason       TEXT          NULL,
    notes               TEXT          NULL,
    status              ENUM('pending_approval','approved','rejected') NOT NULL DEFAULT 'pending_approval',
    returned_by         INT           NOT NULL,
    approved_by         INT           NULL,
    approved_at         TIMESTAMP     NULL,
    rejected_by         INT           NULL,
    rejected_at         TIMESTAMP     NULL,
    rejection_reason    TEXT          NULL,
    created_at          TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    updated_at          TIMESTAMP     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_srd_org_status (organization_id, status),
    INDEX idx_srd_supplier_lpo (supplier_id, lpo_no),
    INDEX idx_srd_branch (branch_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE supplier_return_document_lines (
    id                  BIGINT        PRIMARY KEY AUTO_INCREMENT,
    document_id         BIGINT        NOT NULL,
    product_code        VARCHAR(200)  NOT NULL,
    product_name        VARCHAR(200)  NULL,
    quantity            DOUBLE        NOT NULL,
    package_type        ENUM('full_package','partial','pieces') NOT NULL DEFAULT 'partial',
    package_type_label  VARCHAR(100)  NULL,
    uom_label           VARCHAR(45)   NULL,
    stock_location      ENUM('shop','store') NOT NULL DEFAULT 'store',
    reason              TEXT          NULL,
    lpo_txn_id          BIGINT        NULL,
    stock_deduct_qty    DOUBLE        NULL,
    created_at          TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    updated_at          TIMESTAMP     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (document_id) REFERENCES supplier_return_documents(id) ON DELETE CASCADE,
    INDEX idx_srdl_product (product_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP TABLE IF EXISTS supplier_returns;
CREATE TABLE supplier_returns (
    id              BIGINT        PRIMARY KEY AUTO_INCREMENT,
    supplier_id     INT           NOT NULL,
    branch_id       INT           NOT NULL,
    product_code    VARCHAR(200)  NOT NULL,
    quantity        FLOAT         NOT NULL,
    package_type    ENUM('full_package','partial','pieces') NOT NULL DEFAULT 'partial',
    uom_label       VARCHAR(45),
    stock_location  ENUM('shop','store') NOT NULL DEFAULT 'store',
    reason          TEXT,
    reference_type  VARCHAR(50),
    reference_id    BIGINT,
    returned_by     INT           NOT NULL,
    created_at      TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (supplier_id)  REFERENCES suppliers(id),
    FOREIGN KEY (branch_id)    REFERENCES branches(id),
    FOREIGN KEY (returned_by)  REFERENCES users(id),
    INDEX idx_supplier_id  (supplier_id),
    INDEX idx_product_code (product_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ================================================================
-- SECTION 5: PAYMENTS
-- ================================================================

DROP TABLE IF EXISTS payment_methods;
CREATE TABLE payment_methods (
    id                 INT           PRIMARY KEY AUTO_INCREMENT,
    method_name        VARCHAR(200)  UNIQUE NOT NULL,
    method_code        VARCHAR(20)   UNIQUE NOT NULL,
    requires_reference BOOLEAN       DEFAULT FALSE,
    is_active          BOOLEAN       DEFAULT TRUE,
    branch_id          INT           NULL,
    INDEX idx_payment_methods_branch_id (branch_id),
    CONSTRAINT payment_methods_branch_id_foreign
        FOREIGN KEY (branch_id) REFERENCES branches(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP TABLE IF EXISTS vouchers;
CREATE TABLE vouchers (
    id                  BIGINT        PRIMARY KEY AUTO_INCREMENT,
    organization_id     INT           NOT NULL,
    voucher_code        VARCHAR(50)   NOT NULL,
    voucher_kind        ENUM('discount','payment') NOT NULL DEFAULT 'discount',
    name                VARCHAR(200)  NULL,
    description         TEXT          NULL,
    discount_type       ENUM('fixed','percentage') NOT NULL DEFAULT 'fixed',
    discount_value      DOUBLE        NOT NULL DEFAULT 0,
    initial_balance     DOUBLE        NOT NULL DEFAULT 0,
    balance             DOUBLE        NOT NULL DEFAULT 0,
    min_order_amount    DOUBLE        NOT NULL DEFAULT 0,
    max_redemptions     INT           NULL,
    redemption_count    INT           NOT NULL DEFAULT 0,
    valid_from          DATE          NULL,
    valid_until         DATE          NULL,
    is_active           BOOLEAN       DEFAULT TRUE,
    created_by          INT           NULL,
    created_at          TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    updated_at          TIMESTAMP     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (organization_id) REFERENCES organizations(id),
    FOREIGN KEY (created_by)      REFERENCES users(id),
    UNIQUE KEY uq_org_voucher_code (organization_id, voucher_code),
    INDEX idx_vouchers_org_active (organization_id, is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP TABLE IF EXISTS loyalty_cards;
CREATE TABLE loyalty_cards (
    id                  BIGINT        PRIMARY KEY AUTO_INCREMENT,
    organization_id     INT           NOT NULL,
    customer_num        INT           NOT NULL,
    card_number         VARCHAR(32)   NOT NULL,
    phone_number        VARCHAR(45)   NOT NULL,
    points_balance      DOUBLE        NOT NULL DEFAULT 0,
    is_active           BOOLEAN       DEFAULT TRUE,
    issued_at           DATE          NULL,
    created_by          INT           NULL,
    created_at          TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    updated_at          TIMESTAMP     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (organization_id) REFERENCES organizations(id),
    FOREIGN KEY (organization_id, customer_num) REFERENCES customers(organization_id, customer_num),
    FOREIGN KEY (created_by)      REFERENCES users(id),
    UNIQUE KEY uq_org_loyalty_card (organization_id, card_number),
    INDEX idx_loyalty_phone (organization_id, phone_number),
    INDEX idx_loyalty_customer (organization_id, customer_num)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ================================================================
-- SECTION 6: SALES
-- ================================================================

DROP TABLE IF EXISTS sales;
CREATE TABLE sales (
    id                     BIGINT        PRIMARY KEY AUTO_INCREMENT,
    order_num              INT           NOT NULL,
    pos_order_num          INT UNSIGNED  NULL,
    pos_order_date         DATE          NULL,
    branch_id              INT           NOT NULL,
    organization_id        INT           NOT NULL,
    channel                ENUM('pos','mobile','backend') NOT NULL DEFAULT 'pos',
    payment_status         ENUM('unpaid','partial','paid') NOT NULL DEFAULT 'unpaid',
    amount_paid            DECIMAL(12,2) NOT NULL DEFAULT 0,
    fulfillment_meta       JSON          NULL,  -- vehicle, driver, weights, loading sheet refs
    till_id                INT           NULL,
    float_session_id       BIGINT        NULL,
    cashier_id             INT           NOT NULL,
    customer_num           INT           NULL,
    customer_name_override TEXT,
    route_id               INT           NULL,
    required_date          DATE          NULL,
    delivery_date          DATETIME      NULL,
    status                 ENUM(
        'draft','held','booked','pending','unpaid','processed',
        'pending_payment','paid','delivered','completed','cancelled','expired'
    ) NOT NULL DEFAULT 'draft',
    total_vat              FLOAT         NOT NULL DEFAULT 0,
    order_total            FLOAT         NOT NULL DEFAULT 0,
    order_discount         DOUBLE        NOT NULL DEFAULT 0,
    voucher_payment_amount DOUBLE        NOT NULL DEFAULT 0,
    points_payment_amount  DOUBLE        NOT NULL DEFAULT 0,
    loyalty_card_id        BIGINT        NULL,
    cash                   INT           NOT NULL DEFAULT 0,
    mpesa_amount           INT           DEFAULT 0,
    equity_amount          INT           DEFAULT 0,
    kcb_amount             INT           DEFAULT 0,
    order_change           INT           NOT NULL DEFAULT 0,
    payment_method_code    VARCHAR(45)   DEFAULT 'CASH',
    is_credit_sale         TINYINT       DEFAULT 0,
    stock_balanced         INT           DEFAULT 0,
    receipt_printed        INT           DEFAULT 0,
    comments               TEXT,
    archived               TINYINT       DEFAULT 0,
    deleted_by             INT           NULL,
    deleted_at             TIMESTAMP     NULL,
    created_at             TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    completed_at           TIMESTAMP     NULL,
    cancelled_at           TIMESTAMP     NULL,
    cancelled_by           INT           NULL,
    expired_at             TIMESTAMP     NULL,
    expired_by             INT           NULL,
    FOREIGN KEY (branch_id)        REFERENCES branches(id),
    FOREIGN KEY (organization_id)  REFERENCES organizations(id),
    FOREIGN KEY (till_id)          REFERENCES tills(id),
    FOREIGN KEY (float_session_id) REFERENCES till_float_sessions(id),
    FOREIGN KEY (cashier_id)       REFERENCES users(id),
    FOREIGN KEY (organization_id, customer_num)     REFERENCES customers(organization_id, customer_num),
    FOREIGN KEY (route_id)         REFERENCES routes(id) ON DELETE SET NULL,
    FOREIGN KEY (cancelled_by)     REFERENCES users(id),
    FOREIGN KEY (expired_by)       REFERENCES users(id),
    FOREIGN KEY (deleted_by)       REFERENCES users(id),
    UNIQUE KEY uq_org_order_num (organization_id, order_num),
    UNIQUE KEY uq_pos_daily_order_num (organization_id, cashier_id, pos_order_date, pos_order_num),
    INDEX idx_order_num     (order_num),
    INDEX idx_branch_id     (branch_id),
    INDEX idx_channel       (channel),
    INDEX idx_status        (status),
    INDEX idx_cashier_id    (cashier_id),
    INDEX idx_customer_num  (customer_num),
    INDEX idx_archived      (archived),
    INDEX idx_created_at    (created_at),
    INDEX idx_completed_at   (completed_at),
    INDEX idx_payment_status (payment_status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP TABLE IF EXISTS product_service_components;
CREATE TABLE product_service_components (
    id                      BIGINT        PRIMARY KEY AUTO_INCREMENT,
    organization_id         INT           NOT NULL,
    service_product_code    VARCHAR(200)  NOT NULL,
    component_product_code  VARCHAR(200)  NOT NULL,
    quantity                DECIMAL(18,4) NOT NULL,
    created_at              TIMESTAMP     NULL,
    updated_at              TIMESTAMP     NULL,
    UNIQUE KEY uq_service_component_products (organization_id, service_product_code, component_product_code),
    INDEX idx_service_components_service (organization_id, service_product_code),
    INDEX idx_service_components_component (organization_id, component_product_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP TABLE IF EXISTS sale_items;
CREATE TABLE sale_items (
    id                  BIGINT        PRIMARY KEY AUTO_INCREMENT,
    sale_id             BIGINT        NOT NULL,
    product_code        VARCHAR(200)  NOT NULL,
    product_name        VARCHAR(250)  NULL,
    line_no             INT           NOT NULL DEFAULT 1,
    item_code           VARCHAR(50)   NULL,
    quantity            FLOAT         NOT NULL,
    uom                 VARCHAR(45),
    retail_measure_level VARCHAR(10)    NULL,
    selling_price       FLOAT         NOT NULL,
    discount_given      FLOAT         NOT NULL DEFAULT 0,
    product_vat         FLOAT         NOT NULL DEFAULT 0,
    amount              FLOAT         NOT NULL,
    on_wholesale_retail INT           DEFAULT 0,
    mixture_group_id    VARCHAR(36)   NULL,
    mixture_group_label VARCHAR(500)  NULL,
    serial_unit_id      BIGINT        NULL,
    service_laborer_employee_id INT   NULL,
    service_components_used JSON      NULL,
    service_expenses       JSON      NULL,
    created_at          DATE          DEFAULT (CURRENT_DATE),
    FOREIGN KEY (sale_id)       REFERENCES sales(id) ON DELETE CASCADE,
    UNIQUE KEY uq_sale_line (sale_id, line_no),
    INDEX idx_sale_id      (sale_id),
    INDEX idx_product_code (product_code),
    INDEX sale_items_serial_unit_id_index (serial_unit_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP TABLE IF EXISTS sale_payments;
CREATE TABLE sale_payments (
    id                BIGINT        PRIMARY KEY AUTO_INCREMENT,
    sale_id           BIGINT        NOT NULL,
    payment_method_id INT           NOT NULL,
    amount            DECIMAL(10,2) NOT NULL,
    reference_number  VARCHAR(100),
    paid_at           TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (sale_id)           REFERENCES sales(id) ON DELETE CASCADE,
    FOREIGN KEY (payment_method_id) REFERENCES payment_methods(id),
    INDEX idx_sale_id (sale_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP TABLE IF EXISTS cart_lines;
DROP TABLE IF EXISTS temporary_carts;
CREATE TABLE temporary_carts (
    id              INT           PRIMARY KEY AUTO_INCREMENT,
    user_id         INT           NOT NULL,
    branch_id       INT           NULL,
    channel         ENUM('pos','mobile','backend') NOT NULL DEFAULT 'pos',
    till_id         INT           NULL,
    route_id        INT           NULL,
    order_discount  DOUBLE        NOT NULL DEFAULT 0,
    held_order_num  INT UNSIGNED  NULL,
    superseded_sale_id BIGINT     NULL,
    payment_voucher_id BIGINT     NULL,
    voucher_payment_amount DOUBLE  NOT NULL DEFAULT 0,
    loyalty_card_id BIGINT        NULL,
    points_redeemed DOUBLE        NOT NULL DEFAULT 0,
    points_payment_amount DOUBLE  NOT NULL DEFAULT 0,
    mpesa_phone     VARCHAR(45)   NULL,
    update_no       INT           DEFAULT 0,
    created_at      TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    updated_at      TIMESTAMP     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id)   REFERENCES users(id),
    FOREIGN KEY (branch_id) REFERENCES branches(id),
    FOREIGN KEY (till_id)   REFERENCES tills(id),
    FOREIGN KEY (route_id)  REFERENCES routes(id) ON DELETE SET NULL,
    INDEX idx_user_channel (user_id, channel)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE cart_lines (
    id                  INT           PRIMARY KEY AUTO_INCREMENT,
    cart_id             INT           NOT NULL,
    update_code         VARCHAR(24)   NOT NULL,
    product_code        VARCHAR(200)  NOT NULL,
    product_name        VARCHAR(250),
    unit_price          DOUBLE,
    quantity            FLOAT,
    uom                 VARCHAR(45),
    retail_measure_level VARCHAR(10)    NULL,
    product_vat         DOUBLE,
    amount              DOUBLE,
    discount_given      DOUBLE        NOT NULL DEFAULT 0,
    on_wholesale_retail INT           DEFAULT 0,
    line_no             INT           DEFAULT 1,
    mixture_group_id    VARCHAR(36)   NULL,
    mixture_group_label VARCHAR(500)  NULL,
    serial_unit_id      BIGINT        NULL,
    service_laborer_employee_id INT   NULL,
    service_components_used JSON      NULL,
    service_expenses       JSON      NULL,
    FOREIGN KEY (cart_id) REFERENCES temporary_carts(id) ON DELETE CASCADE,
    INDEX idx_cart_id (cart_id),
    INDEX cart_lines_serial_unit_id_index (serial_unit_id),
    UNIQUE KEY uq_cart_line_update_code (update_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP TABLE IF EXISTS stock_reservations;
CREATE TABLE stock_reservations (
    id              BIGINT        PRIMARY KEY AUTO_INCREMENT,
    branch_id       INT           NOT NULL,
    product_code    VARCHAR(200)  NOT NULL,
    stock_location  ENUM('shop','store') NOT NULL DEFAULT 'shop',
    quantity        FLOAT         NOT NULL,
    cart_id         INT           NULL,
    cart_line_id    INT           NULL,
    sale_id         BIGINT        NULL,
    reserved_by     INT           NOT NULL,
    expires_at      TIMESTAMP     NULL,
    released_at     TIMESTAMP     NULL,
    reservation_purpose VARCHAR(32) NULL,
    created_at      TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (branch_id)     REFERENCES branches(id),
    FOREIGN KEY (cart_id)       REFERENCES temporary_carts(id) ON DELETE SET NULL,
    FOREIGN KEY (cart_line_id)  REFERENCES cart_lines(id) ON DELETE SET NULL,
    FOREIGN KEY (sale_id)       REFERENCES sales(id) ON DELETE SET NULL,
    FOREIGN KEY (reserved_by)   REFERENCES users(id),
    INDEX idx_branch_product (branch_id, product_code),
    INDEX idx_cart_id (cart_id),
    INDEX idx_cart_line_id (cart_line_id),
    INDEX idx_sale_id (sale_id),
    INDEX stock_reservations_sale_purpose_product (sale_id, reservation_purpose, product_code),
    INDEX idx_expires_at (expires_at),
    INDEX idx_stock_reservations_availability (branch_id, product_code, stock_location, released_at, expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ================================================================
-- SECTION 7: ACCOUNTS RECEIVABLE
-- ================================================================

DROP TABLE IF EXISTS customer_invoice_payments;
DROP TABLE IF EXISTS customer_invoices;
CREATE TABLE customer_invoices (
    id               BIGINT        PRIMARY KEY AUTO_INCREMENT,
    invoice_number   VARCHAR(50)   NOT NULL,
    sale_id          BIGINT        NOT NULL,
    customer_num     INT           NOT NULL,
    branch_id        INT           NOT NULL,
    organization_id  INT           NOT NULL,
    created_by       INT           NOT NULL,
    invoice_date     DATE          NOT NULL,
    due_date         DATE          NULL,
    total_vat        FLOAT         NOT NULL DEFAULT 0,
    invoice_total    DECIMAL(10,2) NOT NULL,
    amount_paid      DECIMAL(10,2) NOT NULL DEFAULT 0,
    balance_due      DECIMAL(10,2) GENERATED ALWAYS AS (invoice_total - amount_paid) STORED,
    payment_status   TINYINT       NOT NULL DEFAULT 0,
    notes            TEXT,
    deleted_by       INT           NULL,
    deleted_at       DATE          NULL,
    created_at       TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    updated_at       TIMESTAMP     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (sale_id)         REFERENCES sales(id),
    FOREIGN KEY (branch_id)       REFERENCES branches(id),
    FOREIGN KEY (organization_id) REFERENCES organizations(id),
    FOREIGN KEY (organization_id, customer_num)    REFERENCES customers(organization_id, customer_num),
    FOREIGN KEY (created_by)      REFERENCES users(id),
    FOREIGN KEY (deleted_by)      REFERENCES users(id),
    UNIQUE KEY uq_org_customer_invoice_number (organization_id, invoice_number),
    INDEX idx_customer_num   (customer_num),
    INDEX idx_payment_status (payment_status),
    INDEX idx_invoice_date   (invoice_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE customer_invoice_payments (
    id                  INT           PRIMARY KEY AUTO_INCREMENT,
    customer_invoice_id BIGINT        NOT NULL,
    customer_num        INT           NOT NULL,
    payment_method_id   INT           NOT NULL,
    amount_paid         DECIMAL(10,2) NOT NULL,
    amount_due_snapshot DECIMAL(10,2) NULL,
    cheque_number       VARCHAR(45),
    reference_number    VARCHAR(100),
    date_paid           DATE          NOT NULL,
    received_by         INT           NOT NULL,
    organization_id     INT           NOT NULL,
    notes               TEXT,
    is_account_credit_application TINYINT(1) NOT NULL DEFAULT 0,
    account_credit_transaction_id BIGINT NULL,
    created_at          TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (customer_invoice_id) REFERENCES customer_invoices(id),
    FOREIGN KEY (organization_id, customer_num)        REFERENCES customers(organization_id, customer_num),
    FOREIGN KEY (payment_method_id)  REFERENCES payment_methods(id),
    FOREIGN KEY (received_by)         REFERENCES users(id),
    FOREIGN KEY (organization_id)   REFERENCES organizations(id),
    INDEX idx_customer_invoice_id (customer_invoice_id),
    INDEX idx_date_paid           (date_paid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE customer_account_credit_transactions (
    id                  BIGINT        PRIMARY KEY AUTO_INCREMENT,
    organization_id     BIGINT        NOT NULL,
    customer_num        INT           NOT NULL,
    branch_id           BIGINT        NULL,
    sale_id             BIGINT        NULL,
    source_transaction_id BIGINT      NULL,
    transaction_type    VARCHAR(20)   NOT NULL,
    amount              DECIMAL(12,2) NOT NULL,
    payment_method_id   BIGINT        NULL,
    reference_number    VARCHAR(120)  NULL,
    transaction_date    DATE          NOT NULL,
    created_by          BIGINT        NULL,
    notes               TEXT          NULL,
    created_at          TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    updated_at          TIMESTAMP     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX cust_acct_credit_customer_type_date_idx
        (organization_id, customer_num, transaction_type, transaction_date),
    INDEX cust_acct_credit_source_idx (source_transaction_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DELIMITER $$
DROP TRIGGER IF EXISTS trg_update_ar_on_payment$$
CREATE TRIGGER trg_update_ar_on_payment
AFTER INSERT ON customer_invoice_payments
FOR EACH ROW
BEGIN
    DECLARE new_paid DECIMAL(10,2);
    DECLARE inv_total DECIMAL(10,2);

    SELECT (amount_paid + NEW.amount_paid), invoice_total
    INTO new_paid, inv_total
    FROM customer_invoices WHERE id = NEW.customer_invoice_id;

    UPDATE customer_invoices
    SET amount_paid    = new_paid,
        payment_status = CASE
            WHEN new_paid >= inv_total THEN 2
            WHEN new_paid > 0         THEN 1
            ELSE 0
        END,
        updated_at = CURRENT_TIMESTAMP
    WHERE id = NEW.customer_invoice_id;

    UPDATE customers
    SET current_balance = (
        SELECT COALESCE(SUM(balance_due), 0)
        FROM customer_invoices
        WHERE organization_id = NEW.organization_id
          AND customer_num = NEW.customer_num
          AND payment_status IN (0,1)
          AND deleted_at IS NULL
    )
    WHERE organization_id = NEW.organization_id
      AND customer_num = NEW.customer_num;
END$$
DELIMITER ;

-- ================================================================
-- SECTION 8: LPO / PURCHASING
-- ================================================================

DROP TABLE IF EXISTS lpo_statuses;
CREATE TABLE lpo_statuses (
    status_code INT           NOT NULL,
    status_name VARCHAR(45),
    PRIMARY KEY (status_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP TABLE IF EXISTS lpo_mst;
CREATE TABLE lpo_mst (
    lpo_no              INT           PRIMARY KEY AUTO_INCREMENT,
    organization_id     INT           NOT NULL,
    lpo_seq             INT UNSIGNED  NOT NULL,
    supplier_id         INT           NOT NULL,
    reference_number    VARCHAR(45),
    total_amount        DECIMAL(10,2),
    vat_amount          FLOAT,
    cost_price_includes_vat BOOLEAN NOT NULL DEFAULT TRUE,
    net_amount          FLOAT,
    created_by          INT,
    created_at          TIMESTAMP     NULL,
    deleted_by          VARCHAR(45),
    deleted_at          TIMESTAMP     NULL,
    due_date            DATE,
    lpo_status_code     INT           DEFAULT 1,
    delivery_address    VARCHAR(45),
    cleared_flag        INT           DEFAULT 0,
    cleared_by          VARCHAR(45),
    cleared_at          DATETIME,
    email_sent_flag     INT           DEFAULT 0,
    sent_at             DATETIME,
    sent_by             VARCHAR(45),
    supplier_invoice_no VARCHAR(45),
    terms               VARCHAR(200),
    instructions        VARCHAR(200),
    FOREIGN KEY (supplier_id)     REFERENCES suppliers(id),
    FOREIGN KEY (organization_id) REFERENCES organizations(id),
    FOREIGN KEY (lpo_status_code) REFERENCES lpo_statuses(status_code),
    FOREIGN KEY (created_by)      REFERENCES users(id),
    UNIQUE KEY uq_org_lpo_seq (organization_id, lpo_seq),
    INDEX idx_supplier_id (supplier_id),
    INDEX idx_lpo_status  (lpo_status_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP TABLE IF EXISTS lpo_txn;
CREATE TABLE lpo_txn (
    id              INT           PRIMARY KEY AUTO_INCREMENT,
    lpo_no          INT           NOT NULL,
    product_code    VARCHAR(200)  NOT NULL,
    ordered_qty     DOUBLE        NOT NULL,
    uom             VARCHAR(45),
    cost_price      DOUBLE        NOT NULL,
    vat_rate        DECIMAL(8,4),
    received_qty    DOUBLE,
    markup_amount   FLOAT,
    markup_percent  FLOAT,
    FOREIGN KEY (lpo_no)       REFERENCES lpo_mst(lpo_no),
    INDEX idx_lpo_no       (lpo_no),
    INDEX idx_product_code (product_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP TABLE IF EXISTS lpo_attachments;
CREATE TABLE lpo_attachments (
    id        INT           PRIMARY KEY AUTO_INCREMENT,
    lpo_no    INT           NOT NULL,
    file_name VARCHAR(200),
    FOREIGN KEY (lpo_no) REFERENCES lpo_mst(lpo_no)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP TABLE IF EXISTS lpo_supplier_invoices;
CREATE TABLE lpo_supplier_invoices (
    id                      INT           PRIMARY KEY AUTO_INCREMENT,
    lpo_no                  INT           NOT NULL,
    supplier_id             INT           NOT NULL,
    supplier_invoice_number VARCHAR(100)  NOT NULL,
    invoice_date            DATE          NULL,
    invoice_amount          DECIMAL(12,2) NULL,
    created_at              TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (lpo_no)     REFERENCES lpo_mst(lpo_no),
    FOREIGN KEY (supplier_id) REFERENCES suppliers(id),
    INDEX idx_lpo_no (lpo_no)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP TABLE IF EXISTS supplier_payments;
CREATE TABLE supplier_payments (
    id                  BIGINT        PRIMARY KEY AUTO_INCREMENT,
    organization_id     INT           NOT NULL,
    supplier_id         INT           NOT NULL,
    lpo_no              INT           NULL,
    payment_method_id   INT           NOT NULL,
    amount_paid         DECIMAL(10,2) NOT NULL,
    manual_amount       TINYINT(1)    DEFAULT 0,
    declared_payable    DECIMAL(10,2) NULL,
    amount_due_snapshot DECIMAL(10,2) NULL,
    cheque_number       VARCHAR(45)   NULL,
    reference_number    VARCHAR(100)  NULL,
    date_paid           DATE          NOT NULL,
    paid_by             INT           NOT NULL,
    notes               TEXT          NULL,
    created_at          TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    updated_at          TIMESTAMP     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (organization_id)   REFERENCES organizations(id),
    FOREIGN KEY (supplier_id)       REFERENCES suppliers(id),
    FOREIGN KEY (payment_method_id) REFERENCES payment_methods(id),
    FOREIGN KEY (paid_by)           REFERENCES users(id),
    INDEX idx_org_supplier_date (organization_id, supplier_id, date_paid),
    INDEX idx_lpo_no (lpo_no)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ================================================================
-- SECTION 9: RETURNS
-- ================================================================

DROP TABLE IF EXISTS returns;
CREATE TABLE returns (
    id            INT           PRIMARY KEY AUTO_INCREMENT,
    sale_id       BIGINT        NULL,
    branch_id     INT           NOT NULL,
    product_code  VARCHAR(200)  NOT NULL,
    quantity      FLOAT         NOT NULL,
    uom           VARCHAR(45),
    amount        FLOAT         NOT NULL,
    reason        VARCHAR(200),
    return_type   ENUM('CURRENT','PREVIOUS','MOBILE','SUPPLIER') NOT NULL DEFAULT 'CURRENT',
    item_code     VARCHAR(50)   NULL,
    returned_by   INT           NOT NULL,
    is_mobile     TINYINT       DEFAULT 0,
    created_at    DATE          DEFAULT (CURRENT_DATE),
    FOREIGN KEY (sale_id)      REFERENCES sales(id),
    FOREIGN KEY (branch_id)    REFERENCES branches(id),
    FOREIGN KEY (returned_by)  REFERENCES users(id),
    INDEX idx_sale_id      (sale_id),
    INDEX idx_product_code (product_code),
    INDEX idx_created_at   (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ================================================================
-- SECTION 10: EXPENSES
-- ================================================================

DROP TABLE IF EXISTS expense_groups;
CREATE TABLE expense_groups (
    id         INT           PRIMARY KEY AUTO_INCREMENT,
    group_name VARCHAR(200)  UNIQUE NOT NULL,
    deleted_at DATETIME      NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP TABLE IF EXISTS expenses;
CREATE TABLE expenses (
    id                 INT           PRIMARY KEY AUTO_INCREMENT,
    branch_id          INT           NOT NULL,
    expense_group_id   INT           NOT NULL,
    float_session_id   BIGINT        NULL,
    description        VARCHAR(200),
    expense_amount     DECIMAL(12,2),
    expense_date       DATE          NOT NULL,
    balance_due        VARCHAR(45),
    invoice_no         VARCHAR(45),
    receipt_image      MEDIUMBLOB,
    billable_status    INT           DEFAULT 1,
    payment_method_id  INT           NULL,
    service_sale_id    BIGINT        NULL,
    service_line_no    INT           NULL,
    service_journal_version INT      NULL,
    recorded_by        INT           NOT NULL,
    deleted_at         DATETIME,
    deleted_by         INT,
    created_at         TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    updated_at         TIMESTAMP     NULL,
    FOREIGN KEY (branch_id)        REFERENCES branches(id),
    FOREIGN KEY (expense_group_id) REFERENCES expense_groups(id),
    FOREIGN KEY (float_session_id) REFERENCES till_float_sessions(id),
    FOREIGN KEY (payment_method_id) REFERENCES payment_methods(id),
    FOREIGN KEY (service_sale_id) REFERENCES sales(id) ON DELETE CASCADE,
    FOREIGN KEY (recorded_by)      REFERENCES users(id),
    FOREIGN KEY (deleted_by)       REFERENCES users(id),
    INDEX idx_branch_id    (branch_id),
    INDEX idx_expense_date (expense_date),
    UNIQUE KEY uq_expenses_service_sale_line (service_sale_id, service_line_no)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ================================================================
-- SECTION 11: KRA & AUDIT
-- ================================================================

DROP TABLE IF EXISTS kra_responses;
CREATE TABLE kra_responses (
    id                BIGINT        PRIMARY KEY AUTO_INCREMENT,
    sale_id           BIGINT        NOT NULL,
    organization_id   INT           NOT NULL,
    order_no          INT           NOT NULL,
    invoice_number    VARCHAR(255),
    receipt_signature TEXT,
    signature_link    TEXT,
    serial_number     VARCHAR(255),
    kra_timestamp     VARCHAR(255),
    request_payload   JSON,
    response_payload  JSON,
    status            ENUM('pending','success','failed','skipped') NOT NULL DEFAULT 'pending',
    error_message     TEXT,
    created_at        TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    updated_at        TIMESTAMP     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (sale_id) REFERENCES sales(id),
    FOREIGN KEY (organization_id) REFERENCES organizations(id),
    UNIQUE KEY uq_org_kra_invoice_number (organization_id, invoice_number),
    INDEX idx_order_no (order_no),
    INDEX idx_status   (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP TABLE IF EXISTS audit_logs;
CREATE TABLE audit_logs (
    id         BIGINT        PRIMARY KEY AUTO_INCREMENT,
    user_id    INT           NOT NULL,
    branch_id  INT           NULL,
    action     VARCHAR(50)   NOT NULL,
    table_name VARCHAR(100)  NOT NULL,
    record_id  VARCHAR(100)  NOT NULL,
    old_values JSON,
    new_values JSON,
    ip_address VARCHAR(45),
    user_agent TEXT,
    created_at TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id)   REFERENCES users(id),
    FOREIGN KEY (branch_id) REFERENCES branches(id),
    INDEX idx_user_id    (user_id),
    INDEX idx_table_name (table_name),
    INDEX idx_created_at (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP TABLE IF EXISTS system_settings;
CREATE TABLE system_settings (
    id                        INT           PRIMARY KEY AUTO_INCREMENT,
    organization_id           INT           NULL,
    allow_below_stock         INT           DEFAULT 0,
    global_low_stock_threshold DECIMAL(10,2) NULL,
    stock_alert_mode          ENUM('per_product','global','both') DEFAULT 'per_product',
    mail_host                 VARCHAR(200),
    mail_user                 VARCHAR(200),
    mail_password             VARCHAR(200),
    mail_port                 INT,
    mail_from                 VARCHAR(200),
    admin_email               VARCHAR(200),
    backup_folder_path        VARCHAR(200),
    customer_debtor_message   TEXT,
    mpesa_callback_url        VARCHAR(350),
    equity_callback_url       VARCHAR(350),
    kra_device_callback_url   VARCHAR(250),
    created_at                TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    updated_at                TIMESTAMP     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (organization_id) REFERENCES organizations(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ================================================================
-- SECTION 12: FULFILLMENT, STOCK TAKE, ACCOUNTING, HR
-- ================================================================

DROP TABLE IF EXISTS pod_lines;
DROP TABLE IF EXISTS pod_records;
DROP TABLE IF EXISTS loading_list_lines;
DROP TABLE IF EXISTS loading_lists;
DROP TABLE IF EXISTS dispatch_trip_sales;
DROP TABLE IF EXISTS dispatch_trips;
DROP TABLE IF EXISTS route_schedules;
DROP TABLE IF EXISTS vehicles;
CREATE TABLE vehicles (
    id              INT           PRIMARY KEY AUTO_INCREMENT,
    branch_id       INT           NOT NULL,
    vehicle_code    VARCHAR(45)   NOT NULL,
    vehicle_name    VARCHAR(200)  NOT NULL,
    plate_number    VARCHAR(45),
    max_weight_kg   DECIMAL(10,2) NULL,
    max_volume_m3   DECIMAL(10,2) NULL,
    is_active       BOOLEAN       DEFAULT TRUE,
    created_at      TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (branch_id) REFERENCES branches(id),
    UNIQUE KEY uq_branch_vehicle (branch_id, vehicle_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP TABLE IF EXISTS drivers;
CREATE TABLE drivers (
    id                  INT           PRIMARY KEY AUTO_INCREMENT,
    branch_id           INT           NOT NULL,
    user_id             INT           NULL,
    default_vehicle_id  INT           NULL,
    default_route_id    INT           NULL,
    driver_code         VARCHAR(45)   NOT NULL,
    full_name           VARCHAR(200)  NOT NULL,
    phone               VARCHAR(45),
    is_active           BOOLEAN       DEFAULT TRUE,
    created_at          TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (branch_id) REFERENCES branches(id),
    FOREIGN KEY (user_id) REFERENCES users(id),
    FOREIGN KEY (default_vehicle_id) REFERENCES vehicles(id) ON DELETE SET NULL,
    FOREIGN KEY (default_route_id) REFERENCES routes(id) ON DELETE SET NULL,
    UNIQUE KEY uq_branch_driver (branch_id, driver_code),
    INDEX idx_default_vehicle (default_vehicle_id),
    INDEX idx_default_route (default_route_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP TABLE IF EXISTS route_schedules;
CREATE TABLE route_schedules (
    id                  INT           PRIMARY KEY AUTO_INCREMENT,
    branch_id           INT           NOT NULL,
    route_id            INT           NOT NULL,
    day_of_week         TINYINT UNSIGNED NOT NULL,
    default_driver_id   INT           NULL,
    default_vehicle_id  INT           NULL,
    departure_time      TIME          NULL,
    is_active           BOOLEAN       DEFAULT TRUE,
    created_at          TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    updated_at          TIMESTAMP     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (branch_id) REFERENCES branches(id),
    FOREIGN KEY (route_id) REFERENCES routes(id) ON DELETE CASCADE,
    FOREIGN KEY (default_driver_id) REFERENCES drivers(id) ON DELETE SET NULL,
    FOREIGN KEY (default_vehicle_id) REFERENCES vehicles(id) ON DELETE SET NULL,
    UNIQUE KEY uq_branch_route_day (branch_id, route_id, day_of_week)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP TABLE IF EXISTS dispatch_trips;
CREATE TABLE dispatch_trips (
    id                  BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    branch_id           INT           NOT NULL,
    trip_code           VARCHAR(50)   NOT NULL,
    route_id            INT           NULL,
    driver_id           INT           NULL,
    vehicle_id          INT           NULL,
    scheduled_date      DATE          NOT NULL,
    status              ENUM('draft','loading','in_transit','completed','cancelled') NOT NULL DEFAULT 'draft',
    notes               TEXT          NULL,
    expected_cash       DECIMAL(14,2) NULL,
    collected_cash      DECIMAL(14,2) NULL,
    cash_variance       DECIMAL(14,2) NULL,
    prepared_by_name    VARCHAR(200)  NULL,
    prepared_at         TIMESTAMP     NULL,
    checked_by_name     VARCHAR(200)  NULL,
    checked_at          TIMESTAMP     NULL,
    departed_at         TIMESTAMP     NULL,
    completed_at        TIMESTAMP     NULL,
    settled_at          TIMESTAMP     NULL,
    settled_by          INT           NULL,
    stock_deducted_at   TIMESTAMP     NULL,
    created_by          INT           NULL,
    created_at          TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    updated_at          TIMESTAMP     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (branch_id) REFERENCES branches(id),
    FOREIGN KEY (route_id) REFERENCES routes(id) ON DELETE SET NULL,
    FOREIGN KEY (driver_id) REFERENCES drivers(id) ON DELETE SET NULL,
    FOREIGN KEY (vehicle_id) REFERENCES vehicles(id) ON DELETE SET NULL,
    FOREIGN KEY (settled_by) REFERENCES users(id) ON DELETE SET NULL,
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
    UNIQUE KEY uq_branch_trip_code (branch_id, trip_code),
    INDEX idx_branch_date_status (branch_id, scheduled_date, status),
    INDEX idx_route_date (route_id, scheduled_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP TABLE IF EXISTS dispatch_trip_sales;
CREATE TABLE dispatch_trip_sales (
    id              BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    trip_id         BIGINT UNSIGNED NOT NULL,
    sale_id         BIGINT        NOT NULL,
    stop_seq        SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    FOREIGN KEY (trip_id) REFERENCES dispatch_trips(id) ON DELETE CASCADE,
    FOREIGN KEY (sale_id) REFERENCES sales(id) ON DELETE CASCADE,
    UNIQUE KEY uq_trip_sale (trip_id, sale_id),
    INDEX idx_sale_id (sale_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP TABLE IF EXISTS loading_lists;
CREATE TABLE loading_lists (
    id                  BIGINT        PRIMARY KEY AUTO_INCREMENT,
    branch_id           INT           NOT NULL,
    trip_id             BIGINT UNSIGNED NOT NULL,
    route_id            INT           NULL,
    list_date           DATE          NOT NULL,
    status              ENUM('open','locked','loaded') NOT NULL DEFAULT 'open',
    prepared_by_name    VARCHAR(200)  NULL,
    checked_by_name     VARCHAR(200)  NULL,
    locked_at           TIMESTAMP     NULL,
    total_amount        DECIMAL(14,2) NOT NULL DEFAULT 0,
    created_at          TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    updated_at          TIMESTAMP     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (branch_id) REFERENCES branches(id),
    FOREIGN KEY (trip_id) REFERENCES dispatch_trips(id) ON DELETE CASCADE,
    FOREIGN KEY (route_id) REFERENCES routes(id) ON DELETE SET NULL,
    UNIQUE KEY uq_trip_loading_list (trip_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP TABLE IF EXISTS loading_list_lines;
CREATE TABLE loading_list_lines (
    id                  BIGINT        PRIMARY KEY AUTO_INCREMENT,
    loading_list_id     BIGINT        NOT NULL,
    line_no             SMALLINT UNSIGNED NOT NULL,
    product_code        VARCHAR(200)  NOT NULL,
    product_name        VARCHAR(255)  NOT NULL,
    quantity            FLOAT         NOT NULL,
    quantity_label      VARCHAR(120)  NULL,
    pack_breakdown      VARCHAR(200)  NULL,
    unit_price          DECIMAL(12,2) NOT NULL DEFAULT 0,
    line_total          DECIMAL(14,2) NOT NULL DEFAULT 0,
    FOREIGN KEY (loading_list_id) REFERENCES loading_lists(id) ON DELETE CASCADE,
    INDEX idx_loading_list_line (loading_list_id, line_no)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP TABLE IF EXISTS pod_records;
CREATE TABLE pod_records (
    id                  BIGINT        PRIMARY KEY AUTO_INCREMENT,
    branch_id           INT           NOT NULL,
    sale_id             BIGINT        NOT NULL,
    trip_id             BIGINT UNSIGNED NULL,
    captured_at         TIMESTAMP     NOT NULL,
    captured_by         INT           NULL,
    recipient_name      VARCHAR(200)  NOT NULL,
    notes               TEXT          NULL,
    signature_path      VARCHAR(500)  NULL,
    photo_path          VARCHAR(500)  NULL,
    status              ENUM('complete','partial','refused') NOT NULL DEFAULT 'complete',
    gps_lat             DECIMAL(10,7) NULL,
    gps_lng             DECIMAL(10,7) NULL,
    created_at          TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    updated_at          TIMESTAMP     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (branch_id) REFERENCES branches(id),
    FOREIGN KEY (sale_id) REFERENCES sales(id) ON DELETE CASCADE,
    FOREIGN KEY (trip_id) REFERENCES dispatch_trips(id) ON DELETE SET NULL,
    FOREIGN KEY (captured_by) REFERENCES users(id) ON DELETE SET NULL,
    INDEX idx_pod_sale (sale_id),
    INDEX idx_pod_trip (trip_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP TABLE IF EXISTS pod_lines;
CREATE TABLE pod_lines (
    id                  BIGINT        PRIMARY KEY AUTO_INCREMENT,
    pod_record_id       BIGINT        NOT NULL,
    sale_item_id        BIGINT        NOT NULL,
    qty_ordered         FLOAT         NOT NULL,
    qty_delivered       FLOAT         NOT NULL,
    qty_refused         FLOAT         NOT NULL DEFAULT 0,
    reason              VARCHAR(255)  NULL,
    FOREIGN KEY (pod_record_id) REFERENCES pod_records(id) ON DELETE CASCADE,
    FOREIGN KEY (sale_item_id) REFERENCES sale_items(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP TABLE IF EXISTS stock_take_lines;
DROP TABLE IF EXISTS stock_take_sessions;
CREATE TABLE stock_take_sessions (
    id              INT           PRIMARY KEY AUTO_INCREMENT,
    branch_id       INT           NOT NULL,
    session_code    VARCHAR(50)   NOT NULL,
    status          ENUM('draft','in_progress','completed','cancelled') DEFAULT 'draft',
    stock_location  ENUM('shop','store','both') NOT NULL DEFAULT 'both',
    filter_category_id INT NULL,
    filter_subcategory_id INT NULL,
    filter_supplier_id INT NULL,
    started_by      INT           NOT NULL,
    completed_by    INT           NULL,
    started_at      TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    completed_at    TIMESTAMP     NULL,
    notes           TEXT,
    FOREIGN KEY (branch_id) REFERENCES branches(id),
    FOREIGN KEY (started_by) REFERENCES users(id),
    FOREIGN KEY (completed_by) REFERENCES users(id),
    INDEX idx_branch_status (branch_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE stock_take_lines (
    id              INT           PRIMARY KEY AUTO_INCREMENT,
    session_id      INT           NOT NULL,
    product_code    VARCHAR(200)  NOT NULL,
    stock_location  ENUM('shop','store') NOT NULL,
    system_quantity FLOAT         NOT NULL DEFAULT 0,
    counted_quantity FLOAT        NOT NULL DEFAULT 0,
    is_counted      BOOLEAN       NOT NULL DEFAULT FALSE,
    counted_serial_unit_ids JSON  NULL,
    variance        FLOAT         GENERATED ALWAYS AS (counted_quantity - system_quantity) STORED,
    FOREIGN KEY (session_id) REFERENCES stock_take_sessions(id) ON DELETE CASCADE,
    INDEX idx_session (session_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP TABLE IF EXISTS journal_entry_lines;
DROP TABLE IF EXISTS journal_entries;
DROP TABLE IF EXISTS chart_of_accounts;
CREATE TABLE chart_of_accounts (
    id               INT           PRIMARY KEY AUTO_INCREMENT,
    organization_id  INT           NOT NULL,
    account_code     VARCHAR(20)   NOT NULL,
    account_name     VARCHAR(200)  NOT NULL,
    account_type     ENUM('asset','liability','equity','revenue','expense') NOT NULL,
    parent_id        INT           NULL,
    is_active        BOOLEAN       DEFAULT TRUE,
    created_at       TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (organization_id) REFERENCES organizations(id),
    FOREIGN KEY (parent_id) REFERENCES chart_of_accounts(id),
    UNIQUE KEY uq_org_account (organization_id, account_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE journal_entries (
    id               BIGINT        PRIMARY KEY AUTO_INCREMENT,
    organization_id  INT           NOT NULL,
    branch_id        INT           NULL,
    entry_number     VARCHAR(50)   NOT NULL,
    entry_date       DATE          NOT NULL,
    reference_type   VARCHAR(50),
    reference_id     BIGINT,
    description      TEXT,
    status           ENUM('draft','posted','void') NOT NULL DEFAULT 'draft',
    created_by       INT           NOT NULL,
    posted_at        TIMESTAMP     NULL,
    created_at       TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (organization_id) REFERENCES organizations(id),
    FOREIGN KEY (branch_id) REFERENCES branches(id),
    FOREIGN KEY (created_by) REFERENCES users(id),
    UNIQUE KEY uq_entry_number (organization_id, entry_number)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE journal_entry_lines (
    id               BIGINT        PRIMARY KEY AUTO_INCREMENT,
    journal_entry_id BIGINT        NOT NULL,
    account_id       INT           NOT NULL,
    debit            DECIMAL(14,2) NOT NULL DEFAULT 0,
    credit           DECIMAL(14,2) NOT NULL DEFAULT 0,
    line_notes       VARCHAR(255),
    FOREIGN KEY (journal_entry_id) REFERENCES journal_entries(id) ON DELETE CASCADE,
    FOREIGN KEY (account_id) REFERENCES chart_of_accounts(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP TABLE IF EXISTS payroll_lines;
DROP TABLE IF EXISTS payroll_runs;
DROP TABLE IF EXISTS pay_periods;
DROP TABLE IF EXISTS employee_documents;
DROP TABLE IF EXISTS employee_kpis;
DROP TABLE IF EXISTS employee_attendance;
DROP TABLE IF EXISTS employee_cash_advances;
DROP TABLE IF EXISTS employee_overtime;
DROP TABLE IF EXISTS employee_deductions;
DROP TABLE IF EXISTS payroll_deduction_types;
DROP TABLE IF EXISTS employee_next_of_kin;
DROP TABLE IF EXISTS employee_emergency_contacts;
DROP TABLE IF EXISTS employee_bank_accounts;
DROP TABLE IF EXISTS employees;
DROP TABLE IF EXISTS positions;
DROP TABLE IF EXISTS departments;
CREATE TABLE departments (
    id               INT           PRIMARY KEY AUTO_INCREMENT,
    organization_id  INT           NOT NULL,
    department_code  VARCHAR(45)   NOT NULL,
    department_name  VARCHAR(200)  NOT NULL,
    is_active        BOOLEAN       DEFAULT TRUE,
    FOREIGN KEY (organization_id) REFERENCES organizations(id),
    UNIQUE KEY uq_org_dept (organization_id, department_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE positions (
    id               INT           PRIMARY KEY AUTO_INCREMENT,
    organization_id  INT           NOT NULL,
    position_code    VARCHAR(45)   NOT NULL,
    position_title   VARCHAR(200)  NOT NULL,
    description      VARCHAR(500)  NULL,
    is_active        BOOLEAN       DEFAULT TRUE,
    created_at       TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (organization_id) REFERENCES organizations(id),
    UNIQUE KEY uq_org_position (organization_id, position_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE employees (
    id                    INT           PRIMARY KEY AUTO_INCREMENT,
    organization_id       INT           NOT NULL,
    branch_id             INT           NULL,
    department_id         INT           NULL,
    position_id           INT           NULL,
    user_id               INT           NULL,
    reports_to_employee_id INT          NULL,
    employee_code         VARCHAR(45)   NOT NULL,
    payroll_number        VARCHAR(45)   NULL,
    first_name            VARCHAR(100)  NULL,
    middle_name           VARCHAR(100)  NULL,
    last_name             VARCHAR(100)  NULL,
    full_name             VARCHAR(200)  NOT NULL,
    gender                ENUM('male','female','other','undisclosed') NULL,
    date_of_birth         DATE          NULL,
    nationality           VARCHAR(100)  NULL,
    national_id           VARCHAR(45)   NULL,
    id_document_type      ENUM('national_id','passport') DEFAULT 'national_id',
    marital_status        ENUM('single','married','divorced','widowed','other') NULL,
    personal_email        VARCHAR(255)  NULL,
    email                 VARCHAR(255)  NULL,
    phone                 VARCHAR(45)   NULL,
    alt_phone             VARCHAR(45)   NULL,
    physical_address      VARCHAR(500)  NULL,
    postal_address        VARCHAR(500)  NULL,
    city                  VARCHAR(100)  NULL,
    county                VARCHAR(100)  NULL,
    country               VARCHAR(100)  DEFAULT 'Kenya',
    photo_path            VARCHAR(500)  NULL,
    employment_status     ENUM('active','suspended','terminated','retired') DEFAULT 'active',
    employment_type       ENUM('permanent','contract','casual','intern') DEFAULT 'permanent',
    job_title             VARCHAR(100)  NULL,
    hire_date             DATE          NULL,
    confirmation_date     DATE          NULL,
    probation_end_date    DATE          NULL,
    contract_start_date   DATE          NULL,
    contract_end_date     DATE          NULL,
    notice_period_days    INT           NULL,
    pay_frequency         ENUM('monthly','biweekly','weekly') DEFAULT 'monthly',
    base_salary           DECIMAL(12,2) DEFAULT 0,
    kra_pin               VARCHAR(45)   NULL,
    nssf_number           VARCHAR(45)   NULL,
    sha_number            VARCHAR(45)   NULL,
    housing_levy_number   VARCHAR(45)   NULL,
    is_active             BOOLEAN       DEFAULT TRUE,
    created_at            TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (organization_id) REFERENCES organizations(id),
    FOREIGN KEY (branch_id) REFERENCES branches(id),
    FOREIGN KEY (department_id) REFERENCES departments(id),
    FOREIGN KEY (position_id) REFERENCES positions(id) ON DELETE SET NULL,
    FOREIGN KEY (user_id) REFERENCES users(id),
    FOREIGN KEY (reports_to_employee_id) REFERENCES employees(id) ON DELETE SET NULL,
    UNIQUE KEY uq_org_employee (organization_id, employee_code),
    INDEX idx_emp_branch (branch_id),
    INDEX idx_emp_dept (department_id),
    INDEX idx_emp_position (position_id),
    INDEX idx_emp_reports_to (reports_to_employee_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE payroll_deduction_types (
    id                  INT           PRIMARY KEY AUTO_INCREMENT,
    organization_id     INT           NOT NULL,
    deduction_code      VARCHAR(45)   NOT NULL,
    name                VARCHAR(200)  NOT NULL,
    calc_type           ENUM('fixed','percentage') NOT NULL DEFAULT 'fixed',
    default_amount      DECIMAL(12,2) NOT NULL DEFAULT 0,
    default_percentage  DECIMAL(5,2)  NULL,
    is_active           BOOLEAN       DEFAULT TRUE,
    created_at          TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (organization_id) REFERENCES organizations(id),
    UNIQUE KEY uq_org_deduction_code (organization_id, deduction_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE employee_deductions (
    id                  INT           PRIMARY KEY AUTO_INCREMENT,
    employee_id         INT           NOT NULL,
    deduction_type_id   INT           NULL,
    name                VARCHAR(200)  NOT NULL,
    calc_type           ENUM('fixed','percentage') NOT NULL DEFAULT 'fixed',
    amount              DECIMAL(12,2) NOT NULL DEFAULT 0,
    percentage          DECIMAL(5,2)  NULL,
    start_date          DATE          NULL,
    end_date            DATE          NULL,
    is_active           BOOLEAN       DEFAULT TRUE,
    notes               VARCHAR(500)  NULL,
    created_at          TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
    FOREIGN KEY (deduction_type_id) REFERENCES payroll_deduction_types(id) ON DELETE SET NULL,
    INDEX idx_emp_deduction (employee_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE employee_bank_accounts (
    id               INT           PRIMARY KEY AUTO_INCREMENT,
    employee_id      INT           NOT NULL,
    bank_name        VARCHAR(200)  NOT NULL,
    bank_branch      VARCHAR(200)  NULL,
    account_number   VARCHAR(45)   NOT NULL,
    account_name     VARCHAR(200)  NOT NULL,
    payment_method   ENUM('bank_transfer','mpesa','cash','cheque') DEFAULT 'bank_transfer',
    is_primary       BOOLEAN       DEFAULT TRUE,
    created_at       TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
    INDEX idx_emp_bank (employee_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE employee_emergency_contacts (
    id               INT           PRIMARY KEY AUTO_INCREMENT,
    employee_id      INT           NOT NULL,
    full_name        VARCHAR(200)  NOT NULL,
    relationship     VARCHAR(100)  NULL,
    phone            VARCHAR(45)   NOT NULL,
    email            VARCHAR(255)  NULL,
    address          VARCHAR(500)  NULL,
    is_primary       BOOLEAN       DEFAULT FALSE,
    created_at       TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
    INDEX idx_emp_emergency (employee_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE employee_next_of_kin (
    id               INT           PRIMARY KEY AUTO_INCREMENT,
    employee_id      INT           NOT NULL,
    full_name        VARCHAR(200)  NOT NULL,
    relationship     VARCHAR(100)  NULL,
    national_id      VARCHAR(45)   NULL,
    phone            VARCHAR(45)   NOT NULL,
    address          VARCHAR(500)  NULL,
    created_at       TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
    UNIQUE KEY uq_employee_nok (employee_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE pay_periods (
    id               INT           PRIMARY KEY AUTO_INCREMENT,
    organization_id  INT           NOT NULL,
    period_code      VARCHAR(45)   NOT NULL,
    period_start     DATE          NOT NULL,
    period_end       DATE          NOT NULL,
    status           ENUM('open','closed') DEFAULT 'open',
    FOREIGN KEY (organization_id) REFERENCES organizations(id),
    UNIQUE KEY uq_org_period (organization_id, period_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE employee_overtime (
    id               INT           PRIMARY KEY AUTO_INCREMENT,
    employee_id      INT           NOT NULL,
    organization_id  INT           NOT NULL,
    work_date        DATE          NOT NULL,
    hours            DECIMAL(6,2)  NOT NULL DEFAULT 0,
    hourly_rate      DECIMAL(12,2) NULL,
    rate_multiplier  DECIMAL(4,2)  NOT NULL DEFAULT 1.50,
    amount           DECIMAL(12,2) NOT NULL DEFAULT 0,
    status           ENUM('pending','approved','paid','rejected') NOT NULL DEFAULT 'pending',
    pay_period_id    INT           NULL,
    notes            VARCHAR(500)  NULL,
    created_at       TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
    FOREIGN KEY (organization_id) REFERENCES organizations(id),
    FOREIGN KEY (pay_period_id) REFERENCES pay_periods(id) ON DELETE SET NULL,
    INDEX idx_ot_emp_date (employee_id, work_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE employee_cash_advances (
    id                 INT           PRIMARY KEY AUTO_INCREMENT,
    employee_id        INT           NOT NULL,
    organization_id    INT           NOT NULL,
    branch_id          INT           NULL,
    advance_date       DATE          NOT NULL,
    amount             DECIMAL(12,2) NOT NULL,
    balance            DECIMAL(12,2) NOT NULL,
    status             ENUM('pending','open','repaid','cancelled') NOT NULL DEFAULT 'pending',
    repayment_mode     ENUM('full_next_cycle','fixed_per_cycle') NOT NULL DEFAULT 'full_next_cycle',
    repayment_amount   DECIMAL(12,2) NULL,
    notes              VARCHAR(500)  NULL,
    created_at         TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
    FOREIGN KEY (organization_id) REFERENCES organizations(id),
    INDEX idx_adv_emp (employee_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE employee_attendance (
    id               INT           PRIMARY KEY AUTO_INCREMENT,
    employee_id      INT           NOT NULL,
    organization_id  INT           NOT NULL,
    branch_id        INT           NULL,
    attendance_date  DATE          NOT NULL,
    check_in         TIME          NULL,
    check_out        TIME          NULL,
    status           ENUM('present','absent','late','half_day','leave','holiday') NOT NULL DEFAULT 'present',
    hours_worked     DECIMAL(5,2)  NULL,
    notes            VARCHAR(500)  NULL,
    created_at       TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
    FOREIGN KEY (organization_id) REFERENCES organizations(id),
    FOREIGN KEY (branch_id) REFERENCES branches(id) ON DELETE SET NULL,
    UNIQUE KEY uq_emp_attendance_date (employee_id, attendance_date),
    INDEX idx_att_org_date (organization_id, attendance_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE mobile_rep_attendance_sessions (
    id                        INT UNSIGNED  PRIMARY KEY AUTO_INCREMENT,
    organization_id           INT           NOT NULL,
    branch_id                 INT           NULL,
    user_id                   INT           NOT NULL,
    sign_in_at                DATETIME      NOT NULL,
    sign_out_at               DATETIME      NULL,
    suspended_at              DATETIME      NULL,
    last_resumed_at           DATETIME      NULL,
    accumulated_work_seconds  INT UNSIGNED  NOT NULL DEFAULT 0,
    close_reason              VARCHAR(50)   NULL,
    sign_in_latitude          DECIMAL(10,7) NOT NULL,
    sign_in_longitude         DECIMAL(10,7) NOT NULL,
    sign_out_latitude         DECIMAL(10,7) NULL,
    sign_out_longitude        DECIMAL(10,7) NULL,
    sign_in_address           VARCHAR(500)  NULL,
    sign_out_address          VARCHAR(500)  NULL,
    sign_in_photo_path        VARCHAR(255)  NULL,
    sign_out_photo_path       VARCHAR(255)  NULL,
    device_identifier         VARCHAR(100)  NULL,
    created_at                TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    updated_at                TIMESTAMP     NULL,
    FOREIGN KEY (organization_id) REFERENCES organizations(id),
    FOREIGN KEY (branch_id) REFERENCES branches(id) ON DELETE SET NULL,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    INDEX idx_mobile_rep_attendance_open (user_id, sign_out_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE employee_kpis (
    id               BIGINT        PRIMARY KEY AUTO_INCREMENT,
    organization_id  INT           NOT NULL,
    employee_id      INT           NOT NULL,
    kpi_code         VARCHAR(64)   NULL,
    label            VARCHAR(200)  NOT NULL,
    period_start     DATE          NULL,
    period_end       DATE          NULL,
    target_value     DECIMAL(12,2) NULL,
    actual_value     DECIMAL(12,2) NULL,
    unit             VARCHAR(32)   NULL,
    notes            TEXT          NULL,
    created_at       TIMESTAMP     NULL,
    updated_at       TIMESTAMP     NULL,
    FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
    FOREIGN KEY (organization_id) REFERENCES organizations(id),
    INDEX idx_kpi_employee_period (employee_id, period_start),
    INDEX idx_kpi_org (organization_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE employee_documents (
    id               INT           PRIMARY KEY AUTO_INCREMENT,
    employee_id      INT           NOT NULL,
    document_type    ENUM('contract','national_id','passport','kra_pin','offer_letter','certificate','other') NOT NULL DEFAULT 'other',
    title            VARCHAR(200)  NOT NULL,
    file_path        VARCHAR(500)  NOT NULL,
    file_name        VARCHAR(255)  NOT NULL,
    mime_type        VARCHAR(100)  NULL,
    file_size        INT           NULL,
    uploaded_by      INT           NULL,
    notes            VARCHAR(500)  NULL,
    created_at       TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
    FOREIGN KEY (uploaded_by) REFERENCES users(id) ON DELETE SET NULL,
    INDEX idx_emp_doc (employee_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE payroll_runs (
    id               INT           PRIMARY KEY AUTO_INCREMENT,
    pay_period_id    INT           NOT NULL,
    branch_id        INT           NULL,
    run_date         DATE          NOT NULL,
    status           ENUM('draft','pending_approval','approved','processed','paid','void') DEFAULT 'draft',
    processed_by     INT           NULL,
    approved_by      INT           NULL,
    approved_at      TIMESTAMP     NULL,
    paid_by          INT           NULL,
    paid_at          TIMESTAMP     NULL,
    payment_reference VARCHAR(120) NULL,
    total_gross      DECIMAL(14,2) DEFAULT 0,
    total_net        DECIMAL(14,2) DEFAULT 0,
    created_at       TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (pay_period_id) REFERENCES pay_periods(id),
    FOREIGN KEY (processed_by) REFERENCES users(id),
    FOREIGN KEY (approved_by) REFERENCES users(id),
    FOREIGN KEY (paid_by) REFERENCES users(id),
    INDEX payroll_runs_branch_period_status_idx (branch_id, pay_period_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE payroll_lines (
    id               INT           PRIMARY KEY AUTO_INCREMENT,
    payroll_run_id   INT           NOT NULL,
    employee_id      INT           NOT NULL,
    gross_pay        DECIMAL(12,2) NOT NULL DEFAULT 0,
    nssf             DECIMAL(12,2) NOT NULL DEFAULT 0,
    shif             DECIMAL(12,2) NOT NULL DEFAULT 0,
    housing_levy     DECIMAL(12,2) NOT NULL DEFAULT 0,
    paye             DECIMAL(12,2) NOT NULL DEFAULT 0,
    other_deductions DECIMAL(12,2) NOT NULL DEFAULT 0,
    deductions       DECIMAL(12,2) NOT NULL DEFAULT 0,
    net_pay          DECIMAL(12,2) NOT NULL DEFAULT 0,
    taxable_income   DECIMAL(12,2) NOT NULL DEFAULT 0,
    employer_nssf    DECIMAL(12,2) NOT NULL DEFAULT 0,
    employer_housing DECIMAL(12,2) NOT NULL DEFAULT 0,
    statutory_meta   JSON          NULL,
    FOREIGN KEY (payroll_run_id) REFERENCES payroll_runs(id) ON DELETE CASCADE,
    FOREIGN KEY (employee_id) REFERENCES employees(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ================================================================
-- SECTION 13: REPORTING VIEWS
-- ================================================================

DROP VIEW IF EXISTS v_eod_cashier_summary;
CREATE VIEW v_eod_cashier_summary AS
SELECT
    DATE(s.created_at) AS sale_date,
    s.branch_id,
    b.branch_name,
    s.cashier_id,
    u.username AS cashier,
    COUNT(DISTINCT s.id) AS total_transactions,
    SUM(s.order_total) AS gross_sales,
    SUM(s.total_vat) AS total_vat,
    SUM(s.cash) AS cash_collected,
    SUM(s.mpesa_amount) AS mpesa_collected,
    SUM(s.equity_amount) AS equity_collected,
    SUM(s.kcb_amount) AS kcb_collected,
    SUM(s.order_total) - SUM(s.total_vat) AS net_sales,
    tfs.working_amount AS opening_float,
    tfs.float_breakdown AS float_breakdown_json
FROM sales s
JOIN branches b ON s.branch_id = b.id
JOIN users u ON s.cashier_id = u.id
LEFT JOIN till_float_sessions tfs ON s.float_session_id = tfs.id
WHERE s.status = 'completed' AND s.archived = 0
GROUP BY DATE(s.created_at), s.branch_id, s.cashier_id, tfs.id;

DROP VIEW IF EXISTS v_sales_by_product;
CREATE VIEW v_sales_by_product AS
SELECT
    s.organization_id,
    si.product_code,
    COALESCE(p.product_name, si.product_code) AS product_name,
    DATE(s.created_at) AS sale_date,
    s.branch_id,
    s.channel,
    SUM(si.quantity) AS qty_sold,
    si.uom AS sell_uom,
    SUM(
        CASE WHEN ls.line_gross > 0 THEN (si.amount * (s.order_total / ls.line_gross)) ELSE 0 END
    ) AS total_revenue,
    SUM(
        CASE
            WHEN ls.line_vat > 0 THEN (si.product_vat * (s.total_vat / ls.line_vat))
            WHEN ls.line_gross > 0 THEN (s.total_vat * (si.amount / ls.line_gross))
            ELSE 0
        END
    ) AS total_vat,
    SUM(
        COALESCE(si.discount_given, 0)
        + CASE WHEN ls.line_gross > 0 THEN (si.amount * (COALESCE(s.order_discount, 0) / ls.line_gross)) ELSE 0 END
    ) AS total_discount
FROM sale_items si
JOIN sales s ON si.sale_id = s.id
JOIN (
    SELECT sale_id, SUM(amount) AS line_gross, SUM(product_vat) AS line_vat
    FROM sale_items
    GROUP BY sale_id
) ls ON ls.sale_id = si.sale_id
LEFT JOIN products p ON si.product_code = p.product_code AND p.organization_id = s.organization_id
WHERE s.status IN ('booked','pending','unpaid','pending_payment','paid','processed','delivered','completed')
  AND s.archived = 0
GROUP BY s.organization_id, si.product_code, COALESCE(p.product_name, si.product_code), DATE(s.created_at), s.branch_id, s.channel, si.uom;

DROP VIEW IF EXISTS v_sales_by_supplier;
CREATE VIEW v_sales_by_supplier AS
SELECT
    s.organization_id,
    sup.id AS supplier_id,
    COALESCE(sup.supplier_name, 'No supplier') AS supplier_name,
    COALESCE(sup.supplier_code, '') AS supplier_code,
    DATE(s.completed_at) AS sale_date,
    s.branch_id,
    s.channel,
    COUNT(DISTINCT si.product_code) AS products_sold,
    COUNT(DISTINCT s.id) AS order_count,
    SUM(si.quantity) AS qty_sold,
    SUM(si.amount) AS total_revenue,
    SUM(si.product_vat) AS total_vat,
    SUM(si.discount_given) AS total_discount
FROM sale_items si
JOIN sales s ON si.sale_id = s.id
JOIN products p ON si.product_code = p.product_code AND p.organization_id = s.organization_id
LEFT JOIN suppliers sup ON p.supplier_id = sup.id AND sup.organization_id = s.organization_id
WHERE s.status = 'completed' AND s.archived = 0
GROUP BY s.organization_id, sup.id, sup.supplier_name, sup.supplier_code, DATE(s.completed_at), s.branch_id, s.channel;

DROP VIEW IF EXISTS v_sales_by_customer;
CREATE VIEW v_sales_by_customer AS
SELECT
    c.organization_id,
    c.customer_num,
    c.customer_name,
    c.phone_number,
    r.route_name,
    COUNT(DISTINCT s.id) AS total_orders,
    COALESCE(SUM(s.order_total),0) AS total_purchased,
    COALESCE(SUM(ci.invoice_total),0) AS total_invoiced,
    COALESCE(SUM(ci.amount_paid),0) AS total_paid,
    COALESCE(SUM(ci.balance_due),0) AS total_outstanding,
    c.current_balance AS ar_balance
FROM customers c
LEFT JOIN sales s ON s.customer_num = c.customer_num AND s.organization_id = c.organization_id AND s.status='completed'
LEFT JOIN routes r ON c.route_id = r.id
LEFT JOIN customer_invoices ci ON ci.customer_num = c.customer_num AND ci.organization_id = c.organization_id AND ci.deleted_at IS NULL
WHERE c.deleted_at IS NULL
GROUP BY c.organization_id, c.customer_num, c.customer_name, c.phone_number, r.route_name, c.current_balance
UNION ALL
SELECT
    s.organization_id,
    NULL AS customer_num,
    'Walk-in' AS customer_name,
    NULL AS phone_number,
    NULL AS route_name,
    COUNT(DISTINCT s.id) AS total_orders,
    COALESCE(SUM(s.order_total),0) AS total_purchased,
    0 AS total_invoiced,
    0 AS total_paid,
    0 AS total_outstanding,
    0 AS ar_balance
FROM sales s
WHERE s.customer_num IS NULL AND s.status='completed' AND s.archived = 0
GROUP BY s.organization_id;

DROP VIEW IF EXISTS v_ar_aging;
CREATE VIEW v_ar_aging AS
SELECT
    ci.organization_id,
    ci.customer_num,
    c.customer_name,
    c.phone_number,
    ci.invoice_number,
    ci.invoice_date,
    ci.due_date,
    ci.invoice_total,
    ci.amount_paid,
    ci.balance_due,
    ci.payment_status,
    DATEDIFF(CURRENT_DATE, ci.invoice_date) AS days_outstanding,
    CASE
        WHEN DATEDIFF(CURRENT_DATE, ci.invoice_date) <= 30 THEN '0-30 days'
        WHEN DATEDIFF(CURRENT_DATE, ci.invoice_date) <= 60 THEN '31-60 days'
        WHEN DATEDIFF(CURRENT_DATE, ci.invoice_date) <= 90 THEN '61-90 days'
        ELSE 'Over 90 days'
    END AS aging_bucket
FROM customer_invoices ci
JOIN customers c ON ci.customer_num = c.customer_num AND ci.organization_id = c.organization_id
WHERE ci.payment_status IN (0,1) AND ci.deleted_at IS NULL;

DROP VIEW IF EXISTS v_stock_on_hand;
CREATE VIEW v_stock_on_hand AS
SELECT
    b.organization_id,
    cs.branch_id,
    p.product_code,
    p.product_name,
    p.unit_price AS wholesale_price,
    u.full_name AS uom_name,
    u.conversion_factor,
    cs.shop_quantity,
    cs.store_quantity,
    (cs.shop_quantity + cs.store_quantity) AS total_base_units,
    p.reorder_point,
    p.low_stock_alert_enabled,
    CASE
        WHEN (cs.shop_quantity + cs.store_quantity) <= p.reorder_point THEN 'REORDER'
        ELSE 'OK'
    END AS product_alert,
    rps.max_qty_measure,
    rps.markup_price,
    rps.wholesale_markup_price
FROM current_stock cs
JOIN branches b ON b.id = cs.branch_id
JOIN products p ON cs.product_code = p.product_code AND p.organization_id = b.organization_id
JOIN uoms u ON p.unit_id = u.id
LEFT JOIN retail_package_settings rps
  ON p.id = rps.product_id
 AND p.organization_id = rps.organization_id
WHERE p.deleted_at IS NULL;

DROP VIEW IF EXISTS v_purchases_by_supplier;
CREATE VIEW v_purchases_by_supplier AS
SELECT
    s.id AS supplier_id,
    s.supplier_name,
    l.lpo_no,
    l.created_at AS order_date,
    l.due_date,
    l.total_amount,
    l.lpo_status_code,
    ls.status_name,
    COUNT(t.id) AS line_items,
    SUM(t.ordered_qty) AS total_qty_ordered,
    SUM(t.received_qty) AS total_qty_received
FROM suppliers s
JOIN lpo_mst l ON l.supplier_id = s.id
JOIN lpo_statuses ls ON l.lpo_status_code = ls.status_code
JOIN lpo_txn t ON t.lpo_no = l.lpo_no
GROUP BY s.id, l.lpo_no;

DROP VIEW IF EXISTS v_profit_loss_summary;
CREATE VIEW v_profit_loss_summary AS
SELECT
    sales_agg.period,
    sales_agg.branch_id,
    sales_agg.branch_name,
    sales_agg.gross_revenue,
    sales_agg.vat_collected,
    sales_agg.net_revenue,
    COALESCE(cogs.total_cost, 0) AS cogs,
    sales_agg.gross_revenue - COALESCE(cogs.total_cost, 0) AS gross_profit,
    COALESCE(exp.total_expenses, 0) AS total_expenses,
    sales_agg.gross_revenue - COALESCE(cogs.total_cost, 0) - COALESCE(exp.total_expenses, 0) AS net_profit
FROM (
    SELECT
        DATE(s.created_at) AS period,
        s.branch_id,
        b.branch_name,
        SUM(s.order_total) AS gross_revenue,
        SUM(s.total_vat) AS vat_collected,
        SUM(s.order_total) - SUM(s.total_vat) AS net_revenue
    FROM sales s
    JOIN branches b ON s.branch_id = b.id
    WHERE s.status = 'completed' AND s.archived = 0
    GROUP BY DATE(s.created_at), s.branch_id, b.branch_name
) sales_agg
LEFT JOIN (
    SELECT
        DATE(s.created_at) AS cost_date,
        s.branch_id,
        SUM(((si.quantity) / GREATEST(COALESCE(u.conversion_factor, 1), 1)) * (COALESCE(p.last_cost_price, 0))) AS total_cost
    FROM sale_items si
    JOIN sales s ON s.id = si.sale_id
    LEFT JOIN products p
        ON p.product_code = si.product_code
       AND p.organization_id = s.organization_id
    LEFT JOIN uoms u ON u.id = p.unit_id
    WHERE s.status = 'completed' AND s.archived = 0
    GROUP BY DATE(s.created_at), s.branch_id
) cogs ON sales_agg.period = cogs.cost_date AND sales_agg.branch_id = cogs.branch_id
LEFT JOIN (
    SELECT
        expense_date,
        branch_id,
        SUM(expense_amount) AS total_expenses
    FROM expenses
    WHERE deleted_at IS NULL
    GROUP BY expense_date, branch_id
) exp ON sales_agg.period = exp.expense_date AND sales_agg.branch_id = exp.branch_id;

DROP VIEW IF EXISTS v_route_loading_summary;
CREATE VIEW v_route_loading_summary AS
SELECT
    DATE(COALESCE(s.delivery_date, s.created_at)) AS loading_date,
    r.route_name,
    s.channel,
    s.cashier_id,
    u.username AS salesperson,
    COUNT(DISTINCT s.id) AS total_orders,
    COUNT(si.id) AS total_items,
    SUM(si.quantity) AS total_qty,
    SUM(si.amount) AS total_value,
    SUM(s.order_total) AS grand_total,
    SUM(CASE WHEN s.status = 'completed' THEN s.order_total ELSE 0 END) AS delivered_value,
    SUM(CASE WHEN s.is_credit_sale = 0 THEN s.order_total ELSE 0 END) AS cash_collected,
    SUM(CASE WHEN s.is_credit_sale = 1 THEN s.order_total ELSE 0 END) AS credit_outstanding
FROM sales s
JOIN routes r ON s.route_id = r.id
JOIN users u ON s.cashier_id = u.id
JOIN sale_items si ON si.sale_id = s.id
WHERE s.route_id IS NOT NULL
  AND s.channel IN ('mobile', 'pos')
  AND s.archived = 0
GROUP BY DATE(COALESCE(s.delivery_date, s.created_at)), s.route_id, s.cashier_id, s.channel;

DROP VIEW IF EXISTS v_stock_chain;
CREATE VIEW v_stock_chain AS
SELECT
    it.branch_id,
    it.product_code,
    p.product_name,
    p.unit_id,
    MIN(CASE WHEN it.transaction_type = 'PURCHASE' AND it.quantity_change > 0 THEN it.created_at END) AS first_received_at,
    MIN(CASE WHEN it.transaction_type = 'ADJUSTMENT' AND it.quantity_change > 0 THEN it.created_at END) AS first_adjustment_at,
    MIN(CASE
        WHEN it.quantity_change > 0
         AND it.transaction_type IN ('PURCHASE', 'ADJUSTMENT')
        THEN it.created_at
    END) AS first_entered_at,
    MIN(CASE WHEN it.transaction_type IN ('POS_SALE','MOBILE_SALE','BACKEND_SALE') THEN it.created_at END) AS first_sold_at,
    MAX(it.created_at) AS last_movement_at,
    SUM(CASE
        WHEN it.transaction_type = 'PURCHASE' AND it.quantity_change > 0
        THEN it.quantity_change * COALESCE(it.unit_cost, p.last_cost_price, 0)
        ELSE 0
    END) AS total_received,
    SUM(CASE
        WHEN it.transaction_type IN ('POS_SALE','MOBILE_SALE','BACKEND_SALE')
        THEN COALESCE(
            si.amount,
            ABS(it.quantity_change) * COALESCE(si.selling_price, p.unit_price, 0)
        )
        ELSE 0
    END) AS total_sold,
    COALESCE(cs.shop_quantity, 0) AS current_shop_stock,
    COALESCE(cs.store_quantity, 0) AS current_store_stock
FROM inventory_transactions it
JOIN products p ON it.product_code = p.product_code AND p.deleted_at IS NULL
LEFT JOIN sale_items si
    ON si.sale_id = it.reference_id
   AND si.product_code = it.product_code
   AND it.reference_type = 'sale'
LEFT JOIN current_stock cs ON cs.product_code = it.product_code AND cs.branch_id = it.branch_id
GROUP BY it.branch_id, it.product_code, p.product_name, p.unit_id, cs.shop_quantity, cs.store_quantity;

DROP VIEW IF EXISTS v_sales_by_user;
CREATE VIEW v_sales_by_user AS
SELECT
    s.organization_id,
    DATE(s.created_at) AS sale_date,
    s.branch_id,
    s.cashier_id,
    u.full_name AS salesperson,
    s.channel,
    COUNT(DISTINCT s.id) AS order_count,
    SUM(s.order_total) AS gross_sales,
    SUM(s.total_vat) AS total_vat,
    SUM(s.order_total - s.total_vat) AS net_sales,
    SUM(s.amount_paid) AS amount_collected
FROM sales s
JOIN users u ON s.cashier_id = u.id
WHERE s.status IN (
        'booked',
        'pending',
        'unpaid',
        'pending_payment',
        'paid',
        'processed',
        'delivered',
        'completed'
    )
  AND s.archived = 0
  AND s.cashier_id IS NOT NULL
GROUP BY
    s.organization_id,
    DATE(s.created_at),
    s.branch_id,
    s.cashier_id,
    u.full_name,
    s.channel;

DROP VIEW IF EXISTS v_stock_valuation;
CREATE VIEW v_stock_valuation AS
SELECT
    b.organization_id,
    cs.branch_id,
    p.product_code,
    p.product_name,
    cs.shop_quantity,
    cs.store_quantity,
    (cs.shop_quantity + cs.store_quantity) AS total_qty,
    u.conversion_factor,
    p.last_cost_price,
    COALESCE(
        NULLIF(p.last_cost_price, 0),
        (
            SELECT sr.cost_price
            FROM stock_receipts sr
            WHERE sr.organization_id = b.organization_id
              AND sr.product_code = p.product_code
              AND sr.cost_price IS NOT NULL
              AND sr.cost_price > 0
            ORDER BY sr.id DESC
            LIMIT 1
        ),
        0
    ) AS effective_unit_cost,
    p.unit_price,
    (cs.shop_quantity / GREATEST(COALESCE(u.conversion_factor, 1), 1)) * COALESCE(
        NULLIF(p.last_cost_price, 0),
        (
            SELECT sr.cost_price
            FROM stock_receipts sr
            WHERE sr.organization_id = b.organization_id
              AND sr.product_code = p.product_code
              AND sr.cost_price IS NOT NULL
              AND sr.cost_price > 0
            ORDER BY sr.id DESC
            LIMIT 1
        ),
        0
    ) AS shop_cost_value,
    (cs.store_quantity / GREATEST(COALESCE(u.conversion_factor, 1), 1)) * COALESCE(
        NULLIF(p.last_cost_price, 0),
        (
            SELECT sr.cost_price
            FROM stock_receipts sr
            WHERE sr.organization_id = b.organization_id
              AND sr.product_code = p.product_code
              AND sr.cost_price IS NOT NULL
              AND sr.cost_price > 0
            ORDER BY sr.id DESC
            LIMIT 1
        ),
        0
    ) AS store_cost_value,
    ((cs.shop_quantity + cs.store_quantity) / GREATEST(COALESCE(u.conversion_factor, 1), 1)) * COALESCE(
        NULLIF(p.last_cost_price, 0),
        (
            SELECT sr.cost_price
            FROM stock_receipts sr
            WHERE sr.organization_id = b.organization_id
              AND sr.product_code = p.product_code
              AND sr.cost_price IS NOT NULL
              AND sr.cost_price > 0
            ORDER BY sr.id DESC
            LIMIT 1
        ),
        0
    ) AS cost_value,
    ((cs.shop_quantity + cs.store_quantity) / GREATEST(COALESCE(u.conversion_factor, 1), 1)) * p.unit_price AS retail_value
FROM current_stock cs
JOIN branches b ON b.id = cs.branch_id
JOIN products p ON cs.product_code = p.product_code AND p.organization_id = b.organization_id
JOIN uoms u ON u.id = p.unit_id
WHERE p.deleted_at IS NULL;

DROP VIEW IF EXISTS v_daily_sales;
CREATE VIEW v_daily_sales AS
SELECT
    DATE(s.completed_at) AS sale_day,
    s.branch_id,
    b.branch_name,
    s.channel,
    COUNT(*) AS orders,
    SUM(s.order_total) AS gross,
    SUM(s.total_vat) AS vat,
    SUM(s.order_total - s.total_vat) AS net
FROM sales s
JOIN branches b ON s.branch_id = b.id
WHERE s.status = 'completed' AND s.archived = 0
GROUP BY DATE(s.completed_at), s.branch_id, s.channel;

DROP VIEW IF EXISTS v_sales_by_channel;
CREATE VIEW v_sales_by_channel AS
SELECT
    DATE(s.completed_at) AS sale_date,
    s.branch_id,
    b.branch_name,
    s.channel,
    s.payment_status,
    COUNT(*) AS order_count,
    SUM(s.order_total) AS gross_sales,
    SUM(s.amount_paid) AS collected,
    SUM(s.total_vat) AS total_vat,
    SUM(s.order_total - s.total_vat) AS net_sales,
    SUM(CASE WHEN s.is_credit_sale = 1 THEN s.order_total ELSE 0 END) AS credit_sales
FROM sales s
JOIN branches b ON s.branch_id = b.id
WHERE s.status = 'completed' AND s.archived = 0
GROUP BY DATE(s.completed_at), s.branch_id, s.channel, s.payment_status;

DROP VIEW IF EXISTS v_payment_collection;
CREATE VIEW v_payment_collection AS
SELECT
    DATE(sp.paid_at) AS payment_date,
    s.branch_id,
    s.channel,
    pm.method_code,
    pm.method_name,
    COUNT(*) AS payment_count,
    SUM(sp.amount) AS total_collected
FROM sale_payments sp
JOIN sales s ON sp.sale_id = s.id
JOIN payment_methods pm ON sp.payment_method_id = pm.id
WHERE s.status = 'completed'
GROUP BY DATE(sp.paid_at), s.branch_id, s.channel, pm.method_code, pm.method_name;

DROP VIEW IF EXISTS v_low_stock;
CREATE VIEW v_low_stock AS
SELECT * FROM v_stock_on_hand WHERE product_alert = 'REORDER';

DROP VIEW IF EXISTS v_open_lpo_lines;
CREATE VIEW v_open_lpo_lines AS
SELECT
    l.lpo_no,
    l.supplier_id,
    sup.supplier_name,
    l.lpo_status_code,
    ls.status_name,
    l.due_date,
    t.product_code,
    p.product_name,
    t.ordered_qty,
    COALESCE(t.received_qty, 0) AS received_qty,
    (t.ordered_qty - COALESCE(t.received_qty, 0)) AS pending_qty,
    t.cost_price,
    t.uom
FROM lpo_txn t
JOIN lpo_mst l ON t.lpo_no = l.lpo_no
JOIN suppliers sup ON l.supplier_id = sup.id
JOIN lpo_statuses ls ON l.lpo_status_code = ls.status_code
JOIN products p ON t.product_code = p.product_code
WHERE l.deleted_at IS NULL
  AND l.lpo_status_code IN (2, 3)
  AND (t.ordered_qty - COALESCE(t.received_qty, 0)) > 0.0001;

DROP VIEW IF EXISTS v_expenses_summary;
CREATE VIEW v_expenses_summary AS
SELECT
    e.expense_date,
    e.branch_id,
    b.branch_name,
    eg.id AS expense_group_id,
    eg.group_name,
    COUNT(*) AS expense_count,
    SUM(e.expense_amount) AS total_amount
FROM expenses e
JOIN branches b ON e.branch_id = b.id
JOIN expense_groups eg ON e.expense_group_id = eg.id
WHERE e.deleted_at IS NULL
GROUP BY e.expense_date, e.branch_id, eg.id, eg.group_name;

DROP VIEW IF EXISTS v_damages_summary;
CREATE VIEW v_damages_summary AS
SELECT
    DATE(d.created_at) AS damage_date,
    d.branch_id,
    d.product_code,
    p.product_name,
    d.stock_location,
    d.package_type,
    SUM(d.quantity) AS total_qty,
    COUNT(*) AS incident_count
FROM damages d
JOIN products p ON d.product_code = p.product_code
GROUP BY DATE(d.created_at), d.branch_id, d.product_code, p.product_name, d.stock_location, d.package_type;

DROP VIEW IF EXISTS v_supplier_returns_detail;
CREATE VIEW v_supplier_returns_detail AS
SELECT
    DATE(sr.created_at) AS return_date,
    sr.branch_id,
    sr.supplier_id,
    s.supplier_name,
    sr.product_code,
    p.product_name,
    sr.quantity,
    sr.stock_location,
    sr.reason,
    u.username AS returned_by
FROM supplier_returns sr
JOIN suppliers s ON sr.supplier_id = s.id
JOIN products p ON sr.product_code = p.product_code
JOIN users u ON sr.returned_by = u.id;

DROP VIEW IF EXISTS v_customer_returns_detail;
CREATE VIEW v_customer_returns_detail AS
SELECT
    COALESCE(DATE(r.created_at), CURRENT_DATE) AS return_date,
    s.organization_id,
    r.branch_id,
    s.customer_num,
    COALESCE(c.customer_name, s.customer_name_override, 'Walk-in') AS customer_name,
    r.product_code,
    p.product_name,
    r.quantity,
    CAST(NULL AS CHAR(10) CHARACTER SET utf8mb4) COLLATE utf8mb4_0900_ai_ci AS stock_location,
    r.reason,
    u.username AS returned_by
FROM returns r
JOIN users u ON r.returned_by = u.id
JOIN sales s ON r.sale_id = s.id
JOIN products p ON r.product_code = p.product_code AND p.organization_id = s.organization_id
LEFT JOIN customers c ON s.customer_num = c.customer_num AND s.organization_id = c.organization_id;

DROP VIEW IF EXISTS v_stock_receipts_detail;
CREATE VIEW v_stock_receipts_detail AS
SELECT
    DATE(sr.created_at) AS receipt_date,
    sr.branch_id,
    sr.organization_id,
    sr.product_code,
    p.product_name,
    sr.units_received,
    sr.stock_location,
    sr.cost_price,
    (sr.units_received * COALESCE(sr.cost_price, 0)) AS line_cost,
    sr.invoice_number,
    sr.batch_no,
    sr.expiry_date,
    u.username AS received_by
FROM stock_receipts sr
JOIN products p ON sr.product_code = p.product_code AND p.organization_id = sr.organization_id
JOIN users u ON sr.received_by = u.id;

DROP VIEW IF EXISTS v_credit_outstanding;
CREATE VIEW v_credit_outstanding AS
SELECT
    s.id AS sale_id,
    s.order_num,
    s.branch_id,
    s.channel,
    s.customer_num,
    COALESCE(c.customer_name, s.customer_name_override) AS customer_name,
    s.status,
    s.payment_status,
    s.order_total,
    s.amount_paid,
    (s.order_total - s.amount_paid) AS balance_due,
    s.created_at,
    s.completed_at
FROM sales s
LEFT JOIN customers c ON s.customer_num = c.customer_num
WHERE s.is_credit_sale = 1
  AND s.payment_status IN ('unpaid', 'partial')
  AND s.status NOT IN ('cancelled')
  AND s.archived = 0;

DROP VIEW IF EXISTS v_kra_receipts_replay;
DROP VIEW IF EXISTS v_kra_receipts;
CREATE VIEW v_kra_receipts AS
SELECT
    kr.id AS kra_response_id,
    kr.sale_id,
    CASE
        WHEN LOWER(COALESCE(s.channel, '')) = 'pos' AND s.pos_order_num IS NOT NULL
        THEN s.pos_order_num
        ELSE COALESCE(kr.order_no, s.order_num)
    END AS order_no,
    s.order_num AS sale_order_num,
    s.pos_order_num,
    COALESCE(
        NULLIF(TRIM(c.customer_name), ''),
        NULLIF(TRIM(s.customer_name_override), ''),
        'Walk-in'
    ) AS customer_name,
    DATE(kr.created_at) AS receipt_date,
    kr.created_at AS receipt_at,
    kr.invoice_number,
    kr.serial_number,
    kr.signature_link,
    kr.receipt_signature,
    kr.kra_timestamp,
    kr.status,
    kr.error_message,
    kr.request_payload,
    kr.response_payload,
    CASE
        WHEN LOWER(COALESCE(
            NULLIF(JSON_UNQUOTE(JSON_EXTRACT(kr.response_payload, '$.document_type')), ''),
            ''
        )) IN ('credit_note', 'credit', 'creditnote') THEN 'credit_note'
        WHEN LOWER(COALESCE(
            NULLIF(JSON_UNQUOTE(JSON_EXTRACT(kr.request_payload, '$.sign_structure.InvoiceType')), ''),
            ''
        )) IN ('credit', 'credit_note', 'creditnote') THEN 'credit_note'
        ELSE 'sale'
    END AS document_type,
    COALESCE(
        NULLIF(JSON_UNQUOTE(JSON_EXTRACT(kr.response_payload, '$.relevant_invoice_number')), ''),
        NULLIF(JSON_UNQUOTE(JSON_EXTRACT(kr.request_payload, '$.sign_structure.relevantInvoiceNumber')), '')
    ) AS relevant_invoice_number,
    s.cashier_id,
    COALESCE(
        NULLIF(TRIM(u.full_name), ''),
        NULLIF(TRIM(u.username), '')
    ) AS cashier_name,
    s.branch_id,
    b.branch_name,
    s.channel,
    s.order_total,
    s.amount_paid,
    s.total_vat,
    COALESCE(kr.organization_id, s.organization_id) AS organization_id
FROM kra_responses kr
INNER JOIN sales s ON s.id = kr.sale_id
LEFT JOIN users u ON u.id = s.cashier_id
LEFT JOIN branches b ON b.id = s.branch_id
LEFT JOIN customers c ON c.customer_num = s.customer_num
    AND c.organization_id = s.organization_id
    AND c.deleted_at IS NULL;

CREATE VIEW v_kra_receipts_replay AS
SELECT
    receipts.*,
    DATE(COALESCE(sale.completed_at, sale.created_at)) AS sale_date,
    CASE
        WHEN LOWER(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(receipts.request_payload, '$.is_test')), '')) IN ('true', '1')
          OR JSON_UNQUOTE(JSON_EXTRACT(receipts.request_payload, '$.sign_structure.SignType')) = '0'
        THEN 1
        ELSE 0
    END AS is_test,
    CASE
        WHEN JSON_UNQUOTE(JSON_EXTRACT(receipts.response_payload, '$.live_replay_status')) = 'processing'
        THEN 1
        ELSE 0
    END AS is_live_replay_in_progress
FROM v_kra_receipts receipts
INNER JOIN sales sale ON sale.id = receipts.sale_id;

DROP VIEW IF EXISTS v_kra_compliance_summary;
CREATE VIEW v_kra_compliance_summary AS
SELECT
    DATE(kr.created_at) AS receipt_date,
    s.branch_id,
    b.branch_name,
    s.channel,
    COUNT(*) AS receipt_count,
    COUNT(DISTINCT s.id) AS sale_count,
    SUM(CASE WHEN kr.status = 'success' THEN 1 ELSE 0 END) AS success_count,
    SUM(CASE WHEN kr.status = 'failed' THEN 1 ELSE 0 END) AS failed_count,
    SUM(CASE WHEN kr.status = 'pending' THEN 1 ELSE 0 END) AS pending_count,
    COUNT(DISTINCT CASE
        WHEN kr.status = 'success' AND kr.invoice_number IS NOT NULL AND kr.invoice_number != ''
        THEN kr.invoice_number
    END) AS cu_invoice_count,
    ROUND(
        100 * SUM(CASE WHEN kr.status = 'success' THEN 1 ELSE 0 END) / NULLIF(COUNT(*), 0),
        1
    ) AS success_rate_pct,
    SUM(CASE WHEN kr.status = 'success' THEN s.order_total ELSE 0 END) AS fiscalized_total,
    SUM(CASE WHEN kr.status = 'failed' THEN s.order_total ELSE 0 END) AS failed_total,
    SUM(s.order_total) AS order_total,
    SUM(CASE WHEN kr.status = 'success' THEN COALESCE(s.total_vat, 0) ELSE 0 END) AS fiscalized_vat,
    SUM(CASE WHEN kr.status = 'failed' THEN COALESCE(s.total_vat, 0) ELSE 0 END) AS failed_vat,
    SUM(COALESCE(s.total_vat, 0)) AS total_vat,
    COALESCE(kr.organization_id, s.organization_id) AS organization_id
FROM kra_responses kr
INNER JOIN sales s ON s.id = kr.sale_id
LEFT JOIN branches b ON b.id = s.branch_id
GROUP BY
    DATE(kr.created_at),
    s.branch_id,
    b.branch_name,
    s.channel,
    COALESCE(kr.organization_id, s.organization_id);

DROP VIEW IF EXISTS v_kra_unfiscalized_sales;
CREATE VIEW v_kra_unfiscalized_sales AS
SELECT
    DATE(COALESCE(s.completed_at, s.created_at)) AS sale_date,
    COALESCE(s.completed_at, s.created_at) AS sale_at,
    s.id AS sale_id,
    s.order_num AS order_no,
    s.pos_order_num,
    s.branch_id,
    b.branch_name,
    s.channel,
    s.status AS sale_status,
    s.payment_status,
    s.order_total,
    s.total_vat,
    s.organization_id,
    (
        SELECT kr.id
        FROM kra_responses kr
        WHERE kr.sale_id = s.id
        ORDER BY kr.id DESC
        LIMIT 1
    ) AS last_kra_response_id,
    (
        SELECT kr.status
        FROM kra_responses kr
        WHERE kr.sale_id = s.id
        ORDER BY kr.id DESC
        LIMIT 1
    ) AS last_kra_status,
    (
        SELECT kr.error_message
        FROM kra_responses kr
        WHERE kr.sale_id = s.id
        ORDER BY kr.id DESC
        LIMIT 1
    ) AS last_kra_error
FROM sales s
LEFT JOIN branches b ON b.id = s.branch_id
WHERE s.archived = 0
  AND s.deleted_at IS NULL
  AND s.status IN ('completed', 'paid', 'delivered')
  AND NOT EXISTS (
      SELECT 1
      FROM kra_responses kr
      WHERE kr.sale_id = s.id
        AND kr.status = 'success'
  );

DROP VIEW IF EXISTS v_stock_reservations_active;
CREATE VIEW v_stock_reservations_active AS
SELECT
    sr.branch_id,
    sr.product_code,
    p.product_name,
    sr.stock_location,
    SUM(sr.quantity) AS reserved_qty,
    COUNT(*) AS reservation_count
FROM stock_reservations sr
JOIN products p ON sr.product_code = p.product_code
WHERE sr.released_at IS NULL
GROUP BY sr.branch_id, sr.product_code, p.product_name, sr.stock_location;

DROP VIEW IF EXISTS v_sales_pipeline;
CREATE VIEW v_sales_pipeline AS
SELECT
    DATE(s.created_at) AS order_date,
    s.branch_id,
    b.branch_name,
    s.channel,
    s.status,
    s.payment_status,
    COUNT(*) AS order_count,
    SUM(s.order_total) AS pipeline_value,
    SUM(s.amount_paid) AS collected_so_far
FROM sales s
JOIN branches b ON s.branch_id = b.id
WHERE s.status NOT IN ('completed', 'cancelled')
  AND s.archived = 0
GROUP BY DATE(s.created_at), s.branch_id, s.channel, s.status, s.payment_status;

DROP VIEW IF EXISTS v_vat_collected;
CREATE VIEW v_vat_collected AS
SELECT
    DATE(s.completed_at) AS sale_date,
    s.branch_id,
    b.branch_name,
    s.channel,
    SUM(s.total_vat) AS vat_collected,
    SUM(s.order_total) AS gross_sales,
    COUNT(*) AS orders
FROM sales s
JOIN branches b ON s.branch_id = b.id
WHERE s.status = 'completed' AND s.archived = 0
GROUP BY DATE(s.completed_at), s.branch_id, s.channel;

DROP VIEW IF EXISTS v_category_sales;
CREATE VIEW v_category_sales AS
SELECT
    DATE(s.completed_at) AS sale_date,
    s.branch_id,
    c.id AS category_id,
    c.category_name,
    sc.id AS sub_category_id,
    sc.subcategory_name,
    SUM(si.quantity) AS qty_sold,
    SUM(si.amount) AS revenue,
    SUM(si.product_vat) AS vat,
    SUM(si.discount_given) AS discounts
FROM sale_items si
JOIN sales s ON si.sale_id = s.id
JOIN products p ON si.product_code = p.product_code
JOIN sub_categories sc ON p.subcategory_id = sc.id
JOIN categories c ON sc.category_id = c.id
WHERE s.status = 'completed'
GROUP BY DATE(s.completed_at), s.branch_id, c.id, sc.id;

DROP VIEW IF EXISTS v_till_session_summary;
CREATE VIEW v_till_session_summary AS
SELECT
    tfs.id AS session_id,
    tfs.session_date,
    tfs.branch_id,
    tfs.till_id,
    t.till_number,
    tfs.cashier_id,
    u.username AS cashier,
    tfs.status,
    tfs.working_amount AS opening_float,
    tfs.closing_amount,
    tfs.expected_amount,
    tfs.cash_sales,
    COALESCE(s.txn_count, 0) AS completed_sales,
    COALESCE(s.gross, 0) AS gross_sales
FROM till_float_sessions tfs
JOIN tills t ON tfs.till_id = t.id
JOIN users u ON tfs.cashier_id = u.id
LEFT JOIN (
    SELECT float_session_id, COUNT(*) AS txn_count, SUM(order_total) AS gross
    FROM sales WHERE status = 'completed' GROUP BY float_session_id
) s ON s.float_session_id = tfs.id;

DROP VIEW IF EXISTS v_payroll_summary;
CREATE VIEW v_payroll_summary AS
SELECT
    pr.id AS payroll_run_id,
    pp.organization_id,
    pp.period_code,
    pp.period_start,
    pp.period_end,
    pr.run_date,
    pr.status,
    pr.total_gross,
    pr.total_net,
    COUNT(pl.id) AS employee_count
FROM payroll_runs pr
JOIN pay_periods pp ON pr.pay_period_id = pp.id
LEFT JOIN payroll_lines pl ON pl.payroll_run_id = pr.id
GROUP BY pr.id;

DROP VIEW IF EXISTS v_statutory_deductions;
CREATE VIEW v_statutory_deductions AS
SELECT
    e.organization_id,
    e.branch_id,
    pr.id AS payroll_run_id,
    pp.period_code,
    pp.period_start,
    pp.period_end,
    pr.run_date,
    pr.status AS payroll_status,
    e.id AS employee_id,
    e.employee_code,
    e.full_name,
    d.department_name,
    pl.gross_pay,
    pl.taxable_income,
    pl.nssf,
    pl.shif,
    pl.housing_levy,
    pl.paye,
    pl.other_deductions,
    pl.deductions AS total_deductions,
    pl.net_pay,
    pl.employer_nssf,
    pl.employer_housing
FROM payroll_lines pl
JOIN payroll_runs pr ON pl.payroll_run_id = pr.id
JOIN pay_periods pp ON pr.pay_period_id = pp.id
JOIN employees e ON pl.employee_id = e.id
LEFT JOIN departments d ON e.department_id = d.id;

DROP VIEW IF EXISTS v_bank_transfer_report;
CREATE VIEW v_bank_transfer_report AS
SELECT
    e.organization_id,
    e.branch_id,
    b.branch_name,
    pr.id AS payroll_run_id,
    pp.period_code,
    pp.period_start,
    pp.period_end,
    pr.run_date,
    pr.status AS payroll_status,
    e.id AS employee_id,
    e.employee_code,
    e.full_name,
    eba.bank_name,
    eba.bank_branch,
    eba.account_number,
    eba.account_name,
    eba.payment_method,
    pl.net_pay
FROM payroll_lines pl
JOIN payroll_runs pr ON pl.payroll_run_id = pr.id
JOIN pay_periods pp ON pr.pay_period_id = pp.id
JOIN employees e ON pl.employee_id = e.id
JOIN employee_bank_accounts eba ON eba.employee_id = e.id AND eba.is_primary = 1
LEFT JOIN branches b ON e.branch_id = b.id
WHERE eba.payment_method = 'bank_transfer' AND pl.net_pay > 0;

DROP VIEW IF EXISTS v_nssf_remittance_report;
CREATE VIEW v_nssf_remittance_report AS
SELECT
    e.organization_id,
    e.branch_id,
    b.branch_name,
    pr.id AS payroll_run_id,
    pp.period_code,
    pp.period_start,
    pp.period_end,
    pr.run_date,
    pr.status AS payroll_status,
    e.id AS employee_id,
    e.employee_code,
    e.last_name AS surname,
    TRIM(CONCAT_WS(' ', e.first_name, e.middle_name)) AS other_names,
    e.national_id AS id_number,
    e.nssf_number,
    pl.gross_pay AS income,
    pl.nssf AS member,
    pl.employer_nssf AS employer,
    ROUND(pl.nssf + pl.employer_nssf, 2) AS total
FROM payroll_lines pl
JOIN payroll_runs pr ON pl.payroll_run_id = pr.id
JOIN pay_periods pp ON pr.pay_period_id = pp.id
JOIN employees e ON pl.employee_id = e.id
LEFT JOIN branches b ON e.branch_id = b.id
WHERE (pl.nssf + pl.employer_nssf) > 0;

DROP VIEW IF EXISTS v_other_deductions_by_period;
CREATE VIEW v_other_deductions_by_period AS
SELECT
    e.organization_id,
    e.branch_id,
    b.branch_name,
    pr.id AS payroll_run_id,
    pp.period_code,
    pp.period_start,
    pp.period_end,
    pr.run_date,
    pr.status AS payroll_status,
    e.id AS employee_id,
    e.employee_code,
    e.full_name,
    d.department_name,
    jt.deduction_name,
    jt.source_type,
    jt.deduction_scope,
    jt.calc_type,
    jt.frequency,
    jt.amount
FROM payroll_lines pl
JOIN payroll_runs pr ON pl.payroll_run_id = pr.id
JOIN pay_periods pp ON pr.pay_period_id = pp.id
JOIN employees e ON pl.employee_id = e.id
LEFT JOIN departments d ON e.department_id = d.id
LEFT JOIN branches b ON e.branch_id = b.id
JOIN JSON_TABLE(
    COALESCE(pl.statutory_meta, JSON_OBJECT()),
    '$.payroll.deductions_detail[*]'
    COLUMNS (
        deduction_name VARCHAR(200) PATH '$.name',
        source_type VARCHAR(50) PATH '$.type',
        deduction_scope VARCHAR(50) PATH '$.scope',
        calc_type VARCHAR(50) PATH '$.calc_type',
        frequency VARCHAR(50) PATH '$.frequency',
        amount DECIMAL(15, 2) PATH '$.amount'
    )
) AS jt
WHERE jt.amount > 0

UNION ALL

SELECT
    e.organization_id,
    e.branch_id,
    b.branch_name,
    pr.id AS payroll_run_id,
    pp.period_code,
    pp.period_start,
    pp.period_end,
    pr.run_date,
    pr.status AS payroll_status,
    e.id AS employee_id,
    e.employee_code,
    e.full_name,
    d.department_name,
    'Other deductions' AS deduction_name,
    'aggregate' AS source_type,
    NULL AS deduction_scope,
    NULL AS calc_type,
    NULL AS frequency,
    pl.other_deductions AS amount
FROM payroll_lines pl
JOIN payroll_runs pr ON pl.payroll_run_id = pr.id
JOIN pay_periods pp ON pr.pay_period_id = pp.id
JOIN employees e ON pl.employee_id = e.id
LEFT JOIN departments d ON e.department_id = d.id
LEFT JOIN branches b ON e.branch_id = b.id
WHERE pl.other_deductions > 0
  AND COALESCE(
      JSON_LENGTH(JSON_EXTRACT(pl.statutory_meta, '$.payroll.deductions_detail')),
      0
  ) = 0;

DROP VIEW IF EXISTS v_headcount_report;
CREATE VIEW v_headcount_report AS
SELECT
    e.organization_id,
    e.branch_id,
    b.branch_name,
    e.department_id,
    d.department_name,
    e.id AS employee_id,
    e.employee_code,
    e.full_name,
    e.employment_status,
    e.employment_type,
    e.job_title,
    e.hire_date,
    e.base_salary,
    e.is_active
FROM employees e
LEFT JOIN departments d ON e.department_id = d.id
LEFT JOIN branches b ON e.branch_id = b.id;

DROP VIEW IF EXISTS v_contract_expiry;
CREATE VIEW v_contract_expiry AS
SELECT
    e.organization_id,
    e.branch_id,
    b.branch_name,
    e.id AS employee_id,
    e.employee_code,
    e.full_name,
    e.employment_type,
    e.employment_status,
    e.contract_start_date,
    e.contract_end_date,
    DATEDIFF(e.contract_end_date, CURDATE()) AS days_until_expiry,
    d.department_name,
    e.job_title
FROM employees e
LEFT JOIN departments d ON e.department_id = d.id
LEFT JOIN branches b ON e.branch_id = b.id
WHERE e.contract_end_date IS NOT NULL
  AND e.employment_status = 'active';

DROP VIEW IF EXISTS v_staff_turnover;
CREATE VIEW v_staff_turnover AS
SELECT
    e.organization_id,
    e.branch_id,
    b.branch_name,
    e.department_id,
    d.department_name,
    SUM(CASE WHEN e.employment_status = 'active' AND e.is_active = 1 THEN 1 ELSE 0 END) AS active_employees,
    SUM(CASE WHEN e.employment_status IN ('terminated', 'retired') THEN 1 ELSE 0 END) AS separated_employees,
    COUNT(*) AS total_employees,
    ROUND(
        100.0 * SUM(CASE WHEN e.employment_status IN ('terminated', 'retired') THEN 1 ELSE 0 END)
        / NULLIF(COUNT(*), 0),
        2
    ) AS turnover_rate_pct
FROM employees e
LEFT JOIN departments d ON e.department_id = d.id
LEFT JOIN branches b ON e.branch_id = b.id
GROUP BY e.organization_id, e.branch_id, b.branch_name, e.department_id, d.department_name;

DROP VIEW IF EXISTS v_hr_dashboard_kpi;
CREATE VIEW v_hr_dashboard_kpi AS
SELECT
    o.id AS organization_id,
    (SELECT COUNT(*) FROM employees emp WHERE emp.organization_id = o.id) AS total_employees,
    (SELECT COUNT(*) FROM employees emp WHERE emp.organization_id = o.id AND emp.is_active = 1 AND emp.employment_status = 'active') AS active_employees,
    (SELECT COUNT(*) FROM departments dep WHERE dep.organization_id = o.id AND dep.is_active = 1) AS department_count,
    (SELECT COALESCE(SUM(emp.base_salary), 0) FROM employees emp WHERE emp.organization_id = o.id AND emp.is_active = 1 AND emp.employment_status = 'active') AS monthly_base_payroll,
    (SELECT COUNT(*) FROM employees emp WHERE emp.organization_id = o.id AND emp.contract_end_date IS NOT NULL AND emp.contract_end_date >= CURDATE() AND emp.contract_end_date <= DATE_ADD(CURDATE(), INTERVAL 90 DAY) AND emp.employment_status = 'active') AS contracts_expiring_90d,
    (SELECT COUNT(*) FROM employees emp WHERE emp.organization_id = o.id AND emp.employment_status IN ('terminated', 'retired')) AS separated_employees,
    (SELECT COUNT(*) FROM payroll_runs pr JOIN pay_periods pp ON pr.pay_period_id = pp.id WHERE pp.organization_id = o.id AND pr.status IN ('processed', 'paid')) AS processed_payroll_runs
FROM organizations o;

DROP VIEW IF EXISTS v_journal_register;
CREATE VIEW v_journal_register AS
SELECT
    je.id AS journal_entry_id,
    je.organization_id,
    je.branch_id,
    je.entry_number,
    je.entry_date,
    je.reference_type,
    je.reference_id,
    je.status,
    je.description,
    SUM(jel.debit) AS total_debit,
    SUM(jel.credit) AS total_credit,
    u.username AS created_by
FROM journal_entries je
JOIN journal_entry_lines jel ON jel.journal_entry_id = je.id
JOIN users u ON je.created_by = u.id
GROUP BY je.id;

DROP VIEW IF EXISTS v_accounts_receivable_summary;
CREATE VIEW v_accounts_receivable_summary AS
SELECT
    c.organization_id,
    c.customer_num,
    c.customer_name,
    c.phone_number,
    r.route_name,
    COALESCE(c.current_balance, 0) AS customer_balance,
    COALESCE(inv.open_invoice_total, 0) AS invoice_balance_due,
    COALESCE(inv.open_invoice_count, 0) AS open_invoices,
    COALESCE(credit.credit_sales_outstanding, 0) AS credit_sales_outstanding,
    COALESCE(c.current_balance, 0)
        + COALESCE(inv.open_invoice_total, 0)
        + COALESCE(credit.credit_sales_outstanding, 0) AS total_outstanding
FROM customers c
LEFT JOIN routes r ON c.route_id = r.id
LEFT JOIN (
    SELECT
        ci.organization_id,
        ci.customer_num,
        SUM(ci.balance_due) AS open_invoice_total,
        COUNT(*) AS open_invoice_count
    FROM customer_invoices ci
    WHERE ci.payment_status IN (0, 1) AND ci.deleted_at IS NULL
    GROUP BY ci.organization_id, ci.customer_num
) inv ON inv.customer_num = c.customer_num AND inv.organization_id = c.organization_id
LEFT JOIN (
    SELECT
        s.organization_id,
        s.customer_num,
        SUM(s.order_total - s.amount_paid) AS credit_sales_outstanding
    FROM sales s
    WHERE s.status = 'completed'
        AND s.is_credit_sale = 1
        AND s.payment_status IN ('unpaid', 'partial')
        AND s.customer_num IS NOT NULL
    GROUP BY s.organization_id, s.customer_num
) credit ON credit.customer_num = c.customer_num AND credit.organization_id = c.organization_id
WHERE c.deleted_at IS NULL
    AND (
        COALESCE(c.current_balance, 0) > 0
        OR COALESCE(inv.open_invoice_total, 0) > 0
        OR COALESCE(credit.credit_sales_outstanding, 0) > 0
    );

DROP VIEW IF EXISTS v_top_debtors;
CREATE VIEW v_top_debtors AS
SELECT
    c.organization_id,
    c.customer_num,
    c.customer_name,
    c.phone_number,
    r.route_name,
    c.current_balance,
    COUNT(DISTINCT ci.id) AS open_invoices,
    COALESCE(SUM(ci.balance_due), 0) AS invoice_balance
FROM customers c
LEFT JOIN routes r ON c.route_id = r.id
LEFT JOIN customer_invoices ci ON ci.customer_num = c.customer_num
    AND ci.organization_id = c.organization_id
    AND ci.payment_status IN (0, 1) AND ci.deleted_at IS NULL
WHERE c.deleted_at IS NULL AND (c.current_balance > 0 OR ci.id IS NOT NULL)
GROUP BY c.organization_id, c.customer_num, c.customer_name, c.phone_number, r.route_name, c.current_balance
HAVING c.current_balance > 0 OR COALESCE(SUM(ci.balance_due), 0) > 0;

DROP VIEW IF EXISTS v_discount_summary;
CREATE VIEW v_discount_summary AS
SELECT
    DATE(s.completed_at) AS sale_date,
    s.branch_id,
    s.channel,
    COUNT(DISTINCT s.id) AS orders_with_discount,
    SUM(si.discount_given) AS total_discount,
    SUM(si.amount) AS net_line_sales
FROM sale_items si
JOIN sales s ON si.sale_id = s.id
WHERE s.status = 'completed' AND si.discount_given > 0
GROUP BY DATE(s.completed_at), s.branch_id, s.channel;

DROP VIEW IF EXISTS v_branch_stock_transfers;
CREATE VIEW v_branch_stock_transfers AS
SELECT
    DATE(bst.created_at) AS transfer_date,
    bst.id AS transfer_id,
    bst.organization_id,
    bst.from_branch_id,
    fb.branch_name AS from_branch_name,
    fb.branch_code AS from_branch_code,
    bst.to_branch_id,
    tb.branch_name AS to_branch_name,
    tb.branch_code AS to_branch_code,
    bst.product_code,
    p.product_name,
    bst.quantity,
    bst.from_location,
    bst.to_location,
    bst.notes,
    bst.status,
    bst.accepted_by,
    bst.accepted_at,
    bst.created_by,
    u.username AS created_by_username,
    bst.created_at
FROM branch_stock_transfers bst
JOIN products p ON bst.product_code COLLATE utf8mb4_unicode_ci = p.product_code
JOIN branches fb ON bst.from_branch_id = fb.id
JOIN branches tb ON bst.to_branch_id = tb.id
JOIN users u ON bst.created_by = u.id;

DROP VIEW IF EXISTS v_stock_transfers;
CREATE VIEW v_stock_transfers AS
SELECT
    DATE(smh.created_at) AS transfer_date,
    smh.branch_id,
    b.organization_id,
    smh.product_code,
    MAX(p.product_name) AS product_name,
    smh.from_location,
    smh.to_location,
    SUM(smh.quantity_moved) AS total_moved,
    COUNT(*) AS transfer_count
FROM stock_movement_history smh
JOIN branches b ON smh.branch_id = b.id
JOIN products p ON smh.product_code = p.product_code
    AND p.organization_id = b.organization_id
GROUP BY DATE(smh.created_at), smh.branch_id, b.organization_id, smh.product_code, smh.from_location, smh.to_location;

DROP VIEW IF EXISTS v_invoice_payment_history;
CREATE VIEW v_invoice_payment_history AS
SELECT
    cip.id AS payment_id,
    cip.customer_invoice_id,
    cip.organization_id,
    COALESCE(ci.branch_id, c.branch_id) AS branch_id,
    cip.customer_num,
    c.customer_name,
    ci.invoice_number,
    cip.date_paid,
    cip.amount_paid,
    pm.method_name,
    u.username AS received_by,
    cip.reference_number
FROM customer_invoice_payments cip
JOIN customer_invoices ci ON ci.id = cip.customer_invoice_id
LEFT JOIN customers c ON c.customer_num = cip.customer_num
    AND c.organization_id = cip.organization_id
JOIN payment_methods pm ON cip.payment_method_id = pm.id
JOIN users u ON cip.received_by = u.id;

-- ================================================================
-- SECTION 14: SEED DATA
-- ================================================================

INSERT INTO lpo_statuses (status_code, status_name) VALUES
(0,'Awaiting check'),(1,'Awaiting approval'),(2,'Awaiting send'),
(3,'Awaiting receive'),(4,'Partially received'),(5,'Fully received'),
(6,'Cleared'),(7,'Cancelled / returned');

INSERT INTO payment_methods (method_name, method_code, requires_reference) VALUES
('Cash',        'CASH',   FALSE),
('M-Pesa',      'MPESA',  TRUE),
('Equity Bank', 'EQUITY', TRUE),
('KCB Bank',    'KCB',    TRUE),
('Credit',      'CREDIT', FALSE),
('Airtel Money','AIRTEL', TRUE),
('Cheque',      'CHEQUE', TRUE),
('Legacy import','LEGACY',FALSE);

UPDATE payment_methods SET is_active = FALSE WHERE method_code = 'LEGACY';

INSERT INTO roles (role_name, scope) VALUES
('Organisation Admin','org'),('Branch Manager','branch'),('Cashier','branch'),
('Stock Clerk','branch'),('Route Salesperson','branch'),('Viewer','branch'),
('Distribution Manager','branch');

INSERT INTO expense_groups (group_name) VALUES
('Utilities'),('Rent'),('Salaries'),('Maintenance'),
('Marketing'),('Transport'),('Stationery'),('Other');

INSERT INTO system_settings (allow_below_stock, stock_alert_mode) VALUES (0, 'per_product');

SET FOREIGN_KEY_CHECKS = 1;

-- END SCHEMA v3.1 — Tables: 56 | Triggers: 2 | Views: 36
