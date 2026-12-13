-- Other names a party is known by: a spoken Tanglish spelling, the name in Tamil script, a short name. Learned when the
-- user picks the party from "did you mean" candidates, and matched exactly before any fuzzy search.
CREATE TABLE ledger_aliases (
  id          bigserial PRIMARY KEY,
  ledger_id   bigint NOT NULL REFERENCES ledgers(id) ON DELETE CASCADE,
  alias       text NOT NULL,
  alias_key   text NOT NULL,
  created_by  bigint REFERENCES users(id),
  created_at  timestamptz NOT NULL DEFAULT now(),
  UNIQUE (ledger_id, alias_key)
);
CREATE INDEX ledger_aliases_key ON ledger_aliases (alias_key);
