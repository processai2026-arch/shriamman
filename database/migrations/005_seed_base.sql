-- 005 base data every install needs (no client parties here; those come from the Tally import)

INSERT INTO company (id, name, state_name, state_code) VALUES (1, 'Shri Amman Dhall Mill', 'Tamil Nadu', '33');

INSERT INTO ledger_groups (name, nature, is_reserved) VALUES
 ('Capital Account','liabilities',true), ('Loans (Liability)','liabilities',true), ('Current Liabilities','liabilities',true),
 ('Fixed Assets','assets',true), ('Investments','assets',true), ('Current Assets','assets',true),
 ('Purchase Accounts','expenses',true), ('Direct Expenses','expenses',true), ('Indirect Expenses','expenses',true),
 ('Sales Accounts','income',true), ('Direct Incomes','income',true), ('Indirect Incomes','income',true),
 ('Suspense A/c','liabilities',true), ('Branch / Divisions','liabilities',true), ('Misc. Expenses (ASSET)','assets',true);
INSERT INTO ledger_groups (name, parent_id, nature, is_reserved)
SELECT g.name, p.id, p.nature, true FROM (VALUES
 ('Sundry Creditors','Current Liabilities'), ('Duties & Taxes','Current Liabilities'), ('Provisions','Current Liabilities'),
 ('Sundry Debtors','Current Assets'), ('Bank Accounts','Current Assets'), ('Cash-in-Hand','Current Assets'),
 ('Deposits (Asset)','Current Assets'), ('Loans & Advances (Asset)','Current Assets'), ('Stock-in-Hand','Current Assets'),
 ('Secured Loans','Loans (Liability)'), ('Unsecured Loans','Loans (Liability)'), ('Bank OD A/c','Loans (Liability)'),
 ('Reserves & Surplus','Capital Account')
) AS g(name, parent) JOIN ledger_groups p ON p.name = g.parent;

INSERT INTO units (symbol, name, decimals) VALUES ('Bag','Bag',2), ('kgs','Kilograms',3), ('Qtl','Quintal',2), ('MT','Metric ton',3), ('Nos','Numbers',0);

INSERT INTO godowns (name) VALUES ('Main Location'), ('Raw store'), ('FG store');

INSERT INTO stock_groups (name) VALUES ('Raw pulses'), ('Dhall'), ('Dhall Split'), ('By-products'), ('Packing'), ('Trading items');

-- Voucher types exactly as in their Tally (meeting 30 Nov 2026)
INSERT INTO voucher_types (name, base_type, shortcut, is_inventory) VALUES
 ('CASH RECEIPT','Receipt','F6',false), ('CASH SALES','Sales','F8',true), ('Contra','Contra','F4',false),
 ('Credit Note','Credit Note','Alt+F6',false), ('CREDIT SALES','Sales','F8',true), ('CST PURCHASES','Purchase','F9',true),
 ('Debit Note','Debit Note','Alt+F5',false), ('EXPORT SALES','Sales','F8',true), ('GST PURCHASE','Purchase','F9',true),
 ('GST SALES','Sales','F8',true), ('IMPORT PURCHASES','Purchase','F9',true), ('Journal','Journal','F7',false),
 ('LOCAL PURCHASES','Purchase','F9',true), ('Memorandum','Memorandum',NULL,false),
 ('OTHER STATE PURCHASE - EXAMPTED','Purchase','F9',true), ('Payment','Payment','F5',false), ('Purchase','Purchase','F9',true),
 ('PURCHASE EXPENSES','Purchase','F9',false), ('Receipt','Receipt','F6',false), ('Reversing Journal','Reversing Journal',NULL,false),
 ('SALE PATTIAL','Sales','F8',true), ('Sales','Sales','F8',true),
 ('DC','Delivery Note','Alt+F8',true), ('Physical Stock','Physical Stock','Ctrl+F7',true), ('Processing','Stock Journal','Alt+F7',true),
 ('Receipt Note','Receipt Note','Alt+F9',true), ('Rejections In','Rejections In','Ctrl+F6',true),
 ('Rejections Out','Rejections Out','Ctrl+F5',true), ('Stock Journal','Stock Journal','Alt+F7',true);

-- The permanent purchase checklist (video s1 + transcript audio 2); owner can edit
INSERT INTO checklist_templates (key, label, hint, sort) VALUES
 ('delivery_place','Delivery place','Theni delivery: freight is supplier''s. Spot: freight is our cost',1),
 ('cash_discount','Cash discount','CD % on prompt payment, checked on every bill',2),
 ('weight_shortage','Weight shortage','Theni slip vs bill, every load',3),
 ('quality','Quality dispute','Size small, moisture, damage — asked on arrival',4),
 ('advance','Advance variation','Round-figure advances tracked against bills',5),
 ('lorry_freight','Lorry freight','Booked once per lorry receipt',6),
 ('tds','TDS','0.1 % 194Q after turnover above ₹50 L',7),
 ('rate','Rate','Every bill vs the agreed rate',8),
 ('broker','Broker','Broker on every bill',9),
 ('lorry_documents','Lorry documents','RC + 194C declaration',10),
 ('gps_photo','GPS unloading photo','Required for every load',11),
 ('final_bill','Final bill vs proforma','Weight and bags',12);

INSERT INTO rules (key, value, label) VALUES
 ('weight_shortage_tolerance_kg', '50', 'Shortage per lorry accepted without asking (kg)'),
 ('weight_shortage_tolerance_pct', '0.5', 'Shortage per lorry accepted without asking (%)'),
 ('rate_tolerance_per_kg', '0', 'Bill rate difference accepted without asking (₹/kg)'),
 ('default_cd_percent', '3', 'Default cash discount %'),
 ('tds_194q_threshold', '5000000', 'TDS 194Q starts after this purchase value per PAN per year (₹)'),
 ('tds_194q_rate', '0.1', 'TDS 194Q rate %'),
 ('po_inactivity_hours', '24', 'Alert when an open deal has no activity for (hours)'),
 ('gps_photo_max_minutes_after_theni', '720', 'GPS unloading photo must be within this many minutes of Theni weighment'),
 ('morning_checklist_time', '"07:30"', 'Morning checklist time'),
 ('evening_report_time', '"20:00"', 'Evening report time'),
 ('auto_accept_when_all_match', 'true', 'Post a load silently when every check passes');

INSERT INTO yield_standards (output_kind, label, pct, tolerance_pct) VALUES
 ('dal','Urad dal (Uruttu)',76,2.5), ('split','Split (Pattai)',5,1.5), ('husk','Husk',0,1),
 ('kurunai','Kurunai (broken)',2,1), ('dust','Dust (Thavudu)',16,2), ('loss','Process loss',1,1);

INSERT INTO expense_heads (name) VALUES ('Electricity (EB)'), ('Oil'), ('Labour'), ('Lorry freight'), ('Bank interest'), ('Packing bags'), ('Unloading charges');

-- AI providers and models. Keys are added on the AI models screen (never in files).
INSERT INTO ai_providers (key, label, kind, base_url) VALUES
 ('scripted','Built-in (no key, for testing)','scripted',NULL),
 ('gemini','Google Gemini','gemini','https://generativelanguage.googleapis.com/v1beta'),
 ('groq','Groq','openai_compat','https://api.groq.com/openai/v1'),
 ('anthropic','Anthropic Claude','anthropic','https://api.anthropic.com'),
 ('openai_compat','Other (OpenAI-compatible)','openai_compat',NULL);

INSERT INTO ai_models (provider_id, model_id, label, vision, audio, tools, cache, context_tokens, in_usd, out_usd, cache_write_usd, cache_read_usd, is_free_tier)
SELECT p.id, m.model_id, m.label, m.vision, m.audio, m.tools, m.cache, m.ctx, m.i, m.o, m.cw, m.cr, m.free
FROM (VALUES
 ('scripted','scripted-v1','Built-in test replies',true,true,true,false,32000,0,0,0,0,true),
 ('gemini','gemini-3.5-flash','Gemini 3.5 Flash',true,true,true,true,1000000,0,0,0,0,true),
 ('gemini','gemini-3.5-flash-lite','Gemini 3.5 Flash-Lite',true,true,true,true,1000000,0,0,0,0,true),
 ('groq','openai/gpt-oss-120b','GPT-OSS 120B on Groq',false,false,true,false,128000,0,0,0,0,true),
 ('anthropic','claude-haiku-5-5','Claude Haiku 5.5',true,false,true,true,1000000,0.10,0.50,0.125,0.01,false),
 ('anthropic','claude-sonnet-5-5','Claude Sonnet 5.5',true,false,true,true,1000000,2.00,10.00,2.50,0.10,false)
) AS m(provider, model_id, label, vision, audio, tools, cache, ctx, i, o, cw, cr, free)
JOIN ai_providers p ON p.key = m.provider;

-- Test mode: free models first, the built-in scripted model last so the app always answers.
INSERT INTO ai_routes (task, label, model_ids, max_tokens, mode)
SELECT t.task, t.label, ARRAY(SELECT m.id FROM unnest(t.models) WITH ORDINALITY AS u(mid, ord) JOIN ai_models m ON m.model_id = u.mid ORDER BY u.ord), t.max_tokens, 'test'
FROM (VALUES
 ('agent_chat','Agent chat and actions', ARRAY['gemini-3.5-flash-lite','gemini-3.5-flash','openai/gpt-oss-120b','scripted-v1'], 4096),
 ('extract_entities','Voice/text to draft order', ARRAY['gemini-3.5-flash-lite','gemini-3.5-flash','openai/gpt-oss-120b','scripted-v1'], 2048),
 ('ocr_document','Read bills, slips and photos', ARRAY['gemini-3.5-flash','gemini-3.5-flash-lite','scripted-v1'], 4096),
 ('voice_transcribe','Tamil / English voice notes', ARRAY['gemini-3.5-flash','gemini-3.5-flash-lite','scripted-v1'], 2048),
 ('digest','Morning checklist and evening report', ARRAY['gemini-3.5-flash-lite','openai/gpt-oss-120b','scripted-v1'], 2048),
 ('bank_categorise','Bank statement lines', ARRAY['gemini-3.5-flash-lite','openai/gpt-oss-120b','scripted-v1'], 2048),
 ('compact','Summarise old chat (compact)', ARRAY['gemini-3.5-flash-lite','openai/gpt-oss-120b','scripted-v1'], 1500)
) AS t(task, label, models, max_tokens);

INSERT INTO wallet (id) VALUES (1);
