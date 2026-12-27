-- Inbound transport only. A return waybill never represents a refund or receipt of stock.
CREATE TABLE cm_ozon_return (
 id INTEGER PRIMARY KEY, sale INTEGER NOT NULL REFERENCES cm_shipment(sale),
 account_ref TEXT NOT NULL, posting TEXT NOT NULL, waybill TEXT NOT NULL,
 method INTEGER NOT NULL CHECK(method>0), kind TEXT NOT NULL CHECK(kind IN ('client_return','cancellation')),
 status TEXT NOT NULL, status_at INTEGER NOT NULL, created INTEGER NOT NULL, checked INTEGER NOT NULL,
 UNIQUE(account_ref,waybill));
CREATE INDEX cm_ozon_return_sale ON cm_ozon_return(sale,id);
CREATE TABLE cm_ozon_return_event (
 inbound INTEGER NOT NULL REFERENCES cm_ozon_return(id),
 happened INTEGER NOT NULL, status TEXT NOT NULL, PRIMARY KEY(inbound,happened));
