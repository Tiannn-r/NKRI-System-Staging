<?php



namespace App\Http\Controllers;



use Illuminate\Http\Request;

use Illuminate\Support\Facades\DB;

use App\Models\Assembly;

use App\Models\AssemblyTest;



class ReportController extends Controller

{

    /**

     * 1. Laporan Work Order Traveler (WO Traveler)

     * Endpoint: /api/laporan

     */

    public function traveler(Request $request)
    {
        $startDate = $request->query('start_date');
        $endDate = $request->query('end_date');
        $operator = $request->query('operator');
        $statusParam = $request->query('status');
        $trayCode = $request->query('tray_code');
        $q = trim($request->query('q', ''));
        $sortBy = strtolower($request->query('sort_by', 'date'));
        $order = strtolower($request->query('order', 'desc')) === 'asc' ? 'ASC' : 'DESC';

        // Preload map users sekali saja untuk hilangkan 5x LEFT JOIN users dengan OR
        $allUsers = DB::table('users')->get(['username', 'full_name']);
        $userNameMap = [];
        $matchedUserKeys = [];
        $opLowerFilter = $operator ? strtolower($operator) : '';
        foreach ($allUsers as $u) {
            if ($u->username) $userNameMap[strtolower(trim($u->username))] = $u->full_name;
            if ($u->full_name) $userNameMap[strtolower(trim($u->full_name))] = $u->full_name;
            if ($opLowerFilter && $u->full_name && str_contains(strtolower($u->full_name), $opLowerFilter)) {
                if ($u->username) $matchedUserKeys[] = $u->username;
                $matchedUserKeys[] = $u->full_name;
            }
        }
        $matchedUserKeys = array_values(array_unique($matchedUserKeys));

        $query = DB::table('assemblies as a')
            ->join('trays as t', 'a.tray_id', '=', 't.id')
            ->leftJoin('assembly_wo_history as h', function ($join) {
                $join->on('h.tray_id', '=', 'a.tray_id')
                     ->on('h.set_number', '=', 'a.set_number');
            })
            ->select([
                'a.id',
                'a.tray_id',
                'a.set_number',
                DB::raw("COALESCE(a.part15_sn, h.part15_sn) as part15_sn"),
                DB::raw("COALESCE(a.part12_sn, h.part12_sn) as part12_sn"),
                DB::raw("COALESCE(a.part1_sn, h.part1_sn) as part1_sn"),
                'a.original_assembly_status',
                DB::raw("COALESCE(a.original_assembly_status, CASE WHEN a.status = 'Dirakit Ulang' THEN 'Good' ELSE a.status END, h.status, 'Good') as status"),
                DB::raw("COALESCE(a.original_assembly_status, CASE WHEN a.status = 'Dirakit Ulang' THEN 'Good' ELSE a.status END, h.status, 'Good') as assembly_status"),
                DB::raw("COALESCE(a.reason, h.reason) as reason"),
                DB::raw("COALESCE(a.defective_parts, h.defective_parts) as defective_parts"),
                'a.verified_status',
                'a.is_declined',
                'a.is_reregistered',
                'a.declined_reason',
                DB::raw("COALESCE(a.started_at, h.started_at) as started_at"),
                DB::raw("COALESCE(a.finished_at, h.finished_at) as finished_at"),
                DB::raw("COALESCE(a.pic_assembly, h.pic_assembly) as pic_assembly"),
                't.tray_code',
                't.pic_warehouse',
                't.assigned_operator',
                't.source_document_mo',
                DB::raw("COALESCE(t.product_type, 'Nanggala P9') as product_type"),
                DB::raw("COALESCE(t.verified_by_gudang, FALSE) as verified_by_gudang"),
                't.verified_at',
                't.verified_by_user',
                't.created_at as created_at',
                't.created_at as tray_created_at',
                't.status as tray_status',
                't.session_status',
                't.return_verified',
                't.return_verified_at',
                't.return_reason',
                'a.assy_doc_number',
                'a.assy_test_status',
                'a.assy_tested_at',
                'a.assy_tester_username',
                'a.qc_doc_number',
                'a.qc_status',
                'a.qc_failure_reasons',
                'a.qc_notes',
                'a.rework_reason',
                'a.lifecycle_path',
                'a.assy_status_history',
                'a.qc_status_history',
                DB::raw("'[]' as assy_test_checklist"),
                DB::raw("'[]' as test_checklist"),
                'a.assy_failure_reasons',
            ]);

        // Filter Rentang Tanggal
        if ($startDate) {
            $query->whereDate(DB::raw("COALESCE(a.finished_at, h.finished_at, a.started_at, h.started_at, t.created_at)"), '>=', $startDate);
        }
        if ($endDate) {
            $query->whereDate(DB::raw("COALESCE(a.finished_at, h.finished_at, a.started_at, h.started_at, t.created_at)"), '<=', $endDate);
        }

        // Filter Operator (SARGable via pre-resolved user keys)
        if ($operator) {
            $query->where(function ($w) use ($operator, $matchedUserKeys) {
                $like = "%{$operator}%";
                $w->where('a.pic_assembly', 'LIKE', $like)
                  ->orWhere('t.pic_warehouse', 'LIKE', $like)
                  ->orWhere('t.assigned_operator', 'LIKE', $like);
                if (!empty($matchedUserKeys)) {
                    $w->orWhereIn('a.pic_assembly', $matchedUserKeys)
                      ->orWhereIn('t.pic_warehouse', $matchedUserKeys)
                      ->orWhereIn('t.assigned_operator', $matchedUserKeys);
                }
            });
        }

        // Filter Status
        if ($statusParam && !in_array($statusParam, ['Semua Status', 'ALL'])) {
            $stUpper = strtoupper($statusParam);
            if ($stUpper === 'SELESAI') {
                $query->where(function ($w) {
                    $w->whereNotNull('a.finished_at')
                      ->orWhereRaw("UPPER(COALESCE(a.status, '')) = 'GOOD'")
                      ->orWhere('t.session_status', 'COMPLETED_SHIFT')
                      ->orWhere('t.status', 'returned')
                      ->orWhere('t.return_verified', 1);
                });
            } elseif ($stUpper === 'TERSUPPLY') {
                $query->where(function ($w) {
                    $w->whereNull('a.finished_at')
                      ->where('t.session_status', '!=', 'COMPLETED_SHIFT')
                      ->where('t.status', '!=', 'returned')
                      ->where(function ($subW) {
                          $subW->whereNull('t.return_verified')->orWhere('t.return_verified', 0);
                      });
                });
            } else {
                $query->whereRaw("UPPER(COALESCE(a.status, h.status, 'Good')) = UPPER(?)", [$statusParam]);
            }
        }

        // Filter Tray Code (fleksibel menerima WH/WO/..., WH/ASSY/..., atau suffix sequence)
        if ($trayCode) {
            $cleanCode = trim($trayCode);
            $cleanSuffix = preg_replace('/^(WH\/WO\/|WH\/ASSY\/|ASSY\/QC\/|WH\/QC\/|WH\/GR\/)/i', '', $cleanCode);
            $query->where(function ($w) use ($cleanCode, $cleanSuffix) {
                $w->where('t.tray_code', 'LIKE', "%{$cleanCode}%")
                  ->orWhere('t.tray_code', 'LIKE', "%{$cleanSuffix}%")
                  ->orWhere('a.assy_doc_number', 'LIKE', "%{$cleanCode}%")
                  ->orWhere('t.source_document_mo', 'LIKE', "%{$cleanCode}%");
            });
        }

        // Pencarian Umum (q)
        if ($q) {
            $query->where(function ($w) use ($q) {
                $like = "%{$q}%";
                $w->where('a.part15_sn', 'LIKE', $like)
                  ->orWhere('a.part1_sn', 'LIKE', $like)
                  ->orWhere('a.part12_sn', 'LIKE', $like)
                  ->orWhere('t.tray_code', 'LIKE', $like)
                  ->orWhere('t.source_document_mo', 'LIKE', $like)
                  ->orWhere('a.reason', 'LIKE', $like);
            });
        }

        // Sorting
        switch ($sortBy) {
            case 'sn15':
                $query->orderBy(DB::raw("COALESCE(a.part15_sn, h.part15_sn)"), $order)->orderBy('a.id', $order);
                break;
            case 'sn1':
                $query->orderBy(DB::raw("COALESCE(a.part1_sn, h.part1_sn)"), $order)->orderBy('a.id', $order);
                break;
            case 'sn12':
                $query->orderBy(DB::raw("COALESCE(a.part12_sn, h.part12_sn)"), $order)->orderBy('a.id', $order);
                break;
            case 'doc':
                $query->orderBy('t.tray_code', $order)->orderBy('a.id', $order);
                break;
            case 'mo':
                $query->orderBy('t.source_document_mo', $order)->orderBy('a.id', $order);
                break;
            case 'operator':
                $query->orderBy(DB::raw("COALESCE(t.pic_warehouse, t.assigned_operator, a.pic_assembly)"), $order)->orderBy('a.id', $order);
                break;
            case 'status':
                $query->orderBy(DB::raw("COALESCE(a.status, h.status, 'Good')"), $order)->orderBy('a.id', $order);
                break;
            default:
                $query->orderBy(DB::raw("COALESCE(a.finished_at, h.finished_at, a.started_at, h.started_at, t.created_at)"), $order)
                      ->orderBy('t.tray_code', $order)
                      ->orderBy('a.set_number', $order)
                      ->orderBy('a.id', $order);
                break;
        }

        $assembledRows = $query->get();

        // Map nama user di PHP untuk baris rakitan
        foreach ($assembledRows as $ar) {
            if ($ar->pic_assembly !== null) {
                $ar->pic_assembly = $userNameMap[strtolower(trim((string) $ar->pic_assembly))] ?? $ar->pic_assembly;
            }
            if ($ar->pic_warehouse !== null) {
                $ar->pic_warehouse = $userNameMap[strtolower(trim((string) $ar->pic_warehouse))] ?? $ar->pic_warehouse;
            }
            if ($ar->assigned_operator !== null) {
                $ar->assigned_operator = $userNameMap[strtolower(trim((string) $ar->assigned_operator))] ?? $ar->assigned_operator;
            }
        }

        // 2. Dapatkan tray yang relevan (push filter tanggal & kode tray ke SQL)
        $trayQuery = DB::table('trays as t')
            ->select([
                't.id',
                't.tray_code',
                't.pic_warehouse',
                't.assigned_operator',
                't.source_document_mo',
                DB::raw("COALESCE(t.product_type, 'Nanggala P9') as product_type"),
                DB::raw("COALESCE(t.verified_by_gudang, FALSE) as verified_by_gudang"),
                't.verified_at',
                't.verified_by_user',
                't.created_at as created_at',
                't.created_at as tray_created_at',
                't.session_status',
                't.status',
                't.return_verified',
                't.return_verified_at',
                't.return_reason',
            ]);
        if ($startDate) {
            $trayQuery->where('t.created_at', '>=', $startDate . ' 00:00:00');
        }
        if ($endDate) {
            $trayQuery->where('t.created_at', '<=', $endDate . ' 23:59:59');
        }
        if ($trayCode) {
            $cleanCode = trim($trayCode);
            $cleanSuffix = preg_replace('/^(WH\/WO\/|WH\/ASSY\/|ASSY\/QC\/|WH\/QC\/|WH\/GR\/)/i', '', $cleanCode);
            $trayQuery->where(function ($w) use ($cleanCode, $cleanSuffix) {
                $w->where('t.tray_code', 'LIKE', "%{$cleanCode}%")
                  ->orWhere('t.tray_code', 'LIKE', "%{$cleanSuffix}%")
                  ->orWhere('t.source_document_mo', 'LIKE', "%{$cleanCode}%");
            });
        }
        $allTrays = $trayQuery->get();

        foreach ($allTrays as $tr) {
            if ($tr->pic_warehouse !== null) {
                $tr->pic_warehouse = $userNameMap[strtolower(trim((string) $tr->pic_warehouse))] ?? $tr->pic_warehouse;
            }
            if ($tr->assigned_operator !== null) {
                $tr->assigned_operator = $userNameMap[strtolower(trim((string) $tr->assigned_operator))] ?? $tr->assigned_operator;
            }
        }

        $assembledSetsPerTray = [];
        foreach ($assembledRows as $ar) {
            $assembledSetsPerTray[$ar->tray_id][(int) $ar->set_number] = true;
        }

        // Ambil parts HANYA untuk tray_id yang muncul di assembledRows / allTrays, indeks O(1) per tray & part_type
        $neededTrayIds = array_values(array_unique(array_merge(
            $assembledRows->pluck('tray_id')->all(),
            $allTrays->pluck('id')->all()
        )));
        $partsMap = [];
        if (!empty($neededTrayIds)) {
            $rawParts = DB::table('parts')
                ->whereIn('tray_id', $neededTrayIds)
                ->orderBy('id', 'asc')
                ->get(['tray_id', 'part_type', 'sn']);
            foreach ($rawParts as $rp) {
                $partsMap[$rp->tray_id][(string) $rp->part_type][] = $rp->sn;
            }
        }

        // Pastikan baris rakitan yang nomor serinya belum diisi menggunakan nomor seri yang dialokasikan dari tray
        foreach ($assembledRows as $ar) {
            if (isset($partsMap[$ar->tray_id])) {
                $tParts = $partsMap[$ar->tray_id];
                $idx = ((int)$ar->set_number) - 1;
                if (empty($ar->part15_sn) || $ar->part15_sn === '-') {
                    $ar->part15_sn = $tParts['15'][$idx] ?? '-';
                }
                if (empty($ar->part1_sn) || $ar->part1_sn === '-') {
                    $ar->part1_sn = $tParts['1'][$idx] ?? '-';
                }
                if (empty($ar->part12_sn) || $ar->part12_sn === '-') {
                    $ar->part12_sn = $tParts['12'][$idx] ?? '-';
                }
            }
        }

        $syntheticRows = [];

        foreach ($allTrays as $tr) {
            if (!isset($partsMap[$tr->id])) continue;
            $tParts = $partsMap[$tr->id];
            $p15List = $tParts['15'] ?? [];
            $p1List = $tParts['1'] ?? [];
            $p12List = $tParts['12'] ?? [];
            $totalSets = max(count($p15List), count($p1List), count($p12List));
            $existingSets = $assembledSetsPerTray[$tr->id] ?? [];
            $isTrayReturned = ($tr->status === 'returned' || $tr->session_status === 'COMPLETED_SHIFT' || !empty($tr->return_verified));

            for ($i = 0; $i < $totalSets; $i++) {
                $setNum = $i + 1;
                if (isset($existingSets[$setNum])) continue;

                $p15Val = $p15List[$i] ?? null;
                $p1Val = $p1List[$i] ?? null;
                $p12Val = $p12List[$i] ?? null;

                // Terapkan filter tanggal jika ada
                if ($startDate && substr($tr->created_at, 0, 10) < $startDate) continue;
                if ($endDate && substr($tr->created_at, 0, 10) > $endDate) continue;

                // Terapkan filter operator jika ada
                if ($operator) {
                    $opLower = strtolower($operator);
                    $whMatch = str_contains(strtolower($tr->pic_warehouse ?? ''), $opLower);
                    $asMatch = str_contains(strtolower($tr->assigned_operator ?? ''), $opLower);
                    if (!$whMatch && !$asMatch) continue;
                }

                // Terapkan filter status
                if ($statusParam && !in_array($statusParam, ['Semua Status', 'ALL'])) {
                    $stUpper = strtoupper($statusParam);
                    if ($stUpper === 'GOOD' || $stUpper === 'SELESAI') {
                        if (!$isTrayReturned) continue;
                    } elseif ($stUpper === 'TERSUPPLY' || $stUpper === 'AKTIF' || $stUpper === 'ACTIVE') {
                        if ($isTrayReturned) continue;
                    }
                }

                // Terapkan filter tray code
                if ($trayCode) {
                    $cleanCode = strtolower(trim($trayCode));
                    $cleanSuffix = strtolower(preg_replace('/^(WH\/WO\/|WH\/ASSY\/|ASSY\/QC\/|WH\/QC\/|WH\/GR\/)/i', '', $cleanCode));
                    $trayCodeLower = strtolower($tr->tray_code ?? '');
                    $moLower = strtolower($tr->source_document_mo ?? '');
                    $match = str_contains($trayCodeLower, $cleanCode) ||
                             str_contains($trayCodeLower, $cleanSuffix) ||
                             str_contains($moLower, $cleanCode);
                    if (!$match) continue;
                }

                // Terapkan pencarian umum (q)
                if ($q) {
                    $qLower = strtolower($q);
                    $match = str_contains(strtolower($p15Val ?? ''), $qLower) ||
                             str_contains(strtolower($p1Val ?? ''), $qLower) ||
                             str_contains(strtolower($p12Val ?? ''), $qLower) ||
                             str_contains(strtolower($tr->tray_code ?? ''), $qLower) ||
                             str_contains(strtolower($tr->source_document_mo ?? ''), $qLower);
                    if (!$match) continue;
                }

                $syntheticRows[] = (object)[
                    'id' => 1000000 + ($tr->id * 1000) + $setNum,
                    'tray_id' => $tr->id,
                    'set_number' => $setNum,
                    'part15_sn' => $p15Val,
                    'part12_sn' => $p12Val,
                    'part1_sn' => $p1Val,
                    'status' => $isTrayReturned ? 'Dikembalikan ke Gudang' : 'TERSUPPLY',
                    'reason' => $isTrayReturned ? 'Dikembalikan ke gudang oleh operator assembly' : 'Tray Tersupply ke Perakitan',
                    'defective_parts' => null,
                    'verified_status' => $isTrayReturned ? 'RETURNED' : null,
                    'is_declined' => false,
                    'is_reregistered' => false,
                    'declined_reason' => null,
                    'started_at' => null,
                    'finished_at' => null,
                    'pic_assembly' => null,
                    'tray_code' => $tr->tray_code,
                    'tray_status' => $tr->status,
                    'session_status' => $tr->session_status,
                    'return_verified' => $tr->return_verified,
                    'return_verified_at' => $tr->return_verified_at ?? null,
                    'return_reason' => $tr->return_reason ?? null,
                    'pic_warehouse' => $tr->pic_warehouse,
                    'assigned_operator' => $tr->assigned_operator,
                    'source_document_mo' => $tr->source_document_mo,
                    'product_type' => $tr->product_type,
                    'verified_by_gudang' => $tr->verified_by_gudang,
                    'verified_at' => $tr->verified_at,
                    'verified_by_user' => $tr->verified_by_user,
                    'created_at' => $tr->created_at,
                    'tray_created_at' => $tr->tray_created_at,
                    'assy_doc_number' => null,
                    'qc_doc_number' => null,
                    'qc_status' => null,
                    'qc_failure_reasons' => null,
                    'qc_notes' => null,
                    'rework_reason' => null,
                    'lifecycle_path' => 'FRESH_GOOD',
                    'assy_status_history' => $isTrayReturned ? 'RETURNED' : 'TERSUPPLY',
                    'qc_status_history' => null,
                    'assy_test_checklist' => '[]',
                    'test_checklist' => '[]',
                    'assy_failure_reasons' => null,
                ];
            }
        }

        $allRows = $assembledRows->concat($syntheticRows);

        return $this->successResponse($allRows->values());
    }



    /**

     * 2. Laporan Uji Fungsional 1 (TF 1)

     * Endpoint: /api/reports/assy-tests

     */

    public function assyTests(Request $request)
    {
        $startDate = $request->query('start_date');
        $endDate = $request->query('end_date');
        $operator = $request->query('operator');
        $docNumber = $request->query('doc_number');
        $statusParam = trim($request->query('status', ''));
        $q = trim($request->query('q', ''));
        $sortBy = strtolower($request->query('sort_by', 'date'));
        $order = strtolower($request->query('order', 'desc')) === 'asc' ? 'ASC' : 'DESC';

        // Preload map users sekali saja untuk hilangkan LEFT JOIN users di tiap cabang UNION ALL
        $allUsers = DB::table('users')->get(['username', 'full_name']);
        $userNameMap = [];
        $matchedUserKeys = [];
        $opLowerFilter = $operator ? strtolower($operator) : '';
        foreach ($allUsers as $u) {
            if ($u->username) $userNameMap[strtolower(trim($u->username))] = $u->full_name;
            if ($u->full_name) $userNameMap[strtolower(trim($u->full_name))] = $u->full_name;
            if ($opLowerFilter && $u->full_name && str_contains(strtolower($u->full_name), $opLowerFilter)) {
                if ($u->username) $matchedUserKeys[] = $u->username;
                $matchedUserKeys[] = $u->full_name;
            }
        }
        $matchedUserKeys = array_values(array_unique($matchedUserKeys));
        $cleanCode = $docNumber ? trim($docNumber) : '';
        $cleanSuffix = $cleanCode ? preg_replace('/^(WH\/WO\/|WH\/ASSY\/|ASSY\/QC\/|WH\/QC\/|WH\/GR\/)/i', '', $cleanCode) : '';

        // Query Union All dengan filter yang didorong ke masing-masing cabang (push-down)
        $query = DB::table(function ($unionQuery) use ($startDate, $endDate, $operator, $matchedUserKeys, $cleanCode, $cleanSuffix, $q) {
            $b1 = $unionQuery->select([
                't.id',
                't.stage',
                DB::raw("COALESCE(NULLIF(t.doc_number, '-'), a.assy_doc_number, t.tray_code) as doc_number"),
                DB::raw("COALESCE(NULLIF(t.doc_number, '-'), a.assy_doc_number, t.tray_code) as tf1_doc_number"),
                't.tray_id',
                't.tray_code',
                't.set_number',
                't.assembly_id',
                DB::raw("COALESCE(t.part15_sn, t.p9_sn) as part15_sn"),
                't.part1_sn',
                't.part12_sn',
                't.tester_username',
                DB::raw("'[]' as test_checklist"),
                DB::raw("CASE WHEN (t.test_checklist IS NOT NULL AND t.test_checklist != '' AND t.test_checklist != '[]') OR (a.assy_test_checklist IS NOT NULL AND a.assy_test_checklist != '' AND a.assy_test_checklist != '[]') THEN 1 ELSE 0 END as has_assy_checklist"),
                't.status',
                't.failure_reasons',
                't.notes',
                DB::raw("COALESCE(t.lifecycle_path, a.lifecycle_path, 'FRESH_GOOD') as lifecycle_path"),
                DB::raw("COALESCE(t.status_history, a.assy_status_history, 'Good') as status_history"),
                't.created_at',
                DB::raw("COALESCE(a.started_at, t.created_at) as started_at"),
                DB::raw("COALESCE(a.finished_at, t.created_at) as finished_at"),
                DB::raw("COALESCE(a.pic_assembly, tr_check.assigned_operator, '-') as pic_assembly"),
                DB::raw("COALESCE(a.pic_assembly, tr_check.assigned_operator, '-') as pic_assembly_name"),
                'a.original_assembly_status',
                DB::raw("COALESCE(a.original_assembly_status, CASE WHEN a.status = 'Dirakit Ulang' THEN 'Good' ELSE a.status END, 'Good') as assembly_status"),
                DB::raw("COALESCE(t.tray_code, a.assy_doc_number) as assy_doc_number"),
                't.tester_username as tester_full_name',
            ])
            ->from('assembly_tests as t')
            ->join('trays as tr_check', 't.tray_id', '=', 'tr_check.id')
            ->leftJoin('assemblies as a', 't.assembly_id', '=', 'a.id')
            ->where('t.stage', 'ASSY');

            if ($startDate) $b1->where('t.created_at', '>=', $startDate . ' 00:00:00');
            if ($endDate) $b1->where('t.created_at', '<=', $endDate . ' 23:59:59');
            if ($operator) {
                $b1->where(function ($w) use ($operator, $matchedUserKeys) {
                    $like = "%{$operator}%";
                    $w->where('t.tester_username', 'LIKE', $like);
                    if (!empty($matchedUserKeys)) $w->orWhereIn('t.tester_username', $matchedUserKeys);
                });
            }
            if ($cleanCode) {
                $b1->where(function ($w) use ($cleanCode, $cleanSuffix) {
                    $w->where('t.doc_number', 'LIKE', "%{$cleanCode}%")
                      ->orWhere('t.doc_number', 'LIKE', "%{$cleanSuffix}%")
                      ->orWhere('t.tray_code', 'LIKE', "%{$cleanSuffix}%")
                      ->orWhere('a.assy_doc_number', 'LIKE', "%{$cleanCode}%");
                });
            }
            if ($q) {
                $b1->where(function ($w) use ($q) {
                    $like = "%{$q}%";
                    $w->where('t.part15_sn', 'LIKE', $like)
                      ->orWhere('t.p9_sn', 'LIKE', $like)
                      ->orWhere('t.part1_sn', 'LIKE', $like)
                      ->orWhere('t.part12_sn', 'LIKE', $like)
                      ->orWhere('t.doc_number', 'LIKE', $like)
                      ->orWhere('t.tray_code', 'LIKE', $like)
                      ->orWhere('a.assy_doc_number', 'LIKE', $like)
                      ->orWhere('t.failure_reasons', 'LIKE', $like);
                });
            }

            $b2 = DB::table('assemblies as a')
                ->join('trays as tr', 'a.tray_id', '=', 'tr.id')
                ->select([
                    DB::raw("(1000000 + a.id) as id"),
                    DB::raw("'ASSY' as stage"),
                    DB::raw("COALESCE(a.assy_doc_number, tr.tray_code) as doc_number"),
                    DB::raw("COALESCE(a.assy_doc_number, tr.tray_code) as tf1_doc_number"),
                    'a.tray_id',
                    'tr.tray_code',
                    'a.set_number',
                    'a.id as assembly_id',
                    'a.part15_sn',
                    'a.part1_sn',
                    'a.part12_sn',
                    DB::raw("COALESCE(a.assy_tester_username, tr.assigned_operator, a.pic_assembly, '-') as tester_username"),
                    DB::raw("'[]' as test_checklist"),
                    DB::raw("CASE WHEN a.assy_test_checklist IS NOT NULL AND a.assy_test_checklist != '' AND a.assy_test_checklist != '[]' THEN 1 ELSE 0 END as has_assy_checklist"),
                    DB::raw("CASE 
                        WHEN a.assy_test_status IS NOT NULL AND a.assy_test_status != 'PENDING' AND a.assy_test_status != '' THEN a.assy_test_status 
                        WHEN a.assy_doc_number IS NOT NULL THEN 'Good'
                        ELSE 'Menunggu Test Functional 1' 
                    END as status"),
                    DB::raw("a.assy_failure_reasons as failure_reasons"),
                    DB::raw("COALESCE(a.notes, 'Pengujian TF 1 oleh Operator Assembly') as notes"),
                    DB::raw("COALESCE(a.lifecycle_path, 'FRESH_GOOD') as lifecycle_path"),
                    DB::raw("COALESCE(a.assy_status_history, 'Menunggu Uji TF1') as status_history"),
                    DB::raw("COALESCE(a.assy_tested_at, a.finished_at, a.started_at, tr.created_at) as created_at"),
                    DB::raw("COALESCE(a.started_at, tr.created_at) as started_at"),
                    DB::raw("COALESCE(a.finished_at, tr.created_at) as finished_at"),
                    DB::raw("COALESCE(a.pic_assembly, tr.assigned_operator, '-') as pic_assembly"),
                    DB::raw("COALESCE(a.pic_assembly, tr.assigned_operator, '-') as pic_assembly_name"),
                    'a.original_assembly_status',
                    DB::raw("COALESCE(a.original_assembly_status, CASE WHEN a.status = 'Dirakit Ulang' THEN 'Good' ELSE a.status END, 'Good') as assembly_status"),
                    DB::raw("COALESCE(tr.tray_code, a.assy_doc_number) as assy_doc_number"),
                    DB::raw("COALESCE(tr.assigned_operator, a.pic_assembly, '-') as tester_full_name"),
                ])
                ->where('a.status', 'Good')
                ->whereNotExists(function ($sub) {
                    $sub->select(DB::raw(1))
                        ->from('assembly_tests')
                        ->whereColumn('assembly_tests.assembly_id', 'a.id')
                        ->where('assembly_tests.stage', 'ASSY');
                });

            if ($startDate) {
                $b2->whereRaw("COALESCE(a.assy_tested_at, a.finished_at, a.started_at, tr.created_at) >= ?", [$startDate . ' 00:00:00']);
            }
            if ($endDate) {
                $b2->whereRaw("COALESCE(a.assy_tested_at, a.finished_at, a.started_at, tr.created_at) <= ?", [$endDate . ' 23:59:59']);
            }
            if ($operator) {
                $b2->where(function ($w) use ($operator, $matchedUserKeys) {
                    $like = "%{$operator}%";
                    $w->where('a.assy_tester_username', 'LIKE', $like)
                      ->orWhere('tr.assigned_operator', 'LIKE', $like)
                      ->orWhere('a.pic_assembly', 'LIKE', $like);
                    if (!empty($matchedUserKeys)) {
                        $w->orWhereIn('a.assy_tester_username', $matchedUserKeys)
                          ->orWhereIn('tr.assigned_operator', $matchedUserKeys)
                          ->orWhereIn('a.pic_assembly', $matchedUserKeys);
                    }
                });
            }
            if ($cleanCode) {
                $b2->where(function ($w) use ($cleanCode, $cleanSuffix) {
                    $w->where('a.assy_doc_number', 'LIKE', "%{$cleanCode}%")
                      ->orWhere('a.assy_doc_number', 'LIKE', "%{$cleanSuffix}%")
                      ->orWhere('tr.tray_code', 'LIKE', "%{$cleanCode}%")
                      ->orWhere('tr.tray_code', 'LIKE', "%{$cleanSuffix}%");
                });
            }
            if ($q) {
                $b2->where(function ($w) use ($q) {
                    $like = "%{$q}%";
                    $w->where('a.part15_sn', 'LIKE', $like)
                      ->orWhere('a.part1_sn', 'LIKE', $like)
                      ->orWhere('a.part12_sn', 'LIKE', $like)
                      ->orWhere('a.assy_doc_number', 'LIKE', $like)
                      ->orWhere('tr.tray_code', 'LIKE', $like)
                      ->orWhere('a.assy_failure_reasons', 'LIKE', $like);
                });
            }

            $b1->unionAll($b2);
        }, 't');

        if ($statusParam && $statusParam !== 'Semua Status') {
            if (strtoupper($statusParam) === 'MENUNGGU') {
                $query->where(function ($w) {
                    $w->where('t.status', 'LIKE', '%Menunggu%')
                      ->orWhere('t.status', 'LIKE', '%Belum%');
                });
            } else {
                $query->whereRaw("UPPER(t.status) = ?", [strtoupper($statusParam)]);
            }
        }

        // Sorting
        switch ($sortBy) {
            case 'sn15':
                $query->orderBy('t.part15_sn', $order)->orderBy('t.id', $order);
                break;
            case 'sn1':
                $query->orderBy('t.part1_sn', $order)->orderBy('t.id', $order);
                break;
            case 'sn12':
                $query->orderBy('t.part12_sn', $order)->orderBy('t.id', $order);
                break;
            case 'doc':
                $query->orderBy('t.doc_number', $order)->orderBy('t.id', $order);
                break;
            case 'operator':
                $query->orderBy('t.tester_full_name', $order)->orderBy('t.id', $order);
                break;
            case 'status':
                $query->orderBy('t.status', $order)->orderBy('t.id', $order);
                break;
            default:
                $query->orderBy('t.created_at', $order)->orderBy('t.id', $order);
                break;
        }

        $rows = $query->get();

        // Map nama user di PHP
        $adminTesters = ['tester', 'qc_inspector', 'inspector_qc', 'admin'];
        foreach ($rows as $row) {
            if ($row->pic_assembly_name && $row->pic_assembly_name !== '-') {
                $row->pic_assembly_name = $userNameMap[strtolower(trim((string) $row->pic_assembly_name))] ?? $row->pic_assembly_name;
            }
            if ((int)$row->id < 1000000 && in_array($row->tester_username, $adminTesters, true)) {
                $row->tester_full_name = 'Administrator NKRI';
            } elseif ($row->tester_full_name && $row->tester_full_name !== '-') {
                $row->tester_full_name = $userNameMap[strtolower(trim((string) $row->tester_full_name))] ?? $row->tester_full_name;
            }
        }

        return $this->successResponse($rows);
    }

    /**
     * 3. Laporan Uji Mutu Quality Control (TF 2 / QC)
     * Endpoint: /api/reports/qc-tests
     */
    public function qcTests(Request $request)
    {
        $startDate = $request->query('start_date');
        $endDate = $request->query('end_date');
        $operator = $request->query('operator');
        $docNumber = $request->query('doc_number');
        $statusParam = trim($request->query('status', ''));
        $q = trim($request->query('q', ''));
        $sortBy = strtolower($request->query('sort_by', 'date'));
        $order = strtolower($request->query('order', 'desc')) === 'asc' ? 'ASC' : 'DESC';

        // Preload map users sekali saja untuk hilangkan LEFT JOIN users di cabang UNION ALL
        $allUsers = DB::table('users')->get(['username', 'full_name']);
        $userNameMap = [];
        $matchedUserKeys = [];
        $opLowerFilter = $operator ? strtolower($operator) : '';
        foreach ($allUsers as $u) {
            if ($u->username) $userNameMap[strtolower(trim($u->username))] = $u->full_name;
            if ($u->full_name) $userNameMap[strtolower(trim($u->full_name))] = $u->full_name;
            if ($opLowerFilter && $u->full_name && str_contains(strtolower($u->full_name), $opLowerFilter)) {
                if ($u->username) $matchedUserKeys[] = $u->username;
                $matchedUserKeys[] = $u->full_name;
            }
        }
        $matchedUserKeys = array_values(array_unique($matchedUserKeys));
        $cleanCode = $docNumber ? trim($docNumber) : '';
        $cleanSuffix = $cleanCode ? preg_replace('/^(WH\/WO\/|WH\/ASSY\/|ASSY\/QC\/|WH\/QC\/|WH\/GR\/)/i', '', $cleanCode) : '';

        $query = DB::table(function ($unionQuery) use ($startDate, $endDate, $operator, $matchedUserKeys, $cleanCode, $cleanSuffix, $q) {
            $b1 = $unionQuery->select([
                't.id',
                't.stage',
                DB::raw("COALESCE(NULLIF(t.doc_number, '-'), a.qc_doc_number, t.tray_code) as doc_number"),
                DB::raw("COALESCE(a.assy_doc_number, t.tray_code) as tf1_doc_number"),
                'a.assy_doc_number',
                't.tray_id',
                't.tray_code',
                't.set_number',
                't.assembly_id',
                DB::raw("COALESCE(t.part15_sn, t.p9_sn) as part15_sn"),
                't.part1_sn',
                't.part12_sn',
                't.tester_username',
                DB::raw("'[]' as test_checklist"),
                DB::raw("'[]' as qc_test_checklist"),
                DB::raw("CASE WHEN t.test_checklist IS NOT NULL AND t.test_checklist != '' AND t.test_checklist != '[]' THEN 1 ELSE 0 END as has_qc_checklist"),
                DB::raw("CASE WHEN a.assy_test_checklist IS NOT NULL AND a.assy_test_checklist != '' AND a.assy_test_checklist != '[]' THEN 1 ELSE 0 END as has_assy_checklist"),
                't.created_at as qc_tested_at',
                't.tester_username as qc_tested_by',
                't.tester_username as qc_tester_name',
                't.status',
                't.failure_reasons',
                't.notes',
                DB::raw("COALESCE(t.lifecycle_path, a.lifecycle_path, 'FRESH_GOOD') as lifecycle_path"),
                DB::raw("COALESCE(t.status_history, a.qc_status_history, 'Good QC') as status_history"),
                't.created_at',
                't.tester_username as tester_full_name',
                'a.original_assembly_status',
                DB::raw("COALESCE(a.original_assembly_status, CASE WHEN a.status = 'Dirakit Ulang' THEN 'Good' ELSE a.status END, 'Good') as assembly_status"),
                DB::raw("COALESCE(a.assy_test_status, 'Good') as tf1_status"),
                'a.assy_failure_reasons as tf1_failure_reasons',
                DB::raw("'[]' as assy_test_checklist"),
                DB::raw("'[]' as tf1_test_checklist"),
                'a.pic_assembly',
                'a.pic_assembly as pic_assembly_name',
                'a.started_at',
                'a.finished_at',
                't.status as qc_test_status',
                DB::raw("COALESCE(t.failure_reasons, t.notes, a.qc_failure_reasons) as qc_failure_reasons"),
            ])
            ->from('assembly_tests as t')
            ->join('trays as tr_check', 't.tray_id', '=', 'tr_check.id')
            ->leftJoin('assemblies as a', 't.assembly_id', '=', 'a.id')
            ->where('t.stage', 'QC');

            if ($startDate) $b1->where('t.created_at', '>=', $startDate . ' 00:00:00');
            if ($endDate) $b1->where('t.created_at', '<=', $endDate . ' 23:59:59');
            if ($operator) {
                $b1->where(function ($w) use ($operator, $matchedUserKeys) {
                    $like = "%{$operator}%";
                    $w->where('t.tester_username', 'LIKE', $like);
                    if (!empty($matchedUserKeys)) $w->orWhereIn('t.tester_username', $matchedUserKeys);
                });
            }
            if ($cleanCode) {
                $b1->where(function ($w) use ($cleanCode, $cleanSuffix) {
                    $w->where('t.doc_number', 'LIKE', "%{$cleanCode}%")
                      ->orWhere('t.doc_number', 'LIKE', "%{$cleanSuffix}%")
                      ->orWhere('t.tray_code', 'LIKE', "%{$cleanSuffix}%")
                      ->orWhere('a.assy_doc_number', 'LIKE', "%{$cleanCode}%")
                      ->orWhere('a.qc_doc_number', 'LIKE', "%{$cleanCode}%");
                });
            }
            if ($q) {
                $b1->where(function ($w) use ($q) {
                    $like = "%{$q}%";
                    $w->where('t.part15_sn', 'LIKE', $like)
                      ->orWhere('t.p9_sn', 'LIKE', $like)
                      ->orWhere('t.part1_sn', 'LIKE', $like)
                      ->orWhere('t.part12_sn', 'LIKE', $like)
                      ->orWhere('t.doc_number', 'LIKE', $like)
                      ->orWhere('t.tray_code', 'LIKE', $like)
                      ->orWhere('a.assy_doc_number', 'LIKE', $like)
                      ->orWhere('t.failure_reasons', 'LIKE', $like);
                });
            }

            $b2 = DB::table('assemblies as a')
                ->join('trays as tr', 'a.tray_id', '=', 'tr.id')
                ->select([
                    DB::raw("(2000000 + a.id) as id"),
                    DB::raw("'QC' as stage"),
                    DB::raw("COALESCE(a.qc_doc_number, tr.tray_code) as doc_number"),
                    DB::raw("COALESCE(a.assy_doc_number, tr.tray_code) as tf1_doc_number"),
                    'a.assy_doc_number',
                    'a.tray_id',
                    'tr.tray_code',
                    'a.set_number',
                    'a.id as assembly_id',
                    'a.part15_sn',
                    'a.part1_sn',
                    'a.part12_sn',
                    DB::raw("'-' as tester_username"),
                    DB::raw("'[]' as test_checklist"),
                    DB::raw("'[]' as qc_test_checklist"),
                    DB::raw("0 as has_qc_checklist"),
                    DB::raw("CASE WHEN a.assy_test_checklist IS NOT NULL AND a.assy_test_checklist != '' AND a.assy_test_checklist != '[]' THEN 1 ELSE 0 END as has_assy_checklist"),
                    DB::raw("a.qc_tested_at as qc_tested_at"),
                    DB::raw("COALESCE(a.qc_tested_by, a.qc_inspector_username) as qc_tested_by"),
                    DB::raw("COALESCE(a.qc_tested_by, a.qc_inspector_username) as qc_tester_name"),
                    DB::raw("'Menunggu Test Functional 2' as status"),
                    DB::raw("NULL as failure_reasons"),
                    DB::raw("'Menunggu pengujian mutu oleh Inspector QC' as notes"),
                    DB::raw("COALESCE(a.lifecycle_path, 'FRESH_GOOD') as lifecycle_path"),
                    DB::raw("COALESCE(a.qc_status_history, 'Menunggu QC') as status_history"),
                    DB::raw("COALESCE(a.finished_at, tr.created_at) as created_at"),
                    DB::raw("'Menunggu Inspector QC' as tester_full_name"),
                    'a.original_assembly_status',
                    DB::raw("COALESCE(a.original_assembly_status, CASE WHEN a.status = 'Dirakit Ulang' THEN 'Good' ELSE a.status END, 'Good') as assembly_status"),
                    DB::raw("COALESCE(a.assy_test_status, 'Good') as tf1_status"),
                    'a.assy_failure_reasons as tf1_failure_reasons',
                    DB::raw("'[]' as assy_test_checklist"),
                    DB::raw("'[]' as tf1_test_checklist"),
                    'a.pic_assembly',
                    'a.pic_assembly as pic_assembly_name',
                    'a.started_at',
                    'a.finished_at',
                    DB::raw("'Menunggu Test Functional 2' as qc_test_status"),
                    DB::raw("NULL as qc_failure_reasons"),
                ])
                ->where('a.status', 'Good')
                ->where('a.assy_test_status', 'Good')
                ->whereNotExists(function ($sub) {
                    $sub->select(DB::raw(1))
                        ->from('assembly_tests')
                        ->whereColumn('assembly_tests.assembly_id', 'a.id')
                        ->where('assembly_tests.stage', 'QC');
                });

            if ($startDate) {
                $b2->whereRaw("COALESCE(a.finished_at, tr.created_at) >= ?", [$startDate . ' 00:00:00']);
            }
            if ($endDate) {
                $b2->whereRaw("COALESCE(a.finished_at, tr.created_at) <= ?", [$endDate . ' 23:59:59']);
            }
            if ($operator) {
                $b2->whereRaw('1 = 0'); // Branch 2 tester is '-' / 'Menunggu Inspector QC' unless matched
            }
            if ($cleanCode) {
                $b2->where(function ($w) use ($cleanCode, $cleanSuffix) {
                    $w->where('a.qc_doc_number', 'LIKE', "%{$cleanCode}%")
                      ->orWhere('a.qc_doc_number', 'LIKE', "%{$cleanSuffix}%")
                      ->orWhere('tr.tray_code', 'LIKE', "%{$cleanSuffix}%")
                      ->orWhere('a.assy_doc_number', 'LIKE', "%{$cleanCode}%")
                      ->orWhere('tr.tray_code', 'LIKE', "%{$cleanCode}%");
                });
            }
            if ($q) {
                $b2->where(function ($w) use ($q) {
                    $like = "%{$q}%";
                    $w->where('a.part15_sn', 'LIKE', $like)
                      ->orWhere('a.part1_sn', 'LIKE', $like)
                      ->orWhere('a.part12_sn', 'LIKE', $like)
                      ->orWhere('a.qc_doc_number', 'LIKE', $like)
                      ->orWhere('a.assy_doc_number', 'LIKE', $like)
                      ->orWhere('tr.tray_code', 'LIKE', $like);
                });
            }

            $b1->unionAll($b2);
        }, 't');

        if ($statusParam && $statusParam !== 'Semua Status') {
            if (strtoupper($statusParam) === 'MENUNGGU') {
                $query->where(function ($w) {
                    $w->where('t.status', 'LIKE', '%Menunggu%')
                      ->orWhere('t.status', 'LIKE', '%Belum%');
                });
            } else {
                $query->whereRaw("UPPER(t.status) = ?", [strtoupper($statusParam)]);
            }
        }

        // Sorting
        switch ($sortBy) {
            case 'sn15':
                $query->orderBy('t.part15_sn', $order)->orderBy('t.id', $order);
                break;
            case 'sn1':
                $query->orderBy('t.part1_sn', $order)->orderBy('t.id', $order);
                break;
            case 'sn12':
                $query->orderBy('t.part12_sn', $order)->orderBy('t.id', $order);
                break;
            case 'doc':
                $query->orderBy('t.doc_number', $order)->orderBy('t.id', $order);
                break;
            case 'operator':
                $query->orderBy('t.tester_full_name', $order)->orderBy('t.id', $order);
                break;
            case 'status':
                $query->orderBy('t.status', $order)->orderBy('t.id', $order);
                break;
            default:
                $query->orderBy('t.created_at', $order)->orderBy('t.id', $order);
                break;
        }

        $rows = $query->get();

        // Map nama user di PHP
        $adminTesters = ['tester', 'qc_inspector', 'inspector_qc', 'admin'];
        foreach ($rows as $row) {
            if ($row->pic_assembly_name) {
                $row->pic_assembly_name = $userNameMap[strtolower(trim((string) $row->pic_assembly_name))] ?? $row->pic_assembly_name;
            }
            if ((int)$row->id < 2000000) {
                if (in_array($row->tester_username, $adminTesters, true)) {
                    $row->qc_tester_name = 'Administrator NKRI';
                    $row->tester_full_name = 'Administrator NKRI';
                } elseif ($row->tester_username) {
                    $mapped = $userNameMap[strtolower(trim((string) $row->tester_username))] ?? $row->tester_username;
                    $row->qc_tester_name = $mapped;
                    $row->tester_full_name = $mapped;
                }
            } else {
                if ($row->qc_tested_by && in_array($row->qc_tested_by, $adminTesters, true)) {
                    $row->qc_tester_name = 'Administrator NKRI';
                }
            }
        }

        return $this->successResponse($rows);
    }



    /**

     * 4. Laporan Penerimaan Fisik Gudang

     * Endpoint: /api/reports/warehouse-receipts

     */

    public function warehouseReceipts(Request $request)

    {

        $startDate = $request->query('start_date');

        $endDate = $request->query('end_date');

        $operator = $request->query('operator');

        $docNumber = $request->query('doc_number');

        $statusParam = $request->query('status');

        $q = trim($request->query('q', ''));

        $sortBy = strtolower($request->query('sort_by', 'date'));

        $order = strtolower($request->query('order', 'desc')) === 'asc' ? 'ASC' : 'DESC';



        // Preload map users sekali saja untuk hilangkan 3x LEFT JOIN users dengan OR
        $allUsers = DB::table('users')->get(['username', 'full_name']);
        $userNameMap = [];
        $matchedUserKeys = [];
        $opLowerFilter = $operator ? strtolower($operator) : '';
        foreach ($allUsers as $u) {
            if ($u->username) $userNameMap[strtolower(trim($u->username))] = $u->full_name;
            if ($u->full_name) $userNameMap[strtolower(trim($u->full_name))] = $u->full_name;
            if ($opLowerFilter && $u->full_name && str_contains(strtolower($u->full_name), $opLowerFilter)) {
                if ($u->username) $matchedUserKeys[] = $u->username;
                $matchedUserKeys[] = $u->full_name;
            }
        }
        $matchedUserKeys = array_values(array_unique($matchedUserKeys));

        $query = DB::table('assemblies as a')
            ->join('trays as t', 'a.tray_id', '=', 't.id')
            ->select([
                'a.id as assembly_id',
                'a.tray_id',
                'a.set_number',
                'a.part15_sn',
                'a.part12_sn',
                'a.part1_sn',
                'a.original_assembly_status',
                DB::raw("COALESCE(a.original_assembly_status, CASE WHEN a.status = 'Dirakit Ulang' THEN 'Good' ELSE a.status END, 'Good') as assembly_status"),
                DB::raw("COALESCE(a.status, 'Good') as barang_status"),
                'a.started_at',
                'a.finished_at',
                'a.pic_assembly',
                'a.pic_assembly as pic_assembly_name',
                'a.assy_tester_username',
                DB::raw("COALESCE(a.assy_tester_username, a.pic_assembly) as tf1_tester_name"),
                'a.assy_doc_number',
                'a.assy_doc_number as tf1_doc_number',
                DB::raw("'[]' as assy_test_checklist"),
                DB::raw("'[]' as tf1_test_checklist"),
                DB::raw("COALESCE(a.assy_test_status, 'Good') as assy_test_status"),
                'a.qc_doc_number',
                'a.qc_doc_number as qc_test_doc_number',
                'a.qc_status',
                'a.qc_status as qc_test_status',
                'a.qc_notes as qc_test_checklist',
                'a.qc_tested_at',
                'a.qc_tested_by',
                'a.qc_tested_by as qc_tester_name',
                'a.qc_tested_by as pic_qc',
                'a.reason',
                DB::raw("CASE 
                    WHEN a.warehouse_receipt_status IN ('ACCEPTED', 'ACC', 'DECLINED') THEN a.warehouse_receipt_status 
                    WHEN a.verified_status IN ('ACC', 'ACCEPTED') THEN 'ACCEPTED'
                    WHEN a.verified_status = 'DECLINED' OR a.is_declined = 1 THEN 'DECLINED'
                    WHEN a.warehouse_receipt_status IS NOT NULL AND a.warehouse_receipt_status != '' THEN a.warehouse_receipt_status
                    ELSE 'PENDING'
                END as warehouse_receipt_status"),
                'a.verified_status',
                'a.warehouse_receipt_at',
                DB::raw("COALESCE(a.warehouse_receipt_at, a.qc_tested_at, a.finished_at, a.created_at, t.verified_at, t.created_at) as effective_warehouse_receipt_at"),
                'a.created_at as created_at',
                't.verified_at',
                't.verified_by_user',
                't.pic_warehouse',
                'a.warehouse_receipt_by',
                DB::raw("COALESCE(a.declined_reason, a.reason) as declined_reason"),
                DB::raw("COALESCE(a.declined_reason, a.reason) as warehouse_decline_reason"),
                'a.warehouse_doc_number',
                't.tray_code',
                't.source_document_mo',
                't.product_type',
                DB::raw("COALESCE(a.warehouse_receipt_by, t.verified_by_user, 'Administrator NKRI') as warehouse_receipt_by_name"),
            ])
            ->whereIn('a.qc_status', ['GOOD', 'GOOD_QC', 'PASS', 'PASSED']);

        // Filters
        if ($startDate) {
            $query->whereDate(DB::raw("COALESCE(a.warehouse_receipt_at, a.qc_tested_at, a.finished_at)"), '>=', $startDate);
        }
        if ($endDate) {
            $query->whereDate(DB::raw("COALESCE(a.warehouse_receipt_at, a.qc_tested_at, a.finished_at)"), '<=', $endDate);
        }
        if ($operator) {
            $query->where(function ($w) use ($operator, $matchedUserKeys) {
                $like = "%{$operator}%";
                $w->where('a.warehouse_receipt_by', 'LIKE', $like);
                if (!empty($matchedUserKeys)) {
                    $w->orWhereIn('a.warehouse_receipt_by', $matchedUserKeys);
                }
            });
        }

        if ($docNumber) {

            $cleanCode = trim($docNumber);

            $cleanSuffix = preg_replace('/^(WH\/WO\/|WH\/ASSY\/|ASSY\/QC\/|WH\/QC\/|WH\/GR\/)/i', '', $cleanCode);

            $query->where(function ($w) use ($cleanCode, $cleanSuffix) {

                $w->where('a.warehouse_doc_number', 'LIKE', "%{$cleanCode}%")

                  ->orWhere('a.warehouse_doc_number', 'LIKE', "%{$cleanSuffix}%")

                  ->orWhere('t.tray_code', 'LIKE', "%{$cleanSuffix}%")

                  ->orWhere('a.qc_doc_number', 'LIKE', "%{$cleanCode}%");

            });

        }

        if ($statusParam) {

            $st = strtoupper($statusParam);

            if ($st === 'PENDING') {

                $query->where(function ($w) {

                    $w->where('a.warehouse_receipt_status', 'PENDING')

                      ->orWhereNull('a.warehouse_receipt_status')

                      ->orWhere('a.warehouse_receipt_status', '');

                });

            } elseif (in_array($st, ['ACCEPTED', 'ACC'])) {

                $query->whereIn('a.warehouse_receipt_status', ['ACCEPTED', 'ACC']);

            } elseif ($st === 'DECLINED') {

                $query->where('a.warehouse_receipt_status', 'DECLINED');

            } else {

                $query->where('a.warehouse_receipt_status', $statusParam);

            }

        }

        if ($q) {

            $query->where(function ($w) use ($q) {

                $like = "%{$q}%";

                $w->where('a.part15_sn', 'LIKE', $like)

                  ->orWhere('a.part1_sn', 'LIKE', $like)

                  ->orWhere('a.part12_sn', 'LIKE', $like)

                  ->orWhere('t.tray_code', 'LIKE', $like)

                  ->orWhere('a.qc_doc_number', 'LIKE', $like);

            });

        }



        // Sorting

        switch ($sortBy) {

            case 'sn15':

                $query->orderBy('a.part15_sn', $order)->orderBy('a.id', $order);

                break;

            case 'sn1':

                $query->orderBy('a.part1_sn', $order)->orderBy('a.id', $order);

                break;

            case 'sn12':

                $query->orderBy('a.part12_sn', $order)->orderBy('a.id', $order);

                break;

            case 'doc':

                $query->orderBy('a.qc_doc_number', $order)->orderBy('a.id', $order);

                break;

            case 'operator':
                $query->orderBy('a.warehouse_receipt_by', $order)->orderBy('a.id', $order);
                break;

            case 'status':
                $query->orderBy(DB::raw("COALESCE(a.warehouse_receipt_status, 'PENDING')"), $order)->orderBy('a.id', $order);
                break;

            default:
                $query->orderBy(DB::raw("COALESCE(a.warehouse_receipt_at, a.qc_tested_at, a.finished_at)"), $order)->orderBy('a.id', $order);
                break;
        }

        $rows = $query->get();

        $adminRoles = ['tester', 'qc_inspector', 'inspector_qc', 'admin'];
        $whAdminRoles = ['tester', 'qc_inspector', 'inspector_qc', 'admin', 'Gudang', 'gudang'];
        foreach ($rows as $row) {
            if ($row->pic_assembly !== null) {
                $row->pic_assembly_name = $userNameMap[strtolower(trim((string) $row->pic_assembly))] ?? $row->pic_assembly;
            }
            if (!$row->assy_tester_username && $row->pic_assembly !== null) {
                $row->tf1_tester_name = $row->pic_assembly_name;
            }
            if ($row->qc_tested_by && in_array($row->qc_tested_by, $adminRoles, true)) {
                $row->qc_tester_name = 'Administrator NKRI';
                $row->pic_qc = 'Administrator NKRI';
            } elseif ($row->qc_tested_by !== null) {
                $mappedQc = $userNameMap[strtolower(trim((string) $row->qc_tested_by))] ?? $row->qc_tested_by;
                $row->qc_tester_name = $mappedQc;
                $row->pic_qc = $mappedQc;
            }
            if ($row->warehouse_receipt_by && in_array($row->warehouse_receipt_by, $whAdminRoles, true)) {
                $row->warehouse_receipt_by_name = 'Administrator NKRI';
            } elseif ($row->warehouse_receipt_by) {
                $row->warehouse_receipt_by_name = $userNameMap[strtolower(trim((string) $row->warehouse_receipt_by))] ?? $row->warehouse_receipt_by;
            } elseif ($row->verified_by_user) {
                $row->warehouse_receipt_by_name = $row->verified_by_user;
            } else {
                $row->warehouse_receipt_by_name = 'Administrator NKRI';
            }
        }

        return $this->successResponse($rows);

    }

}

