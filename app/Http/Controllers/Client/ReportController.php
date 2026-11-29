<?php

namespace App\Http\Controllers\Client;

use App\Http\Controllers\Controller;
use App\Services\MonthlyUssdReportService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ReportController extends Controller
{
    public function monthly(Request $request, MonthlyUssdReportService $reports): View
    {
        $client = $request->user()->workspaceOwner();
        $period = $reports->resolvePeriod(
            $request->query('month'),
            $request->query('date_from'),
            $request->query('date_to')
        );

        $summary = $reports->buildSummary(
            $client,
            $period['start'],
            $period['end'],
            false,
            true,
            (bool) ($period['is_all'] ?? false)
        );
        $months = $reports->availableMonths($client->id);

        return view('client.reports-monthly', [
            'client' => $client,
            'period' => $period,
            'summary' => $summary,
            'months' => $months,
        ]);
    }

    public function downloadMonthly(Request $request, MonthlyUssdReportService $reports): BinaryFileResponse|RedirectResponse
    {
        $client = $request->user()->workspaceOwner();
        $period = $reports->resolvePeriod(
            $request->query('month'),
            $request->query('date_from'),
            $request->query('date_to')
        );

        try {
            return $reports->streamXlsxDownload(
                $client,
                $period['start'],
                $period['end'],
                $period['label'],
                $period['short_label'],
                (bool) ($period['is_all'] ?? false)
            );
        } catch (\Throwable $e) {
            Log::error('Failed generating client monthly XLSX report', [
                'client_id' => $client?->id,
                'month' => $period['month'],
                'error' => $e->getMessage(),
                'exception' => get_class($e),
            ]);

            return redirect()->route('reports.monthly', array_filter([
                'month' => $period['is_custom'] ? null : $period['month'],
                'date_from' => $period['is_custom'] ? $period['start']->format('Y-m-d') : null,
                'date_to' => $period['is_custom'] ? $period['end']->format('Y-m-d') : null,
            ]))->withErrors([
                'report' => 'Unable to generate the Excel report right now: '.$e->getMessage(),
            ]);
        }
    }
}
