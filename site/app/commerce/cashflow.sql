-- Local owner forecast. No trading, payout or bank instructions.
CREATE TABLE cm_cash_cut(
 id INTEGER PRIMARY KEY, day INTEGER NOT NULL, balance INTEGER NOT NULL CHECK(balance>=0),
 reserve INTEGER NOT NULL CHECK(reserve>=0), actor TEXT NOT NULL, created INTEGER NOT NULL,
 revision INTEGER NOT NULL, UNIQUE(day,revision)
);
CREATE INDEX cm_cash_balance ON cm_cash_cut(day DESC,revision DESC);
CREATE TABLE cm_cash_plan(
 id INTEGER PRIMARY KEY, direction TEXT NOT NULL CHECK(direction IN ('in','out')),
 category TEXT NOT NULL, channel TEXT NOT NULL DEFAULT '', title TEXT NOT NULL,
 amount INTEGER NOT NULL CHECK(amount>0), due INTEGER NOT NULL,
 state TEXT NOT NULL CHECK(state IN ('expected','confirmed','void')),
 paid INTEGER, actual INTEGER, document TEXT NOT NULL DEFAULT '',
 purchase INTEGER REFERENCES cm_purchase, expense INTEGER REFERENCES cm_expense,
 origin_stamp TEXT NOT NULL DEFAULT '', series TEXT NOT NULL,
 nonce TEXT NOT NULL UNIQUE, revision INTEGER NOT NULL CHECK(revision>0), actor TEXT NOT NULL, created INTEGER NOT NULL, updated INTEGER NOT NULL,
 CHECK((state='confirmed' AND paid IS NOT NULL AND actual>0 AND actual IS NOT NULL AND document<>'')
    OR (state IN ('expected','void') AND paid IS NULL AND actual IS NULL AND document='')),
 CHECK(purchase IS NULL OR expense IS NULL)
);
CREATE INDEX cm_cash_due ON cm_cash_plan(state,due,id);
CREATE INDEX cm_cash_paid ON cm_cash_plan(paid,id) WHERE state='confirmed';
CREATE UNIQUE INDEX cm_cash_purchase ON cm_cash_plan(purchase) WHERE state<>'void';
CREATE UNIQUE INDEX cm_cash_expense ON cm_cash_plan(expense) WHERE state<>'void';
CREATE INDEX cm_cash_series ON cm_cash_plan(series,id);
CREATE TABLE cm_cash_audit(
 plan INTEGER NOT NULL REFERENCES cm_cash_plan, revision INTEGER NOT NULL, event TEXT NOT NULL, note TEXT NOT NULL,
 snapshot TEXT NOT NULL, actor TEXT NOT NULL, created INTEGER NOT NULL, PRIMARY KEY(plan,revision)
);
CREATE UNIQUE INDEX cm_cash_document ON cm_cash_plan(paid,document,direction) WHERE state='confirmed';
