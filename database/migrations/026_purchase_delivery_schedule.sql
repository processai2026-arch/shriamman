-- A delivery plan is independent of the lorry, stock and purchase voucher records.
ALTER TABLE loads ADD CONSTRAINT loads_deal_id_unique UNIQUE (po_id, id);

CREATE TABLE purchase_delivery_schedule (
    id bigserial PRIMARY KEY,
    po_id bigint NOT NULL REFERENCES purchase_orders(id),
    plan_no integer NOT NULL CHECK (plan_no > 0),
    expected_from date,
    expected_to date,
    qty_kg numeric(14,3) CHECK (qty_kg > 0 AND qty_kg < 'NaN'::numeric),
    status text NOT NULL DEFAULT 'planned' CHECK (status IN ('planned', 'linked', 'waived', 'cancelled')),
    actual_load_id bigint UNIQUE,
    reason text CHECK (char_length(btrim(reason)) BETWEEN 1 AND 500),
    created_by bigint NOT NULL REFERENCES users(id),
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_by bigint NOT NULL REFERENCES users(id),
    updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (po_id, plan_no),
    FOREIGN KEY (po_id, actual_load_id) REFERENCES loads (po_id, id),
    CHECK (expected_to IS NULL OR (expected_from IS NOT NULL AND expected_to >= expected_from)),
    CHECK ((status = 'linked') = (actual_load_id IS NOT NULL)),
    CHECK ((status IN ('waived', 'cancelled')) = (reason IS NOT NULL))
);

CREATE INDEX purchase_delivery_schedule_due ON purchase_delivery_schedule (expected_from, expected_to, po_id, plan_no)
    WHERE status = 'planned' AND expected_from IS NOT NULL;

CREATE FUNCTION guard_purchase_delivery_schedule() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'Delivery plans are kept for the purchase history' USING ERRCODE = '23514';
    END IF;
    IF OLD.status <> 'planned' AND OLD IS DISTINCT FROM NEW THEN
        RAISE EXCEPTION 'A resolved delivery plan cannot change' USING ERRCODE = '23514';
    END IF;
    IF (OLD.id, OLD.po_id, OLD.plan_no, OLD.created_by, OLD.created_at)
        IS DISTINCT FROM (NEW.id, NEW.po_id, NEW.plan_no, NEW.created_by, NEW.created_at) THEN
        RAISE EXCEPTION 'Delivery plan identity cannot change' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END;
$$;

CREATE TRIGGER purchase_delivery_schedule_history BEFORE UPDATE OR DELETE ON purchase_delivery_schedule
    FOR EACH ROW EXECUTE FUNCTION guard_purchase_delivery_schedule();
