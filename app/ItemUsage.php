<?php
declare(strict_types=1);

/**
 * v51: may an item be deleted?
 *
 * An item that was never used can be deleted (Item List, or Delete item on its form): one entered by mistake, a
 * duplicate, a line of an import that should not have been there. Once it is on a transaction it stays, so that every
 * document, report and the audit trail keep showing it; it can only be made inactive.
 *
 *   recorded   the transactions it is on: any line (estimates, orders, invoices, receipts, bills, POS sales, transfers,
 *              adjustments, builds, processing, opening quantities ...), stock movements, ledger lines, group sales
 *   used by    the lists that point at it: an assembly or item group it is part of, a processing formula, a memorized
 *              transaction. Take it out of those first, or make it inactive.
 * Its own price level prices, stock rows, components (of an assembly or group) and FB POS picture go with it.
 */
final class ItemUsage
{
    /** How many transactions an item is on (lines, movements, ledger lines, group sales), 0 = none */
    public static function transactions(int $itemId): int
    {
        $p = ['i' => $itemId, 'g' => $itemId];
        $n = (int)DB::value('SELECT COUNT(DISTINCT txn_id) FROM transaction_lines WHERE item_id = :i OR group_item_id = :g', $p);
        if ($n > 0) {
            return $n;
        }
        // stock movements, ledger lines and group sales without a line (a rebuilt or imported history)
        foreach (['SELECT COUNT(*) FROM inventory_movements WHERE item_id = :i', 'SELECT COUNT(*) FROM journal_lines WHERE item_id = :i',
                     'SELECT COUNT(*) FROM item_group_sales WHERE group_item_id = :i'] as $sql) {
            try {
                $c = (int)DB::value($sql, ['i' => $itemId]);
            } catch (Throwable $e) {
                $c = 0;    // a table an older database does not have
            }
            if ($c > 0) {
                return $c;
            }
        }
        return 0;
    }

    /** The lists that point at an item: [what, names] for each kind */
    public static function usedBy(int $itemId): array
    {
        $out = [];
        $parents = DB::all("SELECT i.code, i.item_type FROM item_components ic JOIN items i ON i.id = ic.parent_item_id
                             WHERE ic.component_item_id = :i ORDER BY i.code", ['i' => $itemId]);
        if ($parents) {
            $out[] = ['part of the assembly or item group', array_column($parents, 'code')];
        }
        try {
            $formulas = DB::column('SELECT DISTINCT f.code FROM process_formula_lines l JOIN process_formulas f ON f.id = l.formula_id WHERE l.item_id = :i ORDER BY f.code', ['i' => $itemId]);
        } catch (Throwable $e) {
            $formulas = [];
        }
        if ($formulas) {
            $out[] = ['on the processing formula', $formulas];
        }
        $mem = self::memorized()[$itemId] ?? [];
        if ($mem) {
            $out[] = ['on the memorized transaction', $mem];
        }
        return $out;
    }

    /** Why an item cannot be deleted (null: it can be) */
    public static function refusal(int $itemId): ?string
    {
        $n = self::transactions($itemId);
        if ($n > 0) {
            return 'It is on ' . $n . ' transaction' . ($n === 1 ? '' : 's') . ', so it can only be made inactive (untick Active and save).';
        }
        $by = self::usedBy($itemId);
        if ($by) {
            $parts = array_map(fn($u) => $u[0] . ' ' . implode(', ', array_slice($u[1], 0, 5)) . (count($u[1]) > 5 ? ' and ' . (count($u[1]) - 5) . ' more' : ''), $by);
            return 'It is ' . implode('; ', $parts) . '. Take it out of ' . (count($by) === 1 && count($by[0][1]) === 1 ? 'it' : 'them') . ' first, or make the item inactive.';
        }
        return null;
    }

    /**
     * The items that may not be deleted, for the Item List: item id => 'txn' (on transactions) or 'used' (on a list).
     * A few grouped queries, whatever the number of items.
     */
    public static function blocked(): array
    {
        $out = [];
        $add = function (string $sql, string $why) use (&$out): void {
            try {
                foreach (DB::column($sql) as $id) {
                    $id = (int)$id;
                    if ($id > 0 && ($out[$id] ?? '') !== 'txn') {
                        $out[$id] = $why;
                    }
                }
            } catch (Throwable $e) {
                // a table an older database does not have
            }
        };
        $add('SELECT item_id FROM transaction_lines WHERE item_id IS NOT NULL GROUP BY item_id', 'txn');
        $add('SELECT group_item_id FROM transaction_lines WHERE group_item_id IS NOT NULL GROUP BY group_item_id', 'txn');
        $add('SELECT item_id FROM inventory_movements GROUP BY item_id', 'txn');
        $add('SELECT item_id FROM journal_lines WHERE item_id IS NOT NULL GROUP BY item_id', 'txn');
        $add('SELECT group_item_id FROM item_group_sales GROUP BY group_item_id', 'txn');
        $add('SELECT component_item_id FROM item_components GROUP BY component_item_id', 'used');
        $add('SELECT item_id FROM process_formula_lines GROUP BY item_id', 'used');
        foreach (array_keys(self::memorized()) as $id) {
            $out[$id] ??= 'used';
        }
        return $out;
    }

    /** The items on memorized transactions: item id => [names of the memorized transactions] */
    private static function memorized(): array
    {
        static $map = null;
        if ($map !== null) {
            return $map;
        }
        $map = [];
        try {
            $rows = DB::all('SELECT name, payload FROM memorized_txns');
        } catch (Throwable $e) {
            return $map;
        }
        foreach ($rows as $r) {
            $pl = json_decode((string)$r['payload'], true);
            foreach ((array)($pl['lines'] ?? []) as $l) {
                foreach (['item_id', 'group_item_id'] as $k) {
                    $id = (int)($l[$k] ?? 0);
                    if ($id > 0 && !in_array($r['name'], $map[$id] ?? [], true)) {
                        $map[$id][] = (string)$r['name'];
                    }
                }
            }
        }
        return $map;
    }

    /**
     * Deletes an item that was never used (checked again here, inside the database transaction). Its price level
     * prices, stock rows and its own components go with it, then its FB POS picture. Returns the item deleted.
     */
    public static function delete(int $itemId, string $pageKey): array
    {
        $item = DB::row('SELECT * FROM items WHERE id = :id', ['id' => $itemId]);
        if (!$item) {
            fail('That item is no longer on the list.');
        }
        DB::tx(function () use ($item, $itemId, $pageKey) {
            if ($why = self::refusal($itemId)) {
                fail($item['code'] . ' cannot be deleted. ' . $why);
            }
            $comps = DB::all('SELECT i.code, ic.qty FROM item_components ic JOIN items i ON i.id = ic.component_item_id WHERE ic.parent_item_id = :p', ['p' => $itemId]);
            $levels = DB::all('SELECT pl.name, pli.custom_price FROM price_level_items pli JOIN price_levels pl ON pl.id = pli.price_level_id WHERE pli.item_id = :i', ['i' => $itemId]);
            DB::run('DELETE FROM price_level_items WHERE item_id = :i', ['i' => $itemId]);
            DB::run('DELETE FROM item_site_stock WHERE item_id = :i', ['i' => $itemId]);
            DB::run('DELETE FROM item_components WHERE parent_item_id = :i', ['i' => $itemId]);
            DB::run('DELETE FROM items WHERE id = :i', ['i' => $itemId]);
            $snap = $item + ['components' => array_map(fn($c) => $c['code'] . ' x ' . (float)$c['qty'], $comps),
                'price_levels' => array_map(fn($l) => $l['name'] . ' ' . (float)$l['custom_price'], $levels)];
            Audit::log('delete', 'inv', 'item', $itemId, $item['code'] . ' ' . $item['name'], ['snapshot' => $snap, 'page_key' => $pageKey,
                'reason' => trim((string)p('reason')) ?: 'Never used on a transaction']);
        });
        if (FbPos::ready()) {
            FbPos::removeImage($itemId);
        }
        return $item;
    }
}
