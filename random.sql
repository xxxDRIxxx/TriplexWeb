SELECT TOP (10)
    id,
    batch_reference,
    branch_id,
    source_branch_id,
    request_type,
    production_status,
    quantity,
    status,
    is_locked,
    accepted_by_branch_name,
    created_at
FROM dbo.stock_requests
ORDER BY id DESC;