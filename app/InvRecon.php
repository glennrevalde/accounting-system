<?php
declare(strict_types=1);

/**
 * v46: the inventory asset account(s) in the ledger against the value of the stock (the inventory movements),
 * transaction by transaction.
 *
 * Utilities: Rebuild Data posts again every transaction that moved stock, at the stock value, so what it leaves is
 * what no rebuild can change: entries that put an amount in the inventory account without moving any item's stock
 * (journal entries, opening balances, account lines of checks, cash vouchers and bills, items that are not stocked
 * but whose account is the inventory account) and ledger lines of transactions that no longer exist. These need a
 * person to correct them; this class says which ones they are and why (Inventory GL Variance, Verify Data).
 */
final class InvRecon
{
    /** What each cause is called, and whether Rebuild Data (posting the transaction again) puts it right */
    public const CAUSES = [
        'je'       => ['Journal entry to the inventory account', false],
        'ob'       => ['Opening balance to the inventory account', false],
        'acct'     => ['Account line to the inventory account, no item', false],
        'nonstock' => ['Item that is not stocked, posted to the inventory account', false],
        'gl_other' => ['Posted to the inventory account without a stock movement', false],
        'lost'     => ['Stock movement missing', true],
        'moved'    => ['Stock value posted to another account', true],
        'nogl'     => ['Stock moved, nothing in the inventory account', true],
        'diff'     => ['Ledger amount differs from the stock value', true],
        'round'    => ['Rounding', true],
        'gone'     => ['Transaction no longer exists', false],
    ];

    /** What to do about each cause */
    public const TODO = [
        'je'       => 'Void the journal entry and record the change with Adjust Quantity/Value on Hand (a value or quantity adjustment), so the stock and the ledger move together; or post the entry to another account.',
        'ob'       => 'Enter the opening stock on the items (or with Adjust Quantity/Value on Hand) and take the inventory account off the opening balance entry.',
        'acct'     => 'Goods bought on the Expenses tab do not reach the stock: enter them on the Items tab, or post the line to an expense account.',
        'nonstock' => 'A service, non-inventory part or other charge whose account on the Item List is the inventory account. Change that account to an expense or cost account, then run Utilities: Rebuild Data: it posts these transactions again.',
        'gl_other' => 'Open the transaction and post its inventory account line to the right account.',
        'lost'     => 'The transaction took a stocked item in or out (its ledger lines show it), but its stock movement is missing: it was removed while the costs were being worked out again at the same moment (fixed in version 47). Utilities: Rebuild Data posts it again and gives it back its movement.',
        'moved'    => 'The item\'s inventory asset account was changed after the transaction was posted. Utilities: Rebuild Data posts it again to the item\'s present account.',
        'nogl'     => 'Utilities: Rebuild Data posts the transaction again.',
        'diff'     => 'Utilities: Rebuild Data posts the item lines again at the stock value.',
        'round'    => 'Rounding of a few centavos; Utilities: Rebuild Data posts it again at the stock value.',
        'gone'     => 'Ledger lines left by a transaction that was removed: ask the administrator to remove them (they are not part of any document).',
    ];

    /** The accounts that hold the value of the stock: each inventory part's and assembly's asset account, and the default one */
    public static function accounts(): array
    {
        $ids = array_map('intval', DB::column("SELECT DISTINCT COALESCE(asset_account_id, :d) FROM items WHERE item_type IN ('inventory','assembly')",
            ['d' => Accts::get('inventory_asset')]));
        $ids[] = (int)Accts::get('inventory_asset');
        return array_values(array_unique(array_filter($ids)));
    }

    /** [ledger balance of those accounts, value of all the stock] up to a date (null: everything) */
    public static function totals(?string $asof = null): array
    {
        [$in, $p] = DB::in('irt', self::accounts() ?: [0]);
        $d = $asof ? ' AND txn_date <= :d' : '';
        $pd = $asof ? ['d' => $asof] : [];
        $gl = r2((float)DB::value("SELECT COALESCE(SUM(debit - credit),0) FROM journal_lines WHERE account_id IN $in$d", $p + $pd));
        $stock = r2((float)DB::value('SELECT COALESCE(SUM(total_cost),0) FROM inventory_movements WHERE 1 = 1' . $d, $pd));
        return [$gl, $stock];
    }

    /**
     * Every transaction whose amount in the inventory account(s) is not the value of the stock it moved, up to a date:
     * [['id', 'txn' (row or null), 'gl', 'stock', 'var', 'kind' (gl|stock|both), 'cause', 'why', 'accounts', 'fixable'], ...]
     */
    public static function rows(?string $asof = null): array
    {
        $accts = self::accounts();
        [$in, $p] = DB::in('irv', $accts ?: [0]);
        $d1 = $asof ? ' AND j.txn_date <= :d1' : '';
        $d2 = $asof ? ' WHERE txn_date <= :d2' : '';
        $pd = $asof ? ['d1' => $asof, 'd2' => $asof] : [];
        // per transaction: the inventory accounts split by what the lines are for (a stocked item, an item that is not
        // stocked, no item), and the stock value it moved
        $diff = DB::all("SELECT x.txn_id, SUM(x.gl) AS gl, SUM(x.gs) AS gs, SUM(x.gn) AS gn, SUM(x.ga) AS ga, SUM(x.st) AS st, SUM(x.nl) AS nl, SUM(x.nm) AS nm FROM (
                              SELECT j.txn_id, SUM(j.debit - j.credit) AS gl,
                                     SUM(CASE WHEN i.item_type IN ('inventory','assembly') THEN j.debit - j.credit ELSE 0 END) AS gs,
                                     SUM(CASE WHEN j.item_id IS NOT NULL AND (i.id IS NULL OR i.item_type NOT IN ('inventory','assembly')) THEN j.debit - j.credit ELSE 0 END) AS gn,
                                     SUM(CASE WHEN j.item_id IS NULL THEN j.debit - j.credit ELSE 0 END) AS ga,
                                     0 AS st, COUNT(*) AS nl, 0 AS nm
                                FROM journal_lines j LEFT JOIN items i ON i.id = j.item_id
                               WHERE j.account_id IN $in$d1 GROUP BY j.txn_id
                              UNION ALL
                              SELECT txn_id, 0, 0, 0, 0, SUM(total_cost), 0, COUNT(*) FROM inventory_movements$d2 GROUP BY txn_id
                           ) x GROUP BY x.txn_id HAVING ABS(SUM(x.gl) - SUM(x.st)) >= 0.005", $p + $pd);
        if (!$diff) {
            return [];
        }
        $ids = array_map(fn($r) => (int)$r['txn_id'], $diff);
        [$tin, $tp] = DB::in('irx', $ids);
        $info = [];
        foreach (DB::all("SELECT t.id, t.txn_type, t.txn_no, t.txn_date, t.memo, t.is_voided, COALESCE(c.name, v.name, t.payee_name) AS party
                            FROM transactions t LEFT JOIN customers c ON c.id = t.customer_id LEFT JOIN vendors v ON v.id = t.vendor_id
                           WHERE t.id IN $tin", $tp) as $t) {
            $info[(int)$t['id']] = $t;
        }
        $acctNames = [];
        $lineDate = [];
        foreach (DB::all("SELECT j.txn_id, a.code, a.name, MAX(j.txn_date) AS d FROM journal_lines j JOIN accounts a ON a.id = j.account_id
                           WHERE j.txn_id IN $tin AND j.account_id IN $in GROUP BY j.txn_id, a.code, a.name", $tp + $p) as $r) {
            $acctNames[(int)$r['txn_id']][] = $r['code'] . ' ' . $r['name'];
            $lineDate[(int)$r['txn_id']] = $r['d'];
        }
        // items that are not stocked but post to the inventory account
        $nsItems = [];
        foreach (DB::all("SELECT DISTINCT j.txn_id, i.code FROM journal_lines j JOIN items i ON i.id = j.item_id
                           WHERE j.txn_id IN $tin AND j.account_id IN $in AND i.item_type NOT IN ('inventory','assembly')", $tp + $p) as $r) {
            $nsItems[(int)$r['txn_id']][] = $r['code'];
        }
        // the other asset accounts the stocked item lines went to (an item's asset account changed after posting)
        $other = [];
        $undep = (int)Accts::get('undeposited_funds');
        foreach (DB::all("SELECT j.txn_id, a.code, a.name, SUM(j.debit - j.credit) AS v FROM journal_lines j JOIN accounts a ON a.id = j.account_id
                            JOIN items i ON i.id = j.item_id AND i.item_type IN ('inventory','assembly')
                           WHERE j.txn_id IN $tin AND j.account_id NOT IN $in AND j.account_id <> :ud
                             AND a.account_type IN ('Other Current Asset', 'Other Asset', 'Fixed Asset')
                           GROUP BY j.txn_id, a.code, a.name", $tp + $p + ['ud' => $undep]) as $r) {
            $other[(int)$r['txn_id']][] = ['name' => $r['code'] . ' ' . $r['name'], 'v' => r2((float)$r['v'])];
        }
        $out = [];
        foreach ($diff as $r) {
            $id = (int)$r['txn_id'];
            $t = $info[$id] ?? null;
            $type = (string)($t['txn_type'] ?? '');
            $gl = r2((float)$r['gl']);
            $st = r2((float)$r['st']);
            $gn = r2((float)$r['gn']);
            $ga = r2((float)$r['ga']);
            $gs = r2((float)$r['gs']);
            $kind = (int)$r['nm'] === 0 ? 'gl' : ((int)$r['nl'] === 0 ? 'stock' : 'both');
            $went = null;
            foreach ($other[$id] ?? [] as $o) {
                if (abs($o['v'] - ($st - $gs)) < 0.01) {
                    $went = $o['name'];
                }
            }
            if (!$t) {
                $cause = 'gone';
            } elseif (abs($gn) >= 0.005) {
                $cause = 'nonstock';
            } elseif ($kind === 'gl' && abs($gs) >= 0.005 && abs($ga) < 0.005 && (int)($t['is_voided'] ?? 0) === 0) {
                // v47: lines of stocked items in the inventory account, and no movement at all: the movement was lost
                $cause = 'lost';
            } elseif (abs($ga) >= 0.005 && in_array($type, ['journal', 'opening_balance'], true)) {
                $cause = $type === 'journal' ? 'je' : 'ob';
            } elseif (abs($ga) >= 0.005 && abs(r2($gs - $st)) < 0.005) {
                // the stocked item lines agree with the stock: the variance is the account line
                $cause = in_array($type, ['check', 'cash_voucher', 'bill', 'vendor_credit', 'deposit', 'transfer', 'credit_card_charge'], true) ? 'acct' : 'gl_other';
            } elseif ($kind === 'gl') {
                $cause = in_array($type, ['check', 'cash_voucher', 'bill', 'vendor_credit', 'deposit', 'transfer', 'credit_card_charge'], true) ? 'acct' : 'gl_other';
            } elseif ($went !== null) {
                $cause = 'moved';
            } elseif ($kind === 'stock') {
                $cause = 'nogl';
            } else {
                $cause = abs($gl - $st) < 1 ? 'round' : 'diff';
            }
            $why = match ($cause) {
                'moved' => 'Stock value posted to ' . $went,
                'nonstock' => self::CAUSES['nonstock'][0] . ' (' . implode(', ', array_unique($nsItems[$id] ?? [])) . ')',
                default => self::CAUSES[$cause][0],
            };
            if ((int)($t['is_voided'] ?? 0) === 1) {
                $why .= ' (voided)';
            }
            $out[] = ['id' => $id, 'txn' => $t, 'date' => $t['txn_date'] ?? ($lineDate[$id] ?? null), 'gl' => $gl, 'stock' => $st, 'var' => r2($gl - $st),
                'kind' => $kind, 'cause' => $cause, 'why' => $why, 'accounts' => $acctNames[$id] ?? [], 'fixable' => self::CAUSES[$cause][1]];
        }
        usort($out, fn($a, $b) => [(string)$a['date'], $a['id']] <=> [(string)$b['date'], $b['id']]);
        return $out;
    }

    /**
     * The transactions Rebuild Data should post again besides the ones that moved stock: those with an item line in
     * the inventory account and no stock moved (an item that is not stocked, whose account may have been corrected
     * since). Posting one again uses the item's present accounts.
     */
    public static function repostable(): array
    {
        [$in, $p] = DB::in('irr', self::accounts() ?: [0]);
        return array_map('intval', DB::column(
            "SELECT DISTINCT j.txn_id FROM journal_lines j JOIN transactions t ON t.id = j.txn_id JOIN items i ON i.id = j.item_id
              WHERE j.account_id IN $in AND i.item_type NOT IN ('inventory','assembly')
                AND NOT EXISTS (SELECT 1 FROM inventory_movements m WHERE m.txn_id = j.txn_id)", $p));
    }

    /**
     * v47: posted transactions whose ledger moved a stocked item in or out of the inventory account but that have no
     * stock movement (removed by a re-costing that ran while they were being saved). [['id', 'txn_date', 'txn_no', 'txn_type'], ...]
     */
    public static function lost(): array
    {
        [$in, $p] = DB::in('irl', self::accounts() ?: [0]);
        return DB::all(
            "SELECT DISTINCT t.id, t.txn_date, t.txn_no, t.txn_type FROM journal_lines j JOIN transactions t ON t.id = j.txn_id
               JOIN items i ON i.id = j.item_id AND i.item_type IN ('inventory','assembly')
              WHERE j.account_id IN $in AND t.is_voided = 0
                AND NOT EXISTS (SELECT 1 FROM inventory_movements m WHERE m.txn_id = t.id)", $p);
    }

    /** One line for Verify Data: what the variance is made of */
    public static function summary(): string
    {
        $rows = self::rows();
        if (!$rows) {
            return '';
        }
        $by = [];
        $n = [];
        foreach ($rows as $r) {
            $by[$r['cause']] = ($by[$r['cause']] ?? 0.0) + $r['var'];
            $n[$r['cause']] = ($n[$r['cause']] ?? 0) + 1;
        }
        $parts = [];
        foreach (self::CAUSES as $c => [$label]) {
            if (isset($by[$c])) {
                $parts[] = $label . ': ' . $n[$c] . ' (' . money($by[$c]) . ')';
            }
        }
        return implode('; ', $parts);
    }
}
