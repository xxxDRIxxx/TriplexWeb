-- Temporary demo database for TriplexWebPortalSystem
IF DB_ID('TriplexDemoDB') IS NULL
BEGIN
    CREATE DATABASE TriplexDemoDB;
END
GO

USE TriplexDemoDB;
GO

CREATE TABLE branches (
    id INT IDENTITY(1,1) PRIMARY KEY,
    name NVARCHAR(100) NOT NULL,
    location NVARCHAR(150) NULL,
    is_active BIT NOT NULL DEFAULT 1
);

CREATE TABLE paper_items (
    id INT IDENTITY(1,1) PRIMARY KEY,
    sku NVARCHAR(60) NOT NULL UNIQUE,
    grade NVARCHAR(100) NOT NULL,
    gsm INT NULL,
    dimensions NVARCHAR(100) NULL,
    base_unit NVARCHAR(20) NOT NULL DEFAULT 'sheets'
);

CREATE TABLE branch_inventory (
    id INT IDENTITY(1,1) PRIMARY KEY,
    branch_id INT NOT NULL REFERENCES branches(id),
    paper_item_id INT NOT NULL REFERENCES paper_items(id),
    available_qty INT NOT NULL DEFAULT 0,
    reserved_qty INT NOT NULL DEFAULT 0,
    safety_stock_level INT NOT NULL DEFAULT 0
);

CREATE TABLE reservations (
    id INT IDENTITY(1,1) PRIMARY KEY,
    customer_id INT NOT NULL,
    branch_id INT NOT NULL REFERENCES branches(id),
    paper_item_id INT NOT NULL REFERENCES paper_items(id),
    qty INT NOT NULL,
    status NVARCHAR(30) NOT NULL DEFAULT 'PENDING_CONFIRMATION',
    expires_at DATETIME2 NULL,
    created_at DATETIME2 NOT NULL DEFAULT SYSDATETIME()
);

CREATE TABLE stock_alerts (
    id INT IDENTITY(1,1) PRIMARY KEY,
    requesting_branch_id INT NOT NULL REFERENCES branches(id),
    paper_item_id INT NOT NULL REFERENCES paper_items(id),
    shortage_qty INT NOT NULL,
    status NVARCHAR(30) NOT NULL DEFAULT 'OPEN',
    created_at DATETIME2 NOT NULL DEFAULT SYSDATETIME()
);

CREATE TABLE inventory_movements (
    id INT IDENTITY(1,1) PRIMARY KEY,
    branch_id INT NOT NULL REFERENCES branches(id),
    paper_item_id INT NOT NULL REFERENCES paper_items(id),
    movement_type NVARCHAR(40) NOT NULL,
    qty_delta INT NOT NULL,
    reference_id INT NULL,
    created_at DATETIME2 NOT NULL DEFAULT SYSDATETIME()
);

-- Seed sample branches matching the repository modules
INSERT INTO branches (name, location) VALUES
('Acsie', 'Demo Branch'),
('BLS', 'Demo Branch'),
('Bicutan', 'Demo Branch'),
('Cerventes', 'Demo Branch'),
('Makati', 'Demo Branch'),
('Robinson', 'Demo Branch');

-- Seed sample paper items
INSERT INTO paper_items (sku, grade, gsm, dimensions, base_unit) VALUES
('PPR-A4-80', 'Bond Paper A4', 80, '210x297mm', 'reams'),
('PPR-LG-70', 'Copy Paper Legal', 70, '216x356mm', 'reams');

-- Seed sample inventory
INSERT INTO branch_inventory (branch_id, paper_item_id, available_qty, reserved_qty, safety_stock_level)
SELECT b.id, p.id, 100, 0, 20
FROM branches b
CROSS JOIN paper_items p;