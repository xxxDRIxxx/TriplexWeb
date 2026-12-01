USE TriplexDemoDB;
GO

UPDATE dbo.items SET quantity = 45, safety_stock = 15 WHERE external_item_id = 24413;
UPDATE dbo.items SET quantity = 7,  safety_stock = 15 WHERE external_item_id = 24414;
UPDATE dbo.items SET quantity = 62, safety_stock = 15 WHERE external_item_id = 19394;
UPDATE dbo.items SET quantity = 11, safety_stock = 15 WHERE external_item_id = 1580;
UPDATE dbo.items SET quantity = 85, safety_stock = 15 WHERE external_item_id = 67860;
UPDATE dbo.items SET quantity = 4,  safety_stock = 15 WHERE external_item_id = 81753;
UPDATE dbo.items SET quantity = 28, safety_stock = 15 WHERE external_item_id = 46853;
GO

-- Verify your clean 7-item inventory
SELECT id, external_item_id, sku, item_name, category_id, branch_id, quantity, safety_stock
FROM dbo.items
ORDER BY id ASC;