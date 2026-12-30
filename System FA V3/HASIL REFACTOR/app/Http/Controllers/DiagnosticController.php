<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\SystemErrorLog;
use App\Models\SlowQueryLog;
use App\Services\AnomalyDetectionService;

class DiagnosticController extends Controller
{
    protected AnomalyDetectionService $anomalyService;

    public function __construct(AnomalyDetectionService $anomalyService)
    {
        $this->anomalyService = $anomalyService;
    }

    /**
     * 1. Daftar Error Backend
     * Endpoint: GET /api/admin/error-logs
     */
    public function getErrorLogs(Request $request)
    {
        $limit = min((int) $request->query('limit', 100), 500);
        $logs = SystemErrorLog::orderBy('id', 'desc')->limit($limit)->get();
        return $this->successResponse($logs);
    }

    /**
     * Bersihkan Log Error Backend
     * Endpoint: POST /api/admin/error-logs/clear
     */
    public function clearErrorLogs()
    {
        SystemErrorLog::truncate();
        return $this->successResponse(null, 'Seluruh riwayat error log berhasil dibersihkan.');
    }

    /**
     * 2. Slow Query & Lag Monitor (>500ms)
     * Endpoint: GET /api/admin/slow-queries
     */
    public function getSlowQueries(Request $request)
    {
        $limit = min((int) $request->query('limit', 100), 500);
        $queries = SlowQueryLog::orderBy('id', 'desc')->limit($limit)->get();
        return $this->successResponse($queries);
    }

    /**
     * Bersihkan Log Slow Query
     * Endpoint: POST /api/admin/slow-queries/clear
     */
    public function clearSlowQueries()
    {
        SlowQueryLog::truncate();
        return $this->successResponse(null, 'Seluruh riwayat slow query log berhasil dibersihkan.');
    }

    /**
     * 3. Pemindai Anomali Sistem & Data Desync
     * Endpoint: GET /api/admin/anomalies/scan
     */
    public function scanAnomalies()
    {
        $results = $this->anomalyService->scanAll();
        return $this->successResponse($results);
    }

    /**
     * 4. 1-Click Auto Repair untuk Anomali
     * Endpoint: POST /api/admin/anomalies/repair
     */
    public function autoRepairAnomalies()
    {
        $admin = auth()->user()?->username ?: 'admin';
        $repairResults = $this->anomalyService->autoRepair($admin);
        return $this->successResponse($repairResults, '1-Click Auto Repair selesai dijalankan.');
    }

    private const BADGE_CACHE_KEY = 'sidebar_badge_counts_v1';

    /**
     * Invalidate sidebar badge cache immediately on data mutations (0s stale).
     */
    public static function invalidateBadgeCache(): void
    {
        try {
            \Illuminate\Support\Facades\Cache::forget(self::BADGE_CACHE_KEY);
        } catch (\Throwable $e) {
            // Ignore cache clear failure
        }
    }

    /**
     * 5. Ultra-fast Badge Counts untuk Sidebar Navigation & Polling
     * Konsolidasi 6 query assemblies menjadi 1 query tunggal + Cache 10s dengan instant invalidation (T-15)
     * Endpoint: GET /api/badge-counts
     */
    public function getBadgeCounts()
    {
        $counts = \Illuminate\Support\Facades\Cache::remember(self::BADGE_CACHE_KEY, 10, function () {
            $assyAgg = \Illuminate\Support\Facades\DB::table('assemblies')
                ->selectRaw("
                    SUM(CASE WHEN status = 'Good' AND assy_test_status = 'GOOD' AND assy_doc_number IS NOT NULL AND (qc_status IN ('PENDING_QC', 'PENDING') OR qc_status IS NULL) THEN 1 ELSE 0 END) as qc_pending,
                    SUM(CASE WHEN status IN ('Hold', 'Scrap') AND (is_reregistered = 0 OR is_reregistered IS NULL) THEN 1 ELSE 0 END) as assembly_notif,
                    SUM(CASE WHEN assy_test_status IN ('Hold', 'HOLD', 'NOT_GOOD', 'Hold TF 1', 'HOLD TF 1') OR qc_status IN ('HOLD_ASSY', 'HOLD_QC', 'HOLD') THEN 1 ELSE 0 END) as hold_active,
                    SUM(CASE WHEN status = 'Good' AND qc_status = 'GOOD' AND qc_doc_number IS NOT NULL AND (warehouse_receipt_status IS NULL OR warehouse_receipt_status = 'PENDING') THEN 1 ELSE 0 END) as wh_receipt_pending,
                    SUM(CASE WHEN status = 'Hold' AND rework_reason IS NOT NULL AND (is_reregistered = 0 OR is_reregistered IS NULL) THEN 1 ELSE 0 END) as pending_reassembly,
                    SUM(CASE WHEN status = 'Decline' AND is_declined = 1 THEN 1 ELSE 0 END) as admin_pending_sets
                ")
                ->first();

            $returnsPending = \Illuminate\Support\Facades\DB::table('trays')
                ->where('session_status', 'RETURNED_TO_WAREHOUSE')
                ->where(function ($q) {
                    $q->where('verified_by_gudang', 0)->orWhereNull('verified_by_gudang');
                })
                ->count();

            $adminPendingRequests = \Illuminate\Support\Facades\DB::table('re_register_requests')->where('status', 'PENDING')->count();
            $adminPendingReplacements = \Illuminate\Support\Facades\DB::table('part_replacement_requests')->where('status', 'PENDING')->count();

            $qcPending = (int)($assyAgg->qc_pending ?? 0);
            $assyNotif = (int)($assyAgg->assembly_notif ?? 0);
            $holdActive = (int)($assyAgg->hold_active ?? 0);
            $whReceiptPending = (int)($assyAgg->wh_receipt_pending ?? 0);
            $pendingReassembly = (int)($assyAgg->pending_reassembly ?? 0);
            $adminPendingSets = (int)($assyAgg->admin_pending_sets ?? 0);
            $adminPendingTotal = $adminPendingRequests + $adminPendingSets + $adminPendingReplacements;

            return [
                'qc_pending' => $qcPending,
                'assembly_notif' => $assyNotif,
                'hold_active' => $holdActive,
                'returns_pending' => $returnsPending,
                'wh_receipt_pending' => $whReceiptPending,
                'pending_reassembly' => $pendingReassembly,
                'admin_pending_requests' => $adminPendingRequests,
                'admin_pending_sets' => $adminPendingSets,
                'admin_pending_replacements' => $adminPendingReplacements,
                'admin_pending_total' => $adminPendingTotal,
            ];
        });

        return response()->json([
            'ok' => true,
            'counts' => $counts,
        ]);
    }
}
