CREATE TABLE IF NOT EXISTS payments (
    scope VARBINARY(64) NOT NULL,
    payment_id VARBINARY(64) NOT NULL,
    customer_ref VARBINARY(64) NOT NULL,
    amount_minor INT UNSIGNED NOT NULL CHECK (amount_minor BETWEEN 1 AND 999999999),
    currency VARBINARY(3) NOT NULL CHECK (currency IN ('EUR', 'USD')),
    status VARBINARY(9) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'failed', 'succeeded')),
    PRIMARY KEY (scope, payment_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS receipts (
    scope VARBINARY(64) NOT NULL,
    event_id VARBINARY(64) NOT NULL,
    payment_id VARBINARY(64) NOT NULL,
    event_type VARBINARY(9) NOT NULL CHECK (event_type IN ('pending', 'failed', 'succeeded')),
    amount_minor INT UNSIGNED NOT NULL CHECK (amount_minor BETWEEN 1 AND 999999999),
    currency VARBINARY(3) NOT NULL CHECK (currency IN ('EUR', 'USD')),
    PRIMARY KEY (scope, event_id),
    FOREIGN KEY (scope, payment_id) REFERENCES payments (scope, payment_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS journals (
    scope VARBINARY(64) NOT NULL,
    payment_id VARBINARY(64) NOT NULL,
    PRIMARY KEY (scope, payment_id),
    FOREIGN KEY (scope, payment_id) REFERENCES payments (scope, payment_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS entries (
    scope VARBINARY(64) NOT NULL,
    payment_id VARBINARY(64) NOT NULL,
    line_no SMALLINT UNSIGNED NOT NULL,
    side VARBINARY(6) NOT NULL CHECK (side IN ('debit', 'credit')),
    account VARBINARY(32) NOT NULL,
    customer_ref VARBINARY(64),
    amount_minor INT UNSIGNED NOT NULL CHECK (amount_minor BETWEEN 1 AND 999999999),
    currency VARBINARY(3) NOT NULL CHECK (currency IN ('EUR', 'USD')),
    PRIMARY KEY (scope, payment_id, line_no),
    FOREIGN KEY (scope, payment_id) REFERENCES journals (scope, payment_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS outbox (
    message_id VARBINARY(64) NOT NULL,
    scope VARBINARY(64) NOT NULL,
    payment_id VARBINARY(64) NOT NULL,
    message_type VARBINARY(32) NOT NULL DEFAULT 'PaymentPosted' CHECK (message_type = 'PaymentPosted'),
    delivered_at DATETIME(6),
    PRIMARY KEY (message_id),
    UNIQUE KEY one_message (scope, payment_id),
    FOREIGN KEY (scope, payment_id) REFERENCES journals (scope, payment_id)
) ENGINE=InnoDB;
