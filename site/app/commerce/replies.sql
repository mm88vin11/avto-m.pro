-- Approval, the actual hand-off and later reconciliation are different events.
ALTER TABLE cm_thread ADD COLUMN source_page INTEGER NOT NULL DEFAULT 0;
CREATE TABLE cm_reply_work (
 thread INTEGER PRIMARY KEY REFERENCES cm_thread ON DELETE CASCADE,
 version INTEGER NOT NULL, context TEXT NOT NULL, body TEXT NOT NULL, editor TEXT NOT NULL, edited INTEGER NOT NULL,
 approver TEXT NOT NULL DEFAULT '', approved INTEGER, started INTEGER, settled INTEGER, resolver TEXT NOT NULL DEFAULT '',
 outcome TEXT NOT NULL CHECK(outcome IN ('draft','queued','sending','review','sent','confirmed','closed','external')));
CREATE INDEX cm_reply_active ON cm_reply_work(outcome,edited,thread);

-- Only an untouched, nonrunning job can safely return to draft on upgrade.
-- Old jobs with an uncertain outcome stay locked for manual reconciliation.
INSERT INTO cm_reply_work(thread,version,context,body,editor,edited,started,outcome)
 SELECT t.id,1,'',coalesce(t.answer,''),'До обновления',coalesce(j.updated,t.created),
 CASE WHEN j.state='pending' AND j.attempts=0 THEN NULL ELSE coalesce(j.updated,t.created) END,
 CASE WHEN j.state='pending' AND j.attempts=0 THEN 'draft' ELSE 'review' END
 FROM cm_thread t LEFT JOIN cm_job j ON j.uniq='reply:'||t.id WHERE t.state='pending';
UPDATE cm_thread SET state='open',answer=NULL WHERE id IN(SELECT thread FROM cm_reply_work WHERE outcome='draft');
UPDATE cm_job SET state='skipped',error='Ответ сохранён в черновиках. Сверьте переписку перед отправкой.'
 WHERE kind='reply' AND uniq IN(SELECT 'reply:'||thread FROM cm_reply_work WHERE outcome='draft');
UPDATE cm_job SET state='review',error='Сверьте старую попытку на площадке. Повтор отключён.'
 WHERE kind='reply' AND uniq IN(SELECT 'reply:'||thread FROM cm_reply_work WHERE outcome='review');

-- The shop owner enables advertising independently of service mail.
CREATE TABLE cm_mkt_policy (
 id INTEGER PRIMARY KEY CHECK(id=1), version INTEGER NOT NULL, active INTEGER NOT NULL CHECK(active IN(0,1)),
 audience INTEGER NOT NULL CHECK(audience>=0), budget INTEGER NOT NULL CHECK(budget>=0),
 gap INTEGER NOT NULL CHECK(gap>=0), updated INTEGER, actor TEXT NOT NULL DEFAULT '');
INSERT INTO cm_mkt_policy(id,version,active,audience,budget,gap) VALUES(1,1,0,0,0,0);
