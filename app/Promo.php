<?php
declare(strict_types=1);

/**
 * FB POS promos (v53): "buy 25 of an item, get 1 free".
 *
 * A promo is set up on Point of Sale > Setup > Promos: how many the customer buys (buy_qty), how many are given free
 * for each of those (free_qty), which items it counts (one item, every item of a category, or every item), the item
 * given free (the same item, or another one), and optionally the dates it runs. Each item on the order is counted on
 * its own: 50 of an item with "buy 25, get 1" gives 2 free; 24 gives none.
 *
 * On the FB POS the free items are added to the order by themselves, at a price of zero, and printed on the receipt
 * with the note "Promo Free Item". The lines keep the promo they came from (transaction_lines.promo_id): the free
 * items leave the stock and their cost goes to cost of sales as for any sale, with no income. The sale works the free
 * lines out again when it is saved (what the screen showed is not trusted).
 */
final class Promo
{
    public const SCOPES = ['item' => 'One item', 'category' => 'Every item of a category', 'all' => 'Every item on the FB POS'];
    public const NOTE = 'Promo Free Item';

    public static function ready(): bool
    {
        static $ok = null;
        if ($ok === null) {
            try {
                DB::value('SELECT COUNT(*) FROM pos_promos WHERE 1 = 0');
                DB::value('SELECT COUNT(promo_id) FROM transaction_lines WHERE 1 = 0');
                $ok = true;
            } catch (Throwable $e) {
                $ok = false;
            }
        }
        return $ok;
    }

    /** The promos that run on a date (today by default), first in their order */
    public static function active(?string $date = null): array
    {
        if (!self::ready()) {
            return [];
        }
        $d = $date ?: today();
        return DB::all('SELECT * FROM pos_promos WHERE is_active = 1 AND (date_from IS NULL OR date_from <= :d1) AND (date_to IS NULL OR date_to >= :d2)
                        ORDER BY sort_order, id', ['d1' => $d, 'd2' => $d]);
    }

    /** Does a promo count this item? */
    public static function covers(array $promo, array $item): bool
    {
        return match ($promo['applies_to']) {
            'item' => (int)$promo['item_id'] === (int)$item['id'],
            'category' => $promo['category_id'] && (int)$promo['category_id'] === (int)($item['category_id'] ?? 0),
            'all' => true,
            default => false,
        };
    }

    /** The promos for the FB POS screen, which shows the free items as the order is taken */
    public static function forJs(?string $date = null): array
    {
        return array_map(fn($p) => [
            'id' => (int)$p['id'], 'name' => $p['name'], 'buy' => (float)$p['buy_qty'], 'free' => (float)$p['free_qty'],
            'to' => $p['applies_to'], 'item' => (int)$p['item_id'], 'cat' => (int)$p['category_id'], 'gift' => (int)$p['free_item_id'],
        ], self::active($date));
    }

    /** The items a promo may give free (so the screen can show them even when they are not on the menu) */
    public static function giftIds(?string $date = null): array
    {
        return array_values(array_unique(array_filter(array_map(fn($p) => (int)$p['free_item_id'], self::active($date)))));
    }

    /**
     * The free lines a set of order lines earns: rows in the register's cart-row form (item_id, qty, rate 0 ...), one
     * per promo and item given. $rows: the cart rows (item_id, qty, uom_id); quantities are counted in base units.
     */
    public static function freeRows(array $rows, ?string $date = null): array
    {
        $promos = self::active($date);
        if (!$promos) {
            return [];
        }
        $qty = [];
        foreach ($rows as $r) {
            if (!empty($r['promo_id']) || empty($r['item_id'])) {
                continue;
            }
            $f = !empty($r['uom_id']) ? Uom::factor((int)$r['uom_id']) : 1.0;
            $qty[(int)$r['item_id']] = ($qty[(int)$r['item_id']] ?? 0) + to_num($r['qty'] ?? 0) * $f;
        }
        $out = [];
        foreach ($qty as $itemId => $q) {
            $item = item_cache($itemId);
            if (!$item || $q <= 0) {
                continue;
            }
            foreach ($promos as $p) {
                if (!self::covers($p, $item)) {
                    continue;
                }
                // the first promo that counts the item is the one that applies to it
                $times = (float)$p['buy_qty'] > 0 ? floor($q / (float)$p['buy_qty'] + 0.0000001) : 0;
                if ($times >= 1) {
                    $gift = (int)$p['free_item_id'] ?: $itemId;
                    $key = $p['id'] . ':' . $gift;
                    $out[$key] ??= ['promo_id' => (int)$p['id'], 'item_id' => $gift, 'qty' => 0.0];
                    $out[$key]['qty'] = round($out[$key]['qty'] + $times * (float)$p['free_qty'], 4);
                }
                break;
            }
        }
        $rowsOut = [];
        foreach ($out as $o) {
            $g = item_cache($o['item_id']);
            if (!$g || !(int)$g['is_active']) {
                continue;
            }
            $rowsOut[] = ['item_id' => $o['item_id'], 'qty' => $o['qty'], 'rate' => '0', 'uom_id' => null,
                'discount_kind' => 'pct', 'discount_val' => 0, 'promo_id' => $o['promo_id'],
                'tax_code_id' => $g['item_type'] === 'group' ? ItemGroups::taxCode($g) : $g['tax_code_id'], 'description' => $g['name'], 'lot' => ''];
        }
        return $rowsOut;
    }

    /** How many lines a promo gave (a promo that was used is made inactive rather than deleted) */
    public static function used(int $id): int
    {
        return self::ready() ? (int)DB::value('SELECT COUNT(*) FROM transaction_lines WHERE promo_id = :p', ['p' => $id]) : 0;
    }

    /** "Buy 25, get 1 free" */
    public static function rule(array $p): string
    {
        return 'Buy ' . qty($p['buy_qty']) . ', get ' . qty($p['free_qty']) . ' free';
    }
}
