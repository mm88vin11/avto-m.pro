-- Each confirmed change creates a new recipe. Sales point to their original recipe,
-- including after the owner suspends or replaces it. A disabled recipe has no parts.
CREATE TABLE cm_package_version(
 id INTEGER PRIMARY KEY, product INTEGER NOT NULL REFERENCES cm_stock(product),
 sku TEXT NOT NULL, enabled INTEGER NOT NULL CHECK(enabled IN (0,1)),
 actor TEXT NOT NULL, changed INTEGER NOT NULL,
 UNIQUE(product,id));
CREATE INDEX cm_package_history ON cm_package_version(product,changed);
CREATE TABLE cm_package_item(
 version INTEGER NOT NULL REFERENCES cm_package_version, component INTEGER NOT NULL REFERENCES cm_stock(product),
 sku TEXT NOT NULL, units INTEGER NOT NULL CHECK(units BETWEEN 1 AND 1000),
 PRIMARY KEY(version,component));
CREATE INDEX cm_package_used ON cm_package_item(component,version);
CREATE TABLE cm_package(
 product INTEGER PRIMARY KEY, version INTEGER NOT NULL,
 FOREIGN KEY(product,version) REFERENCES cm_package_version(product,id));
CREATE TABLE cm_package_line(
 line INTEGER PRIMARY KEY REFERENCES cm_line, version INTEGER NOT NULL REFERENCES cm_package_version);
CREATE INDEX cm_package_open ON cm_line(product,sale);

CREATE VIEW cm_package_parts AS
 SELECT p.product,p.version,i.component,i.units,i.sku
 FROM cm_package p JOIN cm_package_version v ON v.id=p.version AND v.enabled=1
 JOIN cm_package_item i ON i.version=v.id;
CREATE VIEW cm_package_snapshot AS
 SELECT l.line,l.version,i.component,i.sku,i.units
 FROM cm_package_line l JOIN cm_package_item i ON i.version=l.version;

-- Keep cm_stock physical. Physical counts, costs and reserves must never be
-- aggregated with virtual capacity. Missing or exhausted components give zero.
CREATE VIEW cm_sale_stock AS
 SELECT s.product,
    CASE WHEN v.enabled=1 THEN COALESCE((
        SELECT MIN(MAX(0,coalesce(c.qty-c.buffer,0))/i.units)
        FROM cm_package_item i LEFT JOIN cm_stock c ON c.product=i.component
        WHERE i.version=v.id),0) ELSE s.qty END qty,
    s.buffer,s.price,s.revision,s.updated,CASE WHEN v.enabled=1 THEN v.id ELSE 0 END package_version
 FROM cm_stock s LEFT JOIN cm_package p ON p.product=s.product
 LEFT JOIN cm_package_version v ON v.id=p.version;

CREATE TRIGGER cm_package_no_units BEFORE UPDATE OF qty,buffer ON cm_stock
WHEN (NEW.qty<>0 OR NEW.buffer<>0) AND EXISTS(SELECT 1 FROM cm_package_parts WHERE product=NEW.product)
BEGIN SELECT RAISE(ABORT,'Adjust component stock instead'); END;
CREATE TRIGGER cm_package_fixed_version BEFORE UPDATE ON cm_package_version
BEGIN SELECT RAISE(ABORT,'Immutable package version'); END;
CREATE TRIGGER cm_package_fixed_item BEFORE UPDATE ON cm_package_item
BEGIN SELECT RAISE(ABORT,'Immutable package component'); END;
CREATE TRIGGER cm_package_keep_item BEFORE DELETE ON cm_package_item
BEGIN SELECT RAISE(ABORT,'Immutable package component'); END;
CREATE TRIGGER cm_package_sealed BEFORE INSERT ON cm_package_item
WHEN EXISTS(SELECT 1 FROM cm_package WHERE version=NEW.version)
  OR EXISTS(SELECT 1 FROM cm_package_line WHERE version=NEW.version)
BEGIN SELECT RAISE(ABORT,'Package version already in use'); END;
CREATE TRIGGER cm_package_fixed_line BEFORE UPDATE ON cm_package_line
BEGIN SELECT RAISE(ABORT,'Immutable package allocation'); END;
CREATE TRIGGER cm_package_keep_line BEFORE DELETE ON cm_package_line
BEGIN SELECT RAISE(ABORT,'Immutable package allocation'); END;
-- Keep the identity confirmed by the owner while listing these quantities.
CREATE TRIGGER cm_package_identity BEFORE UPDATE OF sku,brand_id ON products
WHEN (NEW.sku COLLATE BINARY IS NOT OLD.sku OR NEW.brand_id IS NOT OLD.brand_id)
 AND EXISTS (SELECT 1 FROM cm_package_parts WHERE product=OLD.id OR component=OLD.id)
BEGIN SELECT RAISE(ABORT,'Check active package before changing its identity'); END;
