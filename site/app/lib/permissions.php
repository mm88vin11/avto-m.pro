<?php
if (!defined('AVTOM')) { http_response_code(404); exit; }

/** Доступ к разделам. Управление доступом, ключами и копиями остаётся у владельца. */
function admin_permissions(): array {
  return [
    'commerce' => 'Заказы, сборка, клиентские обращения и остатки',
    'products' => 'Товары, цены и импорт таблиц',
    'marketplaces' => 'Маркетплейсы и кнопки магазинов',
    'avito' => 'Объявления, цены и публикация на Авито',
    'references' => 'Категории, бренды, автомобили и характеристики',
    'pages' => 'Страницы и картинки сайта',
    'news' => 'Новости',
    'leads' => 'Заявки и уведомления',
    'settings' => 'Настройки сайта без доступа к почте',
    'history' => 'История правок',
  ];
}

function admin_user_permissions(array $u): array {
  if ($u['role'] === 'owner') return array_keys(admin_permissions());
  if ($u['role'] !== 'manager') return [];
  $grants = json_decode((string)($u['permissions'] ?? ''), true);
  if (!is_array($grants) || !array_is_list($grants)) return [];
  return array_values(array_filter(array_keys(admin_permissions()), static fn($key) => in_array($key, $grants, true)));
}

function admin_can(string $permission): bool {
  $u = admin_user();
  return $u && in_array($permission, admin_user_permissions($u), true);
}

/** Одна проверка для прямого обращения к разделу и ссылок в меню. */
function admin_route_allowed(string $route): bool {
  $user = admin_user();
  if (!$user) return false;
  $path = trim(substr($route, 0, strcspn($route, '?#')), '/');
  $parts = explode('/', $path);
  if ($parts[0] === 'shop') {
    if (!ctype_digit($parts[1] ?? '')) return false;
    $parts = array_slice($parts, 2);
    if (($parts[0] ?? '') !== 'avito' && $parts !== ['products','mp']) return false;
  }
  $sub = $parts[1] ?? '';
  if ($user['role'] === 'owner') return true;
  return match ($parts[0]) {
    '', 'login', 'logout', 'account', 'help', 'tour' => true,
    'products' => admin_can($sub === 'mp' ? 'marketplaces' : 'products'),
    'avito' => $sub !== 'settings' && admin_can('avito'),
    'categories', 'brands', 'cars', 'attributes' => admin_can('references'),
    'images', 'pages' => admin_can('pages'),
    'leads', 'notifications' => admin_can('leads'),
    'commerce' => admin_can('commerce'),
    'news', 'settings', 'history' => admin_can($parts[0]),
    'upload' => (bool)array_intersect(admin_user_permissions($user), ['products','marketplaces','references','pages','news']),
    default => false,
  };
}

/** Дополнительные ограничения для операций в доступных менеджеру разделах. */
function admin_post_allowed(array $parts, array $post): bool {
  if (is_owner()) return true;
  $action = $post['action'] ?? '';
  $sub = $parts[1] ?? '';
  return match ($parts[0] ?? '') {
    'history' => admin_can('products'),
    'settings' => $action === 'save',
    'notifications' => !isset($post['tg_act']),
    'leads' => $action !== 'delete',
    'products' => $sub === 'mp'
      ? in_array($action, ['stores_save','store_delete'], true)
      : (admin_can('avito') || !isset($post['avito_field'])),
    'avito' => ($sub === 'history' && ($post['act'] ?? '') === 'uploads')
      || ($sub === 'act' && in_array($post['act'] ?? '', ['row','bulk','publish','upload','sync','rebuild','apply_xml'], true)
        && !isset($post['document_attestation']) && ($post['op'] ?? '') !== 'document_confirm'),
    default => true,
  };
}

function admin_grants_json(array $permissions): string {
  $available = admin_permissions();
  if (!array_is_list($permissions)) throw new DomainException('Проверьте выбранные права доступа.');
  foreach ($permissions as $key) {
    if (!is_string($key) || !isset($available[$key])) throw new DomainException('Проверьте выбранные права доступа.');
  }
  return json_encode(array_values(array_intersect(array_keys($available), $permissions)), JSON_THROW_ON_ERROR);
}

function admin_checked_name(string $name): string {
  $name = trim($name);
  if ($name === '' || mb_strlen($name) > 100 || preg_match('~[\x00-\x1f\x7f]~', $name)) {
    throw new DomainException('Укажите имя длиной до 100 символов.');
  }
  return $name;
}

function admin_new_password_hash(string $password): string {
  if ($error = password_problem($password)) throw new DomainException($error);
  return password_hash($password, PASSWORD_DEFAULT);
}

function admin_check_password(string $password): void {
  $u = admin_user();
  if (!$u) throw new DomainException('Войдите ещё раз.');
  $key = 'admin-confirm:'.$u['id'];
  if (!rate_hit($key, 8, 900)) throw new DomainException('Слишком много попыток. Повторите через 15 минут.');
  if ($password === '' || !password_verify($password, $u['pass_hash'])) {
    throw new DomainException('Неверный текущий пароль.');
  }
  q('DELETE FROM rate WHERE k=?', [$key]);
}

/** Проверяем права повторно под блокировкой записи. Параллельная передача роли или смена пароля отменяет устаревшую операцию. */
function admin_team_write(callable $operation, bool $ownerOnly = true) {
  $db = db();
  $db->exec('BEGIN IMMEDIATE');
  try {
    $actor = admin_session_user();
    if (!$actor || ($ownerOnly && $actor['role'] !== 'owner')) {
      throw new DomainException('Доступ изменился. Войдите ещё раз.');
    }
    $result = $operation($actor);
    $db->exec('COMMIT');
    return $result;
  } catch (Throwable $e) {
    $db->exec('ROLLBACK');
    throw $e;
  }
}

function admin_manager(int $id): array {
  $target = q_one("SELECT * FROM users WHERE id=? AND role='manager'", [$id]);
  if (!$target || $id === (int)admin_user()['id']) {
    throw new DomainException('Выберите другого сотрудника с ролью менеджера.');
  }
  return $target;
}

function admin_revoke_access(int $id): void {
  q('UPDATE users SET auth_version=auth_version+1 WHERE id=?', [$id]);
  q("DELETE FROM outbound_events WHERE kind='push' AND target IN (SELECT id FROM admin_push WHERE user_id=?)", [$id]);
  q('DELETE FROM admin_push WHERE user_id=?', [$id]);
}

function admin_change_password(string $current, string $password, string $name): void {
  admin_check_password($current);
  if (hash_equals($current, $password)) throw new DomainException('Новый пароль должен отличаться от текущего.');
  $name = admin_checked_name($name);
  $hash = admin_new_password_hash($password);
  $changed = admin_team_write(static function ($actor) use ($name, $hash) {
    $id = (int)$actor['id'];
    q('UPDATE users SET name=?,pass_hash=? WHERE id=?', [$name,$hash,$id]);
    admin_revoke_access($id);
    version_add('user', $id, [], 'password', 'Пароль изменён');
    return q_one('SELECT * FROM users WHERE id=?', [$id]);
  }, false);
  admin_set_session($changed);
}

function admin_create_manager(string $login, string $name, string $password, array $permissions = []): int {
  $login = trim($login);
  if (!preg_match('~^[\p{L}\p{N}._+@-]{2,64}$~uD', $login)) {
    throw new DomainException('Логин должен содержать от 2 до 64 букв, цифр или знаков . _ + @ и дефис.');
  }
  $name = admin_checked_name($name);
  $grants = admin_grants_json($permissions);
  $hash = admin_new_password_hash($password);
  return admin_team_write(static function () use ($login, $name, $hash, $grants) {
    // SQLite NOCASE учитывает только ASCII.
    foreach (q_all('SELECT login FROM users') as $row) {
      if (mb_strtolower($row['login']) === mb_strtolower($login)) throw new DomainException('Этот логин уже занят.');
    }
    // Удалённый номер может оставаться в открытой форме сброса пароля или выдачи прав.
    $next = (int)q_val("SELECT max(coalesce((SELECT max(id) FROM users),0),
      coalesce((SELECT max(CAST(entity_id AS INTEGER)) FROM versions WHERE entity='user'),0)) + 1");
    $id = q_ins('users', [
      'id'=>$next,
      'login'=>$login, 'name'=>$name, 'role'=>'manager', 'active'=>1, 'pass_hash'=>$hash,
      'permissions'=>$grants, 'created_at'=>now(),
    ]);
    version_add('user', $id, [], 'add', 'Создан доступ менеджера №'.$id);
    return $id;
  });
}

function admin_update_manager(int $id, string $name, array $permissions): void {
  $name = admin_checked_name($name);
  $grants = admin_grants_json($permissions);
  admin_team_write(static function () use ($id, $name, $grants) {
    $target = admin_manager($id);
    q('UPDATE users SET name=?,permissions=? WHERE id=?', [$name,$grants,$id]);
    if ($target['permissions'] !== $grants) admin_revoke_access($id);
    version_add('user', $id, [], 'edit', 'Обновлён доступ менеджера №'.$id);
  });
}

function admin_manager_active(int $id, bool $active): void {
  admin_team_write(static function () use ($id, $active) {
    $target = admin_manager($id);
    if ((bool)$target['active'] === $active) return;
    q('UPDATE users SET active=? WHERE id=?', [(int)$active,$id]);
    admin_revoke_access($id);
    version_add('user', $id, [], 'active', ($active ? 'Включён' : 'Отключён').' доступ менеджера №'.$id);
  });
}

function admin_reset_manager_password(int $id, string $password): void {
  $hash = admin_new_password_hash($password);
  admin_team_write(static function () use ($id, $hash) {
    admin_manager($id);
    q('UPDATE users SET pass_hash=? WHERE id=?', [$hash,$id]);
    admin_revoke_access($id);
    version_add('user', $id, [], 'reset', 'Сброшен пароль менеджера №'.$id);
  });
}

function admin_delete_manager(int $id): void {
  admin_team_write(static function () use ($id) {
    admin_manager($id);
    admin_revoke_access($id);
    q('DELETE FROM users WHERE id=?', [$id]);
    version_add('user', $id, [], 'delete', 'Удалён доступ менеджера №'.$id);
  });
}

function admin_transfer_owner(int $id, string $login, string $current): void {
  admin_check_password($current);
  admin_team_write(static function ($actor) use ($id, $login) {
    $target = admin_manager($id);
    if (!(int)$target['active']) throw new DomainException('Передать права можно только активному менеджеру.');
    if (!hash_equals($target['login'], trim($login))) throw new DomainException('Логин не совпадает с выбранным сотрудником.');
    $previous = (int)$actor['id'];
    q("UPDATE users SET role='owner',permissions='[]' WHERE id=?", [$id]);
    q("UPDATE users SET role='manager',permissions='[]' WHERE id=?", [$previous]);
    admin_revoke_access($id);
    admin_revoke_access($previous);
    version_add('user', $id, [], 'transfer', 'Права владельца переданы сотруднику №'.$id);
  });
  admin_logout();
}
