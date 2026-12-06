-- A shortage, rate difference or quality cut that the owner says Yes (or Alter) to is recovered from the
-- supplier with a Debit Note against the bill. The exception keeps the voucher it produced, so it is
-- booked exactly once, whether the decision comes before or after the lorry is posted.
ALTER TABLE exceptions ADD COLUMN voucher_id bigint REFERENCES vouchers(id);
CREATE UNIQUE INDEX exceptions_voucher_once ON exceptions (voucher_id) WHERE voucher_id IS NOT NULL;
