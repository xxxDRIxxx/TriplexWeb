IF DB_ID('TriplexDemoDB') IS NULL
BEGIN
    CREATE DATABASE TriplexDemoDB;
END
GO

USE TriplexDemoDB;
GO

IF OBJECT_ID('dbo.inventory_movements', 'U') IS NOT NULL DROP TABLE dbo.inventory_movements;
IF OBJECT_ID('dbo.stock_alerts', 'U') IS NOT NULL DROP TABLE dbo.stock_alerts;
IF OBJECT_ID('dbo.reservations', 'U') IS NOT NULL DROP TABLE dbo.reservations;
IF OBJECT_ID('dbo.branch_inventory', 'U') IS NOT NULL DROP TABLE dbo.branch_inventory;
IF OBJECT_ID('dbo.paper_items', 'U') IS NOT NULL DROP TABLE dbo.paper_items;
IF OBJECT_ID('dbo.users', 'U') IS NOT NULL DROP TABLE dbo.users;
IF OBJECT_ID('dbo.branches', 'U') IS NOT NULL DROP TABLE dbo.branches;
GO

CREATE TABLE dbo.branches (
    id INT IDENTITY(1,1) PRIMARY KEY,
    name NVARCHAR(100) NOT NULL UNIQUE,
    location NVARCHAR(150) NULL,
    is_active BIT NOT NULL DEFAULT 1
);

CREATE TABLE dbo.users (
    id INT IDENTITY(1,1) PRIMARY KEY,
    username NVARCHAR(80) NOT NULL UNIQUE,
    password_hash NVARCHAR(255) NOT NULL,
    role_name NVARCHAR(40) NOT NULL, -- Admin, IT Support, Operations, Logistics
    branch_id INT NULL REFERENCES dbo.branches(id),
    is_active BIT NOT NULL DEFAULT 1,
    created_at DATETIME2 NOT NULL DEFAULT SYSDATETIME()
);

CREATE TABLE dbo.paper_items (
    id INT IDENTITY(1,1) PRIMARY KEY,
    sku NVARCHAR(60) NOT NULL UNIQUE,
    grade NVARCHAR(100) NOT NULL,
    gsm INT NULL,
    dimensions NVARCHAR(100) NULL,
    base_unit NVARCHAR(20) NOT NULL DEFAULT 'reams'
);

CREATE TABLE dbo.branch_inventory (
    id INT IDENTITY(1,1) PRIMARY KEY,
    branch_id INT NOT NULL REFERENCES dbo.branches(id),
    paper_item_id INT NOT NULL REFERENCES dbo.paper_items(id),
    available_qty INT NOT NULL DEFAULT 0,
    reserved_qty INT NOT NULL DEFAULT 0,
    safety_stock_level INT NOT NULL DEFAULT 15,
    CONSTRAINT UQ_branch_item UNIQUE (branch_id, paper_item_id)
);

CREATE TABLE dbo.reservations (
    id INT IDENTITY(1,1) PRIMARY KEY,
    customer_name NVARCHAR(120) NOT NULL,
    branch_id INT NOT NULL REFERENCES dbo.branches(id),
    paper_item_id INT NOT NULL REFERENCES dbo.paper_items(id),
    qty INT NOT NULL,
    status NVARCHAR(30) NOT NULL DEFAULT 'PENDING_CONFIRMATION',
    expires_at DATETIME2 NULL,
    created_at DATETIME2 NOT NULL DEFAULT SYSDATETIME()
);

CREATE TABLE dbo.stock_alerts (
    id INT IDENTITY(1,1) PRIMARY KEY,
    requesting_branch_id INT NOT NULL REFERENCES dbo.branches(id),
    paper_item_id INT NOT NULL REFERENCES dbo.paper_items(id),
    shortage_qty INT NOT NULL,
    notes NVARCHAR(255) NULL,
    status NVARCHAR(30) NOT NULL DEFAULT 'OPEN',
    created_at DATETIME2 NOT NULL DEFAULT SYSDATETIME()
);

CREATE TABLE dbo.inventory_movements (
    id INT IDENTITY(1,1) PRIMARY KEY,
    branch_id INT NOT NULL REFERENCES dbo.branches(id),
    paper_item_id INT NOT NULL REFERENCES dbo.paper_items(id),
    movement_type NVARCHAR(40) NOT NULL,
    qty_delta INT NOT NULL,
    reference_note NVARCHAR(150) NULL,
    created_at DATETIME2 NOT NULL DEFAULT SYSDATETIME()
);
GO

INSERT INTO dbo.branches (name, location) VALUES
('Makati', 'Demo Branch'),
('Bicutan', 'Demo Branch'),
('Robinson', 'Demo Branch'),
('ACSie', 'Demo Branch'),
('BLS', 'Demo Branch'),
('Cervantes', 'Demo Branch');

-- Demo password for all seeded users below: Demo123!
DECLARE @demoHash NVARCHAR(255) = '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi';

INSERT INTO dbo.users (username, password_hash, role_name, branch_id) VALUES
('admin_demo', @demoHash, 'Admin', NULL),
('it_demo', @demoHash, 'IT Support', NULL);

INSERT INTO dbo.paper_items (sku, grade, gsm, dimensions, base_unit) VALUES
('PPR-A4-80', 'Bond Paper A4', 80, '210x297mm', 'reams'),
('PPR-LG-70', 'Copy Paper Legal', 70, '216x356mm', 'reams');

INSERT INTO dbo.branch_inventory (branch_id, paper_item_id, available_qty, reserved_qty, safety_stock_level)
SELECT b.id, p.id, 100, 0, 15
FROM dbo.branches b
CROSS JOIN dbo.paper_items p;
GO