CREATE TABLE inventory (
    sku TEXT PRIMARY KEY NOT NULL,
    available INTEGER NOT NULL CHECK (available >= 0)
);
CREATE TABLE reservations (
    request_key TEXT PRIMARY KEY NOT NULL,
    sku TEXT NOT NULL,
    quantity INTEGER NOT NULL CHECK (quantity > 0)
);
CREATE TABLE inventory_outbox (
    request_key TEXT PRIMARY KEY NOT NULL REFERENCES reservations(request_key),
    event_type TEXT NOT NULL CHECK (event_type = 'stock.reserved'),
    sku TEXT NOT NULL,
    quantity INTEGER NOT NULL CHECK (quantity > 0)
);
