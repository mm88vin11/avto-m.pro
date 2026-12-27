-- Existing contracts cannot be inferred safely for historical orders.
ALTER TABLE cm_order ADD COLUMN route_ref TEXT;
ALTER TABLE cm_return ADD COLUMN request_token TEXT;
CREATE UNIQUE INDEX cm_return_request ON cm_return(request_token) WHERE request_token IS NOT NULL;
