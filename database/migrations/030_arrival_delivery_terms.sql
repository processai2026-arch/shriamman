-- Confirmed terms for the physical lorry. NULL preserves the order default for legacy arrivals.
ALTER TABLE loads ADD COLUMN arrival_delivery_place text CHECK (arrival_delivery_place IN ('theni', 'spot'));
