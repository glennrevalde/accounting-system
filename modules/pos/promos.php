<?php
declare(strict_types=1);

/**
 * Point of Sale > Setup > Promos (v53): the promos of the FB POS, such as "buy 25 of an item, get 1 free".
 *
 * A promo counts each item on the order on its own (one item, every item of a category, or every item), and for every
 * "buy" quantity reached it adds the "free" quantity of the item given (the same item or another one) to the order at
 * a price of zero, with the note "Promo Free Item" on the receipt. A promo can run between two dates; the first promo
 * in the list that counts an item is the one used for it. A promo already used on a sale can be made inactive but not
 * deleted, so the sales keep the promo they were given by. (See app/Promo.php.)
 */

$pageKey = 'pos.promos';
if (!Promo::ready()) {
    layout_start('Promos');
    echo '<div class="alert alert-warning">Run database/migrations/2027_04_22_shift_memo_promos.sql first.</div>';
    layout_end();
    return;
}

$edit = gint('id') ? DB::row('SELECT * FROM pos_promos WHERE id = :id', ['id' => gint('id')]) : null;
$adding = g('a') === 'new';

/** The items a promo can count or give: those that can be sold on the FB POS */
function promo_items(): array
{
    return DB::pairs("SELECT id, CONCAT(code, IF(name <> code, CONCAT(' - ', name), '')) FROM items
                       WHERE is_active = 1 AND item_type IN ('inventory','assembly','non_inventory','service','other_charge','group') ORDER BY code");
}

handle_post(function () use ($pageKey, $edit) {
    $do = p('do');
    if ($do === 'save') {
        Access::require($pageKey, $edit ? 'edit' : 'create');
        $to = isset(Promo::SCOPES[(string)p('applies_to')]) ? (string)p('applies_to') : 'item';
        $d = [
            'name' => mb_substr(trim((string)p('name')), 0, 80),
            'buy_qty' => round(pnum('buy_qty'), 4),
            'free_qty' => round(pnum('free_qty'), 4),
            'applies_to' => $to,
            'item_id' => $to === 'item' ? (pint('item_id') ?: null) : null,
            'category_id' => $to === 'category' ? (pint('category_id') ?: null) : null,
            'free_item_id' => p('free_kind') === 'other' ? (pint('free_item_id') ?: null) : null,
            'date_from' => pdate('date_from') ?: null,
            'date_to' => pdate('date_to') ?: null,
            'is_active' => p('is_active', '0') === '1' ? 1 : 0,
            'sort_order' => (int)p('sort_order', '0'),
        ];
        if ($d['name'] === '') {
            fail('Enter the name of the promo, for example "Buy 25, get 1 free".');
        }
        if ($d['buy_qty'] <= 0 || $d['free_qty'] <= 0) {
            fail('Enter how many the customer buys and how many are given free (both more than zero).');
        }
        if ($to === 'item' && !$d['item_id']) {
            fail('Choose the item the promo counts.');
        }
        if ($to === 'category' && !$d['category_id']) {
            fail('Choose the category the promo counts.');
        }
        if (p('free_kind') === 'other' && !$d['free_item_id']) {
            fail('Choose the item given free, or tick "The same item".');
        }
        if ($d['date_from'] && $d['date_to'] && $d['date_from'] > $d['date_to']) {
            fail('The promo cannot end before it starts.');
        }
        if ($edit) {
            DB::update('pos_promos', $d + ['updated_at' => date('Y-m-d H:i:s')], 'id = :id', ['id' => $edit['id']]);
            Audit::log('edit', 'pos', 'promo', (int)$edit['id'], $d['name'], ['before' => $edit, 'after' => $d, 'page_key' => $pageKey]);
            flash('success', 'Promo ' . $d['name'] . ' saved.');
        } else {
            $id = DB::insert('pos_promos', $d + ['created_by' => Auth::id()]);
            Audit::log('create', 'pos', 'promo', $id, $d['name'], ['snapshot' => $d, 'page_key' => $pageKey]);
            flash('success', 'Promo ' . $d['name'] . ' added. It applies on the FB POS ' . ($d['is_active'] ? 'from now on' : 'once it is made active') . '.');
        }
        redirect(url($pageKey));
    }
    if ($do === 'delete') {
        Access::require($pageKey, 'delete');
        $pr = DB::row('SELECT * FROM pos_promos WHERE id = :id', ['id' => pint('id')]);
        if ($pr) {
            if (($n = Promo::used((int)$pr['id'])) > 0) {
                fail('Promo ' . $pr['name'] . ' gave free items on ' . $n . ' sale line' . ($n === 1 ? '' : 's') . ', so it can only be made inactive (edit it and untick Active).');
            }
            DB::run('DELETE FROM pos_promos WHERE id = :id', ['id' => $pr['id']]);
            Audit::log('delete', 'pos', 'promo', (int)$pr['id'], $pr['name'], ['snapshot' => $pr, 'page_key' => $pageKey]);
            flash('success', 'Promo ' . $pr['name'] . ' deleted.');
        }
        redirect(url($pageKey));
    }
});

$promos = DB::all('SELECT p.*, i.code AS item_code, i.name AS item_name, c.name AS category_name, f.code AS free_code, f.name AS free_name
                     FROM pos_promos p LEFT JOIN items i ON i.id = p.item_id LEFT JOIN item_categories c ON c.id = p.category_id
                     LEFT JOIN items f ON f.id = p.free_item_id ORDER BY p.is_active DESC, p.sort_order, p.id');
$usedBy = array_map('intval', DB::pairs('SELECT promo_id, COUNT(DISTINCT txn_id) FROM transaction_lines WHERE promo_id IS NOT NULL GROUP BY promo_id'));
$today = today();
$canCreate = Access::can($pageKey, 'create');
$canEdit = Access::can($pageKey, 'edit');
$canDelete = Access::can($pageKey, 'delete');
$showForm = ($edit && $canEdit) || ($adding && $canCreate) || (is_post() && p('do') === 'save');
$items = $showForm ? promo_items() : [];
$cats = $showForm ? DB::pairs('SELECT id, name FROM item_categories ORDER BY name') : [];
$fv = fn(string $k, $default = '') => is_post() && p('do') === 'save' ? p($k, $default) : ($edit[$k] ?? $default);

layout_start('Promos', ['actions' => ($canCreate && !$showForm ? btn_link(url($pageKey, ['a' => 'new']), 'New promo', 'btn-primary', 'plus-lg') . ' ' : '')
    . (FbPos::ready() ? page_link('pos.fb', [], 'Open the FB POS', 'btn-success', 'shop') : '')]);
?>
<p class="text-muted small mb-3">Promos give free items on the FB POS. For each item on the order the first promo below that counts it applies: every time the quantity bought reaches the <strong>Buy</strong> figure, the <strong>Free</strong> quantity of the item given is added to the order at a price of zero and printed on the receipt as "<?= h(Promo::NOTE) ?>". The free items leave the stock as any sale does.</p>
<div class="row g-3">
  <?php if ($showForm): $kind = $fv('free_kind', ($edit['free_item_id'] ?? null) ? 'other' : 'same'); $to = $fv('applies_to', 'item'); ?>
  <div class="col-xl-5">
    <form method="post" class="card promo-form" id="promoForm"><?= csrf_field() ?><input type="hidden" name="do" value="save">
      <div class="card-header fw-semibold"><i class="bi bi-gift"></i> <?= $edit ? 'Edit ' . h($edit['name']) : 'New promo' ?></div>
      <div class="card-body row g-2">
        <?= input_field('name', 'Name', $fv('name'), ['class' => 'col-12', 'extra' => 'maxlength="80" required placeholder="Buy 25, get 1 free"']) ?>
        <div class="col-6"><label class="form-label" for="pBuy">Buy</label><div class="input-group"><input class="form-control text-end" id="pBuy" name="buy_qty" inputmode="decimal" required value="<?= h(qty($fv('buy_qty', '25'))) ?>"><span class="input-group-text">items</span></div></div>
        <div class="col-6"><label class="form-label" for="pFree">Free</label><div class="input-group"><input class="form-control text-end" id="pFree" name="free_qty" inputmode="decimal" required value="<?= h(qty($fv('free_qty', '1'))) ?>"><span class="input-group-text">free</span></div></div>
        <div class="col-12"><label class="form-label" for="pTo">Counts</label>
          <select class="form-select" name="applies_to" id="pTo" data-no-combo><?= options(Promo::SCOPES, $to) ?></select>
          <div class="form-text">Each item on the order is counted on its own: with "Buy 25, get 1 free", 25 burgers give 1 free burger, 50 give 2; 24 give none.</div></div>
        <div class="col-12" data-to="item"<?= $to === 'item' ? '' : ' hidden' ?>><label class="form-label" for="pItem">Item</label>
          <select class="form-select" name="item_id" id="pItem"><?= options($items, $fv('item_id'), 'Choose the item') ?></select></div>
        <div class="col-12" data-to="category"<?= $to === 'category' ? '' : ' hidden' ?>><label class="form-label" for="pCat">Category</label>
          <select class="form-select" name="category_id" id="pCat"><?= options($cats, $fv('category_id'), 'Choose the category') ?></select></div>
        <div class="col-12"><span class="form-label d-block">Item given free</span>
          <div class="promo-kind">
            <label class="form-check"><input class="form-check-input" type="radio" name="free_kind" value="same"<?= $kind !== 'other' ? ' checked' : '' ?>> <span class="form-check-label">The same item</span></label>
            <label class="form-check"><input class="form-check-input" type="radio" name="free_kind" value="other"<?= $kind === 'other' ? ' checked' : '' ?>> <span class="form-check-label">Another item</span></label>
          </div></div>
        <div class="col-12" data-kind="other"<?= $kind === 'other' ? '' : ' hidden' ?>><label class="form-label" for="pGift">Free item</label>
          <select class="form-select" name="free_item_id" id="pGift"><?= options($items, $fv('free_item_id'), 'Choose the item given free') ?></select></div>
        <?= input_field('date_from', 'From (optional)', $fv('date_from'), ['type' => 'date', 'class' => 'col-6']) ?>
        <?= input_field('date_to', 'To (optional)', $fv('date_to'), ['type' => 'date', 'class' => 'col-6']) ?>
        <?= input_field('sort_order', 'Order', $fv('sort_order', (string)(count($promos) + 1)), ['type' => 'number', 'class' => 'col-6']) ?>
        <div class="col-6 d-flex align-items-end"><?= check_field('is_active', 'Active', $fv('is_active', 1), '') ?></div>
        <div class="col-12 d-flex gap-2 mt-2"><button class="btn btn-primary"><i class="bi bi-check-lg"></i> <?= $edit ? 'Save promo' : 'Add promo' ?></button>
          <a class="btn btn-outline-secondary" href="<?= h(url($pageKey)) ?>">Cancel</a></div>
      </div>
    </form>
  </div>
  <?php endif; ?>
  <div class="<?= $showForm ? 'col-xl-7' : 'col-12' ?>">
    <div class="card"><div class="table-responsive"><table class="table table-sm table-hover mb-0 promo-list">
      <thead><tr><th>Promo</th><th>Counts</th><th>Free item</th><th>Runs</th><th>State</th><th class="num">Sales</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($promos as $pr):
          $running = (int)$pr['is_active'] && (!$pr['date_from'] || $pr['date_from'] <= $today) && (!$pr['date_to'] || $pr['date_to'] >= $today);
          $state = !(int)$pr['is_active'] ? 'Inactive' : ($running ? 'Running' : ($pr['date_from'] && $pr['date_from'] > $today ? 'Not started' : 'Ended')); ?>
        <tr class="<?= $edit && (int)$edit['id'] === (int)$pr['id'] ? 'table-active' : '' ?><?= $running ? '' : ' text-muted' ?>">
          <td class="pr-c-name"><div class="fw-semibold"><?= h($pr['name']) ?></div><div class="small text-muted"><?= h(Promo::rule($pr)) ?></div></td>
          <td class="pr-c-to"><?= h($pr['applies_to'] === 'item' ? item_label((string)$pr['item_code'], (string)$pr['item_name']) : ($pr['applies_to'] === 'category' ? 'Category ' . $pr['category_name'] : 'Every item')) ?></td>
          <td class="pr-c-free"><?= h($pr['free_item_id'] ? item_label((string)$pr['free_code'], (string)$pr['free_name']) : 'The same item') ?></td>
          <td class="pr-c-runs small"><?= $pr['date_from'] || $pr['date_to'] ? h(($pr['date_from'] ? fdate($pr['date_from']) : 'Any day') . ' to ' . ($pr['date_to'] ? fdate($pr['date_to']) : 'no end')) : 'Every day' ?></td>
          <td class="pr-c-state"><span class="promo-state is-<?= strtolower(str_replace(' ', '-', $state)) ?>"><?= h($state) ?></span></td>
          <td class="num pr-c-used"><?= (int)($usedBy[(int)$pr['id']] ?? 0) ?></td>
          <td class="text-end text-nowrap pr-c-act">
            <?php if ($canEdit): ?><a class="btn btn-sm btn-outline-secondary" href="<?= h(url($pageKey, ['id' => $pr['id']])) ?>"><i class="bi bi-pencil"></i> Edit</a><?php endif; ?>
            <?php if ($canDelete && empty($usedBy[(int)$pr['id']])): ?><form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="do" value="delete"><input type="hidden" name="id" value="<?= (int)$pr['id'] ?>">
              <button class="btn btn-sm btn-outline-danger" data-confirm="Delete the promo <?= h($pr['name']) ?>?" aria-label="Delete <?= h($pr['name']) ?>"><i class="bi bi-trash"></i></button></form><?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$promos): ?><tr><td colspan="7" class="text-center text-muted py-4">No promo yet.<?= $canCreate ? ' Click New promo to set up one, for example "Buy 25, get 1 free".' : '' ?></td></tr><?php endif; ?>
      </tbody>
    </table></div></div>
    <p class="small text-muted mt-2">Sales: how many sales a promo gave free items on. A promo that gave free items can be made inactive but not deleted.</p>
  </div>
</div>
<script>
(function () {
  var f = document.getElementById('promoForm');
  if (!f) { return; }
  var to = f.querySelector('#pTo');
  var sync = function () {
    f.querySelectorAll('[data-to]').forEach(function (el) { el.hidden = el.dataset.to !== to.value; });
    var k = f.querySelector('input[name="free_kind"]:checked');
    f.querySelectorAll('[data-kind]').forEach(function (el) { el.hidden = !k || el.dataset.kind !== k.value; });
  };
  to.addEventListener('change', sync);
  f.querySelectorAll('input[name="free_kind"]').forEach(function (r) { r.addEventListener('change', sync); });
  sync();
})();
</script>
<?php
layout_end();
