<?php
/**
 * The "Allowed scopes" field. The textarea is the real form field (and the no-JS
 * fallback); when a catalog exists, scope-picker.js shows the picker instead and keeps
 * the textarea in sync. The server validates whatever arrives (AdminService).
 *
 * @var yii\web\View $this
 * @var string $value current scopes, space separated
 * @var AuthSign\Scope\Catalog\ScopeCatalog $catalog
 */

use AuthSign\Admin\AdminService;
use AuthSign\Scope\Scope;
use backend\components\Ui;

$hasCatalog = !$catalog->isEmpty();
?>
<label class="form-label" for="scopes" id="scopes-label"><?= Ui::e(Ui::t('Allowed scopes')) ?></label>
<div class="sc-fallback">
<textarea class="form-control" id="scopes" name="scopes" placeholder="orders:read orders:write stock:read" dir="ltr"><?= Ui::e($value) ?></textarea>
<small class="form-text"><?= Ui::e(Ui::t('Space- or newline-separated. Each is module:read or module:write (the whole module), or an endpoint route module/controller/action (that one endpoint only).')) ?>
<?php if (!$hasCatalog): ?>
<?php if ($this->context->canWrite()): ?><a href="<?= Ui::e(Ui::url('/scopes/import')) ?>"><?= Ui::e(Ui::t('Import a scope catalog to pick scopes from a list.')) ?></a><?php endif; ?>
<?php endif; ?></small>
</div>
<?php if ($hasCatalog): ?>
<div class="sc-picker" hidden
 data-target="scopes"
 data-max="<?= (int) AdminService::MAX_SCOPES ?>"
 data-max-len="<?= (int) AdminService::MAX_SCOPE_CHARS ?>"
 data-t-none="<?= Ui::e(Ui::t('No scope selected yet.')) ?>"
 data-t-cover="<?= Ui::e(Ui::t('Covers {n} endpoints in {m} modules', ['n' => '%n', 'm' => '%m'])) ?>"
 data-t-remove="<?= Ui::e(Ui::t('Remove {scope}', ['scope' => '%s'])) ?>"
 data-t-unknown="<?= Ui::e(Ui::t('Not in the catalog')) ?>"
 data-t-invalid="<?= Ui::e(Ui::t('Invalid: the server will refuse it')) ?>"
 data-t-bad="<?= Ui::e(Ui::t('Use module:read, module:write or an endpoint route module/controller/action (lowercase letters, digits, - or _).')) ?>"
 data-t-limit="<?= Ui::e(Ui::t('At most {n} scopes.', ['n' => AdminService::MAX_SCOPES])) ?>"
 data-t-limit-len="<?= Ui::e(Ui::t('The scopes may be at most {n} characters together (the token must fit in an HTTP header).', ['n' => AdminService::MAX_SCOPE_CHARS])) ?>"
 data-t-added="<?= Ui::e(Ui::t('Added {scope}', ['scope' => '%s'])) ?>"
 data-t-covered="<?= Ui::e(Ui::t('Covered by {scope}', ['scope' => '%s'])) ?>"
 data-t-covered-chip="<?= Ui::e(Ui::t('already covered by a module scope')) ?>"
 data-t-pruned="<?= Ui::e(Ui::t('Removed {n} endpoint scope(s) now covered by a module scope: {list}', ['n' => '%n', 'list' => '%s'])) ?>"
 data-t-modules="<?= Ui::e(Ui::t('Modules ({n})', ['n' => '%n'])) ?>"
 data-t-endpoints="<?= Ui::e(Ui::t('Endpoints ({n})', ['n' => '%n'])) ?>"
 data-t-invalid-group="<?= Ui::e(Ui::t('Invalid ({n})', ['n' => '%n'])) ?>"
 data-t-write="<?= Ui::e(Ui::t('{n} selected scope(s) allow changing data (write).', ['n' => '%n'])) ?>">
<div class="sc-bar" role="region" aria-label="<?= Ui::e(Ui::t('Selected scopes')) ?>">
<div class="sc-chips" dir="ltr"></div>
<p class="sc-cover" aria-live="polite"></p>
<p class="sc-writewarn small" hidden></p>
<p class="sc-note small" role="status" aria-live="polite"></p>
<div class="sc-quick">
<button type="button" class="btn btn-outline-secondary btn-sm sc-review" aria-pressed="false"><?= Ui::e(Ui::t('Review selection')) ?></button>
<button type="button" class="btn btn-outline-secondary btn-sm sc-allread"><?= Ui::e(Ui::t('Select all read')) ?></button>
<button type="button" class="btn btn-outline-secondary btn-sm sc-clear"><?= Ui::e(Ui::t('Clear')) ?></button>
</div>
</div>
<details class="sc-adv">
<summary><?= Ui::e(Ui::t('Advanced: custom scope (not in the catalog)')) ?></summary>
<p class="muted small"><?= Ui::e(Ui::t('For a module or guard route the catalog does not list yet: module:read, module:write or module/controller/action. It is checked by the same rule as on the server.')) ?></p>
<div class="d-flex flex-wrap align-items-center gap-2">
<input id="scopes-custom" class="form-control sc-custom" type="text" dir="ltr" autocomplete="off" spellcheck="false" placeholder="module:read · module/controller/action" aria-label="<?= Ui::e(Ui::t('Custom scope')) ?>" aria-describedby="scopes-custom-msg">
<button type="button" class="btn btn-outline-secondary btn-sm sc-add"><?= Ui::e(Ui::t('Add')) ?></button>
</div>
<p id="scopes-custom-msg" class="sc-msg small" role="status"></p>
</details>
<?= $this->render('//scopes/_catalog', ['catalog' => $catalog, 'mode' => 'pick', 'granted' => Scope::fromString($value), 'prefix' => 'pk']) ?>
</div>
<?php endif; ?>
