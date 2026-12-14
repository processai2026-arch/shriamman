<?php
declare(strict_types=1);

namespace App\Domain;

use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpError;

final class PurchaseVerification
{
    public static function read(int $id): array
    {
        if (!Auth::seesMoney()) throw new HttpError('Ask the owner or accounts staff for purchase verification.', 403);
        $po = Purchase::get($id);
        $checklist = PurchaseChecklist::read(onlyDeal: $id);
        $loads = DB::all("SELECT id, load_no, vehicle_no, status, origin_net_kg, theni_net_kg, shortage_kg, bill_no,
            bill_amount, evidence_started_at, quality_checked_at FROM loads WHERE po_id = ? AND status <> 'rejected'
            ORDER BY load_no, id", [$id]);
        $readings = array_column(DB::all("SELECT d.id,
            CASE WHEN e.reviewed_document_id = e.document_id AND e.reviewed_fields IS NOT NULL THEN e.reviewed_fields ELSE d.fields END AS fields
            FROM loads l JOIN load_evidence e ON e.load_id = l.id JOIN documents d ON d.id = e.document_id
            WHERE l.po_id = ? AND e.status = 'verified'", [$id]), 'fields', 'id');
        foreach ($loads as &$load) {
            $evidence = LoadEvidence::summary($load);
            $load['evidence'] = $evidence ? array_map(fn($doc) => [
                'label' => $doc['label'], 'status' => $doc['status'], 'issues' => $doc['issues'],
                'kg' => self::documentWeight(isset($readings[$doc['document_id']])
                    ? json_decode($readings[$doc['document_id']], true) : null),
            ], $evidence['items']) : [];
        }
        unset($load);
        $claims = DB::all("SELECT e.id, e.load_id, e.kind, e.status, e.detail, e.amount, v.id AS voucher_id,
            COALESCE((SELECT NULLIF(h.before->>'amount','')::numeric FROM exception_events h
                WHERE h.exception_id = e.id AND h.before->>'amount' IS NOT NULL
                  AND h.before->>'status' IN ('open','deferred') ORDER BY h.id LIMIT 1), e.amount) AS proposed,
            (SELECT sum(a.amount) FROM voucher_entries a WHERE a.voucher_id = v.id AND a.ledger_id = ?) AS booked
            FROM exceptions e LEFT JOIN loads l ON l.id = e.load_id
            LEFT JOIN vouchers v ON v.id = e.voucher_id AND v.status = 'active'
            WHERE COALESCE(e.po_id, l.po_id) = ? AND e.status <> 'cleared'
              AND e.kind IN ('weight_shortage','rate_difference','quality','other') ORDER BY e.load_id, e.id",
            [$po['party_ledger_id'], $id]);
        $summary = $checklist['deals'][0] ?? Settlement::bookValues($po);
        $petty = PurchaseBankPosting::pettyExpenses($id);
        return [
            'verification' => $summary['verification'] ?? ($po['status'] === 'cancelled' ? 'cancelled' : 'unverified'),
            'loads' => $loads, 'claims' => $claims, 'tasks' => $checklist['tasks'],
            'clearance' => array_intersect_key($summary, array_flip(['billed', 'tds', 'paid', 'freight_recovered',
                'freight_pending', 'debit_notes', 'cash_discount', 'balance_payable'])),
            'petty_expenses' => $petty, 'petty_expense_total' => round(array_sum(array_column($petty, 'amount')), 2),
            'settlement' => Settlement::get($id),
        ] + (isset($po['adjustments']) ? ['adjustments' => $po['adjustments']] : []);
    }

    private static function documentWeight(?array $fields): ?float
    {
        if (!$fields) return null;
        if (isset($fields['kg']) || isset($fields['net'])) return (float)($fields['kg'] ?? $fields['net']);
        if (isset($fields['weight_ton'])) return (float)$fields['weight_ton'] * 1000;
        if (isset($fields['reported_weight'])) return LoadEvidence::freightWeightKg($fields);
        $kg = Loads::proformaKg($fields);
        return $kg > 0 ? $kg : null;
    }
}
