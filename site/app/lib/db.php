<?php
if (!defined('AVTOM')) { http_response_code(404); exit; }

const DB_SCHEMA_VERSION = 56;

function db() {
  static $pdo = null;
  if ($pdo) return $pdo;
  // CLI audit may inspect a previous release. Never migrate, seed or write to its database.
  if (PHP_SAPI === 'cli' && defined('AVTOM_AUDIT_DB')) {
    $reader = new PDO('sqlite:' . AVTOM_AUDIT_DB, null, null, [
      PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
      PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
      PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY,
    ]);
    $reader->exec('PRAGMA query_only=ON; PRAGMA busy_timeout=1500');
    return $pdo = $reader;
  }
  $file = cfg('data_dir') . '/avtom.sqlite';
  $new = !is_file($file);
  $pdo = new PDO('sqlite:' . $file, null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
  ]);
  $pdo->exec('PRAGMA busy_timeout = 5000; PRAGMA foreign_keys = ON; PRAGMA journal_mode = WAL; PRAGMA synchronous = NORMAL;');
  $v = (int)$pdo->query('PRAGMA user_version')->fetchColumn();
  if ($v < DB_SCHEMA_VERSION) {
    try { $v=db_migrate($pdo, $v); }
    catch (Throwable $e) {
      $pdo=null;
      throw $e;
    }
    require_once APP_DIR . '/seed/seed.php';
    if ($v === 0) {
      $pdo->beginTransaction();
      seed_all($pdo);
      $pdo->commit();
    } else {
      if ($v < 4) seed_upgrade_2611(); // графика заказчика от 26.11: баннеры, чистые картинки плиток
      if ($v < 5) seed_upgrade_2811(); // короче тексты главной, баннер раз в 3 секунды
    }
    if ($v < 7) {
      // v7: ассортимент из выгрузки Ozon (упоры Stellox и BSG) — добавляется и в новую, и в уже работающую базу
      require_once APP_DIR . '/seed/ozon.php';
      $pdo->beginTransaction();
      try { seed_ozon($pdo); $pdo->commit(); }
      catch (Throwable $e) { $pdo->rollBack(); $pdo->exec('PRAGMA user_version = ' . max(1, $v)); throw $e; }
    }
    // v9: ссылки товаров из столбцов wb_url / ozon_url / avito_url — в общую таблицу площадок (и после начального наполнения)
    if ($v < 9) {
      $ids = array_column($pdo->query('SELECT code, id FROM marketplaces')->fetchAll(), 'id', 'code');
      foreach (['wb' => 'wb_url', 'ozon' => 'ozon_url', 'avito' => 'avito_url'] as $code => $col)
        if (isset($ids[$code])) $pdo->exec("INSERT OR IGNORE INTO product_links (product_id, mp_id, url) SELECT id, " . (int)$ids[$code] . ", $col FROM products WHERE COALESCE($col, '') != ''");
      require_once APP_DIR . '/seed/news.php';
      try { seed_news($pdo); } catch (Throwable $e) { log_err('seed news: ' . $e->getMessage()); }
    }
    // новая база: характеристики «для покупателя» по умолчанию (справа у цены)
    if ($v === 0) $pdo->exec("UPDATE attributes SET in_buy = 1 WHERE code IN ('force', 'length', 'volume')");
  }
  // фото начального наполнения догружаются порциями (см. seed/ozon.php)
  static $photosChecked = false;
  if (!$photosChecked && (PHP_SAPI==='cli'||!preg_match('~^/(?:account|checkout|payment-notification|shipping-notification|admin/commerce)(?:/|\?|$)~',$_SERVER['REQUEST_URI']??''))) {
    $photosChecked = true;
    if ($pdo->query("SELECT 1 FROM settings WHERE key = 'seed.photos_pending'")->fetchColumn()) {
      require_once APP_DIR . '/seed/ozon.php';
      ozon_photos_step($pdo);
    }
  }
  return $pdo;
}

function q($sql, $p = []) { $s = db()->prepare(shop_sql($sql)); $s->execute($p); return $s; }
function q_all($sql, $p = []) { return q($sql, $p)->fetchAll(); }
function q_one($sql, $p = []) { $r = q($sql, $p)->fetch(); return $r === false ? null : $r; }
function q_val($sql, $p = []) { $r = q($sql, $p)->fetchColumn(); return $r === false ? null : $r; }
function q_ins($table, array $row) {
  $cols = array_keys($row);
  $values = array_fill(0,count($cols),'?');
  if ($table==='products' && !array_key_exists('id',$row)) {
    // Allocate in this INSERT under the SQLite writer lock, including explicit import transactions.
    // An old product ID still owns its Avito ad, prices, settings and history after deletion.
    $cols[]='id';
    $values[]='(SELECT last_id+1 FROM product_sequence WHERE slot=1)';
  }
  q('INSERT INTO ' . $table . ' (' . implode(',', $cols) . ') VALUES (' . implode(',', $values) . ')', array_values($row));
  return (int)db()->lastInsertId();
}
function q_upd($table, array $row, $id) {
  $set = implode(',', array_map(fn($c) => "$c = ?", array_keys($row)));
  q("UPDATE $table SET $set WHERE id = ?", array_merge(array_values($row), [$id]));
}

function db_migrate(PDO $pdo, int $from): int {
  // Several PHP workers may see the old version on the first request after a release.
  // Acquire SQLite's writer lock before reading the schema to avoid a deferred lock upgrade.
  $pdo->exec('BEGIN IMMEDIATE');
  try {
    $from=max($from,(int)$pdo->query('PRAGMA user_version')->fetchColumn());
    if ($from<DB_SCHEMA_VERSION) db_apply_migrations($pdo,$from);
    $pdo->exec('COMMIT');
    return $from;
  } catch (Throwable $e) {
    $pdo->exec('ROLLBACK');
    throw $e;
  }
}

function db_apply_migrations(PDO $pdo, int $from): void {
  if ($from < 1) {
    $pdo->exec(<<<SQL
CREATE TABLE settings (key TEXT PRIMARY KEY, value TEXT NOT NULL, updated_at TEXT);
CREATE TABLE drafts (entity TEXT NOT NULL, entity_id TEXT NOT NULL, data TEXT NOT NULL, user_id INTEGER, updated_at TEXT, PRIMARY KEY (entity, entity_id));
CREATE TABLE versions (id INTEGER PRIMARY KEY, entity TEXT NOT NULL, entity_id TEXT NOT NULL, data TEXT NOT NULL, action TEXT NOT NULL, user_id INTEGER, user_name TEXT, note TEXT, created_at TEXT NOT NULL);
CREATE INDEX versions_entity ON versions (entity, entity_id, id);

CREATE TABLE users (id INTEGER PRIMARY KEY, login TEXT NOT NULL UNIQUE COLLATE NOCASE, name TEXT NOT NULL, pass_hash TEXT NOT NULL, role TEXT NOT NULL DEFAULT 'manager', active INTEGER NOT NULL DEFAULT 1, created_at TEXT, last_login TEXT);
CREATE TABLE login_attempts (id INTEGER PRIMARY KEY, ip TEXT, login TEXT, at INTEGER);

CREATE TABLE photos (id INTEGER PRIMARY KEY, file TEXT NOT NULL, ext TEXT NOT NULL DEFAULT 'webp', w INTEGER, h INTEGER, orig_name TEXT, created_at TEXT);

CREATE TABLE categories (id INTEGER PRIMARY KEY, slug TEXT NOT NULL UNIQUE, name TEXT NOT NULL, h1 TEXT, intro TEXT, description TEXT, photo_id INTEGER, sort INTEGER NOT NULL DEFAULT 0, published INTEGER NOT NULL DEFAULT 1, seo_title TEXT, seo_desc TEXT, updated_at TEXT);
CREATE TABLE brands (id INTEGER PRIMARY KEY, slug TEXT NOT NULL UNIQUE, name TEXT NOT NULL, tagline TEXT, description TEXT, facts TEXT, country TEXT, logo_photo_id INTEGER, sort INTEGER NOT NULL DEFAULT 0, published INTEGER NOT NULL DEFAULT 1, seo_title TEXT, seo_desc TEXT, updated_at TEXT);

CREATE TABLE attributes (id INTEGER PRIMARY KEY, code TEXT NOT NULL UNIQUE, name TEXT NOT NULL, unit TEXT, type TEXT NOT NULL DEFAULT 'number', filter INTEGER NOT NULL DEFAULT 1, in_card INTEGER NOT NULL DEFAULT 1, sort INTEGER NOT NULL DEFAULT 0);

CREATE TABLE products (
  id INTEGER PRIMARY KEY, slug TEXT NOT NULL UNIQUE, sku TEXT NOT NULL UNIQUE COLLATE NOCASE, sku_norm TEXT, name TEXT NOT NULL,
  category_id INTEGER REFERENCES categories(id) ON DELETE SET NULL, brand_id INTEGER REFERENCES brands(id) ON DELETE SET NULL,
  short TEXT, description TEXT, oem TEXT, oem_norm TEXT, kit TEXT,
  wb_url TEXT, ozon_url TEXT, price_from INTEGER, stock TEXT NOT NULL DEFAULT 'request', badge TEXT,
  published INTEGER NOT NULL DEFAULT 0, sort INTEGER NOT NULL DEFAULT 0, views INTEGER NOT NULL DEFAULT 0,
  seo_title TEXT, seo_desc TEXT, created_at TEXT, updated_at TEXT, published_at TEXT);
CREATE INDEX products_cat ON products (category_id, published);

CREATE TABLE product_attrs (product_id INTEGER NOT NULL REFERENCES products(id) ON DELETE CASCADE, attribute_id INTEGER NOT NULL REFERENCES attributes(id) ON DELETE CASCADE, value_num REAL, value_text TEXT, PRIMARY KEY (product_id, attribute_id));
CREATE TABLE product_photos (product_id INTEGER NOT NULL REFERENCES products(id) ON DELETE CASCADE, photo_id INTEGER NOT NULL REFERENCES photos(id) ON DELETE CASCADE, sort INTEGER NOT NULL DEFAULT 0, alt TEXT, PRIMARY KEY (product_id, photo_id));

CREATE TABLE makes (id INTEGER PRIMARY KEY, slug TEXT NOT NULL UNIQUE, name TEXT NOT NULL, aliases TEXT, sort INTEGER NOT NULL DEFAULT 0);
CREATE TABLE models (id INTEGER PRIMARY KEY, make_id INTEGER NOT NULL REFERENCES makes(id) ON DELETE CASCADE, slug TEXT NOT NULL, name TEXT NOT NULL, aliases TEXT, year_from INTEGER, year_to INTEGER, bodies TEXT, sort INTEGER NOT NULL DEFAULT 0, UNIQUE (make_id, slug));
CREATE TABLE compat (id INTEGER PRIMARY KEY, product_id INTEGER NOT NULL REFERENCES products(id) ON DELETE CASCADE, model_id INTEGER NOT NULL REFERENCES models(id) ON DELETE CASCADE, year_from INTEGER, year_to INTEGER, bodies TEXT, engines TEXT, note TEXT, sort INTEGER NOT NULL DEFAULT 0);
CREATE INDEX compat_model ON compat (model_id);
CREATE INDEX compat_product ON compat (product_id);

CREATE TABLE leads (
  id INTEGER PRIMARY KEY, kind TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'new', name TEXT, phone TEXT, email TEXT, car TEXT, comment TEXT,
  items TEXT, page TEXT, utm TEXT, manager_note TEXT, mail_status TEXT, ip_hash TEXT, ua TEXT,
  consent_at TEXT, consent_version TEXT, created_at TEXT NOT NULL, updated_at TEXT);
CREATE INDEX leads_status ON leads (status, id);
CREATE TABLE lead_events (id INTEGER PRIMARY KEY, lead_id INTEGER NOT NULL REFERENCES leads(id) ON DELETE CASCADE, at TEXT NOT NULL, user_name TEXT, text TEXT NOT NULL);

CREATE TABLE clicks (day TEXT NOT NULL, product_id INTEGER NOT NULL, mp TEXT NOT NULL, n INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (day, product_id, mp));
CREATE TABLE searches (day TEXT NOT NULL, q TEXT NOT NULL, results INTEGER NOT NULL DEFAULT 0, n INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (day, q));
CREATE TABLE rate (k TEXT PRIMARY KEY, n INTEGER NOT NULL, reset_at INTEGER NOT NULL);
SQL);
  }
  if ($from < 2) {
    // v2: прозрачность у фото (вырезанные товары и иллюстрации)
    $cols = array_column($pdo->query('PRAGMA table_info(photos)')->fetchAll(), 'name');
    if (!in_array('alpha', $cols, true)) $pdo->exec('ALTER TABLE photos ADD COLUMN alpha INTEGER NOT NULL DEFAULT 0');
  }
  if ($from < 3) {
    // v3: обложка категории (фото-сцена над списком товаров)
    $cols = array_column($pdo->query('PRAGMA table_info(categories)')->fetchAll(), 'name');
    if (!in_array('cover_id', $cols, true)) $pdo->exec('ALTER TABLE categories ADD COLUMN cover_id INTEGER');
  }
  if ($from < 6 && $from > 0) {
    // v6: у категорий нет обложек-фото с открытым багажником и капотом — в шапке категории теперь сама деталь на прозрачном фоне.
    // Снимаем только обложки из первоначального наполнения; свою обложку из админки владелец может поставить снова
    $pdo->exec("UPDATE categories SET cover_id = NULL WHERE cover_id IN (SELECT id FROM photos WHERE orig_name IN ('cover-tailgate.jpg', 'cover-hood.jpg', 'cover-tanks.jpg', 'cover-brackets.jpg', 'photo-hood.jpg', 'photo-side-hood.jpg'))");
  }
  if ($from < 8) {
    // v7–v8: номер производителя и аналоги, Авито, сертификат, доставка у товара; «для покупателя» у характеристик; VIN в заявке
    $cols = array_column($pdo->query('PRAGMA table_info(products)')->fetchAll(), 'name');
    foreach (['analogs TEXT', 'avito_url TEXT', 'cert_no TEXT', 'cert_url TEXT', 'delivery INTEGER NOT NULL DEFAULT 1'] as $col)
      if (!in_array(strtok($col, ' '), $cols, true)) $pdo->exec('ALTER TABLE products ADD COLUMN ' . $col);
    // характеристика «для покупателя» — показывается в правом блоке карточки рядом с ценой
    $acols = array_column($pdo->query('PRAGMA table_info(attributes)')->fetchAll(), 'name');
    if (!in_array('in_buy', $acols, true)) {
      $pdo->exec('ALTER TABLE attributes ADD COLUMN in_buy INTEGER NOT NULL DEFAULT 0');
      $pdo->exec("UPDATE attributes SET in_buy = 1 WHERE code IN ('force', 'length', 'volume')");
    }
    // VIN или номер кузова в заявке — отдельным полем
    $lcols = array_column($pdo->query('PRAGMA table_info(leads)')->fetchAll(), 'name');
    if (!in_array('vin', $lcols, true)) $pdo->exec('ALTER TABLE leads ADD COLUMN vin TEXT');
    db_fix_attrs($pdo);
  }
  if ($from < 9) {
    db_fix_attrs($pdo);   // ещё раз: характеристики «Сертификат» и коды, заведённые после 2.5
    // v9: площадки (маркетплейсы) — свои кнопки из админки; ссылки товара на каждую площадку; новости
    $pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS marketplaces (id INTEGER PRIMARY KEY, code TEXT NOT NULL UNIQUE, name TEXT NOT NULL, color TEXT NOT NULL DEFAULT '#0a5cff',
  logo_id INTEGER, sort INTEGER NOT NULL DEFAULT 0, active INTEGER NOT NULL DEFAULT 1, builtin INTEGER NOT NULL DEFAULT 0, domains TEXT);
CREATE TABLE IF NOT EXISTS product_links (product_id INTEGER NOT NULL REFERENCES products(id) ON DELETE CASCADE, mp_id INTEGER NOT NULL REFERENCES marketplaces(id) ON DELETE CASCADE,
  url TEXT NOT NULL, PRIMARY KEY (product_id, mp_id));
CREATE TABLE IF NOT EXISTS news (id INTEGER PRIMARY KEY, slug TEXT NOT NULL UNIQUE, title TEXT NOT NULL, lead TEXT, body TEXT, photo_id INTEGER,
  published INTEGER NOT NULL DEFAULT 1, published_at TEXT, created_at TEXT, updated_at TEXT, seo_title TEXT, seo_desc TEXT);
CREATE INDEX IF NOT EXISTS news_pub ON news (published, published_at);
SQL);
    $ins = $pdo->prepare('INSERT OR IGNORE INTO marketplaces (code, name, color, sort, active, builtin, domains) VALUES (?, ?, ?, ?, ?, ?, ?)');
    foreach ([['wb', 'Wildberries', '#b02bc7', 10, 1, 1, 'wildberries.ru, wb.ru'], ['ozon', 'Ozon', '#005bff', 20, 1, 1, 'ozon.ru'],
              ['avito', 'Авито', '#0aa5f0', 30, 1, 1, 'avito.ru'], ['ymarket', 'Яндекс Маркет', '#ffcc00', 40, 1, 1, 'market.yandex.ru, ya.cc']] as $m) $ins->execute($m);
  }
  $pdo->exec('CREATE INDEX IF NOT EXISTS products_sort ON products(sort,id);
    CREATE INDEX IF NOT EXISTS photos_product_order ON product_photos(product_id,sort,photo_id);
    CREATE INDEX IF NOT EXISTS compat_product ON compat(product_id)');
  if ($from < 11) {
    $pdo->exec("CREATE TABLE IF NOT EXISTS lead_numbers(lead_id INTEGER PRIMARY KEY, day TEXT NOT NULL, seq INTEGER NOT NULL, UNIQUE(day,seq));
      INSERT OR IGNORE INTO lead_numbers SELECT id,substr(created_at,1,10),row_number() OVER(PARTITION BY substr(created_at,1,10) ORDER BY id) FROM leads;
      CREATE TRIGGER IF NOT EXISTS lead_daily_number AFTER INSERT ON leads BEGIN
        INSERT INTO lead_numbers VALUES(NEW.id,substr(NEW.created_at,1,10),(SELECT COALESCE(MAX(seq),0)+1 FROM lead_numbers WHERE day=substr(NEW.created_at,1,10))); END;
      CREATE TABLE IF NOT EXISTS inbox_messages(message_key TEXT PRIMARY KEY,lead_id INTEGER NOT NULL);
      CREATE TABLE IF NOT EXISTS outbound_events(id INTEGER PRIMARY KEY,lead_id INTEGER NOT NULL,title TEXT NOT NULL,kind TEXT NOT NULL,target INTEGER NOT NULL,attempt INTEGER DEFAULT 0);
      CREATE TABLE IF NOT EXISTS admin_push(id INTEGER PRIMARY KEY,user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,endpoint TEXT UNIQUE NOT NULL,p256dh TEXT NOT NULL,auth TEXT NOT NULL,last_ok INTEGER);");
  }
  if ($from < 12) {
    $pdo->exec("CREATE TABLE IF NOT EXISTS lead_mail_delivery (
      message_id TEXT PRIMARY KEY, lead_id INTEGER NOT NULL REFERENCES leads(id) ON DELETE CASCADE,
      recipient TEXT NOT NULL, state TEXT NOT NULL
    )");
  }
  if ($from < 13) {
    $pdo->exec('ALTER TABLE products ADD COLUMN rating_override REAL');
  }
  if ($from < 14) {
    $pdo->exec("CREATE TABLE IF NOT EXISTS mp_product_ids (
      market TEXT NOT NULL, external_id TEXT NOT NULL,
      product_id INTEGER REFERENCES products(id) ON DELETE SET NULL,
      offer_code TEXT NOT NULL, listing_key TEXT NOT NULL DEFAULT '', retired INTEGER NOT NULL DEFAULT 0,
      PRIMARY KEY(market,external_id), UNIQUE(market,product_id)
    )");
  }
  if ($from < 15) {
    $pdo->exec("CREATE TABLE IF NOT EXISTS lead_mail_alerts (
      id INTEGER PRIMARY KEY AUTOINCREMENT,
      event_id INTEGER NOT NULL UNIQUE REFERENCES lead_events(id) ON DELETE CASCADE
    );
    INSERT OR IGNORE INTO lead_mail_alerts(event_id)
      SELECT id FROM lead_events WHERE user_name='Почтовый сервер' AND text LIKE 'Ответ не доставлен · %' ORDER BY id");
  }
  if ($from < 16) {
    $pdo->exec("ALTER TABLE outbound_events ADD COLUMN delivery_key TEXT;
      ALTER TABLE admin_push ADD COLUMN last_code INTEGER;
      ALTER TABLE admin_push ADD COLUMN last_attempt INTEGER;
      CREATE TRIGGER admin_push_clear_queue AFTER DELETE ON admin_push BEGIN
        DELETE FROM outbound_events WHERE kind='push' AND target=OLD.id;
      END;
      CREATE TRIGGER admin_push_change_owner AFTER UPDATE OF user_id ON admin_push WHEN OLD.user_id<>NEW.user_id BEGIN
        DELETE FROM outbound_events WHERE kind='push' AND target=OLD.id;
      END");
  }
  if ($from < 17) {
    $pdo->exec('ALTER TABLE products ADD COLUMN market_order TEXT');
    $defaultCount = (int)$pdo->query("SELECT COUNT(*) FROM marketplaces WHERE (code='wb' AND sort=10)
      OR (code='ozon' AND sort=20) OR (code='avito' AND sort=30) OR (code='ymarket' AND sort=40)")->fetchColumn();
    if ($defaultCount===4) $pdo->exec("UPDATE marketplaces SET sort=CASE code WHEN 'ymarket' THEN 30 ELSE 40 END WHERE code IN ('ymarket','avito')");
    $pdo->exec("UPDATE marketplaces SET active=1 WHERE code='avito' AND builtin=1");
  }
  if ($from < 18) $pdo->exec("ALTER TABLE products ADD COLUMN spec_public TEXT;
    CREATE TABLE photo_fingerprints (
      photo_id INTEGER PRIMARY KEY REFERENCES photos(id) ON DELETE CASCADE,
      signature TEXT NOT NULL DEFAULT '',
      retry_at INTEGER NOT NULL DEFAULT 0
    )");
  if ($from < 19) {
    $save=$pdo->prepare("INSERT OR IGNORE INTO attributes(code,name,type,sort) VALUES (?,?,'text',1000)");
    foreach (['trade-tnved','trade-okpd2','trade-seller-code'] as $code) $save->execute([$code,PRODUCT_TRADE_CODES[$code]]);
  }
  if ($from < 20) {
    $save=$pdo->prepare("INSERT OR IGNORE INTO attributes(code,name,type,sort) VALUES ('trade-ean',?,'text',1000)");
    $save->execute([PRODUCT_TRADE_CODES['trade-ean']]);
  }
  if ($from < 21) {
    $save=$pdo->prepare("INSERT OR IGNORE INTO attributes(code,name,type,sort) VALUES (?,'Модель автомобиля','text',1000)");
    $save->execute([PRODUCT_VEHICLE_MODEL]);
  }
  if ($from < 22) {
    $save=$pdo->prepare("INSERT OR IGNORE INTO attributes(code,name,type,unit,sort) VALUES (?,?,?,?,1000)");
    $save->execute([PRODUCT_VEHICLE_MAKE,'Марка автомобиля','text','']);
    foreach (PRODUCT_DIMENSIONS as $code=>[$label,$unit]) $save->execute([$code,$label,'number',$unit]);
    $update=$pdo->prepare('UPDATE settings SET value=? WHERE key=?');
    foreach ($pdo->query("SELECT key,value FROM settings WHERE key GLOB 'category_specs.*'")->fetchAll() as $row) {
      $selected=json_decode($row['value'],true);
      if (!is_array($selected)) continue;
      $selected=array_values(array_unique(array_merge(['_sku','_brand','_category','_fit'],$selected,['_kit'])));
      $update->execute([json_encode($selected),$row['key']]);
    }
  }
  if ($from < 23) {
    // v23: Авито — строка модуля на каждый товар (постоянный Id объявления, отметки, скидка, статус), запуски и журнал
    $pdo->exec("CREATE TABLE IF NOT EXISTS avito_items (
        product_id INTEGER PRIMARY KEY, ad_id TEXT NOT NULL UNIQUE,
        excluded INTEGER NOT NULL DEFAULT 0, test INTEGER NOT NULL DEFAULT 0,
        discount REAL, price_fixed INTEGER, title TEXT,
        in_feed INTEGER NOT NULL DEFAULT 0, feed_hash TEXT, feed_price INTEGER, feed_at TEXT, removed_at TEXT,
        avito_id INTEGER, avito_url TEXT, avito_status TEXT, section TEXT, section_title TEXT, messages TEXT, status_at TEXT,
        created_at TEXT);
      CREATE INDEX IF NOT EXISTS avito_items_feed ON avito_items (in_feed);
      CREATE TABLE IF NOT EXISTS avito_runs (id INTEGER PRIMARY KEY, at TEXT NOT NULL, kind TEXT NOT NULL, ads INTEGER NOT NULL DEFAULT 0, result TEXT, error TEXT);
      CREATE TABLE IF NOT EXISTS avito_log (id INTEGER PRIMARY KEY, at TEXT NOT NULL, level TEXT NOT NULL DEFAULT 'info', text TEXT NOT NULL);");
  }
  if ($from < 24) {
    $pdo->exec('CREATE TABLE IF NOT EXISTS mp_product_content (
    product_id INTEGER NOT NULL REFERENCES products(id) ON DELETE CASCADE,
    market TEXT NOT NULL, external_id TEXT NOT NULL, payload TEXT NOT NULL, fetched_at TEXT NOT NULL,
    PRIMARY KEY (product_id, market)
  )');
    $attribute = $pdo->prepare("INSERT OR IGNORE INTO attributes(code,name,type,filter,in_card,sort) VALUES (?,?,'text',0,0,1000)");
    foreach (PRODUCT_COMPLIANCE_FIELDS as $code => $label) $attribute->execute([$code, $label]);
  }
  if ($from < 25) $pdo->exec('CREATE TABLE IF NOT EXISTS mp_product_payloads (
    product_id INTEGER NOT NULL REFERENCES products(id) ON DELETE CASCADE,
    market TEXT NOT NULL, external_id TEXT NOT NULL, section TEXT NOT NULL,
    payload TEXT NOT NULL, fetched_at TEXT NOT NULL,
    PRIMARY KEY (product_id, market, section)
  )');
  if ($from < 26) $pdo->exec('CREATE TABLE IF NOT EXISTS mp_pending_cards (
    market TEXT NOT NULL, external_id TEXT NOT NULL, payload TEXT NOT NULL, fetched_at TEXT NOT NULL,
    PRIMARY KEY (market, external_id)
  )');
  if ($from < 27) {
    // A random generation survives restores and changes atomically with imports and manual edits.
    $pdo->exec("CREATE TABLE IF NOT EXISTS catalog_generation (id INTEGER PRIMARY KEY, token TEXT NOT NULL);
      INSERT OR IGNORE INTO catalog_generation VALUES (1,hex(randomblob(16)));
      CREATE INDEX IF NOT EXISTS versions_import_date ON versions(entity,entity_id,note,created_at)");
    $tables = ['products','product_attrs','attributes','brands','categories','product_links','marketplaces',
      'product_photos','photos','photo_fingerprints','makes','models','compat','settings',
      'mp_product_ids','mp_product_content','mp_product_payloads','avito_items'];
    foreach ($tables as $table) {
      $update = 'UPDATE';
      if ($table === 'products') {
        // Public view counters are not inputs to either list. Popularity is sorted live by SQL.
        $cols = array_diff(array_column($pdo->query('PRAGMA table_info(products)')->fetchAll(), 'name'), ['views']);
        $update .= ' OF ' . implode(',', $cols);
      }
      foreach (['insert'=>'INSERT','change'=>$update,'remove'=>'DELETE'] as $suffix=>$event) {
        $pdo->exec("CREATE TRIGGER IF NOT EXISTS catalog_{$table}_{$suffix} AFTER $event ON $table
          BEGIN UPDATE catalog_generation SET token=hex(randomblob(16)) WHERE id=1; END");
      }
    }
  }
  if ($from < 28) {
    $pdo->exec('CREATE TRIGGER IF NOT EXISTS clear_changed_photo_signature AFTER UPDATE OF file,ext ON photos
      WHEN OLD.file IS NOT NEW.file OR OLD.ext IS NOT NEW.ext
      BEGIN DELETE FROM photo_fingerprints WHERE photo_id=NEW.id; END');
  }
  if ($from < 29) {
    if (!in_array('shop_id',array_column($pdo->query('PRAGMA table_info(mp_product_ids)')->fetchAll(PDO::FETCH_ASSOC),'name'),true))
      $pdo->exec('ALTER TABLE mp_product_ids ADD COLUMN shop_id INTEGER NOT NULL DEFAULT 0');
    $pdo->exec('CREATE TABLE IF NOT EXISTS integration_shops(id INTEGER PRIMARY KEY AUTOINCREMENT, kind TEXT NOT NULL, name TEXT NOT NULL, UNIQUE(kind,name))');
  }
  if ($from < 30) {
    $pdo->exec('CREATE INDEX IF NOT EXISTS products_brand_published ON products(brand_id,published)');
  }
  if ($from < 31) {
    // No table copy or renumbering. SQLite can reuse the highest deleted rowid without AUTOINCREMENT.
    $pdo->exec("CREATE TABLE IF NOT EXISTS product_sequence (
        slot INTEGER PRIMARY KEY CHECK(slot=1), last_id INTEGER NOT NULL
      );
      INSERT OR IGNORE INTO product_sequence(slot,last_id) VALUES(1,0);
      UPDATE product_sequence SET last_id=max(last_id,
        coalesce((SELECT max(id) FROM products),0),
        coalesce((SELECT max(product_id) FROM avito_items),0),
        coalesce((SELECT max(CAST(entity_id AS INTEGER)) FROM versions WHERE entity='product'),0)
      ) WHERE slot=1;
      CREATE TRIGGER IF NOT EXISTS advance_product_sequence AFTER INSERT ON products
        BEGIN UPDATE product_sequence SET last_id=NEW.id WHERE slot=1 AND last_id<NEW.id; END");
    $shops=$pdo->query("SELECT id FROM integration_shops WHERE kind='avito'")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($shops as $id) {
      $pdo->exec("UPDATE product_sequence SET last_id=max(last_id,
        coalesce((SELECT max(product_id) FROM avito_items_$id),0)) WHERE slot=1");
    }
    $pdo->exec("CREATE INDEX IF NOT EXISTS products_sku_norm ON products(sku_norm);
      CREATE INDEX IF NOT EXISTS active_shop_offers ON mp_product_ids(shop_id,offer_code COLLATE NOCASE,market)
        WHERE retired=0 AND product_id IS NOT NULL;
      CREATE INDEX IF NOT EXISTS market_ids_product ON mp_product_ids(product_id);
      CREATE INDEX IF NOT EXISTS market_links ON product_links(mp_id,product_id);
      INSERT OR IGNORE INTO catalog_generation(id,token) VALUES (2,hex(randomblob(16))),(3,hex(randomblob(16)))");
    // 1 = full Avito validation, 2 = public cards / product list, 3 = link ownership only.
    // Replacing an old trigger is transactional; don't rebuild a 3000-item list on every cron heartbeat.
    foreach (['products','product_attrs','attributes','brands','categories','product_links','marketplaces',
              'product_photos','photos','makes','models','compat','mp_product_ids','mp_product_content'] as $table) {
      $cols=array_column($pdo->query("PRAGMA table_info($table)")->fetchAll(PDO::FETCH_ASSOC),'name');
      $updates=array_map(static fn($col)=>'"'.str_replace('"','""',$col).'"',array_diff($cols,['views','fetched_at']));
      $changed=implode(' OR ',array_map(static fn($col)=>"OLD.$col IS NOT NEW.$col",$updates));
      $tokens=in_array($table,['product_links','marketplaces'],true)?'1,2,3':'1,2';
      foreach (['insert'=>'INSERT','change'=>'UPDATE OF '.implode(',',$updates),'remove'=>'DELETE'] as $suffix=>$event) {
        $when=$suffix==='change' ? " WHEN $changed" : '';
        $pdo->exec("DROP TRIGGER IF EXISTS catalog_{$table}_{$suffix};
          CREATE TRIGGER catalog_{$table}_{$suffix} AFTER $event ON $table$when
          BEGIN UPDATE catalog_generation SET token=hex(randomblob(16)) WHERE id IN ($tokens); END");
      }
    }
    // Legacy WB URLs can still be present without a corresponding product_links record.
    foreach (['INSERT'=>'NEW.wb_url IS NOT NULL','UPDATE OF wb_url,id'=>'NEW.wb_url IS NOT OLD.wb_url OR NEW.id IS NOT OLD.id','DELETE'=>'OLD.wb_url IS NOT NULL'] as $event=>$when) {
      $trigger='catalog_legacy_wb_'.strtok($event,' ');
      $pdo->exec("CREATE TRIGGER IF NOT EXISTS $trigger AFTER $event ON products WHEN $when
        BEGIN UPDATE catalog_generation SET token=hex(randomblob(16)) WHERE id=3; END");
    }
    // A scheduler heartbeat, token refresh or sync report does not change the catalogue.
    $reportKeys = "'avito_cron_last','avito_feed_read','avito_token','avito_feed_error','avito_auto_checked',
      'avito_upload_last','avito_upload_attempt','mp_content_last','mp_api_last','mp_prices_last_run',
      'wb_sales_attempt','mp_content_requested','inbox_status','avito_uploads','avito_sync','avito_send_result',
      'mp_price_checks','avito_feed','avito_feed_dirty','avito_schema_attempt','avito_auto_pending','avito_report_notes'";
    foreach (['insert'=>'INSERT','change'=>'UPDATE','remove'=>'DELETE'] as $suffix=>$event) {
      $ref = $event==='DELETE' ? 'OLD' : 'NEW';
      $key = "CASE WHEN $ref.key GLOB 'shop.[0-9]*.*' THEN substr($ref.key,6+instr(substr($ref.key,6),'.')) ELSE $ref.key END";
      $when = "($key) NOT IN ($reportKeys)";
      if ($event==='UPDATE') $when = "OLD.key IS NOT NEW.key OR (OLD.value IS NOT NEW.value AND $when)";
      $public="($key)<>'avito' AND ($key) NOT GLOB 'avito_*'";
      if ($event==='UPDATE') $public="OLD.key IS NOT NEW.key OR ($public)";
      $pdo->exec("DROP TRIGGER IF EXISTS catalog_settings_$suffix;
        CREATE TRIGGER catalog_settings_$suffix AFTER $event ON settings WHEN $when
        BEGIN UPDATE catalog_generation SET token=hex(randomblob(16)) WHERE id=1 OR (id=2 AND ($public)); END");
    }
    foreach (['mp_product_payloads','avito_items'] as $table)
      db_catalog_change($pdo,$table,"catalog_{$table}_change");
    foreach ($shops as $id)
      db_catalog_change($pdo,"avito_items_$id","shop_{$id}_UPDATE");
  }
  if ($from < 32) {
    $columns = array_column($pdo->query('PRAGMA table_info(users)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('permissions', $columns, true)) {
      $pdo->exec("ALTER TABLE users ADD COLUMN permissions TEXT NOT NULL DEFAULT '[]'");
      // Only pre-existing managers inherit the former set of sections. Future rights are opt-in.
      $legacy = ['products','marketplaces','avito','references','pages','news','leads','settings','history'];
      $pdo->prepare("UPDATE users SET permissions=? WHERE role='manager'")->execute([json_encode($legacy)]);
    }
    if (!in_array('auth_version', $columns, true)) {
      $pdo->exec('ALTER TABLE users ADD COLUMN auth_version INTEGER NOT NULL DEFAULT 1');
    }
  }
  if ($from<33) $pdo->exec('CREATE INDEX IF NOT EXISTS product_photos_by_photo ON product_photos(photo_id)');
  if ($from < 34) {
    $schema=file_get_contents(APP_DIR . "/commerce/schema.sql");
    if (!$schema) throw new RuntimeException("Нет схемы модуля продаж");
    $pdo->exec($schema);
  }
  if ($from<35) {
    foreach (['finance','fulfill','warehouse'] as $module) {
      $schema=file_get_contents(APP_DIR.'/commerce/'.$module.'.sql');
      if (!$schema) throw new RuntimeException('Не найдена миграция раздела продаж');
      $pdo->exec($schema);
    }
  }
  if ($from<36) {
    foreach (['media','insights','shipping','inbox','fbo','inventory','planner','marketing','billing'] as $module) {
      $schema=file_get_contents(APP_DIR.'/commerce/'.$module.'.sql');
      if (!$schema) throw new RuntimeException('Не найдена миграция раздела продаж');
      $pdo->exec($schema);
    }
    if($from>=34){
      require_once APP_DIR.'/commerce/core.php';
      cm_inventory_upgrade();
    }
  }
  if ($from<37) {
    foreach (['operations','phone','refund_api','supplier_requests'] as $module) {
      $schema=file_get_contents(APP_DIR.'/commerce/'.$module.'.sql');
      if (!$schema) throw new RuntimeException('Не найдена миграция раздела продаж');
      $pdo->exec($schema);
    }
  }
  if ($from<38) {
    foreach (['listing','delivery_points','fulfill_pick','crm'] as $module) {
      $schema=file_get_contents(APP_DIR.'/commerce/'.$module.'.sql');
      if (!$schema) throw new RuntimeException('Не найдена миграция раздела продаж');
      $pdo->exec($schema);
    }
  }
  if ($from<39) {
    foreach (['payment_hints','account'] as $module) {
      $schema=file_get_contents(APP_DIR.'/commerce/'.$module.'.sql');
      if (!$schema) throw new RuntimeException('Не найдена миграция раздела продаж');
      $pdo->exec($schema);
    }
  }
  if ($from<40) {
    foreach (['packages'] as $module) {
      $schema=file_get_contents(APP_DIR.'/commerce/'.$module.'.sql');
      if (!$schema) throw new RuntimeException('Не найдена миграция раздела продаж');
      $pdo->exec($schema);
    }
  }
  if ($from<41) {
    foreach (['receipt_review'] as $module) {
      $schema=file_get_contents(APP_DIR.'/commerce/'.$module.'.sql');
      if (!$schema) throw new RuntimeException('Не найдена миграция раздела продаж');
      $pdo->exec($schema);
    }
  }
  if ($from<42) {
    foreach (['queue'] as $module) {
      $schema=file_get_contents(APP_DIR.'/commerce/'.$module.'.sql');
      if (!$schema) throw new RuntimeException('Не найдена миграция раздела продаж');
      $pdo->exec($schema);
    }
  }
  if ($from<43) {
    foreach (['notifications'] as $module) {
      $schema=file_get_contents(APP_DIR.'/commerce/'.$module.'.sql');
      if (!$schema) throw new RuntimeException('Не найдена миграция раздела продаж');
      $pdo->exec($schema);
    }
    if ($from>=34) { require_once APP_DIR.'/commerce/core.php'; cm_notice_upgrade($pdo); }
  }
  if ($from<44) {
    foreach (['charge_watch'] as $module) {
      $schema=file_get_contents(APP_DIR.'/commerce/'.$module.'.sql');
      if (!$schema) throw new RuntimeException('Не найдена миграция раздела продаж');
      $pdo->exec($schema);
    }
  }
  if ($from<45) {
    foreach (['procurement'] as $module) {
      $schema=file_get_contents(APP_DIR.'/commerce/'.$module.'.sql');
      if (!$schema) throw new RuntimeException('Не найдена миграция раздела продаж');
      $pdo->exec($schema);
    }
  }
  if ($from<46) {
    foreach (['ozon_delivery'] as $module) {
      $schema=file_get_contents(APP_DIR.'/commerce/'.$module.'.sql');
      if (!$schema) throw new RuntimeException('Не найдена миграция раздела продаж');
      $pdo->exec($schema);
    }
  }
  if ($from<47) {
    foreach (['media_sets'] as $module) {
      $schema=file_get_contents(APP_DIR.'/commerce/'.$module.'.sql');
      if (!$schema) throw new RuntimeException('Не найдена миграция раздела продаж');
      $pdo->exec($schema);
    }
  }
  if ($from<48) {
    foreach (['rate_guard'] as $module) {
      $schema=file_get_contents(APP_DIR.'/commerce/'.$module.'.sql');
      if (!$schema) throw new RuntimeException('Не найдена миграция раздела продаж');
      $pdo->exec($schema);
    }
  }
  if ($from<49) {
    foreach (['dispatch'] as $module) {
      $schema=file_get_contents(APP_DIR.'/commerce/'.$module.'.sql');
      if (!$schema) throw new RuntimeException('Не найдена миграция раздела продаж');
      $pdo->exec($schema);
    }
  }
  if ($from<50) {
    foreach (['checkout_guard'] as $module) {
      $schema=file_get_contents(APP_DIR.'/commerce/'.$module.'.sql');
      if (!$schema) throw new RuntimeException('Не найдена миграция раздела продаж');
      $pdo->exec($schema);
    }
  }
  if ($from<51) {
    foreach (['phone_call'] as $module) {
      $schema=file_get_contents(APP_DIR.'/commerce/'.$module.'.sql');
      if (!$schema) throw new RuntimeException('Не найдена миграция раздела продаж');
      $pdo->exec($schema);
    }
  }
  if ($from<52) {
    foreach (['cashflow'] as $module) {
      $schema=file_get_contents(APP_DIR.'/commerce/'.$module.'.sql');
      if (!$schema) throw new RuntimeException('Не найдена миграция раздела продаж');
      $pdo->exec($schema);
    }
  }
  if ($from<53) {
    foreach (['stock_guard'] as $module) {
      $schema=file_get_contents(APP_DIR.'/commerce/'.$module.'.sql');
      if (!$schema) throw new RuntimeException('Не найдена миграция раздела продаж');
      $pdo->exec($schema);
    }
  }
  if ($from<54) {
    foreach (['replies'] as $module) {
      $schema=file_get_contents(APP_DIR.'/commerce/'.$module.'.sql');
      if (!$schema) throw new RuntimeException('Не найдена миграция раздела продаж');
      $pdo->exec($schema);
    }
  }
  if ($from<55) {
    foreach (['placements'] as $module) {
      $schema=file_get_contents(APP_DIR.'/commerce/'.$module.'.sql');
      if (!$schema) throw new RuntimeException('Не найдена миграция раздела продаж');
      $pdo->exec($schema);
    }
  }
  if ($from<56) {
    foreach (['supplier_review'] as $module) {
      $schema=file_get_contents(APP_DIR.'/commerce/'.$module.'.sql');
      if (!$schema) throw new RuntimeException('Не найдена миграция раздела продаж');
      $pdo->exec($schema);
    }
  }
  $pdo->exec('PRAGMA user_version = ' . DB_SCHEMA_VERSION);
}

/** Характеристика «Сертификат» → отдельное поле товара; коды (ТН ВЭД, штрихкод) — текстом, без пробелов между разрядами.
 *  Названия сравниваем в PHP: SQLite не меняет регистр русских букв («Сертификат» ≠ «сертификат» для LIKE). */
function db_fix_attrs(PDO $pdo) {
  foreach ($pdo->query('SELECT id, name, type, unit FROM attributes')->fetchAll() as $a) {
    $n = mb_strtolower((string)$a['name']);
    if (str_contains($n, 'сертификат') || str_contains($n, 'декларац')) {
      $pdo->prepare("UPDATE products SET cert_no = (SELECT COALESCE(pa.value_text, CAST(pa.value_num AS TEXT)) FROM product_attrs pa WHERE pa.product_id = products.id AND pa.attribute_id = ?) WHERE COALESCE(cert_no, '') = '' AND EXISTS (SELECT 1 FROM product_attrs pa WHERE pa.product_id = products.id AND pa.attribute_id = ?)")->execute([$a['id'], $a['id']]);
      $pdo->prepare('DELETE FROM product_attrs WHERE attribute_id = ?')->execute([$a['id']]);
      $pdo->prepare('DELETE FROM attributes WHERE id = ?')->execute([$a['id']]);
      continue;
    }
    if ($a['type'] === 'number' && trim((string)$a['unit']) === '' && preg_match('~тн\s*вэд|штрих|ean|код|номер|артикул~u', $n)) {
      $pdo->prepare("UPDATE product_attrs SET value_text = printf('%d', value_num), value_num = NULL WHERE attribute_id = ? AND value_num IS NOT NULL")->execute([$a['id']]);
      $pdo->prepare("UPDATE attributes SET type = 'text', filter = 0 WHERE id = ?")->execute([$a['id']]);
    }
  }
}

/** Простой ограничитель частоты: не больше $max событий за $window секунд на ключ */
function rate_hit($key, $max, $window) {
  $t = time();
  $r = q_one('SELECT n, reset_at FROM rate WHERE k = ?', [$key]);
  if (!$r || $r['reset_at'] < $t) { q('REPLACE INTO rate (k, n, reset_at) VALUES (?, 1, ?)', [$key, $t + $window]); return true; }
  if ($r['n'] >= $max) return false;
  q('UPDATE rate SET n = n + 1 WHERE k = ?', [$key]);
  return true;
}

/** Keep list caches on identical API responses with a newer retrieval timestamp. */
function db_catalog_change(PDO $pdo,string $table,string $trigger): void {
  $columns=array_column($pdo->query("PRAGMA table_info($table)")->fetchAll(PDO::FETCH_ASSOC),'name');
  $condition=[];
  foreach (array_diff($columns,['status_at','fetched_at']) as $col) {
    $col='"'.str_replace('"','""',$col).'"';
    $condition[]="OLD.$col IS NOT NEW.$col";
  }
  $when=implode(' OR ',$condition);
  $pdo->exec("DROP TRIGGER IF EXISTS $trigger;
    CREATE TRIGGER $trigger AFTER UPDATE ON $table WHEN $when
    BEGIN UPDATE catalog_generation SET token=hex(randomblob(16)) WHERE id=1; END");
}
