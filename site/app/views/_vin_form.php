<?php
/**
 * Подбор по VIN или номеру кузова (FRAME): короткая форма в одну-две строки. Отправка — /api/lead, вид заявки «vin».
 * $id — префикс полей.
 */
$id = $id ?? 'vf';
?>
<form class="lead-form vin-form" action="/api/lead" method="post" novalidate data-lead-form>
  <input type="hidden" name="kind" value="vin">
  <input type="hidden" name="items" value="">
  <input type="hidden" name="page" value="">
  <div class="hp" aria-hidden="true"><label>Сайт <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>
  <div class="form-error" data-form-error role="alert" hidden></div>
  <div class="vin-row">
    <div class="field vin-main">
      <label for="<?= $id ?>-vin">VIN-номер или номер кузова (FRAME)</label>
      <input id="<?= $id ?>-vin" name="vin" type="text" maxlength="24" autocapitalize="characters" autocomplete="off" spellcheck="false" required placeholder="17 знаков или GX110-6012345" data-vin>
      <p class="field-err" hidden></p>
    </div>
    <div class="field">
      <label for="<?= $id ?>-name">Имя</label>
      <input id="<?= $id ?>-name" name="name" type="text" autocomplete="given-name" required maxlength="80" placeholder="Как к вам обращаться">
      <p class="field-err" hidden></p>
    </div>
    <div class="field">
      <label for="<?= $id ?>-phone">Телефон</label>
      <input id="<?= $id ?>-phone" name="phone" type="tel" inputmode="tel" autocomplete="tel" required placeholder="+7 (___) ___-__-__" data-phone>
      <p class="field-err" hidden></p>
    </div>
    <div class="field"><label for="<?= $id ?>-email">Электронная почта <span class="opt">необязательно</span></label>
      <input id="<?= $id ?>-email" name="email" type="email" autocomplete="email" maxlength="120" placeholder="name@example.ru"><p class="field-err" hidden></p></div>
    <button class="btn btn-primary btn-lg vin-go" type="submit"><?= icon('search') ?><span>Подобрать</span></button>
  </div>
  <div class="field field-check">
    <label class="check"><input type="checkbox" name="consent" value="1" required><span class="check-box" aria-hidden="true"><?= icon('check') ?></span>
      <span>Даю <a href="/legal/consent" target="_blank">согласие на обработку персональных данных</a></span></label>
    <p class="field-err" hidden></p>
  </div>
  <div class="field field-check">
    <label class="check"><input type="checkbox" name="privacy" value="1" required><span class="check-box" aria-hidden="true"><?= icon('check') ?></span>
      <span>Принимаю <a href="/legal/privacy" target="_blank">политику конфиденциальности</a></span></label>
    <p class="field-err" hidden></p>
  </div>
  <p class="form-note">VIN — в свидетельстве о регистрации (СТС), 17 знаков. У японских машин вместо VIN — номер кузова. Подберём детали по каталогу производителя и перезвоним: <?= h(mb_strtolower(site('hours'))) ?>.</p>
</form>
