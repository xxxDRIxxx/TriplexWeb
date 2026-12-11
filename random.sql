USE TriplexDemoDB;
GO

IF OBJECT_ID('dbo.stock_requests', 'U') IS NOT NULL
BEGIN
    IF COL_LENGTH('dbo.stock_requests', 'approved_by') IS NULL
        ALTER TABLE dbo.stock_requests ADD [approved_by] NVARCHAR(255) NULL;
    IF COL_LENGTH('dbo.stock_requests', 'confirmed_by') IS NULL
        ALTER TABLE dbo.stock_requests ADD [confirmed_by] NVARCHAR(255) NULL;
    IF COL_LENGTH('dbo.stock_requests', 'shipped_by') IS NULL
        ALTER TABLE dbo.stock_requests ADD [shipped_by] NVARCHAR(255) NULL;
    IF COL_LENGTH('dbo.stock_requests', 'received_by') IS NULL
        ALTER TABLE dbo.stock_requests ADD [received_by] NVARCHAR(255) NULL;
    IF COL_LENGTH('dbo.stock_requests', 'approved_at') IS NULL
        ALTER TABLE dbo.stock_requests ADD [approved_at] DATETIME2 NULL;
    IF COL_LENGTH('dbo.stock_requests', 'confirmed_at') IS NULL
        ALTER TABLE dbo.stock_requests ADD [confirmed_at] DATETIME2 NULL;
    IF COL_LENGTH('dbo.stock_requests', 'shipped_at') IS NULL
        ALTER TABLE dbo.stock_requests ADD [shipped_at] DATETIME2 NULL;
    IF COL_LENGTH('dbo.stock_requests', 'received_at') IS NULL
        ALTER TABLE dbo.stock_requests ADD [received_at] DATETIME2 NULL;
END
GO