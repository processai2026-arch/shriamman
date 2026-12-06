-- 006 secrets stored as base64 text; read-only grants for the agent's query login

ALTER TABLE ai_providers ALTER COLUMN api_keys_enc TYPE text USING encode(api_keys_enc, 'base64');
ALTER TABLE transporters ALTER COLUMN bank_acct_enc TYPE text USING encode(bank_acct_enc, 'base64');

-- The agent's read-only login sees business data only: never users, secrets, AI internals or the wallet.
DO $$
BEGIN
  IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'amman_ai_ro') THEN
    EXECUTE 'GRANT USAGE ON SCHEMA public TO amman_ai_ro';
    EXECUTE 'GRANT SELECT ON company, ledger_groups, ledgers, units, stock_groups, godowns, stock_items, voucher_types,
             vehicles, tds_declarations_194c, purchase_orders, po_revisions, po_checklist, loads, cross_checks, exceptions,
             quality_checks, deduction_charts, deduction_lines, vouchers, voucher_entries, stock_balances, stock_moves,
             freight_bookings, tds_entries, yield_standards, milling_batches, milling_outputs, expense_heads,
             bank_statements, bank_lines, ledger_balances, po_progress, deal_memory, rules TO amman_ai_ro';
    -- transporters without bank columns
    EXECUTE 'GRANT SELECT (id, name, owner_name, phone, ledger_id, created_at) ON transporters TO amman_ai_ro';
  END IF;
END $$;
