CREATE TABLE inventory (
    sku VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    available INT UNSIGNED NOT NULL
) ENGINE=InnoDB;
CREATE TABLE reservations (
    request_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    sku VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    quantity INT UNSIGNED NOT NULL CHECK (quantity > 0)
) ENGINE=InnoDB;
CREATE TABLE inventory_outbox (
    request_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    event_type VARCHAR(32) NOT NULL,
    sku VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    quantity INT UNSIGNED NOT NULL CHECK (quantity > 0),
    FOREIGN KEY (request_key) REFERENCES reservations(request_key),
    CHECK (event_type = 'stock.reserved')
) ENGINE=InnoDB;
