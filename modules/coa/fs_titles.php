<?php
declare(strict_types=1);

/**
 * v49: Financial Statement Line Titles (Financial > Setup).
 * The headings, totals and result lines of the Income Statement, the Balance Sheet and the Statement of Cash Flows,
 * renamed by the company: "Income" can read "Revenues", "NET INCOME" can read "NET SURPLUS (DEFICIT)". Every report
 * that prints the line follows (see app/FsTitles.php for the list). The account lines are the accounts' own names.
 */

$pageKey = FsTitles::PAGE;
$tab = isset(FsTitles::GROUPS[(string)g('tab')]) ? (string)g('tab') : 'is';
$canEdit = Access::can($pageKey, 'edit');

handle_post(function () use ($pageKey, $canEdit) {
    Access::require($pageKey, 'edit');
    $tab = isset(FsTitles::GROUPS[(string)p('tab')]) ? (string)p('tab') : 'is';
    $typed = is_array($_POST['t'] ?? null) ? $_POST['t'] : [];
    $reset = (string)p('reset');
    if (isset(FsTitles::GROUPS[$reset])) {
        // the standard titles again for one statement: the others keep theirs
        $tab = $reset;
        $typed = FsTitles::custom();
        foreach (FsTitles::GROUPS[$reset][2] as $k => $_) {
            unset($typed[$k]);
        }
    } else {
        // the lines of the other statements were sent too (one form): keep what is not in it
        $typed += FsTitles::custom();
    }
    $changes = FsTitles::save($typed);
    if ($changes) {
        $lines = FsTitles::lines();
        Audit::log('edit', 'coa', 'setting', null, 'Financial Statement Line Titles', [
            'page_key' => $pageKey,
            'changes' => array_map(fn($k, $c) => ['field' => FsTitles::GROUPS[$lines[$k][2]][0] . ': ' . $lines[$k][0], 'old' => $c[0], 'new' => $c[1]], array_keys($changes), $changes),
            'reason' => isset(FsTitles::GROUPS[$reset]) ? 'Standard titles of the ' . FsTitles::GROUPS[$reset][0] . ' restored' : null,
        ]);
        flash('success', isset(FsTitles::GROUPS[$reset])
            ? 'The ' . FsTitles::GROUPS[$reset][0] . ' prints its standard line titles again.'
            : count($changes) . ' line title' . (count($changes) === 1 ? '' : 's') . ' changed. The statements print them from now on.');
    } else {
        flash('info', 'No line title was changed.');
    }
    redirect(url($pageKey, ['tab' => $tab]));
});

$custom = FsTitles::custom();
$typed = is_post() && is_array($_POST['t'] ?? null) ? $_POST['t'] : null;
$valueOf = fn(string $k) => $typed !== null ? FsTitles::clean($typed[$k] ?? '') : ($custom[$k] ?? '');

// the reports each statement opens, for the buttons of the page bar
$reportsOf = [
    'is' => [['rpt.income_statement', 'Income Statement'], ['rpt.income_statement_class', 'Income Statement by Class'], ['rpt.cmp_is_month', 'Comparative by Month'], ['rpt.budget_income', 'vs Budget']],
    'bs' => [['rpt.balance_sheet', 'Balance Sheet'], ['rpt.balance_sheet_class', 'Balance Sheet by Class'], ['rpt.cmp_bs_month', 'Comparative by Month'], ['rpt.balance_sheet_range', 'by Date Range'], ['rpt.budget_balance', 'vs Budget']],
    'cf' => [['rpt.cash_flow', 'Statement of Cash Flows'], ['rpt.cash_flow_class', 'Statement of Cash Flows by Class']],
];

// a sample of each statement, drawn with the titles as they are typed: [kind, line key or account, sample figure]
$samples = [
    'is' => [
        ['head', 'is_income'], ['acct', '4000 - Sales', '500,000.00'], ['sub', 'is_income_total', '500,000.00'],
        ['head', 'is_cogs'], ['acct', '5000 - Cost of Goods Sold', '300,000.00'], ['sub', 'is_cogs_total', '300,000.00'],
        ['res', 'is_gross', '200,000.00'],
        ['head', 'is_expenses'], ['acct', '6000 - Rent', '40,000.00'], ['acct', '6100 - Salaries', '90,000.00'], ['sub', 'is_expenses_total', '130,000.00'],
        ['res', 'is_operating', '70,000.00'],
        ['head', 'is_other_income'], ['acct', '4200 - Interest Income', '5,000.00'], ['sub', 'is_other_income_total', '5,000.00'],
        ['head', 'is_other_expenses'], ['acct', '8000 - Other Expense', '2,000.00'], ['sub', 'is_other_expenses_total', '2,000.00'],
        ['res', 'is_net', '73,000.00'],
    ],
    'bs' => [
        ['head', 'bs_assets'], ['group', 'bs_current_assets'], ['acct', '1000 - Cash in Bank', '120,000.00'], ['acct', '1100 - Accounts Receivable', '80,000.00'],
        ['sub', 'bs_current_assets_total', '200,000.00'], ['group', 'bs_fixed_assets'], ['acct', '1500 - Equipment', '150,000.00'], ['sub', 'bs_fixed_assets_total', '150,000.00'],
        ['group', 'bs_other_assets'], ['acct', '1800 - Deposits', '10,000.00'], ['sub', 'bs_other_assets_total', '10,000.00'],
        ['res', 'bs_assets_total', '360,000.00'],
        ['head', 'bs_liabilities'], ['group', 'bs_current_liabilities'], ['acct', '2000 - Accounts Payable', '60,000.00'], ['sub', 'bs_current_liabilities_total', '60,000.00'],
        ['group', 'bs_lt_liabilities'], ['acct', '2500 - Bank Loan', '100,000.00'], ['sub', 'bs_lt_liabilities_total', '100,000.00'],
        ['res', 'bs_liabilities_total', '160,000.00'],
        ['head', 'bs_equity'], ['group', 'bs_equity_group'], ['acct', '3000 - Capital', '127,000.00'], ['acct', 'bs_ytd_income', '73,000.00', true], ['sub', 'bs_equity_group_total', '200,000.00'],
        ['res', 'bs_equity_total', '200,000.00'],
        ['res', 'bs_le_total', '360,000.00'],
    ],
    'cf' => [
        ['head', 'cf_operating'], ['acct', 'cf_net_income', '73,000.00', true], ['acct', '1100 - Accounts Receivable', '-20,000.00'], ['dep', '1510 - Accumulated Depreciation', '12,000.00'],
        ['sub', 'cf_operating_total', '65,000.00'],
        ['head', 'cf_investing'], ['acct', '1500 - Equipment', '-50,000.00'], ['sub', 'cf_investing_total', '-50,000.00'],
        ['head', 'cf_financing'], ['acct', '2500 - Bank Loan', '25,000.00'], ['sub', 'cf_financing_total', '25,000.00'],
        ['res', 'cf_net', '40,000.00'], ['plain', 'cf_begin', '80,000.00'], ['res', 'cf_end', '120,000.00'],
    ],
];

$renamed = count($custom);
layout_start('Financial Statement Line Titles', ['actions' =>
    page_link('rpt.income_statement', [], 'Income Statement', 'btn-outline-secondary', 'bar-chart')
    . ' ' . page_link('rpt.balance_sheet', [], 'Balance Sheet', 'btn-outline-secondary', 'columns-gap')
    . ' ' . page_link('rpt.cash_flow', [], 'Cash Flows', 'btn-outline-secondary', 'cash-stack')]);
?>
<p class="text-muted small mb-3">Give the headings, totals and result lines of the financial statements your own words, for example <strong>Revenues</strong> for Income
  or <strong>NET SURPLUS (DEFICIT)</strong> for Net Income. Leave a box empty to keep the standard title. Every statement that prints the line follows, by class and comparative ones included.
  Account lines print the accounts' names; rename those on the <?= Access::page('coa.accounts') ? '<a href="' . h(url('coa.accounts')) . '">Chart of Accounts</a>' : 'Chart of Accounts' ?>.</p>
<?= form_error() ?>

<ul class="nav nav-tabs fs-tabs mb-3" role="tablist">
  <?php foreach (FsTitles::GROUPS as $g => [$name, , $lines]):
      $n = count(array_intersect_key($custom, $lines)); ?>
  <li class="nav-item" role="presentation">
    <button class="nav-link<?= $g === $tab ? ' active' : '' ?>" id="fsTab-<?= $g ?>" data-bs-toggle="tab" data-bs-target="#fsPane-<?= $g ?>" type="button" role="tab"
      aria-controls="fsPane-<?= $g ?>" aria-selected="<?= $g === $tab ? 'true' : 'false' ?>" data-fs-tab="<?= $g ?>">
      <?= h($name) ?><span class="fs-tab-count" data-fs-count="<?= $g ?>"><?= $n ? $n . ' renamed' : '' ?></span></button>
  </li>
  <?php endforeach; ?>
</ul>

<form method="post" id="fsForm" autocomplete="off">
  <?= csrf_field() ?>
  <input type="hidden" name="tab" value="<?= h($tab) ?>" id="fsTabField">
  <div class="tab-content">
  <?php foreach (FsTitles::GROUPS as $g => [$name, $usedOn, $lines]): ?>
    <div class="tab-pane fade<?= $g === $tab ? ' show active' : '' ?>" id="fsPane-<?= $g ?>" role="tabpanel" aria-labelledby="fsTab-<?= $g ?>">
      <div class="row g-3">
        <div class="col-xl-7">
          <div class="card fs-card">
            <div class="card-header d-flex flex-wrap align-items-center gap-2">
              <div class="me-auto"><div class="fw-semibold"><?= h($name) ?></div><div class="small text-muted fs-used">Printed on <?= h($usedOn) ?>.</div></div>
              <?php foreach ($reportsOf[$g] as [$rk, $rl]): if (Access::page($rk)): ?>
                <a class="btn btn-sm btn-outline-secondary" href="<?= h(url($rk)) ?>" target="_blank" rel="noopener"><?= h($rl) ?> <i class="bi bi-box-arrow-up-right small"></i></a>
              <?php endif; endforeach; ?>
            </div>
            <div class="table-responsive">
              <table class="table table-sm align-middle mb-0 fs-table">
                <thead><tr><th style="width:38%">Standard title</th><th>Title on the statements</th><th class="text-end" style="width:1%"></th></tr></thead>
                <tbody>
                <?php foreach ($lines as $k => [$std, $what]): $v = $valueOf($k); ?>
                  <tr class="fs-row<?= $v !== '' && $v !== $std ? ' is-renamed' : '' ?>" data-fs-row="<?= h($k) ?>">
                    <td data-label="Standard title"><div class="fs-std"><?= h($std) ?></div><div class="fs-what"><?= h($what) ?></div></td>
                    <td data-label="Title on the statements">
                      <input class="form-control form-control-sm fs-input" name="t[<?= h($k) ?>]" value="<?= h($v) ?>" placeholder="<?= h($std) ?>" maxlength="<?= FsTitles::MAX ?>"
                        data-fs-key="<?= h($k) ?>" data-fs-group="<?= $g ?>" aria-label="Title for <?= h($std) ?>"<?= $canEdit ? '' : ' disabled' ?>>
                    </td>
                    <td class="text-end">
                      <?php if ($canEdit): ?><button type="button" class="btn btn-sm btn-link fs-undo" data-fs-undo="<?= h($k) ?>" title="Back to the standard title" aria-label="Back to the standard title"<?= $v === '' ? ' hidden' : '' ?>><i class="bi bi-arrow-counterclockwise"></i></button><?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; ?>
                </tbody>
              </table>
            </div>
            <?php if ($canEdit): ?>
            <div class="card-footer d-flex flex-wrap align-items-center gap-2 fs-foot">
              <button class="btn btn-primary btn-sm" name="save" value="1"><i class="bi bi-check-lg"></i> Save line titles</button>
              <button type="button" class="btn btn-outline-secondary btn-sm" form="fsReset-<?= $g ?>" data-fs-reset="<?= $g ?>"><i class="bi bi-arrow-counterclockwise"></i> Standard titles for the <?= h($name) ?></button>
              <span class="small text-muted ms-auto fs-dirty" data-fs-dirty hidden>Not saved yet</span>
            </div>
            <?php endif; ?>
          </div>
        </div>
        <div class="col-xl-5">
          <div class="card fs-preview">
            <div class="card-header d-flex align-items-center"><span class="fw-semibold me-auto">How it prints</span><span class="small text-muted">sample figures</span></div>
            <div class="card-body p-0">
              <table class="table table-sm mb-0 fs-sample">
                <tbody>
                <?php foreach ($samples[$g] as $s):
                    [$kind, $ref] = $s;
                    $amt = $s[2] ?? '';
                    $isLine = isset($lines[$ref]);
                    $text = $isLine ? ($custom[$ref] ?? $lines[$ref][0]) : $ref;
                    $cls = ['head' => 'fs-s-head', 'group' => 'fs-s-group', 'acct' => 'fs-s-acct', 'dep' => 'fs-s-acct', 'sub' => 'fs-s-sub', 'res' => 'fs-s-res', 'plain' => 'fs-s-plain'][$kind]; ?>
                  <tr class="<?= $cls ?>">
                    <td><?php if ($kind === 'dep'): ?><?= h($ref) ?> <span data-fs-pv="cf_depreciation"><?= h($custom['cf_depreciation'] ?? $lines['cf_depreciation'][0]) ?></span>
                        <?php elseif ($isLine): ?><span data-fs-pv="<?= h($ref) ?>"><?= h($text) ?></span>
                        <?php else: ?><?= h($text) ?><?php endif; ?></td>
                    <td class="num"><?= h($amt) ?></td>
                  </tr>
                <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          </div>
        </div>
      </div>
    </div>
  <?php endforeach; ?>
  </div>
</form>
<?php if ($canEdit): foreach (FsTitles::GROUPS as $g => [$name]): ?>
<form method="post" id="fsReset-<?= $g ?>" class="d-none"><?= csrf_field() ?><input type="hidden" name="reset" value="<?= $g ?>"><input type="hidden" name="tab" value="<?= $g ?>"></form>
<?php endforeach; endif; ?>
<?php if (!$canEdit): ?><div class="alert alert-light border small mt-3 mb-0">You can see the line titles; changing them needs the Edit right on this page.</div><?php endif; ?>
<script>
(function () {
  const form = document.getElementById('fsForm');
  if (!form) return;
  const tabField = document.getElementById('fsTabField');
  const dirty = Array.from(document.querySelectorAll('[data-fs-dirty]'));
  const paint = (input) => {
    const key = input.dataset.fsKey;
    const v = input.value.replace(/\s+/g, ' ').trim();
    const text = v === '' ? input.placeholder : v;
    document.querySelectorAll('[data-fs-pv="' + key + '"]').forEach((el) => { el.textContent = text; });
    const row = input.closest('[data-fs-row]');
    if (row) row.classList.toggle('is-renamed', v !== '' && v !== input.placeholder);
    const undo = document.querySelector('[data-fs-undo="' + key + '"]');
    if (undo) undo.hidden = v === '';
  };
  const count = (g) => {
    const n = Array.from(form.querySelectorAll('.fs-input[data-fs-group="' + g + '"]')).filter((i) => { const v = i.value.trim(); return v !== '' && v !== i.placeholder; }).length;
    const el = document.querySelector('[data-fs-count="' + g + '"]');
    if (el) el.textContent = n ? n + ' renamed' : '';
  };
  form.querySelectorAll('.fs-input').forEach((input) => {
    input.addEventListener('input', () => { paint(input); count(input.dataset.fsGroup); dirty.forEach((d) => { d.hidden = false; }); });
  });
  document.querySelectorAll('[data-fs-undo]').forEach((b) => b.addEventListener('click', () => {
    const input = form.querySelector('.fs-input[data-fs-key="' + b.dataset.fsUndo + '"]');
    if (!input) return;
    input.value = '';
    input.dispatchEvent(new Event('input', { bubbles: true }));
    input.focus();
  }));
  // the statement on screen comes back after saving
  document.querySelectorAll('[data-fs-tab]').forEach((t) => t.addEventListener('shown.bs.tab', () => {
    tabField.value = t.dataset.fsTab;
    const u = new URL(window.location.href); u.searchParams.set('tab', t.dataset.fsTab); history.replaceState(null, '', u);
  }));
  document.querySelectorAll('[data-fs-reset]').forEach((b) => b.addEventListener('click', () => {
    const f = document.getElementById(b.getAttribute('form'));
    if (f && window.confirm('Print the standard line titles again on the ' + b.textContent.replace('Standard titles for the', '').trim() + '? The titles typed for it are cleared.')) { form.dataset.sending = '1'; f.submit(); }
  }));
  window.addEventListener('beforeunload', (e) => { if (dirty.some((d) => !d.hidden) && !form.dataset.sending) { e.preventDefault(); e.returnValue = ''; } });
  form.addEventListener('submit', () => { form.dataset.sending = '1'; });
})();
</script>
<?php
layout_end();
