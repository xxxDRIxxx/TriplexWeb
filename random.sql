USE TriplexDemoDB;
GO

-- 1. Drop the table-wide UNIQUE constraint on item_name
IF EXISTS (SELECT 1 FROM sys.key_constraints WHERE name = 'UQ__items__ACA52A972DA46902')
BEGIN
    ALTER TABLE dbo.items DROP CONSTRAINT [UQ__items__ACA52A972DA46902];
END
GO

-- 2. Enforce uniqueness per branch instead of globally across all branches
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'UX_items_branch_item_name' AND object_id = OBJECT_ID('dbo.items'))
BEGIN
    CREATE UNIQUE INDEX UX_items_branch_item_name
    ON dbo.items (branch_id, item_name);
END
GO