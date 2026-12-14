<?php
declare(strict_types=1);

namespace App\Ai;

use App\Core\Auth;

/**
 * The last check on everything the agent hands to the model or the screen: for a role that does not see money (mill,
 * store), rupee fields and card lines showing rupees are removed, whichever tool or screen they came from. Individual
 * datasets already leave money out for these roles; this catches anything that slips through (a total, a card line).
 */
final class MoneyGuard
{
    /** Keys that hold rupee amounts anywhere in agent results and cards. */
    private const KEYS = ['value', 'amount', 'balance', 'rate', 'rate_per_kg', 'rate_input', 'avg_rate', 'bill_amount', 'billed', 'paid',
        'payable', 'tds', 'freight', 'freight_amount', 'cost', 'price', 'total_inr', 'amount_inr', 'balance_inr', 'charge_inr',
        'debit_notes', 'freight_recovered', 'cash_cutting', 'net_payable', 'to_pay', 'net_receivable', 'ledger_balance', 'position_summary',
        'total_invoiced', 'total_paid', 'total_tds', 'total_debit_notes', 'total_cash_discount', 'agreed_disputes_pending',
        'agreed_disputes', 'open_load_claims', 'invoiced', 'supplier_disputes', 'bank_allocations_pending', 'adjustments',
        'profit_credit_inr', 'remaining_credit_inr', 'adjusted_rate_per_kg', 'resale_rate', 'settled_amount_inr', 'pending_inr',
        'suggested_deduction_per_kg', 'deduction_per_kg', 'recommended_amount', 'approved_batta_cuts_inr', 'bill_tax_amount'];

    public static function strip(mixed $data): mixed
    {
        if (Auth::seesMoney() || !is_array($data)) return $data;
        return self::clean($data);
    }

    private static function clean(array $a): array
    {
        $list = array_is_list($a);
        foreach ($a as $k => $v) {
            if (is_string($k) && in_array($k, self::KEYS, true)) { unset($a[$k]); continue; }
            // A card line [label, value] that shows rupees.
            if (is_array($v) && array_is_list($v) && count($v) === 2 && is_string($v[1] ?? null) && str_contains($v[1], '₹')) { unset($a[$k]); continue; }
            if (is_string($v) && $k === 'text') continue;
            if (is_array($v)) $a[$k] = self::clean($v);
        }
        return $list ? array_values($a) : $a;
    }
}
