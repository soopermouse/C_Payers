-- Read-only preflight before applying the ORIGINAL C Payers migration. Must return five TRUE rows.
SELECT required.column_name, EXISTS (
 SELECT 1 FROM information_schema.columns c
 WHERE c.table_schema=current_schema() AND c.table_name='cm_claim_receipts' AND c.column_name=required.column_name
) AS present
FROM (VALUES ('payer_organization_id'),('claim_share_id'),('external_reference'),('amount_cents'),('recorded_by_user_id')) AS required(column_name);
