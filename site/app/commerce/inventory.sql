-- One current comparison per binding. No writes to cm_stock, cm_link or cm_movement.
CREATE TABLE cm_inventory (
 id INTEGER PRIMARY KEY REFERENCES cm_link(id) ON DELETE CASCADE,
 stamp TEXT NOT NULL UNIQUE, scope TEXT NOT NULL, revision INTEGER NOT NULL,
 started INTEGER NOT NULL, checked INTEGER, site INTEGER NOT NULL, actual INTEGER,
 target TEXT NOT NULL DEFAULT '{}', error TEXT NOT NULL DEFAULT '', job TEXT
);

-- Legacy rows originate only in the 3.2 upgrade of previously active campaign stock channels.
CREATE TABLE cm_inventory_route (
 shop INTEGER PRIMARY KEY, business INTEGER NOT NULL, campaign INTEGER NOT NULL,
 stamp TEXT NOT NULL UNIQUE, target TEXT NOT NULL, actor TEXT NOT NULL, updated INTEGER NOT NULL
);
