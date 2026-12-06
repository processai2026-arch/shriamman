-- 007 stock moves out: update the existing balance first. (A CHECK is evaluated on the proposed INSERT row
-- before ON CONFLICT, so a negative delta must never go through the INSERT path unless no balance exists.)
CREATE OR REPLACE FUNCTION apply_stock_move() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
  IF TG_OP = 'INSERT' THEN
    IF NEW.direction = 1 THEN
      INSERT INTO stock_balances AS b (item_id, godown_id, state, bags, kg, value)
      VALUES (NEW.item_id, NEW.godown_id, NEW.state, NEW.bags, NEW.kg, NEW.value)
      ON CONFLICT (item_id, godown_id, state) DO UPDATE
        SET bags = b.bags + EXCLUDED.bags, kg = b.kg + EXCLUDED.kg, value = b.value + EXCLUDED.value;
    ELSE
      UPDATE stock_balances SET bags = bags - NEW.bags, kg = kg - NEW.kg, value = value - NEW.value
       WHERE item_id = NEW.item_id AND godown_id = NEW.godown_id AND state = NEW.state;
      IF NOT FOUND THEN
        -- nothing in stock: this insert fails on stock_never_negative, which is the point
        INSERT INTO stock_balances (item_id, godown_id, state, bags, kg, value)
        VALUES (NEW.item_id, NEW.godown_id, NEW.state, -NEW.bags, -NEW.kg, -NEW.value);
      END IF;
    END IF;
    RETURN NEW;
  ELSIF TG_OP = 'DELETE' THEN
    UPDATE stock_balances SET bags = bags - OLD.direction * OLD.bags, kg = kg - OLD.direction * OLD.kg,
                              value = value - OLD.direction * OLD.value
     WHERE item_id = OLD.item_id AND godown_id = OLD.godown_id AND state = OLD.state;
    RETURN OLD;
  END IF;
  RETURN NULL;
END $$;
