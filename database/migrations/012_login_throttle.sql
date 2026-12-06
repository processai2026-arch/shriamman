-- 012 failed sign-ins, to slow down password guessing: 8 failures for a login (or 20 from one address)
-- within 15 minutes locks further tries for 15 minutes. Old rows are pruned on each sign-in.
CREATE TABLE login_failures (
  id      bigserial PRIMARY KEY,
  login   text NOT NULL,
  ip      text,
  at      timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX login_failures_login ON login_failures (lower(login), at);
CREATE INDEX login_failures_ip ON login_failures (ip, at);
