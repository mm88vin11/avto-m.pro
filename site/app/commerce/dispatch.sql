-- A seller's warehouse is the source of the external order, not a second physical balance.
CREATE TABLE cm_dispatch_route (
 sale INTEGER PRIMARY KEY REFERENCES cm_order, location TEXT NOT NULL, scope TEXT NOT NULL,
 source TEXT NOT NULL, verified INTEGER NOT NULL CHECK(verified IN(0,1)), actor TEXT NOT NULL,
 reason TEXT NOT NULL, revision INTEGER NOT NULL, updated INTEGER NOT NULL);
CREATE INDEX cm_dispatch_location ON cm_dispatch_route(location,verified,sale);
CREATE TABLE cm_dispatch_print (
 printed INTEGER PRIMARY KEY REFERENCES cm_print, sale INTEGER NOT NULL REFERENCES cm_order,
 document TEXT NOT NULL CHECK(document IN ('pick','item','label','shipping')),
 part INTEGER NOT NULL, pages INTEGER NOT NULL, stamp TEXT NOT NULL, digest TEXT NOT NULL,
 token TEXT NOT NULL UNIQUE, reason TEXT NOT NULL);
CREATE INDEX cm_dispatch_prints ON cm_dispatch_print(sale,document,part,printed);
CREATE TABLE cm_dispatch_handoff (
 sale INTEGER PRIMARY KEY REFERENCES cm_order, revision INTEGER NOT NULL, active INTEGER NOT NULL CHECK(active IN(0,1)),
 stamp TEXT NOT NULL, actor TEXT NOT NULL, updated INTEGER NOT NULL);
CREATE TABLE cm_dispatch_event (
 id INTEGER PRIMARY KEY, sale INTEGER NOT NULL REFERENCES cm_order,
 kind TEXT NOT NULL, actor TEXT NOT NULL, created INTEGER NOT NULL, details TEXT NOT NULL);
CREATE INDEX cm_dispatch_history ON cm_dispatch_event(sale,id);
CREATE INDEX cm_print_history ON cm_print(sale,id);
-- Keep single-use Avito label requests from running concurrently.
CREATE TABLE cm_dispatch_label (
 sale INTEGER PRIMARY KEY REFERENCES cm_order, scope TEXT NOT NULL, started INTEGER NOT NULL);
