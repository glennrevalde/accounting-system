<?php
declare(strict_types=1);

/**
 * v49: the line titles of the financial statements, renamed by the company (Financial > Financial Statement Line
 * Titles). "Income" can read "Revenues", "NET INCOME" can read "NET SURPLUS (DEFICIT)", "Total Expenses" can read
 * "Total Operating Expenses" ... The titles are kept in one setting (fs_line_titles, a JSON object of line => title)
 * and every statement that prints the line uses them, so the Income Statement, the Income Statement by Class, the
 * comparative statements and the budget reports all read the same.
 *
 * A line with no title of its own prints its standard title (or, on the reports that word it their own way, such
 * as "Total income" on Income Statement vs Budget, that report's wording). The account lines are the accounts'
 * names: they are renamed on the Chart of Accounts.
 */
final class FsTitles
{
    public const SETTING = 'fs_line_titles';
    public const MAX = 120;

    /**
     * statement => [name, the reports that print it, [line key => [standard title, what the line is]]]
     * The order is the order the lines print in.
     */
    public const GROUPS = [
        'is' => ['Income Statement',
            'Income Statement, Income Statement by Class, the Comparative Income Statements (by Month, Quarter, Year and Custom Range) and Income Statement vs Budget', [
            'is_income'               => ['Income', 'Section heading'],
            'is_income_total'         => ['Total Income', 'Section total'],
            'is_cogs'                 => ['Cost of Goods Sold', 'Section heading'],
            'is_cogs_total'           => ['Total Cost of Goods Sold', 'Section total'],
            'is_gross'                => ['GROSS PROFIT', 'Result line'],
            'is_expenses'             => ['Expenses', 'Section heading'],
            'is_expenses_total'       => ['Total Expenses', 'Section total'],
            'is_operating'            => ['NET OPERATING INCOME', 'Result line'],
            'is_other_income'         => ['Other Income', 'Section heading'],
            'is_other_income_total'   => ['Total Other Income', 'Section total'],
            'is_other_expenses'       => ['Other Expenses', 'Section heading'],
            'is_other_expenses_total' => ['Total Other Expenses', 'Section total'],
            'is_net'                  => ['NET INCOME', 'Result line'],
        ]],
        'bs' => ['Balance Sheet',
            'Balance Sheet, Balance Sheet by Class, the Comparative Balance Sheets (by Month, Quarter, Year and Custom Date), Balance Sheet by Date Range and Balance Sheet vs Budget', [
            'bs_assets'                     => ['ASSETS', 'Section heading'],
            'bs_current_assets'             => ['Current Assets', 'Group heading'],
            'bs_current_assets_total'       => ['Total Current Assets', 'Group total'],
            'bs_fixed_assets'               => ['Fixed Assets', 'Group heading'],
            'bs_fixed_assets_total'         => ['Total Fixed Assets', 'Group total'],
            'bs_other_assets'               => ['Other Assets', 'Group heading'],
            'bs_other_assets_total'         => ['Total Other Assets', 'Group total'],
            'bs_assets_total'               => ['TOTAL ASSETS', 'Section total'],
            'bs_liabilities'                => ['LIABILITIES', 'Section heading'],
            'bs_current_liabilities'        => ['Current Liabilities', 'Group heading'],
            'bs_current_liabilities_total'  => ['Total Current Liabilities', 'Group total'],
            'bs_lt_liabilities'             => ['Long-term Liabilities', 'Group heading'],
            'bs_lt_liabilities_total'       => ['Total Long-term Liabilities', 'Group total'],
            'bs_liabilities_total'          => ['TOTAL LIABILITIES', 'Section total'],
            'bs_equity'                     => ['EQUITY', 'Section heading'],
            'bs_equity_group'               => ['Equity', 'Group heading'],
            'bs_ytd_income'                 => ['Net Income (fiscal year to date)', 'Line'],
            'bs_equity_group_total'         => ['Total Equity', 'Group total'],
            'bs_equity_total'               => ['TOTAL EQUITY', 'Section total'],
            'bs_le_total'                   => ['TOTAL LIABILITIES AND EQUITY', 'Result line'],
            'bs_period_income'              => ['Net income of the period', 'Line (Balance Sheet by Date Range)'],
        ]],
        'cf' => ['Statement of Cash Flows',
            'Statement of Cash Flows and Statement of Cash Flows by Class', [
            'cf_operating'       => ['OPERATING ACTIVITIES', 'Section heading'],
            'cf_net_income'      => ['Net Income', 'Line'],
            'cf_depreciation'    => ['(depreciation)', 'Words after a depreciation account'],
            'cf_operating_total' => ['Net cash provided by operating activities', 'Section total'],
            'cf_investing'       => ['INVESTING ACTIVITIES', 'Section heading'],
            'cf_investing_total' => ['Net cash provided by investing activities', 'Section total'],
            'cf_financing'       => ['FINANCING ACTIVITIES', 'Section heading'],
            'cf_financing_total' => ['Net cash provided by financing activities', 'Section total'],
            'cf_net'             => ['NET CASH INCREASE (DECREASE) FOR THE PERIOD', 'Result line'],
            'cf_begin'           => ['Cash at beginning of period', 'Line'],
            'cf_end'             => ['CASH AT END OF PERIOD', 'Result line'],
        ]],
    ];

    /** The page the titles are set on */
    public const PAGE = 'coa.fs_titles';

    private static ?array $custom = null;

    /** Every line: key => [standard title, what the line is, statement] */
    public static function lines(): array
    {
        $out = [];
        foreach (self::GROUPS as $g => [, , $lines]) {
            foreach ($lines as $k => [$std, $what]) {
                $out[$k] = [$std, $what, $g];
            }
        }
        return $out;
    }

    /** The titles the company has set: key => title (only the lines that were renamed) */
    public static function custom(): array
    {
        if (self::$custom === null) {
            $raw = json_decode(Settings::get(self::SETTING, ''), true);
            $lines = self::lines();
            self::$custom = [];
            foreach (is_array($raw) ? $raw : [] as $k => $v) {
                $v = self::clean($v);
                if (isset($lines[$k]) && $v !== '' && $v !== $lines[$k][0]) {
                    self::$custom[$k] = $v;
                }
            }
        }
        return self::$custom;
    }

    public static function flush(): void
    {
        self::$custom = null;
    }

    /** Has the company given this line a title of its own? */
    public static function renamed(string $key): bool
    {
        return isset(self::custom()[$key]);
    }

    /**
     * The title a line prints: the company's own, else $fallback (a report's own wording of the line), else the
     * standard title.
     */
    public static function t(string $key, ?string $fallback = null): string
    {
        return self::custom()[$key] ?? $fallback ?? (self::lines()[$key][0] ?? $key);
    }

    /** The standard title of a line */
    public static function standard(string $key): string
    {
        return self::lines()[$key][0] ?? $key;
    }

    /** A title as it is kept: one line, no tags, at most MAX characters */
    public static function clean($v): string
    {
        if (!is_string($v)) {
            return '';
        }
        $v = trim(preg_replace('/\s+/u', ' ', strip_tags($v)) ?? '');
        return mb_substr($v, 0, self::MAX);
    }

    /**
     * Keeps the titles typed: key => title. An empty title, or one equal to the standard title, goes back to the
     * standard. Returns [line key => [old title, new title]] of what changed.
     */
    public static function save(array $typed): array
    {
        $lines = self::lines();
        $old = self::custom();
        $new = [];
        foreach ($lines as $k => [$std]) {
            $v = self::clean($typed[$k] ?? '');
            if ($v !== '' && $v !== $std) {
                $new[$k] = $v;
            }
        }
        $changes = [];
        foreach ($lines as $k => [$std]) {
            $a = $old[$k] ?? $std;
            $b = $new[$k] ?? $std;
            if ($a !== $b) {
                $changes[$k] = [$a, $b];
            }
        }
        Settings::set(self::SETTING, $new ? json_encode($new, JSON_UNESCAPED_UNICODE) : '');
        self::flush();
        return $changes;
    }

    /** The statement a report prints, for its "Line titles" button: is, bs or cf */
    public static function link(string $group): ?string
    {
        return Access::page(self::PAGE) ? url(self::PAGE, ['tab' => $group]) : null;
    }
}
